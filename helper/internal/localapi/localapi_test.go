// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package localapi

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/discovery"
	"github.com/SavEvens/TeraLab/helper/internal/launcher"
	"github.com/SavEvens/TeraLab/helper/internal/origin"
)

const (
	enrolledOrigin = "https://lab.example.com"
	testVerifier   = "QUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUE"
	testCode       = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8"
)

type testClock struct {
	mu  sync.Mutex
	now time.Time
}

func newTestClock() *testClock {
	return &testClock{now: time.Date(2026, 12, 1, 0, 0, 0, 0, time.UTC)}
}

func (c *testClock) Now() time.Time {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.now
}

func (c *testClock) Advance(d time.Duration) {
	c.mu.Lock()
	c.now = c.now.Add(d)
	c.mu.Unlock()
}

type stubLauncher struct {
	mu     sync.Mutex
	calls  []launcher.Proof
	ctxs   []context.Context
	err    error
	reject chan struct{}
}

func (s *stubLauncher) Launch(ctx context.Context, proof launcher.Proof) (*launcher.Handle, error) {
	s.mu.Lock()
	s.calls = append(s.calls, proof)
	s.ctxs = append(s.ctxs, ctx)
	err := s.err
	s.mu.Unlock()
	if s.reject != nil {
		<-s.reject
	}
	if err != nil {
		return nil, err
	}
	return &launcher.Handle{}, nil
}

func (s *stubLauncher) snapshot() ([]launcher.Proof, []context.Context) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return append([]launcher.Proof(nil), s.calls...), append([]context.Context(nil), s.ctxs...)
}

type fakeInfo struct{}

func (fakeInfo) Name() string       { return "wireshark" }
func (fakeInfo) Size() int64        { return 0 }
func (fakeInfo) Mode() os.FileMode  { return 0o755 }
func (fakeInfo) ModTime() time.Time { return time.Time{} }
func (fakeInfo) IsDir() bool        { return false }
func (fakeInfo) Sys() any           { return nil }

func testDiscovery(compatible bool) *discovery.Discovery {
	return discovery.New(discovery.Config{
		Override: "/opt/fake/wireshark",
		Stat: func(string) (os.FileInfo, error) {
			if !compatible {
				return nil, os.ErrNotExist
			}
			return fakeInfo{}, nil
		},
		Version: func(context.Context, string) (string, error) {
			if !compatible {
				return "", fmt.Errorf("incompatible")
			}
			return "Wireshark 4.2.0", nil
		},
	})
}

type testHarness struct {
	server   *Server
	http     *httptest.Server
	launcher *stubLauncher
	clock    *testClock
	logs     *bytes.Buffer
}

func newHarness(t *testing.T) *testHarness {
	t.Helper()
	return newHarnessWith(t, true, 8, nil)
}

func newHarnessWith(t *testing.T, compatible bool, rateLimit int, launchErr error) *testHarness {
	t.Helper()
	clock := newTestClock()
	stub := &stubLauncher{err: launchErr}
	logs := &bytes.Buffer{}
	origins, err := origin.NewSet([]string{enrolledOrigin})
	if err != nil {
		t.Fatal(err)
	}
	server, err := New(Config{
		Origins:      origins,
		Discovery:    testDiscovery(compatible),
		Launcher:     stub,
		Now:          clock.Now,
		NewVerifier:  func() (string, error) { return testVerifier, nil },
		HandshakeTTL: 30 * time.Second,
		RateFailures: rateLimit,
		Logger:       slog.New(slog.NewTextHandler(logs, nil)),
	})
	if err != nil {
		t.Fatal(err)
	}
	httpServer := httptest.NewServer(server.Handler())
	t.Cleanup(httpServer.Close)
	return &testHarness{server: server, http: httpServer, launcher: stub, clock: clock, logs: logs}
}

func (h *testHarness) post(path, originValue, body string, extra map[string]string) *http.Response {
	request, err := http.NewRequest(http.MethodPost, h.http.URL+path, strings.NewReader(body))
	if err != nil {
		panic(err)
	}
	request.Header.Set("Content-Type", "application/json")
	if originValue != "" {
		request.Header.Set("Origin", originValue)
	}
	for name, value := range extra {
		request.Header.Set(name, value)
	}
	response, err := h.http.Client().Do(request)
	if err != nil {
		panic(err)
	}
	return response
}

func decodeReply(t *testing.T, response *http.Response) (map[string]any, string) {
	t.Helper()
	defer response.Body.Close()
	raw, err := io.ReadAll(response.Body)
	if err != nil {
		t.Fatal(err)
	}
	var value map[string]any
	if err := json.Unmarshal(raw, &value); err != nil {
		t.Fatalf("invalid JSON response %q: %v", raw, err)
	}
	return value, string(raw)
}

func expectError(t *testing.T, response *http.Response, status int, code string) {
	t.Helper()
	if response.StatusCode != status {
		body, _ := io.ReadAll(response.Body)
		t.Fatalf("status = %d, want %d; body = %s", response.StatusCode, status, body)
	}
	value, raw := decodeReply(t, response)
	if value["v"] != float64(ProtocolVersion) {
		t.Fatalf("error envelope missing version: %s", raw)
	}
	detail, ok := value["error"].(map[string]any)
	if !ok || detail["code"] != code || detail["message"] == "" {
		t.Fatalf("unexpected error envelope: %s", raw)
	}
	if len(value) != 2 || len(detail) != 2 {
		t.Fatalf("unexpected extra fields in error: %s", raw)
	}
}

func handshake(t *testing.T, h *testHarness) string {
	t.Helper()
	response := h.post(handshakePath, enrolledOrigin, `{"v":1}`, nil)
	if response.StatusCode != http.StatusOK {
		expectError(t, response, http.StatusOK, "")
	}
	value, raw := decodeReply(t, response)
	if value["wireshark_installed"] != true || value["code_challenge_method"] != "S256" {
		t.Fatalf("unexpected handshake: %s", raw)
	}
	launchID, ok := value["launch_id"].(string)
	if !ok || launchID == "" {
		t.Fatalf("missing launch id: %s", raw)
	}
	return launchID
}

func challengeFor(verifier string) string {
	sum := sha256.Sum256([]byte(verifier))
	return base64.RawURLEncoding.EncodeToString(sum[:])
}

func makeLaunchBody(launchID string) string {
	return fmt.Sprintf(`{"v":1,"launch_id":%q,"launch_code":%q,"code_challenge":%q,"server_base":"https://lab.example.com/teralab"}`,
		launchID, testCode, challengeFor(testVerifier))
}

func TestLoopbackBindAndOccupiedPort(t *testing.T) {
	t.Parallel()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer listener.Close()
	if _, err := net.Listen("tcp", listener.Addr().String()); err == nil {
		t.Fatal("occupied loopback port must fail to bind")
	}
	harness := newHarness(t)
	served, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	go func() { _ = harness.server.Serve(served) }()
	defer harness.server.Close()
	request, err := http.NewRequest(http.MethodPost, "http://"+served.Addr().String()+handshakePath, strings.NewReader(`{"v":1}`))
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set("Origin", enrolledOrigin)
	request.Header.Set("Content-Type", "application/json")
	response, err := harness.http.Client().Do(request)
	if err != nil {
		t.Fatalf("loopback request failed: %v", err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		t.Fatalf("loopback handshake status = %d", response.StatusCode)
	}
	if response.Header.Get("Access-Control-Allow-Origin") != enrolledOrigin {
		t.Fatal("actual responses must carry the narrow CORS header")
	}
}

func TestHandshakeContractAndChallenge(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	launchID := handshake(t, h)
	response := h.post(handshakePath, enrolledOrigin, `{"v":1}`, nil)
	value, raw := decodeReply(t, response)
	sum := sha256.Sum256([]byte(testVerifier))
	wantChallenge := base64.RawURLEncoding.EncodeToString(sum[:])
	if value["code_challenge"] != wantChallenge {
		t.Fatalf("challenge = %v, want %v; body %s", value["code_challenge"], wantChallenge, raw)
	}
	if strings.Contains(raw, testVerifier) || strings.Contains(raw, "/opt/fake/wireshark") {
		t.Fatalf("handshake leaked verifier or local path: %s", raw)
	}
	if value["launch_id"] == launchID {
		t.Fatal("each handshake must issue a fresh launch id")
	}
	if strings.Contains(h.logs.String(), testVerifier) {
		t.Fatal("verifier appeared in log")
	}
}

func TestHandshakeVersionAndWiresharkChecks(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	expectError(t, h.post(handshakePath, enrolledOrigin, `{"v":2}`, nil),
		http.StatusBadRequest, string(apierr.CodeUnsupportedVersion))
	missing := newHarnessWith(t, false, 8, nil)
	expectError(t, missing.post(handshakePath, enrolledOrigin, `{"v":1}`, nil),
		http.StatusConflict, string(apierr.CodeWiresharkMissing))
}

func TestEnrolledOriginExactMatch(t *testing.T) {
	t.Parallel()
	h := newHarnessWith(t, true, 100, nil)
	bad := []string{
		"", "null", "*", "https://other.example.com", "https://sub.lab.example.com",
		"https://lab.example.com:8443", "http://lab.example.com", "https://lab.example.com/evil",
	}
	for _, value := range bad {
		expectError(t, h.post(handshakePath, value, `{"v":1}`, nil),
			http.StatusForbidden, string(apierr.CodeOriginNotEnrolled))
	}
	response := h.post(handshakePath, "HTTPS://LAB.EXAMPLE.COM", `{"v":1}`, nil)
	if response.StatusCode != http.StatusOK {
		t.Fatalf("canonical origin variant rejected: %d", response.StatusCode)
	}
	response.Body.Close()
}

func TestCredentialsAreRejected(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	for _, extra := range []map[string]string{
		{"Cookie": "session=secret"},
		{"Authorization": "Bearer secret"},
		{"Proxy-Authorization": "Basic secret"},
	} {
		expectError(t, h.post(handshakePath, enrolledOrigin, `{"v":1}`, extra),
			http.StatusForbidden, string(apierr.CodeOriginNotEnrolled))
	}
	request, _ := http.NewRequest(http.MethodPost, h.http.URL+handshakePath+"?token=secret", strings.NewReader(`{"v":1}`))
	request.Header.Set("Origin", enrolledOrigin)
	request.Header.Set("Content-Type", "application/json")
	response, err := h.http.Client().Do(request)
	if err != nil {
		t.Fatal(err)
	}
	expectError(t, response, http.StatusForbidden, string(apierr.CodeOriginNotEnrolled))
}

func TestPreflightIsNarrow(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	request, _ := http.NewRequest(http.MethodOptions, h.http.URL+handshakePath, nil)
	request.Header.Set("Origin", enrolledOrigin)
	request.Header.Set("Access-Control-Request-Method", "POST")
	request.Header.Set("Access-Control-Request-Headers", "content-type")
	request.Header.Set("Access-Control-Request-Private-Network", "true")
	response, err := h.http.Client().Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusNoContent {
		t.Fatalf("preflight status = %d", response.StatusCode)
	}
	if got := response.Header.Get("Access-Control-Allow-Origin"); got != enrolledOrigin {
		t.Fatalf("allow-origin = %q", got)
	}
	if got := response.Header.Get("Access-Control-Allow-Methods"); got != "POST" {
		t.Fatalf("allow-methods = %q", got)
	}
	if got := response.Header.Get("Access-Control-Allow-Headers"); got != "content-type" {
		t.Fatalf("allow-headers = %q", got)
	}
	if got := response.Header.Get("Access-Control-Allow-Private-Network"); got != "true" {
		t.Fatalf("private-network = %q", got)
	}
	if response.Header.Get("Access-Control-Allow-Origin") == "*" ||
		strings.EqualFold(response.Header.Get("Access-Control-Allow-Credentials"), "true") {
		t.Fatal("preflight must not allow wildcard origins or credentials")
	}

	for _, tc := range []struct {
		origin, method, headers string
	}{
		{enrolledOrigin, "GET", "content-type"},
		{enrolledOrigin, "POST", "authorization"},
		{"https://other.example.com", "POST", "content-type"},
	} {
		request, _ := http.NewRequest(http.MethodOptions, h.http.URL+handshakePath, nil)
		request.Header.Set("Origin", tc.origin)
		request.Header.Set("Access-Control-Request-Method", tc.method)
		request.Header.Set("Access-Control-Request-Headers", tc.headers)
		response, err := h.http.Client().Do(request)
		if err != nil {
			t.Fatal(err)
		}
		if response.StatusCode != http.StatusForbidden || response.Header.Get("Access-Control-Allow-Methods") != "" {
			t.Fatalf("narrow preflight failed for %+v", tc)
		}
		response.Body.Close()
	}
}

func TestMethodBodyAndRateLimits(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	request, _ := http.NewRequest(http.MethodGet, h.http.URL+handshakePath, nil)
	request.Header.Set("Origin", enrolledOrigin)
	response, err := h.http.Client().Do(request)
	if err != nil {
		t.Fatal(err)
	}
	expectError(t, response, http.StatusMethodNotAllowed, string(apierr.CodeInvalidLaunch))

	expectError(t, h.post(handshakePath, enrolledOrigin, `{"v":1}`, map[string]string{"Content-Type": "text/plain"}),
		http.StatusUnsupportedMediaType, string(apierr.CodeInvalidLaunch))
	expectError(t, h.post(handshakePath, enrolledOrigin, `{"v":1,"wireshark_path":"/evil"}`, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))
	expectError(t, h.post(handshakePath, enrolledOrigin, `not json`, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))
	expectError(t, h.post(handshakePath, enrolledOrigin, `{"v":1} trailing`, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))
	expectError(t, h.post(handshakePath, enrolledOrigin, `{"v":1,`+strings.Repeat(" ", 5000)+`"x":1}`, nil),
		http.StatusRequestEntityTooLarge, string(apierr.CodeInvalidLaunch))

	limited := newHarnessWith(t, true, 2, nil)
	for range 2 {
		expectError(t, limited.post(handshakePath, enrolledOrigin, `{"v":2}`, nil),
			http.StatusBadRequest, string(apierr.CodeUnsupportedVersion))
	}
	expectError(t, limited.post(handshakePath, enrolledOrigin, `{"v":1}`, nil),
		http.StatusTooManyRequests, string(apierr.CodeBusy))
	limited.clock.Advance(61 * time.Second)
	response = limited.post(handshakePath, enrolledOrigin, `{"v":1}`, nil)
	if response.StatusCode != http.StatusOK {
		t.Fatalf("rate limit did not reset: %d", response.StatusCode)
	}
	response.Body.Close()
}

func TestRateLimiterCapsSustainedRejectedRequests(t *testing.T) {
	t.Parallel()
	h := newHarnessWith(t, true, 2, nil)
	for attempt := 0; attempt < 25; attempt++ {
		response := h.post(handshakePath, enrolledOrigin, `{"v":2}`, nil)
		response.Body.Close()
		switch {
		case attempt < 2 && response.StatusCode != http.StatusBadRequest:
			t.Fatalf("attempt %d status = %d, want 400", attempt, response.StatusCode)
		case attempt >= 2 && response.StatusCode != http.StatusTooManyRequests:
			t.Fatalf("attempt %d status = %d, want 429", attempt, response.StatusCode)
		}
	}
	h.server.limiter.mu.Lock()
	defer h.server.limiter.mu.Unlock()
	if len(h.server.limiter.failures) == 0 {
		t.Fatal("expected tracked rate-limit failures")
	}
	for key, entries := range h.server.limiter.failures {
		if len(entries) > 2 {
			t.Fatalf("failure history for %s = %d entries, want <= 2", key, len(entries))
		}
	}
}

func TestRateLimiterStateIsBoundedAcrossKeys(t *testing.T) {
	t.Parallel()
	clock := newTestClock()
	limiter := newRateLimiter(clock.Now, 2, 60*time.Second)
	for index := 0; index < 1200; index++ {
		limiter.Fail(fmt.Sprintf("198.51.100.%d", index))
	}
	limiter.mu.Lock()
	tracked := len(limiter.failures)
	limiter.mu.Unlock()
	if tracked == 0 || tracked > 1024 {
		t.Fatalf("tracked rate-limit keys = %d, want bounded and non-zero", tracked)
	}
	clock.Advance(61 * time.Second)
	if limiter.Blocked("203.0.113.1") {
		t.Fatal("expired failures must not remain blocked")
	}
	limiter.mu.Lock()
	remaining := len(limiter.failures)
	limiter.mu.Unlock()
	if remaining != 0 {
		t.Fatalf("expired rate-limit keys retained: %d", remaining)
	}
}

func TestLaunchIDExpiryAndConcurrentReuse(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	launchID := handshake(t, h)
	h.clock.Advance(31 * time.Second)
	expectError(t, h.post(launchPath, enrolledOrigin, makeLaunchBody(launchID), nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))

	concurrent := newHarnessWith(t, true, 100, nil)
	id := handshake(t, concurrent)
	release := make(chan struct{})
	concurrent.launcher.reject = release
	const attempts = 12
	var group sync.WaitGroup
	results := make([]int, attempts)
	for index := range attempts {
		group.Add(1)
		go func() {
			defer group.Done()
			results[index] = concurrent.post(launchPath, enrolledOrigin, makeLaunchBody(id), nil).StatusCode
		}()
	}
	time.Sleep(30 * time.Millisecond)
	close(release)
	group.Wait()
	calls, _ := concurrent.launcher.snapshot()
	if len(calls) != 1 {
		t.Fatalf("launch id reached the launcher %d times", len(calls))
	}
	launched := 0
	for _, status := range results {
		if status == http.StatusOK {
			launched++
		} else if status != http.StatusBadRequest {
			t.Fatalf("unexpected concurrent status %d", status)
		}
	}
	if launched != 1 {
		t.Fatalf("exactly one launch should succeed, got %d", launched)
	}
}

func TestLaunchProofAndLifecycleContext(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	launchID := handshake(t, h)
	mismatch := fmt.Sprintf(`{"v":1,"launch_id":%q,"launch_code":%q,"code_challenge":%q,"server_base":"https://lab.example.com/teralab"}`,
		launchID, testCode, challengeFor("another-verifier"))
	expectError(t, h.post(launchPath, enrolledOrigin, mismatch, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))

	remote := fmt.Sprintf(`{"v":1,"launch_id":%q,"launch_code":%q,"code_challenge":%q,"server_base":"http://192.168.1.10"}`,
		launchID, testCode, challengeFor(testVerifier))
	expectError(t, h.post(launchPath, enrolledOrigin, remote, nil),
		http.StatusForbidden, string(apierr.CodeOriginNotEnrolled))

	launchID = handshake(t, h)
	response := h.post(launchPath, enrolledOrigin,
		strings.Replace(makeLaunchBody(launchID), "https://lab.example.com/teralab", "https://other.example.com", 1), nil)
	expectError(t, response, http.StatusForbidden, string(apierr.CodeOriginNotEnrolled))

	launchID = handshake(t, h)
	response = h.post(launchPath, enrolledOrigin, makeLaunchBody(launchID), nil)
	if response.StatusCode != http.StatusOK {
		body, _ := io.ReadAll(response.Body)
		t.Fatalf("launch failed: %d %s", response.StatusCode, body)
	}
	value, raw := decodeReply(t, response)
	if value["status"] != "launched" || value["v"] != float64(ProtocolVersion) {
		t.Fatalf("unexpected launch reply: %s", raw)
	}
	calls, contexts := h.launcher.snapshot()
	if len(calls) != 1 {
		t.Fatalf("launcher calls = %d", len(calls))
	}
	proof := calls[0]
	if proof.LaunchID != launchID || proof.LaunchCode != testCode || proof.Verifier != testVerifier ||
		proof.ServerBase != "https://lab.example.com/teralab" {
		t.Fatalf("unexpected proof: %+v", proof)
	}
	sum := sha256.Sum256([]byte(proof.Verifier))
	if proof.Challenge != base64.RawURLEncoding.EncodeToString(sum[:]) {
		t.Fatal("launch challenge does not match verifier")
	}
	if strings.Contains(raw, testVerifier) || strings.Contains(raw, testCode) {
		t.Fatalf("launch response leaked secrets: %s", raw)
	}
	requestContext, cancel := context.WithCancel(context.Background())
	cancel()
	if contexts[0] == requestContext || contexts[0].Err() != nil {
		t.Fatal("launcher must use a live lifecycle context, not the cancelled browser request context")
	}
}

// TestLaunchRequiresMatchingChallenge pins plan §5.5: the helper verifies the
// launch id, the S256 challenge and the pending verifier together. A missing
// or malformed challenge is rejected before the pending handshake is consumed;
// a valid-looking but different challenge is rejected by the constant-time
// comparison in take.
func TestLaunchRequiresMatchingChallenge(t *testing.T) {
	t.Parallel()
	h := newHarnessWith(t, true, 100, nil)
	launchID := handshake(t, h)
	withoutChallenge := fmt.Sprintf(`{"v":1,"launch_id":%q,"launch_code":%q,"server_base":"https://lab.example.com/teralab"}`,
		launchID, testCode)
	expectError(t, h.post(launchPath, enrolledOrigin, withoutChallenge, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))

	malformed := fmt.Sprintf(`{"v":1,"launch_id":%q,"launch_code":%q,"code_challenge":"AAAA","server_base":"https://lab.example.com/teralab"}`,
		launchID, testCode)
	expectError(t, h.post(launchPath, enrolledOrigin, malformed, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))

	// Rejection happened before take: the same launch id must still work with
	// the exact challenge returned by the handshake.
	response := h.post(launchPath, enrolledOrigin, makeLaunchBody(launchID), nil)
	if response.StatusCode != http.StatusOK {
		body, _ := io.ReadAll(response.Body)
		t.Fatalf("correct challenge failed after invalid attempts: %d %s", response.StatusCode, body)
	}
	response.Body.Close()

	secondID := handshake(t, h)
	wrongChallenge := fmt.Sprintf(`{"v":1,"launch_id":%q,"launch_code":%q,"code_challenge":%q,"server_base":"https://lab.example.com/teralab"}`,
		secondID, testCode, challengeFor("wrong-verifier"))
	expectError(t, h.post(launchPath, enrolledOrigin, wrongChallenge, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))
	calls, _ := h.launcher.snapshot()
	if len(calls) != 1 {
		t.Fatalf("invalid challenge reached the launcher; calls = %d", len(calls))
	}
}

func TestLaunchErrorCodes(t *testing.T) {
	t.Parallel()
	cases := []struct {
		err    error
		status int
		code   string
	}{
		{apierr.New(apierr.CodeExchangeFailed, "exchange rejected"), http.StatusBadGateway, string(apierr.CodeExchangeFailed)},
		{apierr.New(apierr.CodeRelayFailed, "relay rejected"), http.StatusBadGateway, string(apierr.CodeRelayFailed)},
		{apierr.New(apierr.CodeBusy, "busy"), http.StatusTooManyRequests, string(apierr.CodeBusy)},
		{apierr.New(apierr.CodeWiresharkMissing, "missing"), http.StatusConflict, string(apierr.CodeWiresharkMissing)},
	}
	for _, tc := range cases {
		t.Run(tc.code, func(t *testing.T) {
			t.Parallel()
			h := newHarnessWith(t, true, 8, tc.err)
			id := handshake(t, h)
			expectError(t, h.post(launchPath, enrolledOrigin, makeLaunchBody(id), nil), tc.status, tc.code)
		})
	}
}

func TestNoSecretsPersisted(t *testing.T) {
	directory := t.TempDir()
	previous, err := os.Getwd()
	if err != nil {
		t.Fatal(err)
	}
	if err := os.Chdir(directory); err != nil {
		t.Fatal(err)
	}
	defer func() { _ = os.Chdir(previous) }()

	h := newHarnessWith(t, true, 8, nil)
	id := handshake(t, h)
	response := h.post(launchPath, enrolledOrigin, makeLaunchBody(id), nil)
	if response.StatusCode != http.StatusOK {
		t.Fatalf("launch failed: %d", response.StatusCode)
	}
	response.Body.Close()
	entries, err := os.ReadDir(directory)
	if err != nil {
		t.Fatal(err)
	}
	if len(entries) != 0 {
		t.Fatalf("helper persisted files: %v", entries)
	}
	for _, secret := range []string{testCode, testVerifier, "/opt/fake/wireshark"} {
		if strings.Contains(h.logs.String(), secret) {
			t.Fatalf("secret or path appeared in log: %q", secret)
		}
	}
}

func TestLaunchRejectsUnknownConfiguredFields(t *testing.T) {
	t.Parallel()
	h := newHarness(t)
	id := handshake(t, h)
	body := strings.Replace(makeLaunchBody(id), `"server_base":`, `"wireshark_path":"/evil","args":["--evil"],"server_base":`, 1)
	expectError(t, h.post(launchPath, enrolledOrigin, body, nil),
		http.StatusBadRequest, string(apierr.CodeInvalidLaunch))
	calls, _ := h.launcher.snapshot()
	if len(calls) != 0 {
		t.Fatal("hostile launch body reached the launcher")
	}
}
