// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/http/httputil"
	"net/url"
	"os"
	"path/filepath"
	"syscall"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/capture"
	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/console"
	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"github.com/SavEvens/TeraLab/agent/internal/token"
)

type Server struct {
	cfg        config.Config
	logger     *slog.Logger
	manager    *engine.Manager
	tokens     *token.Store
	console    *console.Gateway
	capture    *capture.Manager
	stream     *capture.Gateway
	listener   net.Listener
	httpServer *http.Server
}

func New(cfg config.Config, logger *slog.Logger) *Server {
	manager := engine.NewManager(cfg, logger)
	tokens := token.New()
	captureManager := capture.NewManager(capture.Config{
		Dumpcap:  cfg.DumpcapBinary,
		TShark:   cfg.TSharkBinary,
		Resolver: manager,
		Logger:   logger,
	})
	// The engine only knows the narrow lifecycle interface, so capture stays
	// uninformed of engine internals and no import cycle is introduced.
	manager.RegisterCaptureLifecycle(captureManager)

	return &Server{
		cfg:     cfg,
		logger:  logger,
		manager: manager,
		tokens:  tokens,
		capture: captureManager,
	}
}

func (s *Server) Run(ctx context.Context) error {
	socketDir := filepath.Dir(s.cfg.SocketPath)
	if err := os.MkdirAll(socketDir, 0o750); err != nil {
		return err
	}
	if s.cfg.SocketGID >= 0 {
		_ = os.Chown(socketDir, 0, s.cfg.SocketGID)
		_ = os.Chmod(socketDir, 0o750)
	}
	if err := os.MkdirAll(s.cfg.RunDir, 0o750); err != nil {
		return err
	}
	// State records are agent-only. Create the root 0700 and re-apply the mode
	// so an upgrade cannot inherit a permissive directory.
	stateDir := s.cfg.StateDir
	if stateDir == "" {
		stateDir = filepath.Join(s.cfg.RunDir, ".state")
	}
	if err := os.MkdirAll(stateDir, 0o700); err != nil {
		return err
	}
	if err := os.Chmod(stateDir, 0o700); err != nil {
		s.logger.Warn("cannot secure the state directory", "path", stateDir, "error", err)
	}
	if os.Geteuid() == 0 {
		if err := os.Chown(stateDir, 0, 0); err != nil {
			s.logger.Warn("cannot own the state directory", "path", stateDir, "error", err)
		}
	}
	if err := os.MkdirAll(s.cfg.ImagesDir, 0o750); err != nil {
		return err
	}
	// Validate the per-lab uid registry before any start. A corrupt file does
	// not stop the agent, but every lab start then fails closed.
	if err := s.manager.PrepareLabUIDs(); err != nil {
		s.logger.Error("per-lab uid registry is invalid; lab starts will fail closed", "error", err)
	}

	if result, err := s.manager.Reconcile(nil); err != nil {
		s.logger.Warn("startup reconciliation incomplete", "error", err)
	} else if len(result.KilledProcesses) > 0 || len(result.RemovedLinks) > 0 || len(result.RemovedDirs) > 0 {
		s.logger.Info("startup reconciliation complete",
			"killed", len(result.KilledProcesses),
			"links", len(result.RemovedLinks),
			"dirs", len(result.RemovedDirs),
		)
	}

	_ = os.Remove(s.cfg.SocketPath)
	listener, err := net.Listen("unix", s.cfg.SocketPath)
	if err != nil {
		return err
	}
	defer func() {
		_ = listener.Close()
		_ = os.Remove(s.cfg.SocketPath)
	}()
	if s.cfg.SocketGID >= 0 {
		_ = os.Chown(s.cfg.SocketPath, 0, s.cfg.SocketGID)
	}
	if err := os.Chmod(s.cfg.SocketPath, s.cfg.SocketMode); err != nil {
		return err
	}

	// The console gateway keeps its own listener behind a loopback proxy; the
	// capture gateway owns the public loopback listener and delegates every
	// non-capture path to it. Console URLs returned to the API still point at
	// the configured address, so no existing console client changes.
	internalAddr, err := s.startConsoleGateway()
	if err != nil {
		return err
	}
	proxyTarget := &url.URL{Scheme: "http", Host: internalAddr}
	s.stream = capture.NewGateway(s.capture, s.cfg.ConsoleAllowedOrigins,
		httputil.NewSingleHostReverseProxy(proxyTarget), s.logger)
	if host, _, splitErr := net.SplitHostPort(s.cfg.ConsoleAddr); splitErr != nil ||
		(host != "127.0.0.1" && host != "localhost") {
		_ = s.console.Shutdown(context.Background())
		return fmt.Errorf("stream listener must bind to loopback: %s", s.cfg.ConsoleAddr)
	}
	front, err := net.Listen("tcp", s.cfg.ConsoleAddr)
	if err != nil {
		_ = s.console.Shutdown(context.Background())
		return err
	}
	s.listener = front
	go func() {
		_ = s.stream.Serve(front)
	}()

	s.httpServer = &http.Server{
		Handler:           s.routes(),
		ConnContext:       connContext,
		ReadHeaderTimeout: 5 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	serveErr := make(chan error, 1)
	go func() {
		serveErr <- s.httpServer.Serve(listener)
	}()
	s.logger.Info("agent listening", "socket", s.cfg.SocketPath,
		"console", s.cfg.ConsoleAddr, "capture", s.cfg.ConsoleAddr)

	select {
	case <-ctx.Done():
		shutdownCtx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		shutdownResources(shutdownCtx, s.capture, s.stream, s.console, s.httpServer, s.manager)
		return nil
	case err := <-serveErr:
		if errors.Is(err, http.ErrServerClosed) {
			return nil
		}
		return err
	}
}

type captureLifecycle interface {
	Shutdown()
}

type gatewayLifecycle interface {
	StopAdmissions()
	Shutdown(context.Context) error
}

type httpShutdowner interface {
	Shutdown(context.Context) error
}

type engineLifecycle interface {
	Shutdown()
}

// shutdownResources stops admissions and cancels capture sessions before
// waiting on HTTP shutdown, so active capture handlers release their children
// and work directories promptly instead of stalling until the context expires.
func shutdownResources(
	ctx context.Context,
	captures captureLifecycle,
	stream gatewayLifecycle,
	consoleGateway gatewayLifecycle,
	api httpShutdowner,
	manager engineLifecycle,
) {
	if captures != nil {
		captures.Shutdown()
	}
	if stream != nil {
		stream.StopAdmissions()
	}
	if consoleGateway != nil {
		consoleGateway.StopAdmissions()
	}
	if api != nil {
		_ = api.Shutdown(ctx)
	}
	if stream != nil {
		_ = stream.Shutdown(ctx)
	}
	if consoleGateway != nil {
		_ = consoleGateway.Shutdown(ctx)
	}
	if manager != nil {
		manager.Shutdown()
	}
}

// reserveLoopbackAddr is replaceable in tests so the EADDRINUSE retry can be
// exercised deterministically.
var reserveLoopbackAddr = freeLoopbackAddr

// startConsoleGateway binds the internal console listener on a fresh loopback
// port. Reserving a port and closing it before the gateway rebinds leaves an
// EADDRINUSE race, so retry with a new port when it loses that race.
func (s *Server) startConsoleGateway() (string, error) {
	var lastErr error
	for attempt := 0; attempt < 16; attempt++ {
		addr, err := reserveLoopbackAddr()
		if err != nil {
			return "", err
		}
		gateway := console.New(addr, s.manager, s.tokens, console.Options{
			AllowedOrigins: s.cfg.ConsoleAllowedOrigins,
			Logger:         s.logger,
		})
		if err := gateway.Start(); err != nil {
			lastErr = err
			_ = gateway.Shutdown(context.Background())
			if errors.Is(err, syscall.EADDRINUSE) {
				continue
			}
			return "", err
		}
		s.console = gateway
		return addr, nil
	}
	return "", fmt.Errorf("cannot bind internal console listener: %w", lastErr)
}

// freeLoopbackAddr reserves an ephemeral loopback port for the internal
// console listener. It is never exposed outside the host.
func freeLoopbackAddr() (string, error) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		return "", err
	}
	addr := listener.Addr().String()
	_ = listener.Close()
	return addr, nil
}

func (s *Server) routes() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /v1/health", s.requireAuth(s.handleHealth))
	mux.HandleFunc("GET /v1/system/status", s.requireAuth(s.handleSystemStatus))
	mux.HandleFunc("POST /v1/node.start", s.requireAuth(s.handleNodeStart))
	mux.HandleFunc("POST /v1/node.stop", s.requireAuth(s.handleNodeStop))
	mux.HandleFunc("POST /v1/node.wipe", s.requireAuth(s.handleNodeWipe))
	mux.HandleFunc("GET /v1/node.status", s.requireAuth(s.handleNodeStatus))
	mux.HandleFunc("POST /v1/console.open", s.requireAuth(s.handleConsoleOpen))
	mux.HandleFunc("POST /v1/lab.ensure", s.requireAuth(s.handleLabEnsure))
	mux.HandleFunc("POST /v1/lab.cleanup", s.requireAuth(s.handleLabCleanup))
	mux.HandleFunc("POST /v1/cleanup.stale", s.requireAuth(s.handleCleanupStale))
	mux.HandleFunc("GET /v1/engines", s.requireAuth(s.handleEngines))
	mux.HandleFunc("POST /v1/image.inspect", s.requireAuth(s.handleImageInspect))
	mux.HandleFunc("GET /v1/docker/images", s.requireAuth(s.handleDockerImages))
	mux.HandleFunc("POST /v1/capture.open", s.requireAuth(s.handleCaptureOpen))
	mux.HandleFunc("POST /v1/capture.exchange", s.requireAuth(s.handleCaptureExchange))
	mux.HandleFunc("POST /v1/capture.stop", s.requireAuth(s.handleCaptureStop))

	return mux
}

func (s *Server) requireAuth(next http.HandlerFunc) http.HandlerFunc {
	return func(writer http.ResponseWriter, request *http.Request) {
		if !s.authorized(request) {
			writeError(writer, http.StatusUnauthorized, "unauthorized", "authentication required")
			return
		}
		next(writer, request)
	}
}
