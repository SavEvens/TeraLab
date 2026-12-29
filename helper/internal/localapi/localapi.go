// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package localapi is the browser-facing loopback HTTP API. It enforces exact
// origin enrolment, narrow CORS and private-network preflight, rejects
// credentials, bounds every request, and expires or consumes each pending
// handshake exactly once. It never receives or returns a session cookie, CSRF
// token, API token or raw capture capability.
package localapi

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"io"
	"log/slog"
	"mime"
	"net"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/discovery"
	"github.com/SavEvens/TeraLab/helper/internal/launcher"
	"github.com/SavEvens/TeraLab/helper/internal/origin"
	"github.com/SavEvens/TeraLab/helper/internal/token"
)

// ProtocolVersion is the single supported local API version.
const ProtocolVersion = 1

const (
	handshakePath = "/v1/handshake"
	launchPath    = "/v1/launch"
	defaultTTL    = 30 * time.Second
	defaultBody   = int64(4096)
	defaultWindow = 60 * time.Second
	defaultLimit  = 8
)

// Launcher is the narrow background surface the API needs.
type Launcher interface {
	Launch(ctx context.Context, proof launcher.Proof) (*launcher.Handle, error)
}

// Config configures one loopback server.
type Config struct {
	Origins      origin.Set
	Discovery    *discovery.Discovery
	Launcher     Launcher
	Lifecycle    context.Context
	Now          func() time.Time
	NewVerifier  func() (string, error)
	HandshakeTTL time.Duration
	MaxBodyBytes int64
	RateFailures int
	RateWindow   time.Duration
	Logger       *slog.Logger
}

type pending struct {
	launchID  string
	verifier  string
	challenge string
	expires   time.Time
}

type pendingStore struct {
	mu      sync.Mutex
	now     func() time.Time
	ttl     time.Duration
	entries map[string]pending
}

func newPendingStore(now func() time.Time, ttl time.Duration) *pendingStore {
	return &pendingStore{now: now, ttl: ttl, entries: map[string]pending{}}
}

func (s *pendingStore) create(launchID, verifier, challenge string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	for id, entry := range s.entries {
		if !now.Before(entry.expires) {
			delete(s.entries, id)
		}
	}
	s.entries[launchID] = pending{
		launchID: launchID, verifier: verifier, challenge: challenge,
		expires: now.Add(s.ttl),
	}
}

// take consumes a pending handshake atomically. The S256 challenge is
// mandatory and must match; a missing, malformed or wrong challenge, expiry,
// and reuse are all indistinguishable from an unknown id.
func (s *pendingStore) take(launchID, challenge string) (pending, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	entry, ok := s.entries[launchID]
	if !ok || !now.Before(entry.expires) {
		delete(s.entries, launchID)
		return pending{}, false
	}
	delete(s.entries, launchID)
	if !token.Valid(challenge) || subtle.ConstantTimeCompare([]byte(challenge), []byte(entry.challenge)) != 1 {
		return pending{}, false
	}
	return entry, true
}

const maxRateKeys = 1024

type rateLimiter struct {
	mu       sync.Mutex
	now      func() time.Time
	window   time.Duration
	max      int
	failures map[string][]time.Time
}

func newRateLimiter(now func() time.Time, max int, window time.Duration) *rateLimiter {
	return &rateLimiter{now: now, max: max, window: window, failures: map[string][]time.Time{}}
}

func (r *rateLimiter) pruneExpiredLocked(now time.Time) {
	cutoff := now.Add(-r.window)
	for key, entries := range r.failures {
		recent := entries[:0]
		for _, at := range entries {
			if at.After(cutoff) {
				recent = append(recent, at)
			}
		}
		if len(recent) == 0 {
			delete(r.failures, key)
		} else {
			r.failures[key] = recent
		}
	}
}

func (r *rateLimiter) evictExcessKeysLocked() {
	for len(r.failures) > maxRateKeys {
		var oldestKey string
		var oldest time.Time
		found := false
		for key, entries := range r.failures {
			latest := entries[len(entries)-1]
			if !found || latest.Before(oldest) || (latest.Equal(oldest) && key < oldestKey) {
				oldestKey, oldest, found = key, latest, true
			}
		}
		delete(r.failures, oldestKey)
	}
}

func (r *rateLimiter) Blocked(key string) bool {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.pruneExpiredLocked(r.now())
	return len(r.failures[key]) >= r.max
}

func (r *rateLimiter) Fail(key string) {
	r.mu.Lock()
	defer r.mu.Unlock()
	now := r.now()
	r.pruneExpiredLocked(now)
	recent := append(r.failures[key], now)
	if r.max > 0 && len(recent) > r.max {
		recent = recent[len(recent)-r.max:]
	}
	r.failures[key] = recent
	r.evictExcessKeysLocked()
}

// Server serves the fixed loopback API.
type Server struct {
	cfg     Config
	http    *http.Server
	pending *pendingStore
	limiter *rateLimiter
	logger  *slog.Logger
}

// New validates dependencies and fills safe defaults.
func New(cfg Config) (*Server, error) {
	if cfg.Origins == nil || len(cfg.Origins) == 0 {
		return nil, errors.New("no enrolled origins configured")
	}
	if cfg.Discovery == nil || cfg.Launcher == nil {
		return nil, errors.New("helper discovery and launcher are required")
	}
	if cfg.Lifecycle == nil {
		cfg.Lifecycle = context.Background()
	}
	if cfg.Now == nil {
		cfg.Now = time.Now
	}
	if cfg.NewVerifier == nil {
		cfg.NewVerifier = token.New
	}
	if cfg.HandshakeTTL <= 0 {
		cfg.HandshakeTTL = defaultTTL
	}
	if cfg.MaxBodyBytes <= 0 {
		cfg.MaxBodyBytes = defaultBody
	}
	if cfg.RateFailures <= 0 {
		cfg.RateFailures = defaultLimit
	}
	if cfg.RateWindow <= 0 {
		cfg.RateWindow = defaultWindow
	}
	if cfg.Logger == nil {
		cfg.Logger = slog.New(slog.NewTextHandler(io.Discard, nil))
	}
	server := &Server{
		cfg:     cfg,
		pending: newPendingStore(cfg.Now, cfg.HandshakeTTL),
		limiter: newRateLimiter(cfg.Now, cfg.RateFailures, cfg.RateWindow),
		logger:  cfg.Logger,
	}
	server.http = &http.Server{
		Handler:           server.Handler(),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      10 * time.Second,
		IdleTimeout:       30 * time.Second,
		MaxHeaderBytes:    8192,
	}
	return server, nil
}

// Serve runs on a caller-supplied listener. The caller owns the bind address
// and must have validated it as numeric loopback.
func (s *Server) Serve(listener net.Listener) error {
	return s.http.Serve(listener)
}

// Close stops the HTTP server without cancelling already launched relays.
func (s *Server) Close() error {
	return s.http.Close()
}

// Handler is exposed for deterministic in-process tests.
func (s *Server) Handler() http.Handler {
	return http.HandlerFunc(s.serveHTTP)
}

func (s *Server) serveHTTP(w http.ResponseWriter, r *http.Request) {
	clientKey := clientKey(r)
	if s.limiter.Blocked(clientKey) {
		s.reject(w, r, "", http.StatusTooManyRequests, apierr.New(apierr.CodeBusy, "too many local failures"), clientKey)
		return
	}
	requestOrigin := r.Header.Get("Origin")
	if !s.cfg.Origins.Contains(requestOrigin) || hasCredentials(r) {
		s.reject(w, r, "", http.StatusForbidden, apierr.New(apierr.CodeOriginNotEnrolled, "origin is not enrolled"), clientKey)
		return
	}
	s.setBaseHeaders(w, requestOrigin)

	switch r.Method {
	case http.MethodOptions:
		s.preflight(w, r, requestOrigin, clientKey)
	case http.MethodPost:
		switch r.URL.Path {
		case handshakePath:
			s.handshake(w, r, requestOrigin, clientKey)
		case launchPath:
			s.launch(w, r, requestOrigin, clientKey)
		default:
			s.reject(w, r, requestOrigin, http.StatusNotFound,
				apierr.New(apierr.CodeInvalidLaunch, "unknown helper endpoint"), clientKey)
		}
	default:
		w.Header().Set("Allow", "POST, OPTIONS")
		s.reject(w, r, requestOrigin, http.StatusMethodNotAllowed,
			apierr.New(apierr.CodeInvalidLaunch, "method is not allowed"), clientKey)
	}
}

func (s *Server) setBaseHeaders(w http.ResponseWriter, requestOrigin string) {
	header := w.Header()
	header.Set("Content-Type", "application/json")
	header.Set("Cache-Control", "no-store")
	header.Set("X-Content-Type-Options", "nosniff")
	header.Set("Vary", "Origin")
	if requestOrigin != "" {
		header.Set("Access-Control-Allow-Origin", requestOrigin)
	}
	header.Set("Access-Control-Allow-Credentials", "false")
}

func (s *Server) preflight(w http.ResponseWriter, r *http.Request, requestOrigin, clientKey string) {
	if !strings.EqualFold(r.Header.Get("Access-Control-Request-Method"), http.MethodPost) ||
		!allowedRequestHeaders(r.Header.Get("Access-Control-Request-Headers")) {
		s.reject(w, r, requestOrigin, http.StatusForbidden,
			apierr.New(apierr.CodeOriginNotEnrolled, "preflight is not allowed"), clientKey)
		return
	}
	header := w.Header()
	header.Set("Access-Control-Allow-Methods", http.MethodPost)
	header.Set("Access-Control-Allow-Headers", "content-type")
	header.Set("Access-Control-Max-Age", "60")
	if strings.EqualFold(strings.TrimSpace(r.Header.Get("Access-Control-Request-Private-Network")), "true") {
		header.Set("Access-Control-Allow-Private-Network", "true")
	}
	w.WriteHeader(http.StatusNoContent)
}

func allowedRequestHeaders(raw string) bool {
	if strings.TrimSpace(raw) == "" {
		return true
	}
	for _, item := range strings.Split(raw, ",") {
		name := strings.ToLower(strings.TrimSpace(item))
		if name != "content-type" {
			return false
		}
	}
	return true
}

func hasCredentials(r *http.Request) bool {
	return r.Header.Get("Cookie") != "" || r.Header.Get("Authorization") != "" ||
		r.Header.Get("Proxy-Authorization") != "" || r.URL.Query().Has("token")
}

func clientKey(r *http.Request) string {
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		return r.RemoteAddr
	}
	return host
}

type handshakeBody struct {
	V int `json:"v"`
}

type launchBody struct {
	V          int    `json:"v"`
	LaunchID   string `json:"launch_id"`
	LaunchCode string `json:"launch_code"`
	ServerBase string `json:"server_base"`

	// Fields returned by the API's desktop creation route are accepted but
	// ignored. A server cannot select the executable, arguments, exchange path
	// or stream path through any of them. Unknown fields are rejected.
	ID                  string          `json:"id,omitempty"`
	CodeChallenge       string          `json:"code_challenge,omitempty"`
	CodeChallengeMethod string          `json:"code_challenge_method,omitempty"`
	ExpiresIn           int             `json:"expires_in,omitempty"`
	Format              string          `json:"format,omitempty"`
	ExchangePath        string          `json:"exchange_path,omitempty"`
	Limits              json.RawMessage `json:"limits,omitempty"`
}

type handshakeReply struct {
	V                   int    `json:"v"`
	LaunchID            string `json:"launch_id"`
	CodeChallenge       string `json:"code_challenge"`
	CodeChallengeMethod string `json:"code_challenge_method"`
	WiresharkInstalled  bool   `json:"wireshark_installed"`
}

type errorReply struct {
	V     int `json:"v"`
	Error struct {
		Code    string `json:"code"`
		Message string `json:"message"`
	} `json:"error"`
}

func (s *Server) handshake(w http.ResponseWriter, r *http.Request, requestOrigin, clientKey string) {
	var body handshakeBody
	if status, err := s.decode(w, r, &body); err != nil {
		s.reject(w, r, requestOrigin, status, err, clientKey)
		return
	}
	if body.V != ProtocolVersion {
		s.reject(w, r, requestOrigin, http.StatusBadRequest,
			apierr.New(apierr.CodeUnsupportedVersion, "unsupported protocol version"), clientKey)
		return
	}
	installed := s.cfg.Discovery.Find(r.Context())
	if !installed.Compatible {
		s.reject(w, r, requestOrigin, http.StatusConflict,
			apierr.New(apierr.CodeWiresharkMissing, "compatible wireshark is not installed"), clientKey)
		return
	}
	verifier, err := s.cfg.NewVerifier()
	if err != nil || !token.Valid(verifier) {
		s.reject(w, r, requestOrigin, http.StatusInternalServerError,
			apierr.New(apierr.CodeInvalidLaunch, "handshake could not be created"), clientKey)
		return
	}
	launchID, err := token.New()
	if err != nil {
		s.reject(w, r, requestOrigin, http.StatusInternalServerError,
			apierr.New(apierr.CodeInvalidLaunch, "handshake could not be created"), clientKey)
		return
	}
	challenge := token.Challenge(verifier)
	s.pending.create(launchID, verifier, challenge)

	s.writeJSON(w, http.StatusOK, handshakeReply{
		V: ProtocolVersion, LaunchID: launchID, CodeChallenge: challenge,
		CodeChallengeMethod: "S256", WiresharkInstalled: true,
	})
}

func (s *Server) launch(w http.ResponseWriter, r *http.Request, requestOrigin, clientKey string) {
	var body launchBody
	if status, err := s.decode(w, r, &body); err != nil {
		s.reject(w, r, requestOrigin, status, err, clientKey)
		return
	}
	if body.V != ProtocolVersion {
		s.reject(w, r, requestOrigin, http.StatusBadRequest,
			apierr.New(apierr.CodeUnsupportedVersion, "unsupported protocol version"), clientKey)
		return
	}
	if !token.Valid(body.LaunchID) || !token.Valid(body.LaunchCode) {
		s.reject(w, r, requestOrigin, http.StatusBadRequest,
			apierr.New(apierr.CodeInvalidLaunch, "launch proof is invalid"), clientKey)
		return
	}
	if !token.Valid(body.CodeChallenge) {
		s.reject(w, r, requestOrigin, http.StatusBadRequest,
			apierr.New(apierr.CodeInvalidLaunch, "launch challenge is missing or invalid"), clientKey)
		return
	}
	if !s.serverAllowed(body.ServerBase) {
		s.reject(w, r, requestOrigin, http.StatusForbidden,
			apierr.New(apierr.CodeOriginNotEnrolled, "server is not enrolled"), clientKey)
		return
	}
	if body.CodeChallengeMethod != "" && body.CodeChallengeMethod != "S256" {
		s.reject(w, r, requestOrigin, http.StatusBadRequest,
			apierr.New(apierr.CodeInvalidLaunch, "challenge method is invalid"), clientKey)
		return
	}
	pendingProof, ok := s.pending.take(body.LaunchID, body.CodeChallenge)
	if !ok {
		s.reject(w, r, requestOrigin, http.StatusBadRequest,
			apierr.New(apierr.CodeInvalidLaunch, "launch is unknown or expired"), clientKey)
		return
	}
	_, err := s.cfg.Launcher.Launch(s.cfg.Lifecycle, launcher.Proof{
		LaunchID:   body.LaunchID,
		LaunchCode: body.LaunchCode,
		ServerBase: body.ServerBase,
		Verifier:   pendingProof.verifier,
		Challenge:  pendingProof.challenge,
	})
	if err != nil {
		s.reject(w, r, requestOrigin, statusFor(apierr.CodeOf(err)), err, clientKey)
		return
	}
	s.writeJSON(w, http.StatusOK, struct {
		V      int    `json:"v"`
		Status string `json:"status"`
	}{V: ProtocolVersion, Status: "launched"})
}

func (s *Server) serverAllowed(serverBase string) bool {
	serverOrigin, err := origin.BaseOrigin(serverBase)
	if err != nil || !s.cfg.Origins.Contains(serverOrigin) {
		return false
	}
	return strings.HasPrefix(serverOrigin, "https://") || origin.AllowsPlainHTTP(serverOrigin)
}

// decode enforces the content type, exact body bound and strict JSON shape.
func (s *Server) decode(w http.ResponseWriter, r *http.Request, target any) (int, error) {
	mediaType, _, err := mime.ParseMediaType(r.Header.Get("Content-Type"))
	if err != nil || mediaType != "application/json" {
		return http.StatusUnsupportedMediaType, apierr.New(apierr.CodeInvalidLaunch, "content type must be application/json")
	}
	if r.ContentLength > s.cfg.MaxBodyBytes {
		return http.StatusRequestEntityTooLarge, apierr.New(apierr.CodeInvalidLaunch, "request body is too large")
	}
	reader := http.MaxBytesReader(w, r.Body, s.cfg.MaxBodyBytes)
	decoder := json.NewDecoder(reader)
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(target); err != nil {
		var tooLarge *http.MaxBytesError
		if errors.As(err, &tooLarge) {
			return http.StatusRequestEntityTooLarge, apierr.New(apierr.CodeInvalidLaunch, "request body is too large")
		}
		return http.StatusBadRequest, apierr.New(apierr.CodeInvalidLaunch, "request body is invalid")
	}
	if err := decoder.Decode(&struct{}{}); err != io.EOF {
		return http.StatusBadRequest, apierr.New(apierr.CodeInvalidLaunch, "request body is invalid")
	}
	return 0, nil
}

func (s *Server) writeJSON(w http.ResponseWriter, status int, value any) {
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(value)
}

func (s *Server) reject(w http.ResponseWriter, r *http.Request, requestOrigin string, status int, err error, clientKey string) {
	code := apierr.CodeOf(err)
	message := "request rejected"
	var public *apierr.Error
	if errors.As(err, &public) {
		message = public.Message
	}
	body := errorReply{V: ProtocolVersion}
	body.Error.Code = string(code)
	body.Error.Message = message
	if requestOrigin != "" && status != http.StatusForbidden {
		s.setBaseHeaders(w, requestOrigin)
	} else if w.Header().Get("Content-Type") == "" {
		s.setBaseHeaders(w, "")
	}
	w.Header().Set("Content-Type", "application/json")
	s.limiter.Fail(clientKey)
	s.logger.Info("helper request rejected", "code", string(code), "path", r.URL.Path)
	s.writeJSON(w, status, body)
}

func statusFor(code apierr.Code) int {
	switch code {
	case apierr.CodeOriginNotEnrolled:
		return http.StatusForbidden
	case apierr.CodeWiresharkMissing:
		return http.StatusConflict
	case apierr.CodeUnsupportedVersion:
		return http.StatusBadRequest
	case apierr.CodeBusy:
		return http.StatusTooManyRequests
	case apierr.CodeExchangeFailed, apierr.CodeRelayFailed:
		return http.StatusBadGateway
	default:
		return http.StatusBadRequest
	}
}
