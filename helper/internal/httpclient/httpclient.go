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
	"net"
	"net/http"
	"time"
)

const (
	requestTimeout        = 15 * time.Second
	responseHeaderTimeout = 15 * time.Second
	dialTimeout           = 10 * time.Second
	tlsHandshakeTimeout   = 10 * time.Second
)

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

func secureTransport() *http.Transport {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DialContext = (&net.Dialer{Timeout: dialTimeout, KeepAlive: 30 * time.Second}).DialContext
	transport.TLSHandshakeTimeout = tlsHandshakeTimeout
	transport.ResponseHeaderTimeout = responseHeaderTimeout
	roots, err := x509.SystemCertPool()
	if err == nil && roots != nil {
		transport.TLSClientConfig = &tls.Config{
			MinVersion: tls.VersionTLS12,
			RootCAs:    roots,
		}
	} else {
		transport.TLSClientConfig = &tls.Config{MinVersion: tls.VersionTLS12}
	}
	return transport
}

// New builds the production streaming client. It has no whole-body timeout so
// a legitimate long capture is not truncated; connection, TLS and response
// header waits remain bounded and cancellation follows the request context.
// There is no option to skip TLS verification: the system root pool is always
// used and TLS 1.2 is required.
func New() *http.Client {
	return RefuseRedirects(&http.Client{Transport: secureTransport()})
}

// NewExchange builds the production exchange client. The exchange is bounded
// to one short request, while its transport keeps the same TLS, redirect and
// header-wait policy as the streaming client.
func NewExchange() *http.Client {
	return RefuseRedirects(&http.Client{Transport: secureTransport(), Timeout: requestTimeout})
}
