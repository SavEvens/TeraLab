// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"regexp"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
)

const (
	// MaxActiveCaptures, MaxPerUser and MaxPerInterface are enforced across
	// both pending capabilities and running sessions.
	MaxActiveCaptures = 16
	MaxPerUser        = 2
	MaxPerInterface   = 1

	activityInterval = 15 * time.Second
)

// gracefulStopTimeout bounds how long a clean stop waits for a child to flush
// its buffered pcapng before it is killed. Tests shorten it.
var gracefulStopTimeout = 3 * time.Second

// isGracefulStop reports whether a stop reason must preserve already-captured
// bytes. Client disconnect, backpressure and errors abort immediately instead.
func isGracefulStop(reason string) bool {
	switch reason {
	case EndUser, EndPacketLimit, EndByteLimit, EndTimeLimit, EndNodeStopped, EndAgentShutdown:
		return true
	default:
		return false
	}
}

var (
	ErrInvalidRequest = errors.New("invalid capture request")
	ErrNotFound       = errors.New("capture not found")
	ErrOwnership      = errors.New("capture belongs to another user or node")
	ErrUnavailable    = errors.New("capture is unavailable")
)

var nodeIDPattern = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$`)

// Resolver is the narrow engine surface the capture manager uses. The engine
// package never imports capture, avoiding an import cycle; the composition
// root passes the real engine.Manager here.
type Resolver interface {
	CaptureTarget(nodeID string, index int) (engine.CaptureTarget, error)
	TouchCaptureActivity(nodeID string)
}

// Config carries trusted binary paths from the agent configuration.
type Config struct {
	Dumpcap  string
	TShark   string
	Resolver Resolver
	Logger   *slog.Logger
	Now      func() time.Time
}

// OpenRequest is the strict internal RPC body for capture.open. Unknown JSON
// fields are rejected by the agent handler before this struct is decoded.
type OpenRequest struct {
	LabID          string `json:"lab_id"`
	NodeID         string `json:"node_id"`
	InterfaceIndex int    `json:"interface_index"`
	UserID         string `json:"user_id"`
	Delivery       string `json:"delivery,omitempty"`
	LaunchID       string `json:"launch_id,omitempty"`
	CodeChallenge  string `json:"code_challenge,omitempty"`
	// CodeChallengeMethod must be the literal "S256" for desktop delivery.
	CodeChallengeMethod string `json:"code_challenge_method,omitempty"`
	CaptureFilter       string `json:"capture_filter,omitempty"`
	Snaplen             int    `json:"snaplen,omitempty"`
	MaxPackets          int    `json:"max_packets,omitempty"`
	MaxBytes            int    `json:"max_bytes,omitempty"`
	MaxSeconds          int    `json:"max_seconds,omitempty"`
	Labels              Labels `json:"labels,omitempty"`
}

// OpenResult is returned for both delivery modes. A desktop open carries only
// the launch code; it never returns a raw or WebSocket capability.
type OpenResult struct {
	ID             string    `json:"id"`
	Token          string    `json:"token,omitempty"`
	LaunchID       string    `json:"launch_id,omitempty"`
	LaunchCode     string    `json:"launch_code,omitempty"`
	ExpiresIn      int       `json:"expires_in"`
	Format         string    `json:"format"`
	InterfaceIndex int       `json:"interface_index"`
	StreamMethod   string    `json:"stream_method,omitempty"`
	StreamPath     string    `json:"stream_path,omitempty"`
	StreamHeader   string    `json:"stream_header,omitempty"`
	WSPath         string    `json:"ws_path,omitempty"`
	Subprotocol    string    `json:"subprotocol,omitempty"`
	ExchangePath   string    `json:"exchange_path,omitempty"`
	Limits         LimitData `json:"limits"`
}

// ExchangeRequest is the narrow public code+PKCE exchange forwarded by PHP.
type ExchangeRequest struct {
	LaunchID     string `json:"launch_id"`
	LaunchCode   string `json:"launch_code"`
	CodeVerifier string `json:"code_verifier"`
}

// AuditData is trusted metadata for PHP's audit log. It is never returned to
// the desktop helper and contains no code, challenge, verifier or token.
type AuditData struct {
	LabID          string `json:"lab_id"`
	NodeID         string `json:"node_id"`
	InterfaceIndex int    `json:"interface_index"`
	UserID         string `json:"user_id"`
}

// ExchangeResult carries the one-shot raw capability to the helper via PHP.
type ExchangeResult struct {
	ID           string    `json:"id"`
	Token        string    `json:"token"`
	ExpiresIn    int       `json:"expires_in"`
	Format       string    `json:"format"`
	StreamMethod string    `json:"stream_method"`
	StreamPath   string    `json:"stream_path"`
	StreamHeader string    `json:"stream_header"`
	Limits       LimitData `json:"limits"`
	Audit        AuditData `json:"audit"`
}

// StopRequest identifies one capture by its id and canonical binding.
type StopRequest struct {
	ID             string `json:"id"`
	NodeID         string `json:"node_id"`
	InterfaceIndex int    `json:"interface_index"`
	UserID         string `json:"user_id"`
}

// Session is one authorized, running capture. Streams never outlive it.
type Session struct {
	Binding Binding
	Target  engine.CaptureTarget
	WorkDir string
	Mode    Mode

	ctx    context.Context
	cancel context.CancelFunc
	done   chan struct{}

	mu     sync.Mutex
	reason string
	once   sync.Once
}

func (s *Session) stop(reason string) {
	s.once.Do(func() {
		s.mu.Lock()
		s.reason = reason
		s.mu.Unlock()
		s.cancel()
	})
}

// Reason returns the first terminal reason, or an empty string while the
// capture is still running. Callers choose the fallback for clean completion.
func (s *Session) Reason() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.reason
}

// Manager owns pending capabilities and active sessions. It never persists a
// session and never writes a capture file.
type Manager struct {
	cfg      Config
	store    *Store
	resolver Resolver
	logger   *slog.Logger
	starter  processStarter

	mu       sync.Mutex
	sessions map[string]*Session

	lifecycleMu  sync.Mutex
	shutdownOnce sync.Once
	cleanupStop  chan struct{}
}

func NewManager(cfg Config) *Manager {
	logger := cfg.Logger
	if logger == nil {
		logger = slog.New(slog.NewTextHandler(io.Discard, nil))
	}
	manager := &Manager{
		cfg:      cfg,
		store:    NewStore(),
		resolver: cfg.Resolver,
		logger:   logger,
		starter:  defaultProcessStarter,
		sessions: map[string]*Session{},
	}
	if cfg.Now != nil {
		manager.store = newStoreAt(cfg.Now)
	}
	manager.store.Cleanup()
	manager.cleanupStop = make(chan struct{})
	go manager.sweepLoop(manager.cleanupStop)
	return manager
}

func (m *Manager) sweepLoop(stop chan struct{}) {
	go func() {
		ticker := time.NewTicker(30 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-ticker.C:
				m.store.Cleanup()
			case <-stop:
				return
			}
		}
	}()
}

// programsAvailable checks trusted, fixed binary paths. A missing program
// makes capture unavailable; it never affects other node engines.
func (m *Manager) programsAvailable(mode Mode) bool {
	if !regularFile(m.cfg.Dumpcap) {
		return false
	}
	if mode == ModeAnalyzer && !regularFile(m.cfg.TShark) {
		return false
	}
	return true
}

func regularFile(path string) bool {
	if path == "" {
		return false
	}
	info, err := os.Stat(path)
	return err == nil && !info.IsDir()
}

// Open resolves the interface, validates all options and issues either a raw
// capability or a desktop launch code. No process is started here.
func (m *Manager) Open(request OpenRequest) (OpenResult, error) {
	if !validUserID(request.UserID) || !nodeIDPattern.MatchString(request.NodeID) ||
		request.LabID == "" || !idPattern.MatchString(request.LabID) || request.InterfaceIndex < 0 {
		return OpenResult{}, ErrInvalidRequest
	}
	options, err := normalizeOptions(request)
	if err != nil {
		return OpenResult{}, err
	}
	labels, err := normalizeLabels(request.Labels)
	if err != nil {
		return OpenResult{}, err
	}
	desktop := false
	switch request.Delivery {
	case "", "raw":
		if request.LaunchID != "" || request.CodeChallenge != "" || request.CodeChallengeMethod != "" {
			return OpenResult{}, ErrInvalidRequest
		}
	case "desktop":
		desktop = true
		if !validLaunchID(request.LaunchID) || !validEncodedValue(request.CodeChallenge) ||
			request.CodeChallengeMethod != "S256" {
			return OpenResult{}, ErrInvalidRequest
		}
	default:
		return OpenResult{}, ErrInvalidRequest
	}
	// Raw API and desktop-helper delivery both stream only dumpcap bytes;
	// TShark is needed only when a browser actually opens the analyzer socket.
	if !m.programsAvailable(ModeRaw) {
		return OpenResult{}, ErrUnavailable
	}
	target, err := m.resolver.CaptureTarget(request.NodeID, request.InterfaceIndex)
	if err != nil || target.LabID != request.LabID {
		return OpenResult{}, ErrUnavailable
	}
	id, err := newCaptureID()
	if err != nil {
		return OpenResult{}, ErrUnavailable
	}
	binding := Binding{
		ID:             id,
		LabID:          request.LabID,
		NodeID:         request.NodeID,
		UserID:         request.UserID,
		InterfaceIndex: request.InterfaceIndex,
		Options:        options,
		Labels:         labels,
		Mode:           ModeRaw,
	}

	m.mu.Lock()
	if err := m.checkCapacityLocked(request.UserID, request.NodeID, request.InterfaceIndex); err != nil {
		m.mu.Unlock()
		return OpenResult{}, err
	}
	var pending Pending
	if desktop {
		code, issueErr := m.store.IssueLaunch(binding, request.LaunchID, request.CodeChallenge)
		if issueErr != nil {
			m.mu.Unlock()
			return OpenResult{}, issueErr
		}
		pending = Pending{Binding: binding, Capability: code, Expires: time.Now().Add(DefaultTTL)}
	} else {
		pending, err = m.store.IssueRaw(binding)
		if err != nil {
			m.mu.Unlock()
			return OpenResult{}, err
		}
	}
	m.mu.Unlock()

	m.logger.Info("capture opened", "id", pending.ID, "node", request.NodeID,
		"lab", request.LabID, "interface", request.InterfaceIndex, "user", request.UserID,
		"delivery", request.Delivery)
	result := OpenResult{
		ID:             pending.ID,
		ExpiresIn:      int(DefaultTTL.Seconds()),
		Format:         "pcapng",
		InterfaceIndex: request.InterfaceIndex,
		Limits:         limitsOf(options),
	}
	if desktop {
		result.LaunchID = request.LaunchID
		result.LaunchCode = pending.Capability
		result.ExchangePath = ExchangePath
		return result, nil
	}
	result.Token = pending.Capability
	result.StreamMethod = "POST"
	result.StreamPath = StreamPath
	result.StreamHeader = StreamHeader
	result.WSPath = WSPath
	result.Subprotocol = SubprotocolPrefix + pending.Capability
	return result, nil
}

func (m *Manager) checkCapacityLocked(userID, nodeID string, index int) error {
	active, activeUser, activeIface := 0, 0, 0
	for _, session := range m.sessions {
		active++
		if session.Binding.UserID == userID {
			activeUser++
		}
		if session.Binding.NodeID == nodeID && session.Binding.InterfaceIndex == index {
			activeIface++
		}
	}
	global, pendingUser, pendingIface := m.store.counts(userID, nodeID, index)
	if active+global >= MaxActiveCaptures {
		return ErrCapacity
	}
	if activeUser+pendingUser >= MaxPerUser {
		return ErrUserCapacity
	}
	if activeIface+pendingIface >= MaxPerInterface {
		return ErrInterfaceCapacity
	}
	return nil
}

// Exchange consumes a desktop launch code and returns the one-shot raw stream
// capability. The audit block is for PHP only; the helper must strip it.
func (m *Manager) Exchange(request ExchangeRequest) (ExchangeResult, error) {
	pending, err := m.store.Exchange(request.LaunchID, request.LaunchCode, request.CodeVerifier)
	if err != nil {
		return ExchangeResult{}, err
	}
	m.logger.Info("capture exchanged", "id", pending.ID, "node", pending.NodeID,
		"lab", pending.LabID, "interface", pending.InterfaceIndex, "user", pending.UserID)
	return ExchangeResult{
		ID:           pending.ID,
		Token:        pending.Capability,
		ExpiresIn:    int(DefaultTTL.Seconds()),
		Format:       "pcapng",
		StreamMethod: "POST",
		StreamPath:   StreamPath,
		StreamHeader: StreamHeader,
		Limits:       limitsOf(pending.Options),
		Audit: AuditData{
			LabID:          pending.LabID,
			NodeID:         pending.NodeID,
			InterfaceIndex: pending.InterfaceIndex,
			UserID:         pending.UserID,
		},
	}, nil
}

// Stop ends one active capture. Ownership is checked on all four bound fields:
// a same-lab user cannot stop another user's capture by guessing its id.
func (m *Manager) Stop(request StopRequest) error {
	if !validCaptureID(request.ID) || !validUserID(request.UserID) ||
		!nodeIDPattern.MatchString(request.NodeID) || request.InterfaceIndex < 0 {
		return ErrInvalidRequest
	}
	m.mu.Lock()
	session, ok := m.sessions[request.ID]
	m.mu.Unlock()
	if !ok {
		return ErrNotFound
	}
	if session.Binding.NodeID != request.NodeID ||
		session.Binding.InterfaceIndex != request.InterfaceIndex ||
		session.Binding.UserID != request.UserID {
		return ErrOwnership
	}
	m.finish(session, EndUser)
	return nil
}

// StartSession consumes a capability and registers the session. It deliberately
// does not spawn processes: the gateway does that only after authorization.
func (m *Manager) StartSession(capability string, mode Mode) (*Session, error) {
	pending, ok := m.store.ConsumeRaw(capability)
	if !ok {
		return nil, ErrInvalidCapability
	}
	// A normal capability is redeemable once by either the raw HTTP stream or
	// the browser WebSocket; the delivery mode is chosen at redemption time.
	if !m.programsAvailable(mode) {
		m.store.RevokeCapture(pending.ID)
		return nil, ErrUnavailable
	}
	target, err := m.resolver.CaptureTarget(pending.NodeID, pending.InterfaceIndex)
	if err != nil || target.LabID != pending.LabID {
		m.store.RevokeCapture(pending.ID)
		return nil, ErrUnavailable
	}
	// TShark must never run as root. Fail closed before a session can reach
	// the analyzer gateway if the lab identity is missing in rollback mode.
	if mode == ModeAnalyzer && (target.LabUID == 0 || target.LabGID == 0) {
		m.store.RevokeCapture(pending.ID)
		return nil, ErrUnavailable
	}
	m.mu.Lock()
	if _, exists := m.sessions[pending.ID]; exists {
		m.mu.Unlock()
		m.store.RevokeCapture(pending.ID)
		return nil, ErrInvalidCapability
	}
	// A capability may have been issued before another session became active.
	// Re-check capacity now that the pending entry is consumed.
	active, activeUser, activeIface := 0, 0, 0
	for _, existing := range m.sessions {
		active++
		if existing.Binding.UserID == pending.UserID {
			activeUser++
		}
		if existing.Binding.NodeID == pending.NodeID && existing.Binding.InterfaceIndex == pending.InterfaceIndex {
			activeIface++
		}
	}
	if active >= MaxActiveCaptures || activeUser >= MaxPerUser || activeIface >= MaxPerInterface {
		m.mu.Unlock()
		m.store.RevokeCapture(pending.ID)
		return nil, ErrCapacity
	}
	ctx, cancel := context.WithCancel(context.Background())
	session := &Session{
		Binding: pending.Binding,
		Target:  target,
		WorkDir: workDirFor(target, pending.ID),
		Mode:    mode,
		ctx:     ctx,
		cancel:  cancel,
		done:    make(chan struct{}),
	}
	m.sessions[pending.ID] = session
	m.mu.Unlock()
	m.resolver.TouchCaptureActivity(pending.NodeID)
	go m.activityLoop(session)
	m.logger.Info("capture session started", "id", pending.ID, "node", pending.NodeID,
		"interface", pending.InterfaceIndex, "mode", string(mode))
	return session, nil
}

func (m *Manager) activityLoop(session *Session) {
	defer close(session.done)
	ticker := time.NewTicker(activityInterval)
	defer ticker.Stop()
	for {
		select {
		case <-session.ctx.Done():
			return
		case <-ticker.C:
			m.resolver.TouchCaptureActivity(session.Binding.NodeID)
		}
	}
}

// finish removes a session and tears down its pending artifacts. It is
// idempotent; the first reason wins.
func (m *Manager) finish(session *Session, reason string) {
	if session == nil {
		return
	}
	if reason == "" {
		reason = EndError
	}
	session.stop(reason)
	m.mu.Lock()
	delete(m.sessions, session.Binding.ID)
	m.mu.Unlock()
	m.store.RevokeCapture(session.Binding.ID)
	m.logger.Info("capture session finished", "id", session.Binding.ID, "reason", session.Reason())
}

func (m *Manager) Finish(session *Session, reason string) {
	m.finish(session, reason)
}

// OnCaptureInvalidated is the engine.CaptureLifecycle entry point.
func (m *Manager) OnCaptureInvalidated(nodeID string) {
	m.InvalidateNode(nodeID)
}

// InvalidateNode runs before taps are removed and after exit/reconcile
// invalidates a node.
func (m *Manager) InvalidateNode(nodeID string) {
	if nodeID == "" {
		return
	}
	m.mu.Lock()
	var sessions []*Session
	for _, session := range m.sessions {
		if session.Binding.NodeID == nodeID {
			sessions = append(sessions, session)
		}
	}
	m.mu.Unlock()
	for _, session := range sessions {
		m.finish(session, EndNodeStopped)
	}
	m.store.RevokeNode(nodeID)
}

// Shutdown stops every session before the agent exits. Parent-death signals
// are a backstop, not a replacement for deterministic cleanup.
func (m *Manager) Shutdown() {
	m.shutdownOnce.Do(func() {
		m.mu.Lock()
		var sessions []*Session
		for _, session := range m.sessions {
			sessions = append(sessions, session)
		}
		m.mu.Unlock()
		for _, session := range sessions {
			m.finish(session, EndAgentShutdown)
		}
		m.store.Cleanup()
		m.lifecycleMu.Lock()
		if m.cleanupStop != nil {
			close(m.cleanupStop)
			m.cleanupStop = nil
		}
		m.lifecycleMu.Unlock()
	})
}

// startStream creates pipes and starts dumpcap (and TShark for analyzer mode).
// It returns handles the gateway drains and cleans up.
type captureStream struct {
	dumpcap     *managedProcess
	tshark      *managedProcess
	dumpcapOut  *io.PipeReader
	dumpcapOutW *io.PipeWriter
	tsharkIn    *io.PipeWriter
	tsharkInR   *io.PipeReader
	tsharkOut   *io.PipeReader
	tsharkOutW  *io.PipeWriter
	stderr      *cappedBuffer
}

func (m *Manager) startStream(session *Session) (*captureStream, error) {
	if !m.programsAvailable(session.Mode) {
		return nil, ErrUnavailable
	}
	// Hard invariant: the dissector is never launched with a root identity,
	// even if a target somehow reached here without the StartSession check.
	if session.Mode == ModeAnalyzer && (session.Target.LabUID == 0 || session.Target.LabGID == 0) {
		return nil, ErrUnavailable
	}
	if err := prepareWorkDir(session.WorkDir, session.Target); err != nil {
		return nil, err
	}
	stream := &captureStream{stderr: &cappedBuffer{limit: maxProgramStderr}}
	read, write := io.Pipe()
	stream.dumpcapOut = read
	stream.dumpcapOutW = write
	spec := buildDumpcapSpec(m.cfg.Dumpcap, session.Target, session.Binding.Options, session.WorkDir, write, stream.stderr)
	process, err := m.starter(spec)
	if err != nil {
		_ = read.Close()
		_ = write.Close()
		return nil, err
	}
	stream.dumpcap = process
	// A real child holding the pipe writer is gone when Cmd.Wait returns; close
	// the parent's copy so the reader can observe EOF and drain the remaining
	// bytes. Fake processes in tests close their writer themselves.
	if process.cmd != nil {
		go func() {
			_ = process.wait()
			_ = write.Close()
		}()
	}
	if session.Mode == ModeAnalyzer {
		inRead, inWrite := io.Pipe()
		ekRead, ekWrite := io.Pipe()
		stream.tsharkIn = inWrite
		stream.tsharkInR = inRead
		stream.tsharkOut = ekRead
		stream.tsharkOutW = ekWrite
		tsharkSpec := buildTSharkSpec(m.cfg.TShark, session.Target, session.Binding.Options, session.WorkDir, inRead, ekWrite, stream.stderr)
		process, err := m.starter(tsharkSpec)
		if err != nil {
			_ = read.Close()
			_ = write.Close()
			_ = inRead.Close()
			_ = inWrite.Close()
			_ = ekRead.Close()
			_ = ekWrite.Close()
			return nil, err
		}
		stream.tshark = process
		if process.cmd != nil {
			go func() {
				_ = process.wait()
				_ = ekWrite.Close()
			}()
		}
	}
	return stream, nil
}

func prepareWorkDir(path string, target engine.CaptureTarget) error {
	// Root-owned and traversable (0711): the unprivileged lab uid must be able
	// to walk through it to reach its own private per-capture directory, with
	// no teralab/api supplementary group.
	if err := os.MkdirAll(captureTempRoot(), 0o711); err != nil {
		return fmt.Errorf("create capture temp root: %w", err)
	}
	if err := os.Chmod(captureTempRoot(), 0o711); err != nil {
		return fmt.Errorf("set capture temp root mode: %w", err)
	}
	if err := os.MkdirAll(path, captureWorkMode); err != nil {
		return fmt.Errorf("create capture work directory: %w", err)
	}
	if err := os.Chmod(path, captureWorkMode); err != nil {
		return fmt.Errorf("set capture work directory mode: %w", err)
	}
	// Ownership is best effort in tests; production runs as root and the lab
	// identity must own its empty HOME/TMPDIR.
	if target.LabUID > 0 {
		_ = os.Chown(path, int(target.LabUID), int(target.LabGID))
	}
	return nil
}

// abortStreamPipes unblocks readers/writers on an immediate abort. It is only
// used for prompt stops; a graceful stop keeps dumpcapOut open until EOF.
func abortStreamPipes(stream *captureStream) {
	if stream == nil {
		return
	}
	if stream.dumpcapOut != nil {
		_ = stream.dumpcapOut.CloseWithError(context.Canceled)
	}
	if stream.tsharkIn != nil {
		_ = stream.tsharkIn.Close()
	}
	if stream.tsharkOut != nil {
		_ = stream.tsharkOut.CloseWithError(context.Canceled)
	}
}

// closeStream stops owned processes and closes pipes. It is idempotent so a
// concurrent disconnect and stop cannot double-close or leak a child.
func closeStream(stream *captureStream) {
	if stream == nil {
		return
	}
	if stream.dumpcap != nil && !stream.dumpcap.alreadyWaited() {
		stream.dumpcap.signal(syscall.SIGKILL)
	}
	if stream.tshark != nil && !stream.tshark.alreadyWaited() {
		stream.tshark.signal(syscall.SIGKILL)
	}
	// Do not build an []io.Closer here: a nil *io.PipeWriter stored in an
	// interface is non-nil and would panic on Close.
	if stream.tsharkIn != nil {
		_ = stream.tsharkIn.Close()
	}
	if stream.tsharkInR != nil {
		_ = stream.tsharkInR.Close()
	}
	if stream.tsharkOut != nil {
		_ = stream.tsharkOut.Close()
	}
	if stream.tsharkOutW != nil {
		_ = stream.tsharkOutW.Close()
	}
	if stream.dumpcapOut != nil {
		_ = stream.dumpcapOut.Close()
	}
	if stream.dumpcapOutW != nil {
		_ = stream.dumpcapOutW.Close()
	}
	go func() {
		if stream.dumpcap != nil {
			_ = stream.dumpcap.wait()
		}
		if stream.tshark != nil {
			_ = stream.tshark.wait()
		}
	}()
}

// cleanupWorkDir removes one per-capture context. It never removes the agent's
// temp root or any other capture's directory; no capture files are written
// there in the first place.
func cleanupWorkDir(path string) {
	if path == "" {
		return
	}
	_ = os.RemoveAll(path)
	// Optional tidy-up: only succeeds when no other session is using the base.
	_ = os.Remove(captureTempRoot())
}

func normalizeOptions(request OpenRequest) (Options, error) {
	options := Options{
		CaptureFilter: request.CaptureFilter,
		Snaplen:       request.Snaplen,
		MaxPackets:    request.MaxPackets,
		MaxBytes:      request.MaxBytes,
		MaxSeconds:    request.MaxSeconds,
	}
	if len(options.CaptureFilter) > 1024 || hasControlChars(options.CaptureFilter) {
		return Options{}, fmt.Errorf("%w: invalid capture filter", ErrInvalidRequest)
	}
	if options.Snaplen != 0 && (options.Snaplen < 64 || options.Snaplen > 262144) {
		return Options{}, fmt.Errorf("%w: invalid snaplen", ErrInvalidRequest)
	}
	if options.MaxPackets == 0 {
		options.MaxPackets = 100000
	}
	if options.MaxPackets < 1 || options.MaxPackets > 100000 {
		return Options{}, fmt.Errorf("%w: invalid max_packets", ErrInvalidRequest)
	}
	if options.MaxBytes == 0 {
		options.MaxBytes = 16 << 20
	}
	if options.MaxBytes < 1 || options.MaxBytes > 64<<20 {
		return Options{}, fmt.Errorf("%w: invalid max_bytes", ErrInvalidRequest)
	}
	if options.MaxSeconds == 0 {
		options.MaxSeconds = 300
	}
	if options.MaxSeconds < 1 || options.MaxSeconds > 3600 {
		return Options{}, fmt.Errorf("%w: invalid max_seconds", ErrInvalidRequest)
	}
	return options, nil
}

func normalizeLabels(labels Labels) (Labels, error) {
	for _, value := range []string{labels.Lab, labels.Node, labels.Interface} {
		if len(value) > 128 || hasControlChars(value) {
			return Labels{}, fmt.Errorf("%w: invalid labels", ErrInvalidRequest)
		}
	}
	return labels, nil
}

func hasControlChars(value string) bool {
	for _, character := range value {
		if character < 0x20 || character == 0x7f {
			return true
		}
	}
	return false
}

// validUserID bounds the API-supplied user id retained for ownership and audit.
func validUserID(value string) bool {
	if value == "" || len(value) > 128 {
		return false
	}
	return !hasControlChars(value)
}

var idPattern = nodeIDPattern

// subprotocolValue extracts exactly one capture capability from the requested
// WebSocket subprotocols. Ambiguous and missing values are rejected.
func subprotocolValue(values []string) (value, protocol string, ok bool) {
	for _, header := range values {
		for _, part := range strings.Split(header, ",") {
			candidate := strings.TrimSpace(part)
			if !strings.HasPrefix(candidate, SubprotocolPrefix) {
				continue
			}
			if protocol != "" {
				return "", "", false
			}
			protocol = candidate
			value = strings.TrimPrefix(candidate, SubprotocolPrefix)
		}
	}
	if !validEncodedValue(value) {
		return "", "", false
	}
	return value, protocol, true
}
