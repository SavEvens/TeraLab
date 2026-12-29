// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package exchange redeems a browser-created launch code for the one-shot raw
// capture capability. It uses only TLS with the system trust store (plain HTTP
// is allowed only for an explicitly loopback development server), sends no
// cookies or long-lived credentials, and discards the PHP-only audit object.
package exchange

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/httpclient"
	"github.com/SavEvens/TeraLab/helper/internal/origin"
	"github.com/SavEvens/TeraLab/helper/internal/token"
)

const (
	// ExchangePath is pinned in the helper. A server-supplied exchange path is
	// never used, so the browser cannot redirect the exchange.
	ExchangePath = "/api/v2/capture/desktop/exchange"
	// StreamPath is the only accepted raw stream path in an exchange reply.
	StreamPath = "/capture/stream"
	// StreamHeader is the single capability header used on the raw stream.
	StreamHeader = "X-TeraLab-Capture-Token"

	maxExchangeBody = 16 * 1024
)

// Doer is the narrow HTTP surface used by the exchange and relay packages.
type Doer interface {
	Do(*http.Request) (*http.Response, error)
}

// Capability is the validated, in-memory result of a successful exchange.
// It deliberately has no field for the server's audit object.
type Capability struct {
	ID           string
	Token        string
	ExpiresIn    int
	Format       string
	StreamMethod string
	StreamPath   string
	StreamHeader string
}

// Client performs the narrow code+PKCE exchange and supplies the HTTP client
// used for the raw capture stream.
type Client struct {
	HTTP       Doer
	StreamHTTP Doer
	Origins    origin.Set
}

// NewClient binds an HTTP client to the enrolled origins. Any *http.Client is
// wrapped so redirects are refused even when a test or caller injects it. The
// same client is used for the stream until a caller with a dedicated streaming
// client overrides StreamHTTP.
func NewClient(httpClient Doer, origins origin.Set) *Client {
	if client, ok := httpClient.(*http.Client); ok {
		httpClient = httpclient.RefuseRedirects(client)
	}
	return &Client{HTTP: httpClient, StreamHTTP: httpClient, Origins: origins}
}

// NewHTTPClient builds the production exchange client with a bounded request
// timeout. There is no option to skip TLS verification: the system root pool
// is always used and TLS 1.2 is required. Redirects are refused so the
// exchange proof cannot reach another host.
func NewHTTPClient() *http.Client {
	return httpclient.NewExchange()
}

// NewStreamHTTPClient builds the production streaming client. It keeps bounded
// connection and response-header waits but has no whole-body timeout, so a
// long capture stream is not cut off by a fixed request deadline.
func NewStreamHTTPClient() *http.Client {
	return httpclient.New()
}

// exchangeRequest is deliberately closed: a caller cannot add a user id, a
// cookie, a capture filter, an executable path or arbitrary arguments.
type exchangeRequest struct {
	LaunchID     string `json:"launch_id"`
	LaunchCode   string `json:"launch_code"`
	CodeVerifier string `json:"code_verifier"`
}

// exchangeResponse ignores the PHP-only "audit" field entirely. Unknown JSON
// fields are not rejected here because the API may add metadata later, but no
// unknown value is retained, returned or logged.
type exchangeResponse struct {
	ID           string          `json:"id"`
	Token        string          `json:"token"`
	ExpiresIn    int             `json:"expires_in"`
	Format       string          `json:"format"`
	StreamMethod string          `json:"stream_method"`
	StreamPath   string          `json:"stream_path"`
	StreamHeader string          `json:"stream_header"`
	Limits       json.RawMessage `json:"limits"`
}

// Exchange posts the proof to the enrolled TeraLab server and returns only the
// validated capability. Every server-side failure is reported as one generic
// exchange_failed code; the remote body is never echoed.
func (c *Client) Exchange(ctx context.Context, serverBase, launchID, code, verifier string) (Capability, error) {
	endpoint, err := c.ExchangeURL(serverBase)
	if err != nil {
		return Capability{}, err
	}
	if !token.Valid(code) || !token.Valid(verifier) || launchID == "" {
		return Capability{}, apierr.New(apierr.CodeInvalidLaunch, "launch proof is invalid")
	}
	body, err := json.Marshal(exchangeRequest{
		LaunchID:     launchID,
		LaunchCode:   code,
		CodeVerifier: verifier,
	})
	if err != nil {
		return Capability{}, apierr.New(apierr.CodeExchangeFailed, "exchange request could not be built")
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(body))
	if err != nil {
		return Capability{}, apierr.New(apierr.CodeExchangeFailed, "exchange request could not be built")
	}
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("Accept", "application/json")

	response, err := c.HTTP.Do(request)
	if err != nil {
		return Capability{}, apierr.Wrap(apierr.CodeExchangeFailed, "exchange request failed", err)
	}
	defer response.Body.Close()
	if response.StatusCode < 200 || response.StatusCode >= 300 {
		_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 1024))
		return Capability{}, apierr.New(apierr.CodeExchangeFailed, "exchange was rejected")
	}
	raw, err := io.ReadAll(io.LimitReader(response.Body, maxExchangeBody+1))
	if err != nil || len(raw) > maxExchangeBody {
		return Capability{}, apierr.New(apierr.CodeExchangeFailed, "exchange response is invalid")
	}
	var reply exchangeResponse
	if err := json.Unmarshal(raw, &reply); err != nil {
		return Capability{}, apierr.New(apierr.CodeExchangeFailed, "exchange response is invalid")
	}
	if !token.Valid(reply.Token) || reply.Format != "pcapng" || reply.StreamMethod != http.MethodPost ||
		reply.StreamPath != StreamPath || reply.StreamHeader != StreamHeader ||
		reply.ExpiresIn <= 0 || reply.ID == "" {
		return Capability{}, apierr.New(apierr.CodeExchangeFailed, "exchange response is invalid")
	}
	return Capability{
		ID:           reply.ID,
		Token:        reply.Token,
		ExpiresIn:    reply.ExpiresIn,
		Format:       reply.Format,
		StreamMethod: reply.StreamMethod,
		StreamPath:   reply.StreamPath,
		StreamHeader: reply.StreamHeader,
	}, nil
}

// ExchangeURL validates that serverBase is enrolled, uses HTTPS unless it is
// loopback, and pins the exchange path.
func (c *Client) ExchangeURL(serverBase string) (string, error) {
	base, err := checkedBase(c.Origins, serverBase)
	if err != nil {
		return "", err
	}
	return strings.TrimSuffix(base, "/") + ExchangePath, nil
}

// StreamURL validates a server-supplied stream path against the pinned value
// and builds the raw stream URL. It never accepts a query string or a path
// prefix chosen by the browser.
func StreamURL(serverBase, streamPath string) (string, error) {
	base, err := checkedBase(nil, serverBase)
	if err != nil {
		return "", err
	}
	if streamPath != StreamPath {
		return "", apierr.New(apierr.CodeRelayFailed, "capture stream path is invalid")
	}
	return strings.TrimSuffix(base, "/") + streamPath, nil
}

func checkedBase(origins origin.Set, serverBase string) (string, error) {
	serverOrigin, err := origin.BaseOrigin(serverBase)
	if err != nil {
		return "", apierr.New(apierr.CodeOriginNotEnrolled, "server is not enrolled")
	}
	if origins != nil && !origins.Contains(serverOrigin) {
		return "", apierr.New(apierr.CodeOriginNotEnrolled, "server is not enrolled")
	}
	if !strings.HasPrefix(serverOrigin, "https://") && !origin.AllowsPlainHTTP(serverOrigin) {
		return "", apierr.New(apierr.CodeOriginNotEnrolled, "remote server requires https")
	}
	return strings.TrimSuffix(serverBase, "/"), nil
}

// TLSVerificationConfig is exposed for tests that assert the helper cannot be
// configured to skip verification. Production always uses NewHTTPClient.
func TLSVerificationConfig(client *http.Client) *tls.Config {
	transport, ok := client.Transport.(*http.Transport)
	if !ok || transport.TLSClientConfig == nil {
		return nil
	}
	return transport.TLSClientConfig
}

// DescribeCapability is intentionally limited to non-secret fields. It is safe
// for diagnostics and never includes the capability itself.
func DescribeCapability(capability Capability) string {
	return fmt.Sprintf("format=%s ttl=%ds", capability.Format, capability.ExpiresIn)
}
