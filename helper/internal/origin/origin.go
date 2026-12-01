// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package origin implements exact, explicit origin enrolment for the helper.
// Entries are serialised origins of the form scheme://host[:port]; wildcards,
// subdomains, paths and user information are never accepted. The same parser
// validates the server_base supplied to a launch request, so a page enrolled
// for one TeraLab server cannot redirect the helper to another one.
package origin

import (
	"fmt"
	"net"
	"net/url"
	"strings"
)

// Set is an immutable set of canonical, enrolled origins.
type Set map[string]struct{}

// Parse canonicalises one serialised origin. It deliberately accepts only an
// absolute http(s) URL with an authority and no path, query, fragment or user
// information. A trailing slash is tolerated because configuration files
// commonly include it, but is not part of the canonical value.
func Parse(raw string) (string, error) {
	if raw == "" || strings.ContainsAny(raw, "*?#,@") {
		return "", fmt.Errorf("invalid enrolled origin")
	}
	value := strings.TrimSuffix(strings.TrimSpace(raw), "/")
	parsed, err := url.Parse(value)
	if err != nil || parsed.Opaque != "" || parsed.User != nil {
		return "", fmt.Errorf("invalid enrolled origin")
	}
	scheme := strings.ToLower(parsed.Scheme)
	if scheme != "http" && scheme != "https" {
		return "", fmt.Errorf("invalid enrolled origin")
	}
	if parsed.Path != "" || parsed.RawQuery != "" || parsed.Fragment != "" {
		return "", fmt.Errorf("invalid enrolled origin")
	}
	host := strings.ToLower(parsed.Host)
	if host == "" || strings.ContainsAny(host, "*") {
		return "", fmt.Errorf("invalid enrolled origin")
	}
	if _, _, err := net.SplitHostPort(host); err != nil {
		// A bare host (no port) is valid; a malformed host:port is not.
		if !strings.Contains(host, ":") {
			return scheme + "://" + host, nil
		}
		return "", fmt.Errorf("invalid enrolled origin")
	}
	return scheme + "://" + host, nil
}

// NewSet builds an immutable set from configured origins. At least one exact
// origin is required; the helper has no default enrolment.
func NewSet(values []string) (Set, error) {
	if len(values) == 0 {
		return nil, fmt.Errorf("at least one enrolled origin is required")
	}
	set := make(Set, len(values))
	for _, value := range values {
		canonical, err := Parse(value)
		if err != nil {
			return nil, err
		}
		set[canonical] = struct{}{}
	}
	return set, nil
}

// Contains reports exact membership. It does not normalise or substring-match:
// null, *, subdomains and port variations are all rejected.
func (s Set) Contains(value string) bool {
	if value == "" || strings.ContainsAny(value, "*?#,@") {
		return false
	}
	canonical, err := Parse(value)
	if err != nil {
		return false
	}
	_, ok := s[canonical]
	return ok
}

// BaseOrigin extracts the serialised origin of a configured TeraLab base URL.
// A path prefix is allowed in the base URL but is not part of its origin.
func BaseOrigin(base string) (string, error) {
	if base == "" || strings.ContainsAny(base, "*?#,@") {
		return "", fmt.Errorf("invalid server base")
	}
	parsed, err := url.Parse(strings.TrimSpace(base))
	if err != nil || parsed.Opaque != "" || parsed.User != nil || parsed.Host == "" {
		return "", fmt.Errorf("invalid server base")
	}
	scheme := strings.ToLower(parsed.Scheme)
	if scheme != "http" && scheme != "https" {
		return "", fmt.Errorf("invalid server base")
	}
	return Parse(scheme + "://" + strings.ToLower(parsed.Host))
}

// IsLoopbackHost reports whether host is a loopback literal. Plain HTTP is
// permitted only for such a server, and only for local development.
func IsLoopbackHost(host string) bool {
	host = strings.TrimSpace(strings.ToLower(host))
	host = strings.Trim(host, "[]")
	if host == "localhost" {
		return true
	}
	ip := net.ParseIP(host)
	return ip != nil && ip.IsLoopback()
}

// AllowsPlainHTTP reports whether a server base may use plain HTTP. Remote
// production servers always require HTTPS; only an explicitly loopback base
// is exempted for development.
func AllowsPlainHTTP(base string) bool {
	parsed, err := url.Parse(base)
	if err != nil {
		return false
	}
	return IsLoopbackHost(parsed.Hostname())
}
