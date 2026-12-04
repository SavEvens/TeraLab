// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"sync"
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

func newGatewayServer(t *testing.T, manager *Manager, logger *slog.Logger) *httptest.Server {
	t.Helper()
	gateway := NewGateway(manager, allowedCaptureOrigin, nil, logger)
	server := httptest.NewServer(gateway.Handler())
	t.Cleanup(server.Close)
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
	server := newGatewayServer(t, manager, nil)
	opened, stop := openRawToken(t, manager)

	previous := gracefulStopTimeout
	gracefulStopTimeout = 200 * time.Millisecond
	t.Cleanup(func() { gracefulStopTimeout = previous })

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

func dialCaptureWS(t *testing.T, server *httptest.Server, capability string) *websocket.Conn {
	t.Helper()
	dialer := websocket.Dialer{Subprotocols: []string{SubprotocolPrefix + capability}}
	headers := http.Header{"Origin": []string{allowedCaptureOrigin[0]}}
	connection, _, err := dialer.Dial("ws"+strings.TrimPrefix(server.URL, "http")+WSPath, headers)
	if err != nil {
		t.Fatalf("dial: %v", err)
	}
	return connection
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
