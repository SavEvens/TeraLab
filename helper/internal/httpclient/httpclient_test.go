// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package httpclient

import (
	"crypto/tls"
	"errors"
	"net/http"
	"testing"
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
