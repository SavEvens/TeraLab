// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"bytes"
	"context"
	"errors"
	"log/slog"
	"regexp"
	"strings"
	"sync"
	"time"
)

const (
	// consoleProbeBudget bounds one probe attempt. A guest that has not
	// answered by then is retried instead of being left not ready forever.
	consoleProbeBudget = 60 * time.Second
	// consoleProbeRetryDelay is the first pause between attempts. It grows
	// exponentially up to consoleProbeMaxRetryDelay so a slow boot is not
	// hammered with new console sessions.
	consoleProbeRetryDelay = 5 * time.Second
	// consoleProbeMaxRetryDelay caps the delay between probe attempts.
	consoleProbeMaxRetryDelay = 30 * time.Second
	// consoleProbeTimeoutLogEvery rate-limits "still no prompt" warnings.
	// The first timeout is logged at warning level, then every nth attempt;
	// the attempts in between are logged at debug level.
	consoleProbeTimeoutLogEvery = 5
	// consoleCommandTimeout bounds one replayed command's echo and prompt.
	consoleCommandTimeout = 10 * time.Second
	// consoleWindowBytes is how much console output the probe keeps to match
	// a prompt or one of the first-boot dialogs.
	consoleWindowBytes = 8192
	// consolePromptMaxLineBytes bounds the per-line scanner buffer. A line
	// longer than this cannot be a short device prompt and is discarded, so
	// binary console noise cannot grow memory without limit.
	consolePromptMaxLineBytes = 2048

	pressReturnPrompt = "Press RETURN to get started"
	setupDialogPrompt = "initial configuration dialog"
)

var (
	// consolePromptPattern matches one whole line that looks like an IOS or
	// VPCS prompt: "R1#", "R1(config-if)#", "VPCS>", "lab-sw1.edge#". The
	// line must start with a hostname character and end with the prompt
	// suffix, so banner or log text that merely contains '#' or '>' does not
	// match.
	consolePromptPattern = regexp.MustCompile(`^[A-Za-z0-9_][\w.@/-]*(?:\([^)]*\))?[#>][ \t]*$`)
	// consoleEscapePattern strips ANSI control sequences from console output.
	consoleEscapePattern = regexp.MustCompile(`\x1b\[[0-9;?]*[A-Za-z]`)
)

// promptScanner recognizes whole prompt-shaped lines as console output
// arrives. Recognition happens before the retained diagnostic window is
// truncated, and an observed prompt is never cleared by later syslog/L1
// chatter: it need not remain the final visible line or the last 8 KiB.
type promptScanner struct {
	line     []byte
	overflow bool
	seen     bool
}

// observe feeds a console chunk through the line-oriented matcher. Complete
// lines and the currently incomplete trailing line are checked; positions in
// the middle of a line are not, so an echoed command such as
// "R1#show version" cannot be mistaken for a prompt.
func (s *promptScanner) observe(chunk []byte) {
	for len(chunk) > 0 {
		index := bytes.IndexAny(chunk, "\r\n")
		if index < 0 {
			s.appendLine(chunk)
			s.checkPartialLine()
			return
		}

		terminator := chunk[index]
		s.appendLine(chunk[:index])
		s.finishLine()
		chunk = chunk[index+1:]
		// A real pty emits CRLF; treat it as one line boundary.
		if terminator == '\r' && len(chunk) > 0 && chunk[0] == '\n' {
			chunk = chunk[1:]
		}
	}
}

// reset forgets the current line and the observation, used before replaying a
// command that must be followed by a fresh prompt.
func (s *promptScanner) reset() {
	s.line = s.line[:0]
	s.overflow = false
	s.seen = false
}

func (s *promptScanner) appendLine(data []byte) {
	if s.overflow {
		return
	}
	if len(s.line)+len(data) > consolePromptMaxLineBytes {
		s.overflow = true
		s.line = s.line[:0]
		return
	}
	s.line = append(s.line, data...)
}

func (s *promptScanner) finishLine() {
	if !s.overflow && promptLine(string(s.line)) {
		s.seen = true
	}
	s.line = s.line[:0]
	s.overflow = false
}

func (s *promptScanner) checkPartialLine() {
	if !s.overflow && len(s.line) > 0 && promptLine(string(s.line)) {
		s.seen = true
	}
}

// consoleReader is an internal console viewer. It replays a node's history,
// follows live output and can write command bursts back to the engine. It is
// used only by the agent's own probes; client consoles keep their own
// PTYSession and both receive the same stream.
type consoleReader struct {
	node    *Node
	session *PTYSession

	chunks chan []byte
	closed chan struct{}
	once   sync.Once
	tail   []byte
	scan   promptScanner

	answeredReturn bool
	answeredSetup  bool
}

// newConsoleReader attaches an internal session to a running node.
func (m *Manager) newConsoleReader(node *Node) (*consoleReader, error) {
	session, ok := m.AttachPTY(node.Spec.ID)
	if !ok {
		return nil, errors.New("node console is not available")
	}

	reader := &consoleReader{
		node:    node,
		session: session,
		chunks:  make(chan []byte, 128),
		closed:  make(chan struct{}),
	}
	go reader.read()

	return reader, nil
}

func (r *consoleReader) read() {
	defer close(r.chunks)

	buffer := make([]byte, 4096)
	for {
		count, err := r.session.Read(buffer)
		if count > 0 {
			chunk := append([]byte(nil), buffer[:count]...)
			select {
			case r.chunks <- chunk:
			case <-r.closed:
				return
			}
		}
		if err != nil {
			return
		}
	}
}

func (r *consoleReader) close() {
	r.once.Do(func() {
		close(r.closed)
		_ = r.session.Close()
	})
}

// text is the console window with escapes and carriage returns removed, so a
// dialog can be matched across chunk boundaries.
func (r *consoleReader) text() string {
	text := consoleEscapePattern.ReplaceAllString(string(r.tail), "")
	text = strings.ReplaceAll(text, "\r\n", "\n")

	return strings.ReplaceAll(text, "\r", "")
}

func (r *consoleReader) push(chunk []byte) {
	// Match first: a single burst larger than the diagnostic window must not
	// lose a prompt that arrived before the chatter that follows it.
	r.scan.observe(chunk)
	r.tail = append(r.tail, chunk...)
	if len(r.tail) > consoleWindowBytes {
		r.tail = r.tail[len(r.tail)-consoleWindowBytes:]
	}
}

// promptSeen reports whether a prompt was observed at any point on this
// console, regardless of what arrived afterwards.
func (r *consoleReader) promptSeen() bool {
	return r.scan.seen
}

func (r *consoleReader) nodeDone() <-chan struct{} {
	if r.node == nil {
		return nil
	}

	return r.node.Done
}

func (r *consoleReader) nodeConsoleDone() <-chan struct{} {
	if r.node == nil {
		return nil
	}

	return r.node.consoleDone
}

// write sends one burst. The session serialises it against user input through
// the node write mutex.
func (r *consoleReader) write(command string) error {
	if _, err := r.session.Write([]byte(command)); err != nil {
		return err
	}

	return nil
}

// awaitPrompt reads console output until a prompt line has been observed or
// the timeout expires. IOL first-boot dialogs are answered while it waits.
func (r *consoleReader) awaitPrompt(timeout time.Duration) bool {
	return r.awaitPromptContext(context.Background(), timeout)
}

// awaitPromptContext is awaitPrompt with cancellation for the probe lifecycle.
// It returns as soon as a prompt has been observed, the attempt times out, the
// caller cancels, or the node console exits.
func (r *consoleReader) awaitPromptContext(ctx context.Context, timeout time.Duration) bool {
	if r.promptSeen() {
		return true
	}

	timer := time.NewTimer(timeout)
	defer timer.Stop()

	for {
		select {
		case chunk, ok := <-r.chunks:
			if !ok {
				return r.promptSeen()
			}
			r.push(chunk)
			r.answerDialogs()
			if r.promptSeen() {
				return true
			}
		case <-timer.C:
			return r.promptSeen()
		case <-ctx.Done():
			return r.promptSeen()
		case <-r.nodeDone():
			return r.promptSeen()
		case <-r.nodeConsoleDone():
			return r.promptSeen()
		}
	}
}

// discard forgets buffered output so the next awaitPrompt only matches the
// response to the command that follows.
func (r *consoleReader) discard() {
	r.tail = r.tail[:0]
	r.scan.reset()
	for {
		select {
		case _, ok := <-r.chunks:
			if !ok {
				return
			}
		default:
			return
		}
	}
}

// send replays one command line and waits briefly for the prompt that follows.
func (r *consoleReader) send(command string, timeout time.Duration) bool {
	r.discard()
	if err := r.write(command + "\r"); err != nil {
		return false
	}

	return r.awaitPrompt(timeout)
}

// answerDialogs answers the IOL first-boot prompts once each. A write error
// ends the probe through the next read, so it is ignored here.
func (r *consoleReader) answerDialogs() {
	text := r.text()
	if !r.answeredReturn && strings.Contains(text, pressReturnPrompt) {
		r.answeredReturn = true
		_ = r.write("\r")
	}
	if !r.answeredSetup && strings.Contains(strings.ToLower(text), setupDialogPrompt) {
		r.answeredSetup = true
		_ = r.write("no\r")
	}
}

// promptLine reports whether one console line is a device prompt. Escape
// sequences are stripped first; trailing blanks and NUL padding are ignored.
func promptLine(line string) bool {
	line = consoleEscapePattern.ReplaceAllString(line, "")
	line = strings.TrimRight(line, " \t\x00")

	return consolePromptPattern.MatchString(line)
}

// consolePromptSeen reports whether any line of text is a device prompt. An
// observed prompt need not be the last visible line.
func consolePromptSeen(text string) bool {
	var scanner promptScanner
	scanner.observe([]byte(text))

	return scanner.seen
}

// consoleProbe drives one node's console readiness. It makes sequential,
// bounded attempts until a prompt is observed, the node leaves the running
// state, or the caller cancels. Only one attempt (one console session) is
// attached at a time.
type consoleProbe struct {
	node       *Node
	logger     *slog.Logger
	budget     time.Duration
	retryDelay time.Duration
	maxDelay   time.Duration
	attach     func() (*consoleReader, error)
	afterReady func(*consoleReader)
}

// run probes until ready or cancelled. The post-boot callback runs at most
// once per node: subsequent attempts never replay configuration or open a
// second console after readiness was already published.
func (p *consoleProbe) run(ctx context.Context) {
	if p.node == nil || p.attach == nil {
		return
	}

	delay := p.retryDelay
	for attempt := 1; ; attempt++ {
		if p.stopped(ctx) || p.node.Ready.Load() {
			return
		}

		reader, err := p.attach()
		if err != nil {
			if p.logger != nil {
				p.logger.Debug("console probe attach failed; retrying",
					"node", p.node.Spec.ID, "attempt", attempt, "reason", err)
			}
			if !p.wait(ctx, delay) {
				return
			}
			delay = nextProbeDelay(delay, p.maxDelay)
			continue
		}

		ready := reader.awaitPromptContext(ctx, p.budget)
		if ready {
			// CompareAndSwap keeps the post-boot replay idempotent even if a
			// second probe were ever started for the same node.
			if p.node.Ready.CompareAndSwap(false, true) {
				if p.logger != nil {
					p.logger.Info("node console ready", "node", p.node.Spec.ID)
				}
				if p.afterReady != nil {
					p.afterReady(reader)
				}
			}
			reader.close()
			return
		}

		reader.close()
		if p.stopped(ctx) || p.node.Ready.Load() {
			return
		}
		p.logTimeout(attempt)
		if !p.wait(ctx, delay) {
			return
		}
		delay = nextProbeDelay(delay, p.maxDelay)
	}
}

// stopped reports whether the probe must end: cancellation, process exit, or
// the console stream closing.
func (p *consoleProbe) stopped(ctx context.Context) bool {
	if p.node == nil {
		return true
	}
	if ctx.Err() != nil {
		return true
	}
	if p.node.Done != nil {
		select {
		case <-p.node.Done:
			return true
		default:
		}
	}
	if p.node.consoleDone != nil {
		select {
		case <-p.node.consoleDone:
			return true
		default:
		}
	}

	return false
}

// wait pauses between attempts. It returns false as soon as the probe is
// cancelled or the node lifecycle ends.
func (p *consoleProbe) wait(ctx context.Context, delay time.Duration) bool {
	if delay < 0 {
		delay = 0
	}
	timer := time.NewTimer(delay)
	defer timer.Stop()

	select {
	case <-timer.C:
		return true
	case <-ctx.Done():
		return false
	case <-p.node.Done:
		return false
	case <-p.node.consoleDone:
		return false
	}
}

// logTimeout records a missed attempt. Only node id and attempt metadata are
// logged; raw PTY output may carry credentials or configuration secrets.
func (p *consoleProbe) logTimeout(attempt int) {
	if p.logger == nil {
		return
	}
	attributes := []any{"node", p.node.Spec.ID, "attempt", attempt, "budget", p.budget}
	if attempt == 1 || attempt%consoleProbeTimeoutLogEvery == 0 {
		p.logger.Warn("console prompt not seen; retrying probe", attributes...)

		return
	}
	p.logger.Debug("console prompt not seen; retrying probe", attributes...)
}

// nextProbeDelay doubles the pause up to the configured ceiling.
func nextProbeDelay(current, maximum time.Duration) time.Duration {
	if current <= 0 {
		return 0
	}
	next := current * 2
	if maximum > 0 && next > maximum {
		next = maximum
	}

	return next
}

// startConsoleProbe follows a node console in the background. It answers the
// IOL first-boot dialogs, retries prompt detection with a bounded budget and
// backoff while the node keeps running, marks the node ready once a prompt is
// observed, then runs the optional post-ready step exactly once. A node start
// never depends on the guest.
func (m *Manager) startConsoleProbe(node *Node, afterReady func(*consoleReader)) {
	probe := &consoleProbe{
		node:       node,
		logger:     m.logger,
		budget:     consoleProbeBudget,
		retryDelay: consoleProbeRetryDelay,
		maxDelay:   consoleProbeMaxRetryDelay,
		attach: func() (*consoleReader, error) {
			return m.newConsoleReader(node)
		},
		afterReady: afterReady,
	}

	go probe.run(context.Background())
}
