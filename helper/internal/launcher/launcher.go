// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package launcher composes discovery, code exchange, the loopback relay and
// Wireshark startup. It is deliberately given a lifecycle context, never the
// browser request context, so closing the browser does not stop a launched
// desktop capture.
package launcher

import (
	"context"
	"io"
	"log/slog"
	"os/exec"
	"sync"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/discovery"
	"github.com/SavEvens/TeraLab/helper/internal/exchange"
	"github.com/SavEvens/TeraLab/helper/internal/relay"
)

const maxProcessOutput = 4096

// Config holds the small, injectable collaborators of a launch.
type Config struct {
	Discovery *discovery.Discovery
	Exchange  *exchange.Client
	Relay     *relay.Relay
	Exec      func(path string, port int) (*exec.Cmd, error)
	Logger    *slog.Logger
}

// Proof is everything the helper carries from an enrolled handshake and the
// API response. The verifier never leaves helper memory.
type Proof struct {
	LaunchID   string
	LaunchCode string
	ServerBase string
	Verifier   string
	Challenge  string
}

// Handle exposes completion for tests and diagnostics. The browser response
// is sent as soon as Wireshark has connected; streaming continues afterwards.
type Handle struct {
	Port int

	mu   sync.Mutex
	done chan struct{}
	err  error
}

// Done is closed when the background relay has finished.
func (h *Handle) Done() <-chan struct{} {
	return h.done
}

// Err returns the safe error code of a finished relay, or nil.
func (h *Handle) Err() error {
	h.mu.Lock()
	defer h.mu.Unlock()
	return h.err
}

func (h *Handle) finish(err error) {
	h.mu.Lock()
	h.err = err
	h.mu.Unlock()
	close(h.done)
}

// Launcher performs one desktop launch at a time per helper process. Multiple
// launches are serialised by the caller's rate limiter and pending store.
type Launcher struct {
	cfg    Config
	logger *slog.Logger
}

// New fills in the direct process builder and a discard logger.
func New(cfg Config) *Launcher {
	if cfg.Exec == nil {
		cfg.Exec = discovery.Command
	}
	if cfg.Logger == nil {
		cfg.Logger = slog.New(slog.NewTextHandler(io.Discard, nil))
	}
	return &Launcher{cfg: cfg, logger: cfg.Logger}
}

// Launch verifies Wireshark, redeems the code, binds an ephemeral loopback
// socket, starts Wireshark with the exact fixed argv and accepts its single
// connection. The HTTP-to-socket copy then runs in the background.
func (l *Launcher) Launch(ctx context.Context, proof Proof) (*Handle, error) {
	installed := l.cfg.Discovery.Find(ctx)
	if !installed.Compatible {
		return nil, apierr.New(apierr.CodeWiresharkMissing, "compatible wireshark is not installed")
	}
	capability, err := l.cfg.Exchange.Exchange(ctx, proof.ServerBase, proof.LaunchID, proof.LaunchCode, proof.Verifier)
	if err != nil {
		return nil, err
	}
	listener, port, err := l.cfg.Relay.Listen(ctx)
	if err != nil {
		return nil, err
	}
	streamURL, err := exchange.StreamURL(proof.ServerBase, capability.StreamPath)
	if err != nil {
		_ = listener.Close()
		return nil, err
	}
	command, err := l.cfg.Exec(installed.Path, port)
	if err != nil || command == nil {
		_ = listener.Close()
		return nil, apierr.Wrap(apierr.CodeRelayFailed, "wireshark could not be prepared", err)
	}
	command.Stdout = io.Discard
	command.Stderr = &boundedDiscard{limit: maxProcessOutput}
	if err := command.Start(); err != nil {
		_ = listener.Close()
		return nil, apierr.Wrap(apierr.CodeRelayFailed, "wireshark could not be started", err)
	}
	go func() { _ = command.Wait() }()

	connection, err := l.cfg.Relay.Accept(ctx, listener)
	if err != nil {
		_ = command.Process.Kill()
		return nil, err
	}

	streamHTTP := l.cfg.Exchange.StreamHTTP
	if streamHTTP == nil {
		streamHTTP = l.cfg.Exchange.HTTP
	}
	handle := &Handle{Port: port, done: make(chan struct{})}
	go func() {
		relayErr := l.cfg.Relay.Stream(ctx, connection, streamURL, capability.StreamHeader, capability.Token, streamHTTP)
		if relayErr != nil {
			l.logger.Info("capture relay ended", "code", string(apierr.CodeOf(relayErr)))
		}
		handle.finish(relayErr)
	}()
	return handle, nil
}

// boundedDiscard accepts process output without retaining it. Wireshark
// stderr is never logged, relayed or written to disk.
type boundedDiscard struct {
	limit int
	seen  int
}

func (w *boundedDiscard) Write(p []byte) (int, error) {
	if w.seen < w.limit {
		w.seen += len(p)
		if w.seen > w.limit {
			w.seen = w.limit
		}
	}
	return len(p), nil
}
