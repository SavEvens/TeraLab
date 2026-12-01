// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package token

import (
	"crypto/sha256"
	"encoding/base64"
	"strings"
	"testing"
)

func TestNewIsHighEntropyAndWellShaped(t *testing.T) {
	t.Parallel()
	seen := map[string]bool{}
	for range 64 {
		value, err := New()
		if err != nil {
			t.Fatal(err)
		}
		if !Valid(value) || len(value) != EncodedLength {
			t.Fatalf("invalid generated value %q", value)
		}
		if strings.ContainsAny(value, "+/=") {
			t.Fatalf("value is not unpadded base64url: %q", value)
		}
		if seen[value] {
			t.Fatal("duplicate random value")
		}
		seen[value] = true
	}
}

func TestValidRejectsMalformedValues(t *testing.T) {
	t.Parallel()
	for _, value := range []string{
		"", "short", strings.Repeat("A", 44), strings.Repeat("*", 43),
		strings.Repeat("A", 42) + "=",
	} {
		if Valid(value) {
			t.Errorf("Valid(%q) unexpectedly true", value)
		}
	}
}

func TestChallengeIsS256(t *testing.T) {
	t.Parallel()
	verifier, err := New()
	if err != nil {
		t.Fatal(err)
	}
	sum := sha256.Sum256([]byte(verifier))
	want := base64.RawURLEncoding.EncodeToString(sum[:])
	if got := Challenge(verifier); got != want {
		t.Fatalf("challenge = %q, want %q", got, want)
	}
	if !Valid(want) {
		t.Fatal("challenge is not a valid encoded value")
	}
}
