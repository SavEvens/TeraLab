// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package capture brokers short-lived live packet captures. It owns no engine
// state and never writes capture files: dumpcap bytes flow through bounded
// pipes into the authorized stream, and an optional unprivileged TShark
// produces normalized analyzer events from the same stream.
package capture

import (
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/base64"
	"encoding/hex"
	"errors"
	"fmt"
	"strings"
	"sync"
	"time"
)

const (
	// DefaultTTL is the independent issuance lifetime of a raw capability and
	// of a desktop launch code. Both are single-use.
	DefaultTTL = 60 * time.Second
	// capabilityBytes/launchCodeBytes are 256 bits; captureIDBytes is 128 bits
	// rendered as 32 lowercase hex characters.
	capabilityBytes = 32
	captureIDBytes  = 16
	// MaxPendingEntries bounds the whole pending store, including desktop
	// launches which reserve capacity without starting a process.
	MaxPendingEntries = 64
	maxPendingPerNode = 4
	// maxLaunchFailures invalidates a desktop launch after repeated bad proofs.
	maxLaunchFailures = 3
	// SubprotocolPrefix namespaces the WebSocket capability. The capability is
	// carried in Sec-WebSocket-Protocol, never in a URL query.
	SubprotocolPrefix = "teralab.capture."
	// StreamHeader is the single raw-stream capability header.
	StreamHeader = "X-TeraLab-Capture-Token"
	// StreamPath and WSPath are the loopback gateway paths.
	StreamPath = "/capture/stream"
	WSPath     = "/capture"
	// ExchangePath is the narrow internal RPC used by the desktop helper flow.
	ExchangePath = "/v1/capture.exchange"
)

var (
	ErrInvalidCapability = errors.New("invalid or expired capture capability")
	ErrInvalidLaunch     = errors.New("invalid or expired desktop launch")
	ErrInvalidProof      = errors.New("desktop proof is invalid")
	ErrCapacity          = errors.New("capture capacity is full")
	ErrUserCapacity      = errors.New("too many captures for this user")
	ErrInterfaceCapacity = errors.New("a capture is already active on this interface")
	ErrProgramsMissing   = errors.New("capture programs are unavailable")
)

// Mode selects the stream shape. Raw streams start only dumpcap; analyzer
// streams also start an isolated TShark and carry mixed binary/text frames.
type Mode string

const (
	ModeRaw      Mode = "raw"
	ModeAnalyzer Mode = "analyzer"
)

// Options are the effective capture limits after defaults and validation.
type Options struct {
	CaptureFilter string `json:"capture_filter,omitempty"`
	Snaplen       int    `json:"snaplen,omitempty"`
	MaxPackets    int    `json:"max_packets,omitempty"`
	MaxBytes      int    `json:"max_bytes,omitempty"`
	MaxSeconds    int    `json:"max_seconds,omitempty"`
}

// Labels are display-only values supplied by the API for the ready event.
// They are bounded, rendered as text, and never used as identifiers.
type Labels struct {
	Lab       string `json:"lab,omitempty"`
	Node      string `json:"node,omitempty"`
	Interface string `json:"interface,omitempty"`
}

// Binding is everything a pending capability is bound to. The interface is a
// canonical zero-based index; no tap name, ifname or executable path is ever
// accepted from a caller.
type Binding struct {
	ID             string  `json:"id"`
	LabID          string  `json:"lab_id"`
	NodeID         string  `json:"node_id"`
	UserID         string  `json:"user_id"`
	InterfaceIndex int     `json:"interface_index"`
	Options        Options `json:"options"`
	Labels         Labels  `json:"labels"`
	Mode           Mode    `json:"mode"`
}

// Pending is one issued raw stream capability.
type Pending struct {
	Binding
	Capability string
	Issued     time.Time
	Expires    time.Time
}

// Launch is a two-stage desktop handshake. The verifier never enters the
// store: only its S256 challenge is retained.
type Launch struct {
	Binding
	LaunchID  string
	Code      string
	Challenge string
	Failures  int
	Issued    time.Time
	Expires   time.Time
}

// Store holds pending raw capabilities and desktop launches. Entries are
// random 256-bit values, are never logged or persisted, and disappear on a
// successful consume, expiry or revocation.
type Store struct {
	mu       sync.Mutex
	now      func() time.Time
	raw      map[string]Pending
	launches map[string]*Launch
	byID     map[string]string // capture id -> capability, for targeted revocation
}

// NewStore returns a store with the wall clock. Tests may install a deterministic
// clock with newStoreAt.
func NewStore() *Store {
	return newStoreAt(time.Now)
}

func newStoreAt(now func() time.Time) *Store {
	return &Store{
		now:      now,
		raw:      map[string]Pending{},
		launches: map[string]*Launch{},
		byID:     map[string]string{},
	}
}

func randomValue(size int) (string, error) {
	raw := make([]byte, size)
	if _, err := rand.Read(raw); err != nil {
		return "", fmt.Errorf("generate capture value: %w", err)
	}

	return base64.RawURLEncoding.EncodeToString(raw), nil
}

// validEncodedValue checks the exact shape of an issued 256-bit base64url
// value before any map lookup, so malformed input cannot become a log field.
func validEncodedValue(value string) bool {
	if len(value) != base64.RawURLEncoding.EncodedLen(capabilityBytes) {
		return false
	}
	raw, err := base64.RawURLEncoding.DecodeString(value)
	return err == nil && len(raw) == capabilityBytes
}

// validCaptureID checks the canonical 32-lowercase-hex capture id.
func validCaptureID(id string) bool {
	if len(id) != captureIDBytes*2 {
		return false
	}
	if _, err := hex.DecodeString(id); err != nil {
		return false
	}
	return strings.ToLower(id) == id
}

func newCaptureID() (string, error) {
	raw := make([]byte, captureIDBytes)
	if _, err := rand.Read(raw); err != nil {
		return "", fmt.Errorf("generate capture id: %w", err)
	}

	return hex.EncodeToString(raw), nil
}

// IssueRaw creates a single-use raw stream capability for binding. When id is
// already set (desktop exchange) the same capture id is reused.
func (s *Store) IssueRaw(binding Binding) (Pending, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	s.sweepLocked(now)
	if len(s.raw)+len(s.launches) >= MaxPendingEntries {
		return Pending{}, ErrCapacity
	}
	value, err := randomValue(capabilityBytes)
	if err != nil {
		return Pending{}, err
	}
	id := binding.ID
	if id == "" {
		id, err = newCaptureID()
		if err != nil {
			return Pending{}, err
		}
	}
	binding.ID = id
	entry := Pending{
		Binding:    binding,
		Capability: value,
		Issued:     now,
		Expires:    now.Add(DefaultTTL),
	}
	s.raw[value] = entry
	s.byID[id] = value

	return entry, nil
}

// ConsumeRaw redeems a raw capability exactly once. Expired and malformed
// values are indistinguishable to the caller.
func (s *Store) ConsumeRaw(value string) (Pending, bool) {
	if !validEncodedValue(value) {
		return Pending{}, false
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	s.sweepLocked(now)
	entry, ok := s.raw[value]
	if !ok || !now.Before(entry.Expires) {
		return Pending{}, false
	}
	delete(s.raw, value)
	delete(s.byID, entry.ID)

	return entry, true
}

// IssueLaunch reserves a desktop handshake. challenge must be the S256
// base64url challenge computed by the helper; the verifier is never supplied.
func (s *Store) IssueLaunch(binding Binding, launchID, challenge string) (string, error) {
	if !validLaunchID(launchID) || !validEncodedValue(challenge) {
		return "", ErrInvalidLaunch
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	s.sweepLocked(now)
	if _, exists := s.launches[launchID]; exists {
		return "", ErrInvalidLaunch
	}
	if len(s.raw)+len(s.launches) >= MaxPendingEntries {
		return "", ErrCapacity
	}
	code, err := randomValue(capabilityBytes)
	if err != nil {
		return "", err
	}
	id := binding.ID
	if id == "" {
		id, err = newCaptureID()
		if err != nil {
			return "", err
		}
	}
	binding.ID = id
	s.launches[launchID] = &Launch{
		Binding:   binding,
		LaunchID:  launchID,
		Code:      code,
		Challenge: challenge,
		Issued:    now,
		Expires:   now.Add(DefaultTTL),
	}

	return code, nil
}

// validLaunchID bounds the helper-supplied correlation id to a safe printable
// token. It is not a secret; the launch code and verifier are.
func validLaunchID(value string) bool {
	if len(value) < 8 || len(value) > 128 {
		return false
	}
	for _, character := range value {
		if character < 0x21 || character > 0x7e {
			return false
		}
	}
	return true
}

// validVerifier bounds a PKCE verifier to the RFC 7636 grammar (43-128
// unreserved characters). It is checked before hashing so hostile input can
// never reach a hash or a log record.
func validVerifier(value string) bool {
	if len(value) < 43 || len(value) > 128 {
		return false
	}
	for _, character := range value {
		if (character >= 'a' && character <= 'z') || (character >= 'A' && character <= 'Z') ||
			(character >= '0' && character <= '9') || strings.ContainsRune("-._~", character) {
			continue
		}
		return false
	}
	return true
}

// S256Challenge computes the PKCE challenge for a verifier.
func S256Challenge(verifier string) string {
	sum := sha256.Sum256([]byte(verifier))
	return base64.RawURLEncoding.EncodeToString(sum[:])
}

// Exchange validates a desktop launch and issues the one-shot raw capability.
// A failed proof increments a bounded counter; after maxLaunchFailures the
// launch is invalidated. A successful exchange consumes the launch.
func (s *Store) Exchange(launchID, code, verifier string) (Pending, error) {
	if !validLaunchID(launchID) || !validEncodedValue(code) || !validVerifier(verifier) {
		return Pending{}, ErrInvalidProof
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.now()
	s.sweepLocked(now)
	launch, ok := s.launches[launchID]
	if !ok || !now.Before(launch.Expires) {
		return Pending{}, ErrInvalidLaunch
	}
	if subtle.ConstantTimeCompare([]byte(code), []byte(launch.Code)) != 1 {
		return Pending{}, ErrInvalidLaunch
	}
	proof := S256Challenge(verifier)
	if subtle.ConstantTimeCompare([]byte(proof), []byte(launch.Challenge)) != 1 {
		launch.Failures++
		if launch.Failures >= maxLaunchFailures {
			delete(s.launches, launchID)
		}
		return Pending{}, ErrInvalidProof
	}
	delete(s.launches, launchID)
	if len(s.raw) >= MaxPendingEntries {
		return Pending{}, ErrCapacity
	}
	value, err := randomValue(capabilityBytes)
	if err != nil {
		return Pending{}, err
	}
	entry := Pending{
		Binding:    launch.Binding,
		Capability: value,
		Issued:     now,
		Expires:    now.Add(DefaultTTL),
	}
	s.raw[value] = entry
	s.byID[entry.ID] = value

	return entry, nil
}

// RevokeNode removes every pending capability and desktop launch bound to a
// node. It is called on stop/wipe, reconciliation and agent shutdown.
func (s *Store) RevokeNode(nodeID string) {
	if nodeID == "" {
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	for value, item := range s.raw {
		if item.NodeID == nodeID {
			delete(s.raw, value)
			delete(s.byID, item.ID)
		}
	}
	for id, launch := range s.launches {
		if launch.NodeID == nodeID {
			delete(s.launches, id)
		}
	}
}

// RevokeUser removes every pending item for an authenticated user.
func (s *Store) RevokeUser(userID string) {
	if userID == "" {
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	for value, item := range s.raw {
		if item.UserID == userID {
			delete(s.raw, value)
			delete(s.byID, item.ID)
		}
	}
	for id, launch := range s.launches {
		if launch.UserID == userID {
			delete(s.launches, id)
		}
	}
}

// RevokeCapture removes one pending raw capability by capture id.
func (s *Store) RevokeCapture(id string) {
	if id == "" {
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if value, ok := s.byID[id]; ok {
		delete(s.raw, value)
		delete(s.byID, id)
	}
	for launchID, launch := range s.launches {
		if launch.ID == id {
			delete(s.launches, launchID)
		}
	}
}

// Cleanup sweeps expired entries. The manager's gateway calls it on a timer.
func (s *Store) Cleanup() {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.sweepLocked(s.now())
}

func (s *Store) sweepLocked(now time.Time) {
	for value, item := range s.raw {
		if !now.Before(item.Expires) {
			delete(s.raw, value)
			delete(s.byID, item.ID)
		}
	}
	for id, launch := range s.launches {
		if !now.Before(launch.Expires) {
			delete(s.launches, id)
		}
	}
}

// counts returns the number of pending items globally, for one user and for
// one node/interface pair. Callers may hold the manager lock; this method takes
// the store lock itself because the sweep goroutine, redemption and revocation
// mutate the same maps concurrently. No store method calls back into the
// manager, so the manager -> store lock order cannot deadlock.
func (s *Store) counts(userID, nodeID string, index int) (global, user, iface int) {
	s.mu.Lock()
	defer s.mu.Unlock()
	for _, item := range s.raw {
		global++
		if item.UserID == userID {
			user++
		}
		if item.NodeID == nodeID && item.InterfaceIndex == index {
			iface++
		}
	}
	for _, launch := range s.launches {
		global++
		if launch.UserID == userID {
			user++
		}
		if launch.NodeID == nodeID && launch.InterfaceIndex == index {
			iface++
		}
	}
	return global, user, iface
}
