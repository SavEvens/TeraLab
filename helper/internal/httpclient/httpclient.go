// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package httpclient centralises the helper's outbound HTTP security policy.
// TLS uses the system trust store with no skip-verify option, and redirects are
// never followed: a capability header such as X-TeraLab-Capture-Token is not in
// Go's sensitive-header set and must not be replayed to another host.
package httpclient

import (
	"crypto/tls"
	"crypto/x509"
	"net/http"
	"time"
)

const requestTimeout = 15 * time.Second

// RefuseRedirects returns a shallow copy of client that receives a 3xx reply
// without following it. The caller's client is never mutated, and callers see
// the redirect as a non-success status so both the exchange and the relay fail
// closed.
func RefuseRedirects(client *http.Client) *http.Client {
	if client == nil {
		return nil
	}
	copy := *client
	copy.CheckRedirect = func(*http.Request, []*http.Request) error {
		return http.ErrUseLastResponse
	}
	return &copy
}

// New builds the production client. There is no option to skip TLS
// verification: the system root pool is always used and TLS 1.2 is required.
func New() *http.Client {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	roots, err := x509.SystemCertPool()
	if err == nil && roots != nil {
		transport.TLSClientConfig = &tls.Config{
			MinVersion: tls.VersionTLS12,
			RootCAs:    roots,
		}
	} else {
		transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
	}
	return RefuseRedirects(&http.Client{Transport: transport, Timeout: requestTimeout})
}
