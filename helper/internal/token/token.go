// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package token creates and validates the helper's short-lived, high-entropy
// values. Every value is 256 bits encoded as 43 base64url characters. Verifier
// values stay in helper memory for the lifetime of one pending handshake and
// are never serialised, persisted or logged.
package token

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"errors"
)

const (
	// Bytes is the entropy of a generated value.
	Bytes = 32
	// EncodedLength is the length of its base64url representation.
	EncodedLength = 43
)

var errEntropy = errors.New("capture helper random source unavailable")

// New returns a fresh 256-bit base64url value.
func New() (string, error) {
	raw := make([]byte, Bytes)
	if _, err := rand.Read(raw); err != nil {
		return "", errEntropy
	}
	return base64.RawURLEncoding.EncodeToString(raw), nil
}

// Valid checks the exact shape of a helper-generated value before any map
// lookup or hash computation. It rejects verbose base64, wrong lengths and
// non-unreserved characters.
func Valid(value string) bool {
	if len(value) != EncodedLength {
		return false
	}
	raw, err := base64.RawURLEncoding.DecodeString(value)
	return err == nil && len(raw) == Bytes
}

// Challenge returns the RFC 7636 S256 challenge of a verifier.
func Challenge(verifier string) string {
	sum := sha256.Sum256([]byte(verifier))
	return base64.RawURLEncoding.EncodeToString(sum[:])
}
