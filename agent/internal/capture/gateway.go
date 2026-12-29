// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/origin"
	"github.com/gorilla/websocket"
)

const (
	rawChunkSize       = 64 << 10
	frameQueueSize     = 64
	pingInterval       = 30 * time.Second
	captureWSReadLimit = 64 << 10 // inbound analyzer control frames only
	captureWSPongWait  = 90 * time.Second
)

// Timeouts are variables so lifecycle and backpressure tests can use short
// deadlines without waiting for production values.
var (
	frameTimeout     = 2 * time.Second
	writeTimeout     = 10 * time.Second
	drainTimeout     = 5 * time.Second
	abortWaitTimeout = time.Second
)

// errAnalysisAborted stops the EK callback when the drain deadline fires.
var errAnalysisAborted = errors.New("analysis aborted by drain timeout")

// Gateway serves the two loopback stream endpoints. Everything else is
// delegated to the composed console handler so existing console behavior is
// unchanged. It binds no listener of its own: the agent composes it on the
// existing loopback listener.
type Gateway struct {
	manager  *Manager
	origins  []string
	logger   *slog.Logger
	fallback http.Handler
	upgrader websocket.Upgrader

	serverMu     sync.Mutex
	server       *http.Server
	shutdownOnce sync.Once
	shutdownErr  error

	readLimit    int64
	pingInterval time.Duration
	pongWait     time.Duration
	graceTimeout time.Duration
	connections  *wsTracker
}

func NewGateway(manager *Manager, allowedOrigins []string, fallback http.Handler, logger *slog.Logger) *Gateway {
	if logger == nil {
		logger = slog.New(slog.NewTextHandler(io.Discard, nil))
	}
	gateway := &Gateway{
		manager:      manager,
		origins:      append([]string(nil), allowedOrigins...),
		logger:       logger,
		fallback:     fallback,
		readLimit:    captureWSReadLimit,
		pingInterval: pingInterval,
		pongWait:     captureWSPongWait,
		graceTimeout: gracefulStopTimeout,
		connections:  newWSTracker(defaultWSLimits()),
	}
	gateway.upgrader = websocket.Upgrader{
		ReadBufferSize:  4096,
		WriteBufferSize: 4096,
		CheckOrigin:     gateway.checkOrigin,
	}
	return gateway
}

func (g *Gateway) checkOrigin(request *http.Request) bool {
	return origin.Allows(g.origins, request.Header.Get("Origin"), request.Host)
}

// Handler composes the capture endpoints with the existing console routes.
func (g *Gateway) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc(StreamPath, g.handleRaw)
	mux.HandleFunc(WSPath, g.handleWS)
	mux.HandleFunc("/", func(writer http.ResponseWriter, request *http.Request) {
		if g.fallback == nil {
			http.NotFound(writer, request)
			return
		}
		g.fallback.ServeHTTP(writer, request)
	})
	return mux
}

func (g *Gateway) Serve(listener net.Listener) error {
	server := &http.Server{
		Handler:           g.Handler(),
		ReadHeaderTimeout: 5 * time.Second,
		IdleTimeout:       60 * time.Second,
	}
	g.serverMu.Lock()
	g.server = server
	g.serverMu.Unlock()
	return server.Serve(listener)
}

// StopAdmissions rejects new capture WebSocket handshakes immediately.
func (g *Gateway) StopAdmissions() {
	g.connections.stopAdmissions()
}

// Shutdown stops capture WebSocket admissions, waits for active handlers and
// upgraded connections to finish draining within ctx, then closes any
// remaining upgraded connections before returning.
func (g *Gateway) Shutdown(ctx context.Context) error {
	g.shutdownOnce.Do(func() {
		g.connections.stopAdmissions()
		g.serverMu.Lock()
		server := g.server
		g.serverMu.Unlock()
		if server != nil {
			g.shutdownErr = server.Shutdown(ctx)
		}
		g.connections.waitEmpty(ctx)
		g.connections.closeAll()
	})
	return g.shutdownErr
}

// handleRaw streams exact pcapng bytes to an authenticated API client. A
// startup failure is reported as JSON before a 200 header; once bytes begin,
// failures terminate the stream instead of appending JSON to pcapng.
func (g *Gateway) handleRaw(writer http.ResponseWriter, request *http.Request) {
	if request.Method != http.MethodPost {
		http.Error(writer, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	// The raw stream is also consumed by non-browser clients (curl piped into
	// Wireshark and the loopback desktop helper) which send the capability
	// header but no Origin. Enforce the allowlist only when an Origin is
	// actually present; the WebSocket handshake below stays strict because
	// browsers always send Origin there.
	if request.Header.Get("Origin") != "" && !g.checkOrigin(request) {
		g.reject(request, "origin")
		http.Error(writer, "capture origin is not allowed", http.StatusForbidden)
		return
	}
	if request.URL.RawQuery != "" {
		g.reject(request, "query")
		http.Error(writer, "capture tokens must not be sent in the URL", http.StatusUnauthorized)
		return
	}
	values := request.Header.Values(StreamHeader)
	if len(values) != 1 || strings.Contains(values[0], ",") {
		g.reject(request, "header")
		http.Error(writer, "exactly one capture capability header is required", http.StatusUnauthorized)
		return
	}
	capability := strings.TrimSpace(values[0])
	session, err := g.manager.StartSession(capability, ModeRaw)
	if err != nil {
		g.reject(request, "capability")
		http.Error(writer, "invalid or expired capture capability", http.StatusUnauthorized)
		return
	}
	defer g.manager.Finish(session, session.Reason())

	stream, err := g.manager.startStream(session)
	if err != nil {
		g.writeStartupError(writer)
		return
	}
	defer cleanupWorkDir(session.WorkDir)
	defer closeStream(stream)
	stopWatchdog := g.watchdog(session, stream)
	defer stopWatchdog()

	// A raw stream that is idle between packets must still observe the client
	// going away instead of holding the session and privileged child until a
	// byte arrives or max_seconds expires.
	disconnectDone := make(chan struct{})
	defer close(disconnectDone)
	go func() {
		select {
		case <-request.Context().Done():
			session.stop(EndDisconnect)
			abortStreamPipes(stream)
		case <-disconnectDone:
		}
	}()

	first := make([]byte, rawChunkSize)
	count, readErr := stream.dumpcapOut.Read(first)
	if count == 0 {
		g.writeStartupError(writer)
		return
	}
	_ = readErr
	writer.Header().Set("Content-Type", "application/x-pcapng")
	writer.Header().Set("Cache-Control", "no-store")
	writer.Header().Set("X-Content-Type-Options", "nosniff")
	writer.Header().Set("Content-Disposition", `attachment; filename="capture-`+session.Binding.ID+`.pcapng"`)
	writer.WriteHeader(http.StatusOK)

	// Force chunked encoding: a pcapng stream has no known length and must
	// begin delivering bytes immediately through the proxy.
	writer.Header().Del("Content-Length")
	if err := http.NewResponseController(writer).Flush(); err != nil {
		_ = err
	}
	chunk := first[:count]
	maxBytes := int64(session.Binding.Options.MaxBytes)
	written := int64(count)
	if written > maxBytes {
		chunk = chunk[:maxBytes]
		written = maxBytes
		session.stop(EndByteLimit)
	}
	if !g.writeRaw(writer, chunk) {
		session.stop(EndBackpressure)
		return
	}
	limitReached := false
	for {
		buffer := make([]byte, rawChunkSize)
		n, err := stream.dumpcapOut.Read(buffer)
		if n > 0 {
			remaining := maxBytes - written
			if int64(n) > remaining {
				n = int(remaining)
				session.stop(EndByteLimit)
				limitReached = true
			}
			written += int64(n)
			if !g.writeRaw(writer, buffer[:n]) {
				session.stop(EndBackpressure)
				break
			}
		}
		if err != nil {
			break
		}
		// A clean stop must still drain dumpcap's buffered bytes to EOF; an
		// immediate abort is already unblocked by the watchdog.
		if session.Reason() != "" && (!isGracefulStop(session.Reason()) || limitReached) {
			break
		}
	}
	// Reaching the limit is a clean end. A client that closed early keeps its
	// disconnect reason; a hard time limit keeps its own reason.
	if session.Reason() == "" {
		session.stop(EndUser)
	}
}

func (g *Gateway) writeRaw(writer http.ResponseWriter, data []byte) bool {
	controller := http.NewResponseController(writer)
	if err := controller.SetWriteDeadline(time.Now().Add(writeTimeout)); err != nil {
		// Recorders and some wrappers do not support deadlines; the write
		// itself is still bounded by the client connection.
		_ = err
	}
	_, err := writer.Write(data)
	if err != nil {
		return false
	}
	// Deliver each chunk immediately: clients may read the header and stop
	// the capture while later packets are still being flushed.
	_ = controller.Flush()
	return true
}

func (g *Gateway) writeStartupError(writer http.ResponseWriter) {
	writer.Header().Set("Content-Type", "application/json; charset=utf-8")
	writer.Header().Set("Cache-Control", "no-store")
	writer.WriteHeader(http.StatusBadGateway)
	// No stderr, no filter and no host path is included in this response.
	_, _ = writer.Write([]byte(`{"ok":false,"error":{"code":"capture_start_failed","message":"capture could not start"}}` + "\n"))
}

func (g *Gateway) reject(request *http.Request, reason string) {
	g.logger.Warn("capture handshake rejected", "path", request.URL.Path,
		"remote", request.RemoteAddr, "reason", reason)
}

// watchdog unblocks reads when a session is stopped and enforces the hard
// duration limit even if dumpcap's own autostop misbehaves.
func (g *Gateway) watchdog(session *Session, stream *captureStream) func() {
	// Use the immutable per-gateway snapshot taken at construction so a live
	// handler never reads mutable test/configuration state.
	grace := g.graceTimeout
	done := make(chan struct{})
	var once sync.Once
	finish := func() {
		once.Do(func() { close(done) })
	}
	go func() {
		select {
		case <-session.ctx.Done():
			if isGracefulStop(session.Reason()) {
				// dumpcap flushes its userspace pcapng buffer on SIGINT; on
				// SIGTERM it exits without flushing and buffered packets are
				// lost. The handler keeps reading stdout until EOF, so a clean
				// stop delivers every captured packet. A hard deadline remains
				// as a backstop for a child that ignores the signal.
				if stream.dumpcap != nil {
					stream.dumpcap.signal(syscall.SIGINT)
				}
				timer := time.NewTimer(grace)
				defer timer.Stop()
				select {
				case <-timer.C:
					abortStreamPipes(stream)
					closeStream(stream)
				case <-done:
				}
				return
			}
			// Disconnect, backpressure and errors abort promptly.
			abortStreamPipes(stream)
			closeStream(stream)
		case <-done:
		}
	}()
	timer := time.AfterFunc(time.Duration(session.Binding.Options.MaxSeconds)*time.Second, func() {
		session.stop(EndTimeLimit)
	})
	return func() {
		finish()
		timer.Stop()
	}
}

type streamFrame struct {
	binary bool
	data   []byte
}

// handleWS serves the mixed-protocol browser analyzer. Binary frames are
// consecutive unmodified pcapng bytes; text frames are versioned JSON events.
func (g *Gateway) handleWS(writer http.ResponseWriter, request *http.Request) {
	if request.Method != http.MethodGet {
		http.Error(writer, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	if !g.checkOrigin(request) {
		g.reject(request, "origin")
		http.Error(writer, "capture origin is not allowed", http.StatusForbidden)
		return
	}
	if request.URL.RawQuery != "" {
		g.reject(request, "query")
		http.Error(writer, "capture tokens must not be sent in the URL", http.StatusUnauthorized)
		return
	}
	capability, protocol, ok := subprotocolValue(request.Header.Values("Sec-WebSocket-Protocol"))
	if !ok {
		g.reject(request, "subprotocol")
		http.Error(writer, "missing or ambiguous capture subprotocol", http.StatusUnauthorized)
		return
	}
	session, err := g.manager.StartSession(capability, ModeAnalyzer)
	if err != nil {
		g.logger.Warn("capture handshake rejected", "path", request.URL.Path,
			"remote", request.RemoteAddr, "reason", "capability", "detail", err.Error())
		http.Error(writer, "invalid or expired capture capability", http.StatusUnauthorized)
		return
	}
	lease, ok := g.connections.acquire(session.Binding.UserID, session.Binding.NodeID)
	if !ok {
		g.manager.Finish(session, EndError)
		http.Error(writer, "too many capture WebSocket connections", http.StatusTooManyRequests)
		return
	}
	defer lease.release()
	upgrader := g.upgrader
	upgrader.Subprotocols = []string{protocol}
	connection, err := upgrader.Upgrade(writer, request, nil)
	if err != nil {
		g.manager.Finish(session, EndError)
		return
	}
	if !g.connections.track(lease, connection) {
		g.manager.Finish(session, EndError)
		return
	}
	defer connection.Close()
	g.configureWebSocket(connection)
	reason := g.runAnalyzer(session, connection)
	g.manager.Finish(session, reason)
}

func (g *Gateway) configureWebSocket(connection *websocket.Conn) {
	if g.readLimit > 0 {
		connection.SetReadLimit(g.readLimit)
	}
	if g.pongWait > 0 {
		_ = connection.SetReadDeadline(time.Now().Add(g.pongWait))
		connection.SetPongHandler(func(string) error {
			return connection.SetReadDeadline(time.Now().Add(g.pongWait))
		})
	}
}

func (g *Gateway) runAnalyzer(session *Session, connection *websocket.Conn) string {
	stream, err := g.manager.startStream(session)
	if err != nil {
		g.sendEvents(connection, session, nil, EventError, ErrorData{Code: ErrCodeStartup, Message: "capture could not start"})
		g.sendEvents(connection, session, nil, EventEnd, EndData{Reason: EndError, Complete: false})
		return EndError
	}
	defer cleanupWorkDir(session.WorkDir)
	defer closeStream(stream)
	stopWatchdog := g.watchdog(session, stream)
	defer stopWatchdog()

	out := make(chan streamFrame, frameQueueSize)
	writeDone := make(chan struct{})
	// out is never closed: a closed channel could still be selected by a
	// concurrent sender and panic. Instead the writer is stopped explicitly
	// after every sender (including the EK reader) has finished.
	writeStop := make(chan struct{})
	var stopOnce sync.Once
	stopWriting := func() { stopOnce.Do(func() { close(writeStop) }) }
	// abort tells the EK callback to stop emitting on a drain timeout.
	abort := make(chan struct{})
	var abortOnce sync.Once
	abortAnalysis := func() { abortOnce.Do(func() { close(abort) }) }
	var seq atomic.Uint64
	var captured atomic.Uint64
	var bytesSeen atomic.Uint64
	emit := func(frameType string, data any) error {
		body, err := json.Marshal(Event{
			V: EventVersion, Type: frameType, ID: session.Binding.ID,
			Seq: seq.Add(1), Data: data,
		})
		if err != nil {
			return err
		}
		select {
		case <-abort:
			return context.Canceled
		default:
		}
		select {
		case out <- streamFrame{data: body}:
			return nil
		case <-abort:
			return context.Canceled
		case <-writeStop:
			return context.Canceled
		case <-session.ctx.Done():
			return context.Canceled
		case <-time.After(frameTimeout):
			session.stop(EndBackpressure)
			return context.Canceled
		}
	}
	emitBinary := func(data []byte) error {
		select {
		case <-abort:
			return context.Canceled
		default:
		}
		select {
		case out <- streamFrame{binary: true, data: data}:
			return nil
		case <-abort:
			return context.Canceled
		case <-writeStop:
			return context.Canceled
		case <-session.ctx.Done():
			return context.Canceled
		case <-time.After(frameTimeout):
			session.stop(EndBackpressure)
			return context.Canceled
		}
	}
	// Terminal events must be delivered even after a stop has cancelled the
	// session; otherwise a slow consumer or backpressure stop would hide the
	// reason from the client.
	emitFinal := func(frameType string, data any) {
		body, err := json.Marshal(Event{
			V: EventVersion, Type: frameType, ID: session.Binding.ID,
			Seq: seq.Add(1), Data: data,
		})
		if err != nil {
			return
		}
		select {
		case out <- streamFrame{data: body}:
		case <-writeStop:
		case <-time.After(frameTimeout):
		}
	}
	feedTShark := func(data []byte) error {
		if stream.tsharkIn == nil {
			return nil
		}
		result := make(chan error, 1)
		go func() {
			_, err := stream.tsharkIn.Write(data)
			result <- err
		}()
		select {
		case err := <-result:
			return err
		case <-session.ctx.Done():
			return context.Canceled
		case <-time.After(frameTimeout):
			session.stop(EndBackpressure)
			return context.Canceled
		}
	}

	writeFrame := func(frame streamFrame) bool {
		_ = connection.SetWriteDeadline(time.Now().Add(writeTimeout))
		messageType := websocket.TextMessage
		if frame.binary {
			messageType = websocket.BinaryMessage
		}
		if err := connection.WriteMessage(messageType, frame.data); err != nil {
			var netErr net.Error
			if errors.As(err, &netErr) && netErr.Timeout() {
				session.stop(EndBackpressure)
			} else {
				session.stop(EndDisconnect)
			}
			return false
		}
		return true
	}
	go func() {
		defer close(writeDone)
		// If the writer exits on a socket error there is no consumer left;
		// unblock all pending emit calls instead of letting them wait for the
		// full frame timeout.
		defer stopWriting()
		for {
			select {
			case frame := <-out:
				if !writeFrame(frame) {
					return
				}
			case <-writeStop:
				// All senders have finished. Drain what is already queued
				// without blocking, so the end event stays final.
				for {
					select {
					case frame := <-out:
						if !writeFrame(frame) {
							return
						}
					default:
						return
					}
				}
			}
		}
	}()
	// Control frames and client disconnects are observed on a separate reader.
	disconnect := make(chan struct{})
	pongWait := g.pongWait
	go func() {
		defer close(disconnect)
		for {
			if _, _, err := connection.ReadMessage(); err != nil {
				session.stop(EndDisconnect)
				return
			}
			if pongWait > 0 {
				_ = connection.SetReadDeadline(time.Now().Add(pongWait))
			}
		}
	}()
	if interval := g.pingInterval; interval > 0 {
		go func() {
			ticker := time.NewTicker(interval)
			defer ticker.Stop()
			for {
				select {
				case <-session.ctx.Done():
					return
				case <-ticker.C:
					deadline := time.Now().Add(writeTimeout)
					_ = connection.WriteControl(websocket.PingMessage, nil, deadline)
				}
			}
		}()
	}

	// A startup failure must reach the browser as a safe error event before
	// any pcapng bytes are sent.
	first := make([]byte, rawChunkSize)
	count, readErr := stream.dumpcapOut.Read(first)
	if count == 0 {
		_ = readErr
		emitFinal(EventError, ErrorData{Code: ErrCodeStartup, Message: "capture could not start"})
		emitFinal(EventEnd, EndData{Reason: EndError, Complete: false})
		stopWriting()
		<-writeDone
		return EndError
	}

	ready := ReadyData{
		Format: "pcapng", Lab: session.Binding.Labels.Lab, Node: session.Binding.Labels.Node,
		Interface:      session.Binding.Labels.Interface,
		InterfaceIndex: session.Binding.InterfaceIndex,
		Limits:         limitsOf(session.Binding.Options),
	}
	_ = emit(EventReady, ready)
	firstChunk := first[:count]
	if uint64(len(firstChunk)) > uint64(session.Binding.Options.MaxBytes) {
		firstChunk = firstChunk[:session.Binding.Options.MaxBytes]
		session.stop(EndByteLimit)
	}
	if err := emitBinary(append([]byte(nil), firstChunk...)); err != nil {
		stopWriting()
		<-writeDone
		return session.Reason()
	}
	bytesSeen.Add(uint64(len(firstChunk)))
	if err := feedTShark(firstChunk); err != nil {
		session.stop(EndBackpressure)
	}

	analysisDone := make(chan error, 1)
	analysisExited := make(chan struct{})
	go func() {
		defer close(analysisExited)
		analysisDone <- ReadEK(stream.tsharkOut, func(packet PacketData) error {
			select {
			case <-abort:
				return errAnalysisAborted
			default:
			}
			captured.Add(1)
			return emit(EventPacket, packet)
		})
	}()

	for {
		buffer := make([]byte, rawChunkSize)
		n, err := stream.dumpcapOut.Read(buffer)
		if n > 0 {
			original := n
			remaining := uint64(session.Binding.Options.MaxBytes) - bytesSeen.Load()
			if uint64(n) > remaining {
				n = int(remaining)
				session.stop(EndByteLimit)
			}
			if n > 0 {
				bytesSeen.Add(uint64(n))
				if emitBinary(append([]byte(nil), buffer[:n]...)) != nil {
					break
				}
				if feedTShark(buffer[:n]) != nil {
					break
				}
			}
			// At the byte limit the read can truncate to zero. Never emit a
			// zero-length binary frame, and never keep draining afterwards.
			if n == 0 || n != original {
				break
			}
		}
		if err != nil {
			break
		}
		// Clean stops keep draining to EOF so pcapng bytes and EK events are
		// complete; prompt aborts stop immediately.
		if session.Reason() != "" && !isGracefulStop(session.Reason()) {
			break
		}
	}
	// Close the writer ends so TShark sees a clean pcapng EOF and can drain.
	_ = stream.dumpcapOutW.Close()
	if stream.tsharkIn != nil {
		_ = stream.tsharkIn.Close()
	}

	var analysisErr error
	select {
	case analysisErr = <-analysisDone:
	case <-time.After(drainTimeout):
		// A slow dissector must not keep the stream open forever. Abort its
		// callback, then wait for that goroutine to leave before stopping the
		// writer: no sender may still be active when the final events are
		// queued, and out is intentionally never closed.
		abortAnalysis()
		session.stop(EndError)
		analysisErr = ErrEKMalformed
		select {
		case <-analysisExited:
		case <-time.After(abortWaitTimeout):
			// The watchdog closes the TShark pipes on stop, so ReadEK normally
			// returns here. If it cannot, emit still honours abort/writeStop,
			// so no late send can panic or block the writer.
		}
	}
	reason := session.Reason()
	if reason == "" {
		reason = EndUser
	}
	complete := reason == EndUser || reason == EndPacketLimit || reason == EndByteLimit || reason == EndTimeLimit
	if analysisErr != nil && !errors.Is(analysisErr, io.EOF) && (reason == "" || reason == EndError) {
		emitFinal(EventError, ErrorData{Code: ErrCodeDissector, Message: "dissector output was invalid"})
		complete = false
		reason = EndError
	}
	if captured.Load() >= uint64(session.Binding.Options.MaxPackets) && complete {
		reason = EndPacketLimit
	}
	counters := StatusData{
		Captured: captured.Load(), Displayed: captured.Load(),
		Dropped: 0, Bytes: bytesSeen.Load(), State: "complete",
	}
	emitFinal(EventStatus, counters)
	emitFinal(EventEnd, EndData{
		Reason: reason, Complete: complete,
		Captured: counters.Captured, Displayed: counters.Displayed,
		Dropped: counters.Dropped, Bytes: counters.Bytes,
	})
	stopWriting()
	<-writeDone
	return reason
}

// sendEvents is used for the pre-stream error path where no write loop exists.
func (g *Gateway) sendEvents(connection *websocket.Conn, session *Session, seq *atomic.Uint64, frameType string, data any) {
	var counter atomic.Uint64
	if seq == nil {
		seq = &counter
	}
	body, err := json.Marshal(Event{
		V: EventVersion, Type: frameType, ID: session.Binding.ID,
		Seq: seq.Add(1), Data: data,
	})
	if err != nil {
		return
	}
	_ = connection.SetWriteDeadline(time.Now().Add(writeTimeout))
	_ = connection.WriteMessage(websocket.TextMessage, body)
}
