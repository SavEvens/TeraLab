// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/gorilla/websocket"
)

var allowedCaptureOrigin = []string{"http://capture.test"}

var syntheticPCAPNG = []byte{0x0a, 0x0d, 0x0d, 0x0a, 0x1a, 0x2b, 0x3c, 0x4d, 0x00, 0xff, 0x10}

func syntheticEK(number int) []byte {
	return []byte(`{"index":{"_index":"packets"}}` + "\n" +
		`{"timestamp":"2026-12-01T00:00:00Z","layers":{"frame":{"frame.number":"` + itoa(number) +
		`","frame.len":"11","frame.info":"Echo (ping) request"},"ip":{"ip.src":"10.0.0.1","ip.dst":"10.0.0.2"},"icmp":{"type":"8"}}}` + "\n")
}

// scriptedStarter feeds synthetic in-memory streams into the real pipe and
// event plumbing without root, real Wireshark or capture files.
type scriptedStarter struct {
	mu          sync.Mutex
	dumpcap     string
	tshark      string
	pcapng      []byte
	ek          []byte
	blockTShark bool
	keepOpen    bool
	splitWrites bool
	specs       []ProcessSpec
}

func (s *scriptedStarter) start(spec ProcessSpec) (*managedProcess, error) {
	s.mu.Lock()
	s.specs = append(s.specs, spec)
	s.mu.Unlock()
	switch spec.Path {
	case s.dumpcap:
		writer, _ := spec.Stdout.(io.WriteCloser)
		go func() {
			if len(s.pcapng) > 0 {
				if s.splitWrites {
					half := len(s.pcapng) / 2
					_, _ = writer.Write(s.pcapng[:half])
					// io.Pipe reads never coalesce separate writes; the delay
					// makes two distinct pcapng chunks deterministic.
					time.Sleep(20 * time.Millisecond)
					_, _ = writer.Write(s.pcapng[half:])
				} else {
					_, _ = writer.Write(s.pcapng)
				}
			}
			if !s.keepOpen {
				_ = writer.Close()
			}
		}()
	case s.tshark:
		if !s.blockTShark {
			go func() {
				if reader, ok := spec.Stdin.(io.Reader); ok {
					_, _ = io.Copy(io.Discard, reader)
				}
				if writer, ok := spec.Stdout.(io.WriteCloser); ok {
					_, _ = writer.Write(s.ek)
					_ = writer.Close()
				}
			}()
		}
	}
	return &managedProcess{}, nil
}

func (s *scriptedStarter) snapshot() []ProcessSpec {
	s.mu.Lock()
	defer s.mu.Unlock()
	return append([]ProcessSpec(nil), s.specs...)
}

func newGatewayServerWithGateway(t *testing.T, manager *Manager, logger *slog.Logger) (*Gateway, *httptest.Server) {
	t.Helper()
	gateway := NewGateway(manager, allowedCaptureOrigin, nil, logger)
	server := httptest.NewServer(gateway.Handler())
	t.Cleanup(server.Close)
	// Close upgraded connections, cancel any remaining sessions, and wait for
	// handlers to release their leases before closing httptest and before the
	// next test can mutate package configuration.
	t.Cleanup(func() {
		gateway.connections.closeAll()
		deadline := time.Now().Add(time.Second)
		for gateway.connections.activeCount() != 0 && time.Now().Before(deadline) {
			time.Sleep(10 * time.Millisecond)
		}
		manager.Shutdown()
		deadline = time.Now().Add(time.Second)
		for gateway.connections.activeCount() != 0 && time.Now().Before(deadline) {
			time.Sleep(10 * time.Millisecond)
		}
		if remaining := gateway.connections.activeCount(); remaining != 0 {
			t.Errorf("capture gateway still has %d active WebSocket handlers at cleanup", remaining)
		}
	})
	return gateway, server
}

func newGatewayServer(t *testing.T, manager *Manager, logger *slog.Logger) *httptest.Server {
	t.Helper()
	_, server := newGatewayServerWithGateway(t, manager, logger)
	return server
}

func openRawToken(t *testing.T, manager *Manager) (OpenResult, StopRequest) {
	t.Helper()
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	stop := StopRequest{ID: opened.ID, NodeID: "node-1", InterfaceIndex: 0, UserID: "user-1"}
	return opened, stop
}

// termStarter starts a harmless /bin/sh child that honours (or ignores) real
// SIGINT delivery — the signal dumpcap uses to flush its pcapng buffer — so
// graceful-stop behaviour is exercised end to end without root or Wireshark.
type termStarter struct {
	dumpcap string
	body    string
	env     []string
}

func (s *termStarter) start(spec ProcessSpec) (*managedProcess, error) {
	if spec.Path != s.dumpcap {
		return &managedProcess{}, nil
	}
	command := exec.Command("/bin/sh", "-c", s.body)
	command.Env = append([]string{"PATH=/usr/bin:/bin"}, s.env...)
	command.Stdout = spec.Stdout
	command.Stderr = spec.Stderr
	if err := command.Start(); err != nil {
		return nil, err
	}
	return &managedProcess{cmd: command}, nil
}

// Regression: a clean user stop must let dumpcap flush packets buffered in
// userspace. The parent SIGKILLed immediately and lost them, producing a valid
// pcapng with only its section header.
func TestRawStreamUserStopFlushesBufferedPackets(t *testing.T) {
	manager, _ := newTestManager(t)
	const header, packets = "HEADER!", "PACKETS!"
	marker := filepath.Join(t.TempDir(), "signal")
	starter := &termStarter{
		dumpcap: manager.cfg.Dumpcap,
		// Only SIGINT flushes; SIGTERM is recorded and exits without packets.
		// This mirrors real dumpcap, which loses buffered packets on SIGTERM.
		body: `printf '%s' "$HEADER"; ` +
			`trap 'printf INT > "$MARKER"; printf "%s" "$TAIL"; exit 0' INT; ` +
			`trap 'printf TERM > "$MARKER"; exit 1' TERM; ` +
			`while :; do sleep 0.05; done`,
		env: []string{"HEADER=" + header, "TAIL=" + packets, "MARKER=" + marker},
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, stop := openRawToken(t, manager)

	request, _ := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	// Let the fake capture write its first chunk before the DELETE-equivalent
	// stop. Reading only at EOF keeps the test independent of proxy flushing.
	time.Sleep(50 * time.Millisecond)
	if err := manager.Stop(stop); err != nil {
		t.Fatalf("Stop: %v", err)
	}
	body, err := io.ReadAll(response.Body)
	if err != nil {
		t.Fatalf("read stream: %v", err)
	}
	if string(body) != header+packets {
		t.Fatalf("stream = %q, want flushed %q", body, header+packets)
	}
	if got, err := os.ReadFile(marker); err != nil || string(got) != "INT" {
		t.Fatalf("clean signal = %q (err %v), want INT", got, err)
	}
	waitFor(t, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	})
}

// A child that ignores the clean SIGINT must be killed after a bounded grace
// period; the stream must not end immediately (prompt-abort path) nor hang.
func TestRawStreamIgnoresIntIsKilledAfterGrace(t *testing.T) {
	manager, _ := newTestManager(t)
	marker := filepath.Join(t.TempDir(), "signal")
	starter := &termStarter{
		dumpcap: manager.cfg.Dumpcap,
		body: `printf '%s' "$HEADER"; ` +
			`trap 'printf INT > "$MARKER"' INT; ` +
			`trap 'printf TERM > "$MARKER"' TERM; ` +
			`while :; do sleep 0.05; done`,
		env: []string{"HEADER=HEADER!", "MARKER=" + marker},
	}
	manager.starter = starter.start
	previous := gracefulStopTimeout
	gracefulStopTimeout = 200 * time.Millisecond
	t.Cleanup(func() { gracefulStopTimeout = previous })
	server := newGatewayServer(t, manager, nil)
	opened, stop := openRawToken(t, manager)

	request, _ := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	time.Sleep(50 * time.Millisecond)
	started := time.Now()
	if err := manager.Stop(stop); err != nil {
		t.Fatalf("Stop: %v", err)
	}
	if _, err := io.Copy(io.Discard, response.Body); err != nil {
		t.Fatalf("read after stop: %v", err)
	}
	elapsed := time.Since(started)
	if elapsed < 100*time.Millisecond || elapsed > 3*time.Second {
		t.Fatalf("graceful kill window = %s, want roughly the 200ms grace period", elapsed)
	}
	if got, err := os.ReadFile(marker); err != nil || string(got) != "INT" {
		t.Fatalf("clean signal = %q (err %v), want INT", got, err)
	}
	waitFor(t, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	})
}

// blockingChildStarter launches a real unprivileged shell child that ignores
// graceful stop signals and emits no stdout, recording its process group PID.
type blockingChildStarter struct {
	dumpcap string
	started chan int
}

func (s *blockingChildStarter) start(spec ProcessSpec) (*managedProcess, error) {
	if spec.Path != s.dumpcap {
		return &managedProcess{}, nil
	}
	command := exec.Command("/bin/sh", "-c", "trap '' INT TERM; while :; do sleep 0.05; done")
	command.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	command.Stdout = spec.Stdout
	command.Stderr = spec.Stderr
	if err := command.Start(); err != nil {
		return nil, err
	}
	s.started <- command.Process.Pid
	return &managedProcess{cmd: command}, nil
}

func waitForConditionWithin(t *testing.T, timeout time.Duration, condition func() bool, message string) {
	t.Helper()
	deadline := time.Now().Add(timeout)
	for time.Now().Before(deadline) {
		if condition() {
			return
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatal(message)
}

// Regression HIGH-10: a capture child that ignores graceful signals must still
// be escalated, killed and reaped after a stop instead of surviving as a
// background goroutine's already-waited flag suggests.
func TestRawStreamStopKillsAndReapsChildIgnoringSignals(t *testing.T) {
	manager, _ := newTestManager(t)
	previous := gracefulStopTimeout
	gracefulStopTimeout = 150 * time.Millisecond
	t.Cleanup(func() { gracefulStopTimeout = previous })

	starter := &blockingChildStarter{dumpcap: manager.cfg.Dumpcap, started: make(chan int, 1)}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, stop := openRawToken(t, manager)

	result := make(chan error, 1)
	go func() {
		request, err := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
		if err != nil {
			result <- err
			return
		}
		request.Header.Set(StreamHeader, opened.Token)
		response, err := http.DefaultClient.Do(request)
		if err == nil {
			_, _ = io.Copy(io.Discard, response.Body)
			_ = response.Body.Close()
		}
		result <- err
	}()

	var pid int
	select {
	case pid = <-starter.started:
	case <-time.After(3 * time.Second):
		t.Fatal("fake capture child did not start")
	}
	t.Cleanup(func() {
		if pid > 0 {
			_ = syscall.Kill(-pid, syscall.SIGKILL)
			_ = syscall.Kill(pid, syscall.SIGKILL)
		}
	})

	time.Sleep(50 * time.Millisecond)
	if err := manager.Stop(stop); err != nil {
		t.Fatalf("Stop: %v", err)
	}
	select {
	case err := <-result:
		if err != nil {
			t.Fatalf("stream request: %v", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("raw stream did not finish after stop")
	}
	waitForConditionWithin(t, time.Second, func() bool {
		err := syscall.Kill(pid, 0)
		return errors.Is(err, syscall.ESRCH)
	}, fmt.Sprintf("capture child %d survived stop without being reaped", pid))
	waitForConditionWithin(t, 2*time.Second, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	}, "capture session remained registered after stop")
}

// Regression MED-30: an idle raw capture request whose client disconnects must
// cancel the session promptly instead of waiting for traffic or max_seconds.
func TestRawStreamIdleDisconnectStopsSession(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, keepOpen: true,
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, _ := openRawToken(t, manager)

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, server.URL+StreamPath, nil)
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatalf("request: %v", err)
	}
	if response.StatusCode != http.StatusOK {
		_ = response.Body.Close()
		t.Fatalf("status = %d, want 200", response.StatusCode)
	}
	header := make([]byte, len(syntheticPCAPNG))
	if _, err := io.ReadFull(response.Body, header); err != nil {
		_ = response.Body.Close()
		t.Fatalf("read initial capture bytes: %v", err)
	}
	cancel()
	_ = response.Body.Close()
	waitForConditionWithin(t, 1500*time.Millisecond, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	}, "idle disconnected raw capture session remained active")
}

// Regression MED-31: capture analyzer sockets bound inbound frames and close a
// connection that sends an oversized message, releasing its session.
func TestCaptureWebSocketOversizedFrameStopsSession(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, keepOpen: true,
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	connection := dialCaptureWS(t, server, opened.Token)
	defer connection.Close()
	_ = connection.SetWriteDeadline(time.Now().Add(3 * time.Second))
	if err := connection.WriteMessage(websocket.BinaryMessage, make([]byte, (64<<10)+1)); err != nil {
		t.Fatalf("write oversized frame: %v", err)
	}
	waitForConditionWithin(t, 1500*time.Millisecond, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	}, "capture session survived an oversized WebSocket frame")
}

func TestRawStreamExactBytesAndHeaders(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark, pcapng: syntheticPCAPNG,
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, stop := openRawToken(t, manager)

	request, err := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatalf("request: %v", err)
	}
	defer response.Body.Close()
	body, err := io.ReadAll(response.Body)
	if err != nil {
		t.Fatal(err)
	}
	if response.StatusCode != http.StatusOK {
		t.Fatalf("status = %d, body = %s", response.StatusCode, body)
	}
	if !bytes.Equal(body, syntheticPCAPNG) {
		t.Fatalf("pcapng bytes changed: %x", body)
	}
	for header, want := range map[string]string{
		"Content-Type": "application/x-pcapng", "Cache-Control": "no-store",
		"X-Content-Type-Options": "nosniff",
	} {
		if got := response.Header.Get(header); got != want {
			t.Fatalf("%s = %q, want %q", header, got, want)
		}
	}
	if response.ContentLength >= 0 {
		t.Fatalf("stream must not carry Content-Length, got %d", response.ContentLength)
	}
	if !strings.Contains(response.Header.Get("Content-Disposition"), opened.ID) {
		t.Fatalf("attachment name must be derived from the capture id: %s", response.Header.Get("Content-Disposition"))
	}
	if len(starter.snapshot()) != 1 {
		t.Fatalf("expected only dumpcap to start, got %d processes", len(starter.snapshot()))
	}
	if globalPending(manager) != 0 {
		t.Fatal("session was not released after the stream ended")
	}
	if err := manager.Stop(stop); err == nil {
		t.Fatal("ended capture should not be stoppable again")
	}
}

func TestRawStreamAuthorizationRejections(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark, pcapng: syntheticPCAPNG}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, _ := openRawToken(t, manager)

	cases := []struct {
		name   string
		origin string
		query  string
		header string
		extra  string
		status int
	}{
		{name: "foreign origin", origin: "http://evil.test", header: opened.Token, status: http.StatusForbidden},
		{name: "query token no origin", query: "?token=" + opened.Token, header: opened.Token, status: http.StatusUnauthorized},
		{name: "no header no origin", status: http.StatusUnauthorized},
		{name: "duplicate header no origin", header: opened.Token, extra: opened.Token, status: http.StatusUnauthorized},
		{name: "no header with allowed origin", origin: allowedCaptureOrigin[0], status: http.StatusUnauthorized},
	}
	for index, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			target := server.URL + StreamPath + testCase.query
			request, err := http.NewRequest(http.MethodPost, target, nil)
			if err != nil {
				t.Fatal(err)
			}
			if testCase.origin != "" {
				request.Header.Set("Origin", testCase.origin)
			}
			if testCase.header != "" {
				request.Header.Add(StreamHeader, testCase.header)
			}
			if testCase.extra != "" {
				request.Header.Add(StreamHeader, testCase.extra)
			}
			response, err := http.DefaultClient.Do(request)
			if err != nil {
				t.Fatal(err)
			}
			_ = response.Body.Close()
			if response.StatusCode != testCase.status {
				t.Fatalf("status = %d, want %d", response.StatusCode, testCase.status)
			}
			_ = index
		})
	}
	// A rejected handshake must not consume the capability.
	request, _ := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(response.Body)
	_ = response.Body.Close()
	if response.StatusCode != http.StatusOK || !bytes.Equal(body, syntheticPCAPNG) {
		t.Fatalf("valid stream after rejections: status=%d body=%x", response.StatusCode, body)
	}
}

// Regression: curl and the desktop helper send only the token header, with
// no Origin. The raw endpoint must accept that client, while the WebSocket
// handshake stays strict.
func TestRawStreamAcceptsTokenOnlyWithoutOrigin(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark, pcapng: syntheticPCAPNG}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, _ := openRawToken(t, manager)

	request, err := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	if err != nil {
		t.Fatal(err)
	}
	// Deliberately no Origin header: token-only client.
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatalf("request: %v", err)
	}
	body, err := io.ReadAll(response.Body)
	_ = response.Body.Close()
	if err != nil {
		t.Fatal(err)
	}
	if response.StatusCode != http.StatusOK {
		t.Fatalf("status = %d, want 200 (token-only client), body = %s", response.StatusCode, body)
	}
	if !bytes.Equal(body, syntheticPCAPNG) {
		t.Fatalf("pcapng bytes changed: %x", body)
	}
}

func TestRawStreamInvalidFilterFailsBeforeHeaders(t *testing.T) {
	manager, _ := newTestManager(t)
	// Simulate dumpcap rejecting a filter: no bytes and immediate EOF.
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, _ := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-1", InterfaceIndex: 0,
		CaptureFilter: "not-a-filter",
	})
	request, _ := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(response.Body)
	_ = response.Body.Close()
	if response.StatusCode != http.StatusBadGateway {
		t.Fatalf("status = %d, want 502", response.StatusCode)
	}
	if strings.Contains(string(body), "not-a-filter") || strings.Contains(string(body), "/usr/bin") {
		t.Fatalf("startup error leaked internals: %s", body)
	}
	if !strings.Contains(string(body), "capture_start_failed") {
		t.Fatalf("safe JSON error missing: %s", body)
	}
}

func TestRawStreamDisconnectStopsSession(t *testing.T) {
	manager, _ := newTestManager(t)
	// A dumpcap that never writes keeps the stream open until the client leaves.
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, _ := openRawToken(t, manager)

	ctx, cancel := context.WithCancel(context.Background())
	request, _ := http.NewRequestWithContext(ctx, http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	cancel()
	_ = response.Body.Close()
	waitFor(t, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	})
}

func TestWebSocketMixedFramesAndEventOrdering(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, ek: syntheticEK(1),
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-2", InterfaceIndex: 0,
		Labels: Labels{Lab: "Lab A", Node: "R1", Interface: "Gi0/0"},
	})
	if err != nil {
		t.Fatal(err)
	}
	protocol := SubprotocolPrefix + opened.Token
	dialer := websocket.Dialer{Subprotocols: []string{protocol}}
	headers := http.Header{"Origin": []string{allowedCaptureOrigin[0]}}
	connection, response, err := dialer.Dial("ws"+strings.TrimPrefix(server.URL, "http")+WSPath, headers)
	if err != nil {
		if response != nil {
			body, _ := io.ReadAll(response.Body)
			t.Fatalf("dial: %v (status %d, body %s)", err, response.StatusCode, body)
		}
		t.Fatalf("dial: %v", err)
	}
	defer connection.Close()
	if connection.Subprotocol() != protocol {
		t.Fatalf("subprotocol = %q, want %q", connection.Subprotocol(), protocol)
	}

	var binary bytes.Buffer
	var events []Event
	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		_ = connection.SetReadDeadline(time.Now().Add(time.Second))
		messageType, data, err := connection.ReadMessage()
		if err != nil {
			t.Fatalf("read: %v", err)
		}
		if messageType == websocket.BinaryMessage {
			_, _ = binary.Write(data)
			continue
		}
		var event Event
		if err := json.Unmarshal(data, &event); err != nil {
			t.Fatalf("event JSON: %v", err)
		}
		if event.V != EventVersion || event.ID != opened.ID {
			t.Fatalf("bad envelope: %#v", event)
		}
		events = append(events, event)
		if event.Type == EventEnd {
			break
		}
	}
	if !bytes.Equal(binary.Bytes(), syntheticPCAPNG) {
		t.Fatalf("binary frames changed pcapng: %x", binary.Bytes())
	}
	if len(events) < 4 {
		t.Fatalf("events = %d: %#v", len(events), events)
	}
	types := make([]string, 0, len(events))
	for _, event := range events {
		types = append(types, event.Type)
	}
	wantPrefix := []string{EventReady, EventPacket, EventStatus, EventEnd}
	if !hasPrefix(types, wantPrefix) {
		t.Fatalf("event order = %v, want prefix %v", types, wantPrefix)
	}
	if types[len(types)-1] != EventEnd {
		t.Fatal("end was not the final event")
	}
	var end EndData
	body, _ := json.Marshal(events[len(events)-1].Data)
	if err := json.Unmarshal(body, &end); err != nil {
		t.Fatal(err)
	}
	if end.Reason != EndUser || !end.Complete {
		t.Fatalf("end = %#v", end)
	}
	var ready ReadyData
	body, _ = json.Marshal(events[0].Data)
	if err := json.Unmarshal(body, &ready); err != nil {
		t.Fatal(err)
	}
	if ready.Lab != "Lab A" || ready.Node != "R1" || ready.Interface != "Gi0/0" || ready.Format != "pcapng" {
		t.Fatalf("ready = %#v", ready)
	}
	if len(starter.snapshot()) != 2 {
		t.Fatalf("analyzer must start dumpcap and tshark, got %d", len(starter.snapshot()))
	}
}

func hasPrefix(got, want []string) bool {
	if len(got) < len(want) {
		return false
	}
	for index := range want {
		if got[index] != want[index] {
			return false
		}
	}
	return true
}

func TestWebSocketAuthorizationRejections(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark, pcapng: syntheticPCAPNG}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, _ := openRawToken(t, manager)
	url := "ws" + strings.TrimPrefix(server.URL, "http") + WSPath

	cases := []struct {
		name      string
		origin    string
		protocol  string
		query     string
		wantHTTP  int
		wantError bool
	}{
		{name: "bad origin", origin: "http://evil.test", protocol: SubprotocolPrefix + opened.Token, wantHTTP: http.StatusForbidden},
		{name: "missing origin", protocol: SubprotocolPrefix + opened.Token, wantHTTP: http.StatusForbidden},
		{name: "query token", origin: allowedCaptureOrigin[0], protocol: SubprotocolPrefix + opened.Token,
			query: "?token=" + opened.Token, wantHTTP: http.StatusUnauthorized},
		{name: "missing subprotocol", origin: allowedCaptureOrigin[0], wantHTTP: http.StatusUnauthorized},
		{name: "ambiguous subprotocol", origin: allowedCaptureOrigin[0],
			protocol: SubprotocolPrefix + opened.Token + "," + "teralab.capture.other", wantHTTP: http.StatusUnauthorized},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			dialer := websocket.Dialer{Subprotocols: []string{testCase.protocol}}
			if testCase.name == "ambiguous subprotocol" {
				dialer.Subprotocols = []string{SubprotocolPrefix + opened.Token, "teralab.capture.other"}
			}
			headers := http.Header{}
			if testCase.origin != "" {
				headers.Set("Origin", testCase.origin)
			}
			connection, response, err := dialer.Dial(url+testCase.query, headers)
			if err == nil {
				_ = connection.Close()
				t.Fatal("handshake unexpectedly succeeded")
			}
			if response == nil || response.StatusCode != testCase.wantHTTP {
				t.Fatalf("status = %v, want %d", response, testCase.wantHTTP)
			}
		})
	}
	// Consuming the capability once must prevent every later handshake.
	if _, err := manager.StartSession(opened.Token, ModeAnalyzer); err != nil {
		t.Fatalf("first consume: %v", err)
	}
	dialer := websocket.Dialer{Subprotocols: []string{SubprotocolPrefix + opened.Token}}
	headers := http.Header{"Origin": []string{allowedCaptureOrigin[0]}}
	if connection, response, err := dialer.Dial(url, headers); err == nil {
		_ = connection.Close()
		t.Fatal("replayed capability was accepted")
	} else if response == nil || response.StatusCode != http.StatusUnauthorized {
		t.Fatalf("replay status = %v, want 401", response)
	}
}

func TestWebSocketBackpressureOnBlockedTShark(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: bytes.Repeat(syntheticPCAPNG, 32), blockTShark: true,
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(OpenRequest{LabID: "lab-1", NodeID: "node-1", UserID: "user-3", InterfaceIndex: 0})
	if err != nil {
		t.Fatal(err)
	}
	previous, previousDrain := frameTimeout, drainTimeout
	frameTimeout = 50 * time.Millisecond
	drainTimeout = 100 * time.Millisecond
	t.Cleanup(func() { frameTimeout, drainTimeout = previous, previousDrain })

	dialer := websocket.Dialer{Subprotocols: []string{SubprotocolPrefix + opened.Token}}
	headers := http.Header{"Origin": []string{allowedCaptureOrigin[0]}}
	connection, _, err := dialer.Dial("ws"+strings.TrimPrefix(server.URL, "http")+WSPath, headers)
	if err != nil {
		t.Fatal(err)
	}
	defer connection.Close()
	found := false
	deadline := time.Now().Add(3 * time.Second)
	for time.Now().Before(deadline) {
		_, data, err := connection.ReadMessage()
		if err != nil {
			break
		}
		if bytes.Contains(data, []byte(`"type":"end"`)) && bytes.Contains(data, []byte(`"reason":"backpressure"`)) {
			found = true
			break
		}
	}
	if !found {
		t.Fatal("no backpressure end event")
	}
}

func dialCaptureWSStatus(server *httptest.Server, capability string) (*websocket.Conn, *http.Response, error) {
	dialer := websocket.Dialer{Subprotocols: []string{SubprotocolPrefix + capability}}
	headers := http.Header{"Origin": []string{allowedCaptureOrigin[0]}}
	return dialer.Dial("ws"+strings.TrimPrefix(server.URL, "http")+WSPath, headers)
}

func dialCaptureWS(t *testing.T, server *httptest.Server, capability string) *websocket.Conn {
	t.Helper()
	connection, _, err := dialCaptureWSStatus(server, capability)
	if err != nil {
		t.Fatalf("dial: %v", err)
	}
	return connection
}

func mustOpenCapture(t *testing.T, manager *Manager, user, node string, index int) OpenResult {
	t.Helper()
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: node, UserID: user, InterfaceIndex: index,
	})
	if err != nil {
		t.Fatalf("Open(%s/%s/%d): %v", user, node, index, err)
	}
	return opened
}

func newCaptureLimitTest(t *testing.T, limits wsLimits) (*Manager, *Gateway, *httptest.Server) {
	t.Helper()
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, keepOpen: true,
	}
	manager.starter = starter.start
	gateway, server := newGatewayServerWithGateway(t, manager, nil)
	gateway.connections.limits = limits
	return manager, gateway, server
}

// MED-31: capture WebSocket admissions are bounded per node, per user and
// globally, reject excess handshakes, and release capacity on close.
func TestCaptureWebSocketConnectionLimits(t *testing.T) {
	t.Run("per node", func(t *testing.T) {
		manager, gateway, server := newCaptureLimitTest(t, wsLimits{global: 4, perUser: 4, perNode: 1})
		first := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-1", 0).Token)
		waitForConditionWithin(t, time.Second, func() bool {
			return gateway.connections.activeCount() == 1
		}, "first capture WebSocket was not tracked")
		secondToken := mustOpenCapture(t, manager, "user-2", "node-1", 1).Token
		connection, response, err := dialCaptureWSStatus(server, secondToken)
		if err == nil {
			_ = connection.Close()
			t.Fatal("second capture connection on the same node was admitted")
		}
		if response == nil || response.StatusCode != http.StatusTooManyRequests {
			if response != nil {
				_ = response.Body.Close()
				t.Fatalf("per-node rejection status = %d, want 429", response.StatusCode)
			}
			t.Fatalf("per-node rejection error: %v", err)
		}
		_ = response.Body.Close()
		_ = first.Close()
		waitForConditionWithin(t, time.Second, func() bool {
			return gateway.connections.activeCount() == 0
		}, "capture capacity was not released after close")
		recovered := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-2", "node-1", 1).Token)
		_ = recovered.Close()
	})

	t.Run("per user", func(t *testing.T) {
		manager, gateway, server := newCaptureLimitTest(t, wsLimits{global: 4, perUser: 1, perNode: 4})
		first := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-1", 0).Token)
		secondToken := mustOpenCapture(t, manager, "user-1", "node-2", 0).Token
		connection, response, err := dialCaptureWSStatus(server, secondToken)
		if err == nil {
			_ = connection.Close()
			t.Fatal("second capture connection for the same user was admitted")
		}
		if response == nil || response.StatusCode != http.StatusTooManyRequests {
			if response != nil {
				_ = response.Body.Close()
				t.Fatalf("per-user rejection status = %d, want 429", response.StatusCode)
			}
			t.Fatalf("per-user rejection error: %v", err)
		}
		_ = response.Body.Close()
		_ = first.Close()
		waitForConditionWithin(t, time.Second, func() bool {
			return gateway.connections.activeCount() == 0
		}, "capture user capacity was not released")
		recovered := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-2", 0).Token)
		_ = recovered.Close()
	})

	t.Run("global", func(t *testing.T) {
		manager, gateway, server := newCaptureLimitTest(t, wsLimits{global: 2, perUser: 4, perNode: 4})
		first := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-1", 0).Token)
		second := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-2", "node-2", 0).Token)
		thirdToken := mustOpenCapture(t, manager, "user-3", "node-3", 0).Token
		connection, response, err := dialCaptureWSStatus(server, thirdToken)
		if err == nil {
			_ = connection.Close()
			t.Fatal("third capture connection exceeded the global limit")
		}
		if response == nil || response.StatusCode != http.StatusTooManyRequests {
			if response != nil {
				_ = response.Body.Close()
				t.Fatalf("global rejection status = %d, want 429", response.StatusCode)
			}
			t.Fatalf("global rejection error: %v", err)
		}
		_ = response.Body.Close()
		_ = second.Close()
		waitForConditionWithin(t, time.Second, func() bool {
			return gateway.connections.activeCount() == 1
		}, "capture global capacity was not released")
		recovered := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-3", "node-3", 0).Token)
		_ = recovered.Close()
		_ = first.Close()
	})
}

// MED-31: a failed WebSocket upgrade releases admissions and consumes no
// ongoing capacity.
func TestCaptureWebSocketUpgradeFailureReleasesCapacity(t *testing.T) {
	manager, gateway, server := newCaptureLimitTest(t, wsLimits{global: 1, perUser: 1, perNode: 1})
	token := mustOpenCapture(t, manager, "user-1", "node-1", 0).Token
	request, err := http.NewRequest(http.MethodGet, server.URL+WSPath, nil)
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set("Sec-WebSocket-Protocol", SubprotocolPrefix+token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	_ = response.Body.Close()
	if response.StatusCode < 400 {
		t.Fatalf("non-WebSocket upgrade status = %d, want error", response.StatusCode)
	}
	waitForConditionWithin(t, time.Second, func() bool {
		return gateway.connections.activeCount() == 0
	}, "failed upgrade leaked capture connection capacity")
	connection := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-1", 0).Token)
	_ = connection.Close()
}

// MED-31: capture WebSocket liveness releases a peer that stops answering
// pings, allowing a new connection to use the freed capacity.
func TestCaptureWebSocketLivenessReleasesCapacity(t *testing.T) {
	manager, gateway, server := newCaptureLimitTest(t, wsLimits{global: 1, perUser: 1, perNode: 1})
	gateway.pongWait = 120 * time.Millisecond
	gateway.pingInterval = 30 * time.Millisecond
	connection := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-1", 0).Token)
	defer connection.Close()
	// Do not read from the client socket, so Gorilla cannot process pings or
	// send pongs. The server's read deadline must expire and release capacity.
	waitForConditionWithin(t, 2*time.Second, func() bool {
		return gateway.connections.activeCount() == 0
	}, "unresponsive capture WebSocket was not released by liveness timeout")
	recovered := dialCaptureWS(t, server, mustOpenCapture(t, manager, "user-1", "node-1", 0).Token)
	_ = recovered.Close()
}

// Regression: the watchdog grace period is snapshotted when the gateway is
// constructed instead of reading mutable global configuration from a live
// handler. Changing the package default after construction must not alter an
// existing gateway's graceful-stop escalation deadline.
func TestGatewayWatchdogUsesCreationGraceSnapshot(t *testing.T) {
	manager, _ := newTestManager(t)
	previous := gracefulStopTimeout
	t.Cleanup(func() { gracefulStopTimeout = previous })

	gracefulStopTimeout = 100 * time.Millisecond
	gateway := NewGateway(manager, allowedCaptureOrigin, nil, nil)
	gracefulStopTimeout = 5 * time.Second

	ctx, cancel := context.WithCancel(context.Background())
	session := &Session{
		Binding: Binding{Options: Options{MaxSeconds: 3600}},
		ctx:     ctx,
		cancel:  cancel,
		done:    make(chan struct{}),
	}
	read, write := io.Pipe()
	stream := &captureStream{dumpcapOut: read, dumpcapOutW: write}
	stopWatchdog := gateway.watchdog(session, stream)
	defer stopWatchdog()

	readResult := make(chan error, 1)
	go func() {
		buffer := make([]byte, 1)
		_, err := read.Read(buffer)
		readResult <- err
	}()
	session.stop(EndUser)

	select {
	case <-readResult:
	case <-time.After(time.Second):
		abortStreamPipes(stream)
		closeStream(stream)
		<-readResult
		t.Fatal("watchdog did not use the grace timeout snapshotted at gateway creation")
	}
}

// MED-32/HIGH-10: shutdown cancels active capture, preserves a final event
// when possible, removes the work directory, and is idempotent.
func TestCaptureGatewayShutdownPreservesFinalEventAndIsIdempotent(t *testing.T) {
	manager, _ := newTestManager(t)
	previous := gracefulStopTimeout
	gracefulStopTimeout = 100 * time.Millisecond
	t.Cleanup(func() { gracefulStopTimeout = previous })
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, keepOpen: true,
	}
	manager.starter = starter.start
	gateway, server := newGatewayServerWithGateway(t, manager, nil)
	opened := mustOpenCapture(t, manager, "user-1", "node-1", 0)
	connection := dialCaptureWS(t, server, opened.Token)
	defer connection.Close()
	waitForConditionWithin(t, time.Second, func() bool {
		return gateway.connections.activeCount() == 1
	}, "capture WebSocket was not active before shutdown")
	// Consume the initial ready/binary output so the stream is fully running.
	_ = connection.SetReadDeadline(time.Now().Add(time.Second))
	for {
		messageType, _, err := connection.ReadMessage()
		if err != nil {
			t.Fatalf("read initial capture frame: %v", err)
		}
		if messageType == websocket.BinaryMessage {
			break
		}
	}

	manager.Shutdown()
	shutdownCtx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
	defer cancel()
	started := time.Now()
	if err := gateway.Shutdown(shutdownCtx); err != nil {
		t.Fatalf("gateway shutdown: %v", err)
	}
	if elapsed := time.Since(started); elapsed > time.Second {
		t.Fatalf("gateway shutdown took %s", elapsed)
	}

	var end EndData
	_ = connection.SetReadDeadline(time.Now().Add(2 * time.Second))
	for {
		_, data, err := connection.ReadMessage()
		if err != nil {
			t.Fatalf("read final events: %v (end=%#v)", err, end)
		}
		if len(data) == 0 || data[0] != '{' {
			continue
		}
		var event Event
		if err := json.Unmarshal(data, &event); err != nil {
			continue
		}
		if event.Type != EventEnd {
			continue
		}
		body, _ := json.Marshal(event.Data)
		if err := json.Unmarshal(body, &end); err != nil {
			t.Fatal(err)
		}
		break
	}
	if end.Reason != EndAgentShutdown {
		t.Fatalf("final shutdown reason = %q, want %q", end.Reason, EndAgentShutdown)
	}
	workdir := filepath.Join(captureTempRoot(), "capture-"+opened.ID)
	if _, err := os.Lstat(workdir); !os.IsNotExist(err) {
		t.Fatalf("capture workdir survived shutdown: %v", err)
	}
	if err := manager.Stop(StopRequest{ID: opened.ID, NodeID: "node-1", InterfaceIndex: 0, UserID: "user-1"}); !errors.Is(err, ErrNotFound) {
		t.Fatalf("session still registered after shutdown: %v", err)
	}
	if err := gateway.Shutdown(context.Background()); err != nil {
		t.Fatalf("second gateway Shutdown: %v", err)
	}
}

// HIGH-10: closeStream kills and reaps a started child exactly once and is safe
// to invoke repeatedly and concurrently.
func TestCloseStreamKillsAndReapsChildRepeatedly(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &blockingChildStarter{dumpcap: manager.cfg.Dumpcap, started: make(chan int, 1)}
	manager.starter = starter.start
	opened, _ := openRawToken(t, manager)
	session, err := manager.StartSession(opened.Token, ModeRaw)
	if err != nil {
		t.Fatalf("StartSession: %v", err)
	}
	defer manager.Finish(session, EndUser)
	stream, err := manager.startStream(session)
	if err != nil {
		t.Fatalf("startStream: %v", err)
	}
	var pid int
	select {
	case pid = <-starter.started:
	case <-time.After(3 * time.Second):
		closeStream(stream)
		t.Fatal("fake child did not start")
	}
	t.Cleanup(func() {
		if pid > 0 {
			_ = syscall.Kill(-pid, syscall.SIGKILL)
			_ = syscall.Kill(pid, syscall.SIGKILL)
		}
		cleanupWorkDir(session.WorkDir)
	})

	var wait sync.WaitGroup
	for range 2 {
		wait.Add(1)
		go func() {
			defer wait.Done()
			closeStream(stream)
		}()
	}
	wait.Wait()
	closeStream(stream)
	waitForConditionWithin(t, time.Second, func() bool {
		return errors.Is(syscall.Kill(pid, 0), syscall.ESRCH)
	}, fmt.Sprintf("child %d was not reaped by closeStream", pid))
}

func finalEvent(t *testing.T, connection *websocket.Conn) (EndData, []string) {
	t.Helper()
	var types []string
	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		_ = connection.SetReadDeadline(time.Now().Add(4 * time.Second))
		_, data, err := connection.ReadMessage()
		if err != nil {
			t.Fatalf("read: %v", err)
		}
		if len(data) == 0 || data[0] != '{' {
			continue
		}
		var event Event
		if err := json.Unmarshal(data, &event); err != nil {
			continue
		}
		types = append(types, event.Type)
		if event.Type != EventEnd {
			continue
		}
		body, _ := json.Marshal(event.Data)
		var end EndData
		if err := json.Unmarshal(body, &end); err != nil {
			t.Fatal(err)
		}
		return end, types
	}
	t.Fatal("no end event before deadline")
	return EndData{}, types
}

func TestRawStreamByteLimitIsClean(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark, pcapng: syntheticPCAPNG}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-5", InterfaceIndex: 0, MaxBytes: 4,
	})
	if err != nil {
		t.Fatal(err)
	}
	request, _ := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(response.Body)
	_ = response.Body.Close()
	if response.StatusCode != http.StatusOK {
		t.Fatalf("status = %d", response.StatusCode)
	}
	if len(body) != 4 {
		t.Fatalf("byte limit was not enforced: %d bytes", len(body))
	}
}

// Regression: when the byte limit truncates a read to zero in the analyzer
// pump loop, the old code emitted an empty binary frame and kept draining.
func TestAnalyzerByteLimitEmitsNoEmptyBinaryFrame(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, splitWrites: true,
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-byte-limit", InterfaceIndex: 0,
		MaxBytes: len(syntheticPCAPNG) / 2,
	})
	if err != nil {
		t.Fatal(err)
	}
	connection := dialCaptureWS(t, server, opened.Token)
	defer connection.Close()

	binaryFrames, emptyFrames := 0, 0
	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		_ = connection.SetReadDeadline(time.Now().Add(4 * time.Second))
		messageType, data, err := connection.ReadMessage()
		if err != nil {
			t.Fatalf("read: %v", err)
		}
		if messageType == websocket.BinaryMessage {
			binaryFrames++
			if len(data) == 0 {
				emptyFrames++
			}
			continue
		}
		if len(data) > 0 && data[0] == '{' {
			var event Event
			if json.Unmarshal(data, &event) == nil && event.Type == EventEnd {
				break
			}
		}
	}
	if emptyFrames != 0 {
		t.Fatalf("emitted %d empty binary frames at the byte limit", emptyFrames)
	}
	if binaryFrames != 1 {
		t.Fatalf("binary frames = %d, want exactly the first chunk", binaryFrames)
	}
}

func TestAnalyzerPacketAndTimeLimits(t *testing.T) {
	t.Run("packet limit", func(t *testing.T) {
		manager, _ := newTestManager(t)
		starter := &scriptedStarter{
			dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
			pcapng: syntheticPCAPNG, ek: syntheticEK(1),
		}
		manager.starter = starter.start
		server := newGatewayServer(t, manager, nil)
		opened, err := manager.Open(OpenRequest{
			LabID: "lab-1", NodeID: "node-1", UserID: "user-6", InterfaceIndex: 0, MaxPackets: 1,
		})
		if err != nil {
			t.Fatal(err)
		}
		connection := dialCaptureWS(t, server, opened.Token)
		defer connection.Close()
		end, types := finalEvent(t, connection)
		if end.Reason != EndPacketLimit || !end.Complete || end.Captured != 1 {
			t.Fatalf("end = %#v, types = %v", end, types)
		}
	})
	t.Run("time limit", func(t *testing.T) {
		manager, _ := newTestManager(t)
		previous := gracefulStopTimeout
		gracefulStopTimeout = 200 * time.Millisecond
		t.Cleanup(func() { gracefulStopTimeout = previous })
		starter := &scriptedStarter{
			dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
			pcapng: syntheticPCAPNG, keepOpen: true,
		}
		manager.starter = starter.start
		server := newGatewayServer(t, manager, nil)
		opened, err := manager.Open(OpenRequest{
			LabID: "lab-1", NodeID: "node-1", UserID: "user-7", InterfaceIndex: 0, MaxSeconds: 1,
		})
		if err != nil {
			t.Fatal(err)
		}
		connection := dialCaptureWS(t, server, opened.Token)
		defer connection.Close()
		end, types := finalEvent(t, connection)
		if end.Reason != EndTimeLimit || !end.Complete {
			t.Fatalf("end = %#v, types = %v", end, types)
		}
	})
}

func TestWebSocketClientDisconnectStopsSession(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: bytes.Repeat(syntheticPCAPNG, 16), keepOpen: true,
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	connection := dialCaptureWS(t, server, opened.Token)
	_ = connection.Close()
	waitFor(t, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	})
}

func TestPendingDesktopLaunchIsRevoked(t *testing.T) {
	manager, _ := newTestManager(t)
	verifier := "revoke-verifier-revoke-verifier-revoke-verifier-0001"
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-8", InterfaceIndex: 0,
		Delivery: "desktop", LaunchID: "launch-revoke-01",
		CodeChallenge: S256Challenge(verifier), CodeChallengeMethod: "S256",
	})
	if err != nil {
		t.Fatal(err)
	}
	manager.InvalidateNode("node-1")
	if _, err := manager.Exchange(ExchangeRequest{
		LaunchID: opened.LaunchID, LaunchCode: opened.LaunchCode, CodeVerifier: verifier,
	}); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("revoked launch was exchanged: %v", err)
	}
}

func TestStreamCleanupIsIdempotent(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &scriptedStarter{dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark, pcapng: syntheticPCAPNG}
	manager.starter = starter.start
	session, err := manager.StartSession("invalid", ModeRaw)
	if err == nil {
		t.Fatal("invalid capability was accepted")
	}
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	session, err = manager.StartSession(opened.Token, ModeAnalyzer)
	if err != nil {
		t.Fatal(err)
	}
	stream, err := manager.startStream(session)
	if err != nil {
		t.Fatal(err)
	}
	closeStream(stream)
	closeStream(stream)
	manager.finish(session, EndUser)
	manager.finish(session, EndUser)
	cleanupWorkDir(session.WorkDir)
}

// Regression for the drain-timeout panic: the EK reader can still be blocked
// in emit when the drain deadline fires. Closing the frame channel with a
// blocked sender panics; the writer must instead be stopped only after the
// analysis goroutine has been aborted and has exited.
func TestAnalyzerDrainTimeoutDoesNotSendOnClosedChannel(t *testing.T) {
	manager, _ := newTestManager(t)
	flood := []byte(`{"timestamp":"2026-12-01T00:00:00Z","layers":{"frame":{"frame.number":"1","frame.len":"11","frame.info":"` +
		strings.Repeat("x", 200) + `"}}}` + "\n")
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, ek: bytes.Repeat(flood, 20000),
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, nil)
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}

	previousFrame, previousWrite, previousDrain := frameTimeout, writeTimeout, drainTimeout
	frameTimeout = 10 * time.Second
	writeTimeout = time.Second
	drainTimeout = 500 * time.Millisecond
	t.Cleanup(func() {
		frameTimeout, writeTimeout, drainTimeout = previousFrame, previousWrite, previousDrain
	})

	connection := dialCaptureWS(t, server, opened.Token)
	defer connection.Close()
	// Deliberately never read from the socket: the write loop stalls on the
	// socket and the frame queue fills, leaving the EK callback blocked in emit
	// when the drain timeout fires. On the parent the final events then wait
	// behind that blocked sender and close(out) races with it; the fix aborts
	// the reader, waits for it to exit, and only then stops the writer.
	waitFor(t, func() bool {
		manager.mu.Lock()
		defer manager.mu.Unlock()
		return len(manager.sessions) == 0
	})
}

func TestGatewayDelegatesConsolePaths(t *testing.T) {
	manager, _ := newTestManager(t)
	fallback := http.HandlerFunc(func(writer http.ResponseWriter, request *http.Request) {
		writer.WriteHeader(http.StatusTeapot)
		_, _ = writer.Write([]byte("console:" + request.URL.Path))
	})
	gateway := NewGateway(manager, allowedCaptureOrigin, fallback, nil)
	server := httptest.NewServer(gateway.Handler())
	defer server.Close()

	response, err := http.Get(server.URL + "/ws")
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(response.Body)
	_ = response.Body.Close()
	if response.StatusCode != http.StatusTeapot || string(body) != "console:/ws" {
		t.Fatalf("console path was not delegated: %d %s", response.StatusCode, body)
	}
}

func TestNoSensitiveCaptureDataInLogs(t *testing.T) {
	var logs bytes.Buffer
	logger := slog.New(slog.NewTextHandler(&logs, nil))
	manager, _ := newTestManager(t)
	manager.logger = logger
	starter := &scriptedStarter{
		dumpcap: manager.cfg.Dumpcap, tshark: manager.cfg.TShark,
		pcapng: syntheticPCAPNG, ek: syntheticEK(1),
	}
	manager.starter = starter.start
	server := newGatewayServer(t, manager, logger)
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-4", InterfaceIndex: 0,
		CaptureFilter: "icmp and host 192.0.2.1",
	})
	if err != nil {
		t.Fatal(err)
	}
	request, _ := http.NewRequest(http.MethodPost, server.URL+StreamPath, nil)
	request.Header.Set("Origin", allowedCaptureOrigin[0])
	request.Header.Set(StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatal(err)
	}
	_, _ = io.Copy(io.Discard, response.Body)
	_ = response.Body.Close()
	output := logs.String()
	for _, secret := range []string{opened.Token, "icmp and host", "192.0.2.1", string(syntheticPCAPNG), "0a0d0d0a"} {
		if strings.Contains(output, secret) {
			t.Fatalf("sensitive value appeared in logs: %q", secret)
		}
	}
}
