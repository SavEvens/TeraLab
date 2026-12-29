// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package relay

import (
	"bytes"
	"context"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/httpclient"
)

const (
	testToken    = "WlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlo"
	streamPath   = "/capture/stream"
	streamHeader = "X-TeraLab-Capture-Token"
)

// captureDoer intercepts the outgoing stream request before the transport adds
// its own defaults, so tests can assert the exact header set the relay builds.
type captureDoer struct {
	mu       sync.Mutex
	request  *http.Request
	response *http.Response
}

func (d *captureDoer) Do(request *http.Request) (*http.Response, error) {
	d.mu.Lock()
	d.request = request
	d.mu.Unlock()
	return d.response, nil
}

func (d *captureDoer) captured() *http.Request {
	d.mu.Lock()
	defer d.mu.Unlock()
	return d.request
}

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
		if _, present := r.Header["Origin"]; present {
			t.Errorf("stream request must not carry Origin: %v", r.Header.Values("Origin"))
		}
		w.Header().Set("X-Frame-Marker", "HTTP-FRAMING-MUST-NOT-REACH-WIRESHARK")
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
	if bytes.Contains(data, []byte("HTTP-FRAMING-MUST-NOT-REACH-WIRESHARK")) {
		t.Fatal("HTTP response framing was relayed to Wireshark")
	}
	if bufferLength != CopyBufferSize {
		t.Fatalf("copy buffer = %d, want fixed %d", bufferLength, CopyBufferSize)
	}
}

// TestStreamRequestCarriesOnlyTokenHeaderNoOrigin pins the bare HTTP shape of
// the raw stream request. The server contract authorises a token-only POST
// with no Origin; an Origin, if sent, would be subject to the server allowlist.
func TestStreamRequestCarriesOnlyTokenHeaderNoOrigin(t *testing.T) {
	t.Parallel()
	payload := []byte("\x0a\x0d\x0d\xa4TOKEN-ONLY-PCAPNG")
	marker := "HTTP-FRAMING-MUST-NOT-REACH-WIRESHARK"
	doer := &captureDoer{response: &http.Response{
		StatusCode: http.StatusOK,
		Header:     http.Header{"X-Frame-Marker": []string{marker}},
		Body:       io.NopCloser(bytes.NewReader(payload)),
	}}
	serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
	received := make(chan []byte, 1)
	go func() {
		data, _ := io.ReadAll(clientConn)
		received <- data
	}()
	if err := New(Config{}).Stream(context.Background(), serverConn,
		"http://127.0.0.1:1"+streamPath, streamHeader, testToken, doer); err != nil {
		t.Fatal(err)
	}

	request := doer.captured()
	if request == nil {
		t.Fatal("relay did not issue a stream request")
	}
	if request.Method != http.MethodPost {
		t.Errorf("stream method = %q, want POST", request.Method)
	}
	if request.URL.Path != streamPath || request.URL.RawQuery != "" {
		t.Errorf("stream URL = %q, want token-only %s with no query", request.URL.String(), streamPath)
	}
	if len(request.Header) != 1 {
		t.Errorf("stream headers = %v, want exactly the single capability header", request.Header)
	}
	for name := range request.Header {
		if !strings.EqualFold(name, streamHeader) {
			t.Errorf("unexpected stream header %q", name)
		}
	}
	values := request.Header.Values(streamHeader)
	if len(values) != 1 || values[0] != testToken {
		t.Errorf("capability headers = %v, want exactly one %q", values, testToken)
	}
	for _, forbidden := range []string{"Origin", "Cookie", "Authorization", "Referer"} {
		if _, present := request.Header[http.CanonicalHeaderKey(forbidden)]; present {
			t.Errorf("stream request must not carry %s", forbidden)
		}
	}
	if request.Body != nil {
		t.Error("stream request must have no body")
	}
	data := <-received
	if !bytes.Equal(data, payload) || bytes.Contains(data, []byte(marker)) {
		t.Fatalf("relayed %q, want only the exact pcapng body %q", data, payload)
	}
}

type streamObservation struct {
	method   string
	path     string
	rawQuery string
	origin   string
	tokens   []string
}

// TestFullRelayTokenOnlyMockServer drives Listen, Accept and Stream against a
// mock implementing the corrected raw-stream contract: no Origin is required
// for a token-only POST, while an Origin if present would be allowlist-checked.
func TestFullRelayTokenOnlyMockServer(t *testing.T) {
	t.Parallel()
	payload := []byte("\x0a\x0d\x0d\xa4CORRECTED-CONTRACT-PCAPNG-STREAM")
	marker := "FRAMING-MUST-NOT-REACH-WIRESHARK"
	observed := make(chan streamObservation, 1)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		observed <- streamObservation{
			method:   r.Method,
			path:     r.URL.Path,
			rawQuery: r.URL.RawQuery,
			origin:   r.Header.Get("Origin"),
			tokens:   append([]string(nil), r.Header.Values(streamHeader)...),
		}
		if r.Header.Get("Origin") != "" || len(r.Header.Values(streamHeader)) != 1 ||
			r.Header.Get(streamHeader) != testToken {
			w.WriteHeader(http.StatusForbidden)
			return
		}
		w.Header().Set("X-Frame-Marker", marker)
		w.Header().Set("Content-Type", "application/x-pcapng")
		w.WriteHeader(http.StatusOK)
		for _, part := range [][]byte{payload[:8], payload[8:16], payload[16:]} {
			_, _ = w.Write(part)
			w.(http.Flusher).Flush()
		}
	}))
	defer server.Close()

	service := New(Config{AcceptTimeout: 2 * time.Second})
	listener, port, err := service.Listen(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	result := make(chan error, 1)
	go func() {
		connection, err := service.Accept(context.Background(), listener)
		if err != nil {
			result <- err
			return
		}
		result <- service.Stream(context.Background(), connection,
			server.URL+streamPath, streamHeader, testToken, server.Client())
	}()

	wireshark, err := net.Dial("tcp", "127.0.0.1:"+strconv.Itoa(port))
	if err != nil {
		t.Fatal(err)
	}
	data, err := io.ReadAll(wireshark)
	_ = wireshark.Close()
	if err != nil {
		t.Fatal(err)
	}
	if err := <-result; err != nil {
		t.Fatalf("token-only relay failed: %v", err)
	}
	observation := <-observed
	if observation.method != http.MethodPost || observation.path != streamPath || observation.rawQuery != "" {
		t.Errorf("unexpected stream request: %+v", observation)
	}
	if observation.origin != "" {
		t.Error("relay sent Origin; the corrected server would allowlist-check and reject it")
	}
	if len(observation.tokens) != 1 || observation.tokens[0] != testToken {
		t.Errorf("unexpected capability headers: %v", observation.tokens)
	}
	if !bytes.Equal(data, payload) || bytes.Contains(data, []byte(marker)) {
		t.Fatalf("relayed %q, want only the exact pcapng body %q", data, payload)
	}
	second, err := net.Dial("tcp", "127.0.0.1:"+strconv.Itoa(port))
	if err == nil {
		_ = second.Close()
		t.Error("a second Wireshark connection was accepted")
	}
}

// TestStreamRefusesRedirectWithoutLeakingToken pins the relay's fail-closed
// behaviour: the stream endpoint's 3xx is not followed, the capability header
// never reaches the redirect target, and no redirect body enters Wireshark.
func TestStreamRefusesRedirectWithoutLeakingToken(t *testing.T) {
	t.Parallel()
	var otherRequests atomic.Int32
	other := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		otherRequests.Add(1)
		if values := r.Header.Values(streamHeader); len(values) != 0 {
			t.Errorf("capability header leaked across redirect: %v", values)
		}
		_, _ = io.WriteString(w, "redirect body must not reach wireshark")
	}))
	defer other.Close()

	var sourceRequests atomic.Int32
	source := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		sourceRequests.Add(1)
		if got := r.Header.Get(streamHeader); got != testToken {
			t.Errorf("source stream token = %q, want %q", got, testToken)
		}
		w.Header().Set("Location", other.URL+"/collect")
		w.WriteHeader(http.StatusFound)
	}))
	defer source.Close()

	serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
	defer clientConn.Close()
	_ = clientConn.SetReadDeadline(time.Now().Add(time.Second))
	forwarded := make(chan []byte, 1)
	go func() {
		body, _ := io.ReadAll(clientConn)
		forwarded <- body
	}()
	err := New(Config{}).Stream(context.Background(), serverConn,
		source.URL+streamPath, streamHeader, testToken, httpclient.New())
	if !apierr.Is(err, apierr.CodeRelayFailed) {
		t.Fatalf("redirect error = %v, want relay_failed", err)
	}
	body := <-forwarded
	if len(body) != 0 {
		t.Fatalf("redirect response was forwarded: %q", body)
	}
	if otherRequests.Load() != 0 {
		t.Fatalf("token was replayed to the redirect target (%d requests)", otherRequests.Load())
	}
	if sourceRequests.Load() != 1 {
		t.Fatalf("source received %d requests, want 1", sourceRequests.Load())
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

type failingBody struct {
	sent bool
}

func (b *failingBody) Read(p []byte) (int, error) {
	if !b.sent {
		b.sent = true
		const partial = "partial-pcapng"
		copy(p, partial)
		return len(partial), nil
	}
	return 0, errors.New("body read failed after headers")
}

func (b *failingBody) Close() error { return nil }

// TestStreamReportsPostHeaderCopyErrors pins that a failure after the HTTP
// status and headers have been accepted is reported as relay_failed rather
// than masked by the relay's own cancellation.
func TestStreamReportsPostHeaderCopyErrors(t *testing.T) {
	t.Parallel()

	t.Run("http-body-error", func(t *testing.T) {
		t.Parallel()
		doer := &captureDoer{response: &http.Response{
			StatusCode: http.StatusOK,
			Header:     http.Header{"Content-Type": []string{"application/x-pcapng"}},
			Body:       &failingBody{},
		}}
		serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
		received := make(chan []byte, 1)
		go func() {
			data, _ := io.ReadAll(clientConn)
			received <- data
		}()
		err := New(Config{}).Stream(context.Background(), serverConn,
			"http://127.0.0.1:1"+streamPath, streamHeader, testToken, doer)
		if !apierr.Is(err, apierr.CodeRelayFailed) {
			t.Fatalf("post-header body error = %v, want relay_failed", err)
		}
		if data := <-received; string(data) != "partial-pcapng" {
			t.Fatalf("partial stream bytes = %q", data)
		}
	})

	t.Run("http-connection-truncated", func(t *testing.T) {
		t.Parallel()
		handlerErr := make(chan error, 1)
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			hijacker, ok := w.(http.Hijacker)
			if !ok {
				handlerErr <- errors.New("response writer cannot hijack")
				return
			}
			conn, buffered, err := hijacker.Hijack()
			if err != nil {
				handlerErr <- err
				return
			}
			_, writeErr := buffered.WriteString(
				"HTTP/1.1 200 OK\r\nContent-Type: application/x-pcapng\r\nContent-Length: 100\r\n\r\npartial")
			if writeErr == nil {
				writeErr = buffered.Flush()
			}
			_ = conn.Close()
			handlerErr <- writeErr
		}))
		defer server.Close()
		serverConn, clientConn := loopbackPipe(t, loopbackAddr(12345))
		received := make(chan []byte, 1)
		go func() {
			data, _ := io.ReadAll(clientConn)
			received <- data
		}()
		err := New(Config{}).Stream(context.Background(), serverConn,
			server.URL+streamPath, streamHeader, testToken, httpclient.New())
		if handlerError := <-handlerErr; handlerError != nil {
			t.Fatal(handlerError)
		}
		if !apierr.Is(err, apierr.CodeRelayFailed) {
			t.Fatalf("truncated HTTP body error = %v, want relay_failed", err)
		}
		if data := <-received; string(data) != "partial" {
			t.Fatalf("partial stream bytes = %q", data)
		}
	})
}

// TestStreamIntentionalCancellationStillSucceeds ensures local Wireshark exit
// remains a normal completion with the production streaming client.
func TestStreamIntentionalCancellationStillSucceeds(t *testing.T) {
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
		finished <- New(Config{}).Stream(context.Background(), serverConn,
			server.URL+streamPath, streamHeader, testToken, httpclient.New())
	}()
	buffer := make([]byte, 16)
	if _, err := clientConn.Read(buffer); err != nil {
		t.Fatal(err)
	}
	_ = clientConn.Close()
	select {
	case <-cancelled:
	case <-time.After(2 * time.Second):
		t.Fatal("production stream request was not cancelled when Wireshark closed")
	}
	select {
	case err := <-finished:
		if err != nil {
			t.Fatalf("intentional cancellation returned %v", err)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("relay did not finish after intentional cancellation")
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
