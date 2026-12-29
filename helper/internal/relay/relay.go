// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package relay bridges the authenticated pcapng HTTP response to one local
// Wireshark TCP@ socket. The listener is always an ephemeral 127.0.0.1 port,
// exactly one connection is accepted, and only response body bytes are copied.
// No HTTP framing, credential, launch code or pcapng file is retained.
package relay

import (
	"context"
	"io"
	"net"
	"net/http"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/httpclient"
)

const (
	// LoopbackHost is hard-coded: the relay has no configuration for a LAN
	// address and cannot be asked to expose a capture socket.
	LoopbackHost = "127.0.0.1"
	// CopyBufferSize is the fixed relay buffer. Captures are streamed, never
	// accumulated in memory or written to a file.
	CopyBufferSize = 32 * 1024
	// DefaultAcceptTimeout bounds how long Wireshark may take to connect.
	DefaultAcceptTimeout = 8 * time.Second
	watchBufferSize      = 256
)

// Doer is the narrow HTTP surface needed for the raw stream request.
type Doer interface {
	Do(*http.Request) (*http.Response, error)
}

// Config holds injectable operations for deterministic tests.
type Config struct {
	Listen        func(network, address string) (net.Listener, error)
	AcceptTimeout time.Duration
	Copier        func(dst io.Writer, src io.Reader, buf []byte) (int64, error)
	Now           func() time.Time
	CheckPeer     func(net.Addr) bool
}

// Relay owns the single-connection loopback bridge.
type Relay struct {
	cfg Config
}

// New fills in real network operations for any nil injectable field.
func New(cfg Config) *Relay {
	if cfg.Listen == nil {
		cfg.Listen = net.Listen
	}
	if cfg.AcceptTimeout <= 0 {
		cfg.AcceptTimeout = DefaultAcceptTimeout
	}
	if cfg.Copier == nil {
		cfg.Copier = io.CopyBuffer
	}
	if cfg.Now == nil {
		cfg.Now = time.Now
	}
	if cfg.CheckPeer == nil {
		cfg.CheckPeer = IsLoopbackAddr
	}
	return &Relay{cfg: cfg}
}

// Listen binds a random ephemeral loopback port. It never reuses the helper's
// fixed API port and never binds a wildcard or LAN address.
func (r *Relay) Listen(ctx context.Context) (net.Listener, int, error) {
	select {
	case <-ctx.Done():
		return nil, 0, apierr.Wrap(apierr.CodeRelayFailed, "relay was cancelled", ctx.Err())
	default:
	}
	listener, err := r.cfg.Listen("tcp", LoopbackHost+":0")
	if err != nil {
		return nil, 0, apierr.Wrap(apierr.CodeRelayFailed, "relay listener could not be opened", err)
	}
	address, ok := listener.Addr().(*net.TCPAddr)
	if !ok || address.Port <= 0 || !IsLoopbackAddr(address) {
		_ = listener.Close()
		return nil, 0, apierr.New(apierr.CodeRelayFailed, "relay listener is not loopback")
	}
	return listener, address.Port, nil
}

// Accept waits at most the configured deadline for Wireshark's single loopback
// connection and closes the listener immediately after accepting it.
func (r *Relay) Accept(ctx context.Context, listener net.Listener) (net.Conn, error) {
	deadline := r.cfg.Now().Add(r.cfg.AcceptTimeout)
	if timed, ok := listener.(interface{ SetDeadline(time.Time) error }); ok {
		if err := timed.SetDeadline(deadline); err != nil {
			_ = listener.Close()
			return nil, apierr.Wrap(apierr.CodeRelayFailed, "relay deadline could not be set", err)
		}
	}
	conn, err := listener.Accept()
	_ = listener.Close()
	if err != nil {
		select {
		case <-ctx.Done():
			return nil, apierr.Wrap(apierr.CodeRelayFailed, "relay was cancelled", ctx.Err())
		default:
		}
		return nil, apierr.Wrap(apierr.CodeRelayFailed, "wireshark did not connect", err)
	}
	if !r.cfg.CheckPeer(conn.RemoteAddr()) {
		_ = conn.Close()
		return nil, apierr.New(apierr.CodeRelayFailed, "relay peer is not loopback")
	}
	return conn, nil
}

// Stream performs the authenticated POST and copies exactly the response body
// bytes into the accepted socket. Closing Wireshark cancels the HTTP request;
// the end of the remote stream closes the local socket. It returns only when
// both sides have finished, so callers can observe completion via their own
// done channel.
func (r *Relay) Stream(ctx context.Context, conn net.Conn, streamURL, header, token string, client Doer) error {
	defer conn.Close()
	streamCtx, cancel := context.WithCancel(ctx)
	defer cancel()

	request, err := http.NewRequestWithContext(streamCtx, http.MethodPost, streamURL, nil)
	if err != nil {
		return apierr.New(apierr.CodeRelayFailed, "capture stream request is invalid")
	}
	request.Header.Set(header, token)
	// A capability header is not in Go's sensitive-header set. Refuse redirects
	// even for an injected client so the token cannot be replayed elsewhere.
	if httpClient, ok := client.(*http.Client); ok {
		client = httpclient.RefuseRedirects(httpClient)
	}
	response, err := client.Do(request)
	if err != nil {
		return apierr.Wrap(apierr.CodeRelayFailed, "capture stream could not be opened", err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 1024))
		return apierr.New(apierr.CodeRelayFailed, "capture stream was rejected")
	}

	closed := make(chan struct{})
	go func() {
		defer close(closed)
		buffer := make([]byte, watchBufferSize)
		for {
			if _, err := conn.Read(buffer); err != nil {
				cancel()
				return
			}
		}
	}()

	_, copyErr := r.cfg.Copier(conn, response.Body, make([]byte, CopyBufferSize))
	// Classify intentional local cancellation before cancel() makes streamCtx
	// non-nil for every copy error. A remote body or framing error is reported
	// as relay_failed instead of being mistaken for Wireshark closing the socket.
	locallyCancelled := streamCtx.Err() != nil
	cancel()
	_ = conn.Close()
	<-closed

	if copyErr != nil {
		if locallyCancelled {
			return nil
		}
		return apierr.Wrap(apierr.CodeRelayFailed, "capture stream was interrupted", copyErr)
	}
	return nil
}

// IsLoopbackAddr accepts only a numeric loopback TCP peer. Hostnames and
// wildcard addresses are refused.
func IsLoopbackAddr(addr net.Addr) bool {
	if addr == nil {
		return false
	}
	if tcp, ok := addr.(*net.TCPAddr); ok {
		return tcp.IP != nil && tcp.IP.IsLoopback()
	}
	host, _, err := net.SplitHostPort(addr.String())
	if err != nil {
		return false
	}
	ip := net.ParseIP(host)
	return ip != nil && ip.IsLoopback()
}
