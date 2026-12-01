// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package relay

import (
	"bytes"
	"context"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"strconv"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
)

const (
	testToken    = "WlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlo"
	streamPath   = "/capture/stream"
	streamHeader = "X-TeraLab-Capture-Token"
)

type timeoutError struct{}

func (timeoutError) Error() string   { return "test deadline exceeded" }
func (timeoutError) Timeout() bool   { return true }
func (timeoutError) Temporary() bool { return true }

type fakeListener struct {
	addr     net.Addr
	conns    chan net.Conn
	closed   atomic.Bool
	mu       sync.Mutex
	deadline time.Time
}

func newFakeListener(addr net.Addr) *fakeListener {
	return &fakeListener{addr: addr, conns: make(chan net.Conn, 2)}
}

func (l *fakeListener) Accept() (net.Conn, error) {
	l.mu.Lock()
	deadline := l.deadline
	l.mu.Unlock()
	if deadline.IsZero() {
		return <-l.conns, nil
	}
	timer := time.NewTimer(time.Until(deadline))
	defer timer.Stop()
	select {
	case conn := <-l.conns:
		return conn, nil
	case <-timer.C:
		return nil, timeoutError{}
	}
}

func (l *fakeListener) Close() error {
	l.closed.Store(true)
	return nil
}

func (l *fakeListener) Addr() net.Addr { return l.addr }

func (l *fakeListener) SetDeadline(deadline time.Time) error {
	l.mu.Lock()
	l.deadline = deadline
	l.mu.Unlock()
	return nil
}

type testConn struct {
	net.Conn
	remote net.Addr
}

func (c *testConn) RemoteAddr() net.Addr { return c.remote }
func (c *testConn) LocalAddr() net.Addr {
	return &net.TCPAddr{IP: net.ParseIP("127.0.0.1"), Port: 17654}
}

func loopbackPipe(t *testing.T, remote net.Addr) (server, client net.Conn) {
	t.Helper()
	left, right := net.Pipe()
	return &testConn{Conn: left, remote: remote}, &testConn{Conn: right, remote: &net.TCPAddr{IP: net.ParseIP("127.0.0.1"), Port: 12345}}
}

func loopbackAddr(port int) net.Addr {
	return &net.TCPAddr{IP: net.ParseIP("127.0.0.1"), Port: port}
}

func TestListenBindsEphemeralLoopback(t *testing.T) {
	t.Parallel()
	var mu sync.Mutex
	var calls []string
	listener := newFakeListener(loopbackAddr(41234))
	relayService := New(Config{Listen: func(network, address string) (net.Listener, error) {
		mu.Lock()
		calls = append(calls, network+" "+address)
		mu.Unlock()
		return listener, nil
	}})
	got, port, err := relayService.Listen(context.Background())
	if err != nil || got != listener || port != 41234 {
		t.Fatalf("Listen = %v, %d, %v", got, port, err)
	}
	mu.Lock()
	defer mu.Unlock()
	if len(calls) != 1 || calls[0] != "tcp 127.0.0.1:0" {
		t.Fatalf("unexpected bind calls: %v", calls)
	}
}

func TestRealListenersUseDistinctLoopbackPorts(t *testing.T) {
	t.Parallel()
	relayService := New(Config{})
	first, portOne, err := relayService.Listen(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	defer first.Close()
	second, portTwo, err := relayService.Listen(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	defer second.Close()
	if portOne <= 0 || portTwo <= 0 || portOne == portTwo || portOne == 17654 || portTwo == 17654 {
		t.Fatalf("unexpected ports: %d, %d", portOne, portTwo)
	}
}

func TestAcceptOneConnectionThenClosedListener(t *testing.T) {
	t.Parallel()
	relayService := New(Config{AcceptTimeout: 2 * time.Second})
	listener, port, err := relayService.Listen(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	type accepted struct {
		conn net.Conn
		err  error
	}
	done := make(chan accepted, 1)
	go func() {
		conn, err := relayService.Accept(context.Background(), listener)
		done <- accepted{conn: conn, err: err}
	}()
	client, err := net.Dial("tcp", "127.0.0.1:"+strconv.Itoa(port))
	if err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	result := <-done
	if result.err != nil || result.conn == nil {
		t.Fatalf("Accept failed: %v", result.err)
	}
	defer result.conn.Close()
	if !IsLoopbackAddr(result.conn.RemoteAddr()) {
		t.Fatal("accepted a non-loopback peer")
	}
	second, err := net.Dial("tcp", "127.0.0.1:"+strconv.Itoa(port))
	if err == nil {
		second.Close()
		t.Fatal("second connection was accepted after the listener closed")
	}
}

func TestAcceptDeadlineAndCancellation(t *testing.T) {
	t.Parallel()
	listener := newFakeListener(loopbackAddr(41235))
	relayService := New(Config{AcceptTimeout: 30 * time.Millisecond})
	if _, err := relayService.Accept(context.Background(), listener); !apierr.Is(err, apierr.CodeRelayFailed) {
		t.Fatalf("timeout error = %v", err)
	}
	if !listener.closed.Load() {
		t.Fatal("listener must close immediately after a failed accept")
	}
	cancelled, cancel := context.WithCancel(context.Background())
	cancel()
	if _, err := relayService.Accept(cancelled, newFakeListener(loopbackAddr(41236))); !apierr.Is(err, apierr.CodeRelayFailed) {
		t.Fatalf("cancelled accept error = %v", err)
	}
}

func TestAcceptRefusesNonLoopbackPeer(t *testing.T) {
	t.Parallel()
	listener := newFakeListener(loopbackAddr(41237))
	server, client := net.Pipe()
	defer client.Close()
	listener.conns <- &testConn{Conn: server, remote: &net.TCPAddr{IP: net.ParseIP("192.168.1.10"), Port: 1234}}
	conn, err := New(Config{}).Accept(context.Background(), listener)
	if !apierr.Is(err, apierr.CodeRelayFailed) {
		t.Fatalf("non-loopback peer error = %v", err)
	}
	if conn != nil {
		conn.Close()
	}
	if !IsLoopbackAddr(loopbackAddr(41237)) || IsLoopbackAddr(&net.TCPAddr{IP: net.ParseIP("0.0.0.0")}) {
		t.Fatal("loopback address check is incorrect")
	}
}

func TestStreamCopiesOnlyPcapngBodyWithFixedBuffer(t *testing.T) {
	t.Parallel()
	payload := []byte("\x0a\x0d\x0d\xa4SHB\x00\x01\x02\x03\xff")
	block := payload[:6]
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost || r.URL.RawQuery != "" {
			t.Errorf("unexpected stream request %s %s", r.Method, r.URL.String())
		}
		if values := r.Header.Values("X-TeraLab-Capture-Token"); len(values) != 1 || values[0] != testToken {
			t.Errorf("unexpected token headers: %v", values)
		}
		if r.Header.Get("Cookie") != "" || r.Header.Get("Authorization") != "" {
			t.Error("stream request carried browser credentials")
		}
		w.Header().Set("Content-Type", "application/x-pcapng")
		w.WriteHeader(http.StatusOK)
		for _, part := range [][]byte{block, payload[6:9], payload[9:]} {
			_, _ = w.Write(part)
			w.(http.Flusher).Flush()
		}
	}))
	defer server.Close()

	bufferLength := 0
	relayService := New(Config{Copier: func(dst io.Writer, src io.Reader, buf []byte) (int64, error) {
		bufferLength = len(buf)
		return io.CopyBuffer(dst, src, buf)
	}})
	serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
	received := make(chan []byte, 1)
	go func() {
		data, _ := io.ReadAll(clientConn)
		received <- data
	}()
	err := relayService.Stream(context.Background(), serverConn, server.URL+streamPath, streamHeader, testToken, server.Client())
	if err != nil {
		t.Fatal(err)
	}
	data := <-received
	if !bytes.Equal(data, payload) {
		t.Fatalf("relayed %d bytes, want %d exact pcapng bytes", len(data), len(payload))
	}
	if bufferLength != CopyBufferSize {
		t.Fatalf("copy buffer = %d, want fixed %d", bufferLength, CopyBufferSize)
	}
}

func TestStreamRejectsStartupErrorWithoutForwardingBody(t *testing.T) {
	t.Parallel()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.WriteHeader(http.StatusBadRequest)
		_, _ = io.WriteString(w, `{"error":"must not reach wireshark"}`)
	}))
	defer server.Close()
	serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
	defer clientConn.Close()
	_ = clientConn.SetReadDeadline(time.Now().Add(500 * time.Millisecond))
	err := New(Config{}).Stream(context.Background(), serverConn, server.URL+streamPath, streamHeader, testToken, server.Client())
	if !apierr.Is(err, apierr.CodeRelayFailed) {
		t.Fatalf("startup error = %v", err)
	}
	body := make([]byte, 128)
	n, readErr := clientConn.Read(body)
	if n != 0 || readErr == nil {
		t.Fatalf("startup error body was forwarded: n=%d err=%v", n, readErr)
	}
}

func TestStreamWiresharkExitCancelsRemoteRequest(t *testing.T) {
	t.Parallel()
	cancelled := make(chan struct{}, 1)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
		_, _ = io.WriteString(w, "pcapng")
		w.(http.Flusher).Flush()
		<-r.Context().Done()
		cancelled <- struct{}{}
	}))
	defer server.Close()
	serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
	finished := make(chan error, 1)
	go func() {
		finished <- New(Config{}).Stream(context.Background(), serverConn, server.URL+streamPath, streamHeader, testToken, server.Client())
	}()
	buffer := make([]byte, 16)
	if _, err := clientConn.Read(buffer); err != nil {
		t.Fatal(err)
	}
	_ = clientConn.Close() // simulate Wireshark exiting
	select {
	case <-cancelled:
	case <-time.After(2 * time.Second):
		t.Fatal("remote stream was not cancelled when Wireshark closed")
	}
	select {
	case err := <-finished:
		if err != nil {
			t.Fatalf("stream returned %v after Wireshark exit", err)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("relay did not finish after Wireshark exit")
	}
}

func TestStreamEndClosesWiresharkSocket(t *testing.T) {
	t.Parallel()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = io.WriteString(w, "complete pcapng stream")
	}))
	defer server.Close()
	serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
	done := make(chan error, 1)
	go func() {
		done <- New(Config{}).Stream(context.Background(), serverConn, server.URL+streamPath, streamHeader, testToken, server.Client())
	}()
	data, err := io.ReadAll(clientConn)
	if err != nil {
		t.Fatal(err)
	}
	if string(data) != "complete pcapng stream" {
		t.Fatalf("unexpected stream bytes %q", data)
	}
	if err := <-done; err != nil {
		t.Fatal(err)
	}
}
