// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package httpclient

import (
	"crypto/tls"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"
)

func TestRefuseRedirectsReturnsLastResponseWithoutMutation(t *testing.T) {
	t.Parallel()
	original := &http.Client{}
	wrapped := RefuseRedirects(original)
	if original.CheckRedirect != nil {
		t.Fatal("RefuseRedirects must not mutate its argument")
	}
	if wrapped == original || wrapped.CheckRedirect == nil {
		t.Fatal("expected a distinct wrapped client with a redirect policy")
	}
	if err := wrapped.CheckRedirect(&http.Request{}, nil); !errors.Is(err, http.ErrUseLastResponse) {
		t.Fatalf("redirect policy error = %v, want ErrUseLastResponse", err)
	}
	if RefuseRedirects(nil) != nil {
		t.Fatal("nil client must remain nil")
	}
}

func TestNewUsesSystemRootsTLS12AndNoRedirects(t *testing.T) {
	t.Parallel()
	client := New()
	if client.CheckRedirect == nil || !errors.Is(client.CheckRedirect(&http.Request{}, nil), http.ErrUseLastResponse) {
		t.Fatal("production client must refuse redirects")
	}
	transport, ok := client.Transport.(*http.Transport)
	if !ok || transport.TLSClientConfig == nil {
		t.Fatal("expected a TLS transport configuration")
	}
	if transport.TLSClientConfig.InsecureSkipVerify {
		t.Fatal("TLS verification must never be skipped")
	}
	if transport.TLSClientConfig.MinVersion < tls.VersionTLS12 {
		t.Fatal("TLS 1.2 is the minimum")
	}
	if transport.TLSClientConfig.RootCAs == nil {
		t.Fatal("system trust store is required")
	}
}

func TestNewUsesNoWholeBodyTimeoutAndBoundedHeaderWait(t *testing.T) {
	t.Parallel()
	client := New()
	if client.Timeout != 0 {
		t.Fatalf("streaming client must not set a whole-body timeout: %v", client.Timeout)
	}
	transport, ok := client.Transport.(*http.Transport)
	if !ok || transport == nil {
		t.Fatal("expected an HTTP transport")
	}
	if transport.ResponseHeaderTimeout <= 0 || transport.ResponseHeaderTimeout > requestTimeout {
		t.Fatalf("response header timeout = %v, want bounded >0 and <= %v", transport.ResponseHeaderTimeout, requestTimeout)
	}
	if transport.DialContext == nil {
		t.Fatal("dial wait must be bounded")
	}
	if transport.TLSHandshakeTimeout <= 0 {
		t.Fatal("TLS handshake wait must be bounded")
	}
}

func TestNewAllowsLongBodyWhenHeaderWaitIsShortened(t *testing.T) {
	t.Parallel()
	client := New()
	if client.Timeout != 0 {
		t.Fatalf("streaming client must not set a whole-body timeout: %v", client.Timeout)
	}
	transport, ok := client.Transport.(*http.Transport)
	if !ok || transport == nil {
		t.Fatal("expected an HTTP transport")
	}
	transport.ResponseHeaderTimeout = 40 * time.Millisecond

	slowHeader := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		select {
		case <-r.Context().Done():
		case <-time.After(time.Second):
		}
	}))
	defer slowHeader.Close()
	if _, err := client.Get(slowHeader.URL); err == nil {
		t.Fatal("delayed response headers should respect the shortened header deadline")
	}

	slowBody := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "application/x-pcapng")
		w.WriteHeader(http.StatusOK)
		w.(http.Flusher).Flush()
		time.Sleep(120 * time.Millisecond)
		_, _ = io.WriteString(w, "streamed-body")
	}))
	defer slowBody.Close()
	response, err := client.Get(slowBody.URL)
	if err != nil {
		t.Fatalf("headers should arrive before the shortened deadline: %v", err)
	}
	body, err := io.ReadAll(response.Body)
	response.Body.Close()
	if err != nil {
		t.Fatalf("long body must survive the header deadline: %v", err)
	}
	if string(body) != "streamed-body" {
		t.Fatalf("streamed body = %q", body)
	}
}
