// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package origin

import (
	"testing"
)

func TestParseCanonicalizesOrigins(t *testing.T) {
	t.Parallel()
	cases := []struct{ in, want string }{
		{"https://Lab.Example.COM", "https://lab.example.com"},
		{"http://127.0.0.1:8080/", "http://127.0.0.1:8080"},
		{"https://lab.example.com:8443", "https://lab.example.com:8443"},
		{"https://[::1]:8443", "https://[::1]:8443"},
	}
	for _, tc := range cases {
		got, err := Parse(tc.in)
		if err != nil {
			t.Fatalf("Parse(%q): %v", tc.in, err)
		}
		if got != tc.want {
			t.Errorf("Parse(%q) = %q, want %q", tc.in, got, tc.want)
		}
	}
}

func TestParseRejectsWildcardsPathsAndCredentials(t *testing.T) {
	t.Parallel()
	bad := []string{
		"*", "https://*.example.com", "https://example.com/lab", "https://example.com/?a=b",
		"https://user@example.com", "ftp://example.com", "example.com", "", "null",
		"http://example.com:bad", "https://example.com#frag",
	}
	for _, value := range bad {
		if got, err := Parse(value); err == nil {
			t.Errorf("Parse(%q) unexpectedly accepted %q", value, got)
		}
	}
}

func TestSetIsExact(t *testing.T) {
	t.Parallel()
	set, err := NewSet([]string{"https://lab.example.com", "http://127.0.0.1:8080"})
	if err != nil {
		t.Fatal(err)
	}
	good := []string{"https://lab.example.com", "https://LAB.example.com", "http://127.0.0.1:8080/"}
	for _, value := range good {
		if !set.Contains(value) {
			t.Errorf("expected exact match for %q", value)
		}
	}
	bad := []string{
		"", "*", "null", "https://sub.lab.example.com", "https://lab.example.com:8443",
		"http://lab.example.com", "https://example.com", "https://lab.example.com/evil",
		"http://127.0.0.1:8081",
	}
	for _, value := range bad {
		if set.Contains(value) {
			t.Errorf("unexpected match for %q", value)
		}
	}
}

func TestNewSetRequiresExplicitOrigins(t *testing.T) {
	t.Parallel()
	if _, err := NewSet(nil); err == nil {
		t.Fatal("empty enrolment must be rejected")
	}
	if _, err := NewSet([]string{"https://*.example.com"}); err == nil {
		t.Fatal("wildcard enrolment must be rejected")
	}
}

func TestBaseOrigin(t *testing.T) {
	t.Parallel()
	got, err := BaseOrigin("https://lab.example.com:8443/teralab/ui")
	if err != nil || got != "https://lab.example.com:8443" {
		t.Fatalf("BaseOrigin = %q, %v", got, err)
	}
	for _, bad := range []string{"https://u@lab.example.com", "file:///tmp/x", "https://lab.example.com/?q=1", ""} {
		if _, err := BaseOrigin(bad); err == nil {
			t.Errorf("BaseOrigin(%q) unexpectedly accepted", bad)
		}
	}
}

func TestLoopbackRules(t *testing.T) {
	t.Parallel()
	for _, host := range []string{"127.0.0.1", "::1", "[::1]", "LOCALHOST"} {
		if !IsLoopbackHost(host) {
			t.Errorf("%q should be loopback", host)
		}
	}
	for _, host := range []string{"192.168.1.10", "0.0.0.0", "lab.example.com", ""} {
		if IsLoopbackHost(host) {
			t.Errorf("%q must not be loopback", host)
		}
	}
	if !AllowsPlainHTTP("http://127.0.0.1:8080/teralab") || AllowsPlainHTTP("http://192.168.1.10") {
		t.Fatal("plain HTTP must be limited to loopback servers")
	}
}
