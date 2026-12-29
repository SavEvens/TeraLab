// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package exchange

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/origin"
)

const (
	testVerifier = "QUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUE"
	testCode     = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8"
	testToken    = "WlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlo"
)

func enrolled(t *testing.T, serverBase string) origin.Set {
	t.Helper()
	set, err := origin.NewSet([]string{serverBase})
	if err != nil {
		t.Fatal(err)
	}
	return set
}

func trustedClient(t *testing.T, server *httptest.Server) *http.Client {
	t.Helper()
	pool := x509.NewCertPool()
	pool.AddCert(server.Certificate())
	return &http.Client{Transport: &http.Transport{
		TLSClientConfig: &tls.Config{MinVersion: tls.VersionTLS12, RootCAs: pool},
	}}
}

func goodReply() string {
	return `{"id":"0123456789abcdef0123456789abcdef","token":"` + testToken + `",` +
		`"expires_in":60,"format":"pcapng","stream_method":"POST",` +
		`"stream_path":"/capture/stream","stream_header":"X-TeraLab-Capture-Token",` +
		`"limits":{"max_packets":100},"audit":{"launch_code":"AUDIT_SECRET","token":"AUDIT_TOKEN"}}`
}

func TestExchangeSuccessOverTLS(t *testing.T) {
	t.Parallel()
	var received atomic.Value
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != ExchangePath || r.Method != http.MethodPost {
			t.Errorf("unexpected exchange request %s %s", r.Method, r.URL.Path)
		}
		if r.Header.Get("Cookie") != "" || r.Header.Get("Authorization") != "" {
			t.Error("exchange must not carry browser credentials")
		}
		body, _ := io.ReadAll(r.Body)
		received.Store(string(body))
		w.Header().Set("Content-Type", "application/json")
		_, _ = io.WriteString(w, goodReply())
	}))
	defer server.Close()

	client := NewClient(trustedClient(t, server), enrolled(t, server.URL))
	capability, err := client.Exchange(context.Background(), server.URL, "launch-id-1234", testCode, testVerifier)
	if err != nil {
		t.Fatal(err)
	}
	if capability.Token != testToken || capability.ExpiresIn != 60 ||
		capability.StreamPath != StreamPath || capability.StreamHeader != StreamHeader {
		t.Fatalf("unexpected capability: %+v", capability)
	}
	var request map[string]string
	if err := json.Unmarshal([]byte(received.Load().(string)), &request); err != nil {
		t.Fatal(err)
	}
	if len(request) != 3 || request["launch_id"] != "launch-id-1234" ||
		request["launch_code"] != testCode || request["code_verifier"] != testVerifier {
		t.Fatalf("unexpected exchange body: %v", request)
	}
}

// TestExchangeRefusesRedirectWithoutLeakingProof ensures a hostile or
// misconfigured server cannot redirect the PKCE proof (launch code plus
// verifier) to another host. NewClient refuses redirects even for an injected
// *http.Client, so the 3xx is treated as a failed exchange.
func TestExchangeRefusesRedirectWithoutLeakingProof(t *testing.T) {
	t.Parallel()
	var otherRequests atomic.Int32
	other := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		otherRequests.Add(1)
		if values := r.Header.Values(StreamHeader); len(values) != 0 {
			t.Errorf("capability header leaked across redirect: %v", values)
		}
		body, _ := io.ReadAll(r.Body)
		if strings.Contains(string(body), testCode) || strings.Contains(string(body), testVerifier) {
			t.Error("PKCE proof leaked across redirect")
		}
		_, _ = io.WriteString(w, goodReply())
	}))
	defer other.Close()

	var enrolledRequests atomic.Int32
	enrolledServer := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		enrolledRequests.Add(1)
		w.Header().Set("Location", other.URL+"/collect")
		w.WriteHeader(http.StatusFound)
	}))
	defer enrolledServer.Close()

	client := NewClient(enrolledServer.Client(), enrolled(t, enrolledServer.URL))
	wrapped, ok := client.HTTP.(*http.Client)
	if !ok || wrapped.CheckRedirect == nil ||
		!errors.Is(wrapped.CheckRedirect(&http.Request{}, nil), http.ErrUseLastResponse) {
		t.Fatal("exchange client must refuse redirects")
	}
	_, err := client.Exchange(context.Background(), enrolledServer.URL, "launch-id-1234", testCode, testVerifier)
	if !apierr.Is(err, apierr.CodeExchangeFailed) {
		t.Fatalf("redirect error = %v, want exchange_failed", err)
	}
	if otherRequests.Load() != 0 {
		t.Fatalf("redirect forwarded the proof to another host (%d requests)", otherRequests.Load())
	}
	if enrolledRequests.Load() != 1 {
		t.Fatalf("enrolled server received %d requests, want 1", enrolledRequests.Load())
	}
}

func TestExchangeIgnoresAuditObject(t *testing.T) {
	t.Parallel()
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = io.WriteString(w, goodReply())
	}))
	defer server.Close()
	client := NewClient(trustedClient(t, server), enrolled(t, server.URL))
	capability, err := client.Exchange(context.Background(), server.URL, "launch-id-1234", testCode, testVerifier)
	if err != nil {
		t.Fatal(err)
	}
	serialised, err := json.Marshal(capability)
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(serialised), "AUDIT") {
		t.Fatalf("audit leaked into capability: %s", serialised)
	}
	fields := reflect.TypeOf(capability)
	for i := range fields.NumField() {
		if strings.EqualFold(fields.Field(i).Name, "audit") {
			t.Fatal("capability must have no audit field")
		}
	}
}

func TestExchangeRejectsUnenrolledOrRemotePlainHTTP(t *testing.T) {
	t.Parallel()
	server := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {
		t.Error("no request should reach an unenrolled or remote HTTP server")
	}))
	defer server.Close()

	client := NewClient(server.Client(), enrolled(t, "https://lab.example.com"))
	if _, err := client.Exchange(context.Background(), server.URL, "launch-id-1234", testCode, testVerifier); !apierr.Is(err, apierr.CodeOriginNotEnrolled) {
		t.Fatalf("unenrolled server error = %v", err)
	}
	remote := "http://192.168.1.10:8080"
	client = NewClient(server.Client(), enrolled(t, remote))
	if _, err := client.Exchange(context.Background(), remote, "launch-id-1234", testCode, testVerifier); !apierr.Is(err, apierr.CodeOriginNotEnrolled) {
		t.Fatalf("remote plain HTTP error = %v", err)
	}
}

func TestExchangeAllowsLoopbackPlainHTTP(t *testing.T) {
	t.Parallel()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = io.WriteString(w, goodReply())
	}))
	defer server.Close()
	client := NewClient(server.Client(), enrolled(t, server.URL))
	if _, err := client.Exchange(context.Background(), server.URL, "launch-id-1234", testCode, testVerifier); err != nil {
		t.Fatalf("loopback development exchange failed: %v", err)
	}
}

func TestExchangeBadReplayExpiredAndMalformed(t *testing.T) {
	t.Parallel()
	cases := []struct {
		name   string
		status int
		body   string
	}{
		{"bad-proof", http.StatusBadRequest, `{"error":{"code":"invalid_proof"}}`},
		{"replayed", http.StatusConflict, `{"error":{"code":"already_used"}}`},
		{"expired", http.StatusGone, `{"error":{"code":"expired"}}`},
		{"server-error", http.StatusBadGateway, "internal detail with " + testToken},
	}
	for _, tc := range cases {
		t.Run(tc.name, func(t *testing.T) {
			t.Parallel()
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
				w.WriteHeader(tc.status)
				_, _ = io.WriteString(w, tc.body)
			}))
			defer server.Close()
			client := NewClient(server.Client(), enrolled(t, server.URL))
			_, err := client.Exchange(context.Background(), server.URL, "launch-id-1234", testCode, testVerifier)
			if !apierr.Is(err, apierr.CodeExchangeFailed) {
				t.Fatalf("error = %v, want exchange_failed", err)
			}
			if strings.Contains(err.Error(), testToken) || strings.Contains(err.Error(), tc.body) {
				t.Fatal("server error body leaked into error text")
			}
		})
	}
	malformed := []string{
		`{}`, `{"token":"short"}`, `{"token":"` + testToken + `","format":"pcap"}`,
		`{"token":"` + testToken + `","format":"pcapng","stream_method":"POST",
		  "stream_path":"/evil","stream_header":"X-TeraLab-Capture-Token","expires_in":60}`,
	}
	for _, body := range malformed {
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			_, _ = io.WriteString(w, body)
		}))
		client := NewClient(server.Client(), enrolled(t, server.URL))
		_, err := client.Exchange(context.Background(), server.URL, "launch-id-1234", testCode, testVerifier)
		if !apierr.Is(err, apierr.CodeExchangeFailed) {
			t.Errorf("malformed reply accepted: %s", body)
		}
		server.Close()
	}
}

func TestHTTPClientUsesSystemRootsWithoutSkipOption(t *testing.T) {
	t.Parallel()
	client := NewHTTPClient()
	config := TLSVerificationConfig(client)
	if config == nil {
		t.Fatal("expected TLS configuration")
	}
	if config.InsecureSkipVerify {
		t.Fatal("TLS verification must never be skippable")
	}
	if config.MinVersion < tls.VersionTLS12 {
		t.Fatal("TLS 1.2 is the minimum")
	}
	if config.RootCAs == nil {
		t.Fatal("system trust store is required")
	}
	if client.CheckRedirect == nil || !errors.Is(client.CheckRedirect(&http.Request{}, nil), http.ErrUseLastResponse) {
		t.Fatal("production exchange client must refuse redirects")
	}
}

func TestProductionClientsSeparateExchangeAndStreamDeadlines(t *testing.T) {
	t.Parallel()
	exchangeClient := NewHTTPClient()
	if exchangeClient.Timeout <= 0 || exchangeClient.Timeout > 15*time.Second {
		t.Fatalf("exchange timeout = %v, want bounded short deadline", exchangeClient.Timeout)
	}
	streamClient := NewStreamHTTPClient()
	if streamClient.Timeout != 0 {
		t.Fatalf("stream timeout = %v, want no whole-body deadline", streamClient.Timeout)
	}
	if streamClient.CheckRedirect == nil || !errors.Is(streamClient.CheckRedirect(&http.Request{}, nil), http.ErrUseLastResponse) {
		t.Fatal("production stream client must refuse redirects")
	}
	client := NewClient(exchangeClient, enrolled(t, "https://lab.example.com"))
	if client.StreamHTTP == nil {
		t.Fatal("NewClient must default StreamHTTP")
	}
}

func TestStreamURLIsPinned(t *testing.T) {
	t.Parallel()
	url, err := StreamURL("https://lab.example.com/teralab", StreamPath)
	if err != nil || url != "https://lab.example.com/teralab/capture/stream" {
		t.Fatalf("StreamURL = %q, %v", url, err)
	}
	if _, err := StreamURL("https://lab.example.com", "/capture/stream?token=x"); err == nil {
		t.Fatal("server-controlled path must be pinned")
	}
	if _, err := StreamURL("http://192.168.1.10", StreamPath); err == nil {
		t.Fatal("remote plain HTTP stream must be rejected")
	}
}
