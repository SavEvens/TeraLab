// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package apierr defines the small, stable error vocabulary shared by the
// helper's loopback API and its background launch pipeline. Messages are
// fixed strings: no launch code, PKCE verifier, capability, server error body
// or local path may ever be embedded in an error or a log record.
package apierr

import "errors"

// Code is one of the documented local-helper error codes. Both the handshake
// and launch endpoints use the same vocabulary.
type Code string

const (
	// CodeOriginNotEnrolled covers missing, unknown, wildcard and credentialed
	// browser requests, as well as a server base that is not enrolled.
	CodeOriginNotEnrolled Code = "origin_not_enrolled"
	// CodeWiresharkMissing covers absent or incompatible local Wireshark.
	CodeWiresharkMissing Code = "wireshark_missing"
	// CodeUnsupportedVersion covers a protocol version other than 1.
	CodeUnsupportedVersion Code = "unsupported_version"
	// CodeBusy covers local rate limiting and capacity conflicts.
	CodeBusy Code = "busy"
	// CodeInvalidLaunch covers malformed bodies, expired or reused launch ids,
	// and proof mismatches detected before the server exchange.
	CodeInvalidLaunch Code = "invalid_launch"
	// CodeExchangeFailed covers every failure of the server-side code exchange.
	CodeExchangeFailed Code = "exchange_failed"
	// CodeRelayFailed covers listener, Wireshark start, accept and socket relay
	// failures.
	CodeRelayFailed Code = "relay_failed"
)

// Error carries a public code, a fixed public message and an optional cause.
// The cause is deliberately excluded from Error() so that logging an Error
// cannot leak a value supplied by a remote server or a browser.
type Error struct {
	Code    Code
	Message string
	cause   error
}

// New creates a public error without a cause.
func New(code Code, message string) *Error {
	return &Error{Code: code, Message: message}
}

// Wrap creates a public error with an internal cause that is never rendered.
func Wrap(code Code, message string, cause error) *Error {
	return &Error{Code: code, Message: message, cause: cause}
}

// Error implements error. It returns only the stable public code.
func (e *Error) Error() string {
	return string(e.Code)
}

// Unwrap exposes the cause to errors.Is/errors.As inside the helper only.
func (e *Error) Unwrap() error {
	return e.cause
}

// Is reports whether err carries the given public code.
func Is(err error, code Code) bool {
	var apiErr *Error
	return errors.As(err, &apiErr) && apiErr.Code == code
}

// CodeOf returns the public code for err, or invalid_launch for an unclassified
// internal error. Callers must not render the original error text.
func CodeOf(err error) Code {
	var apiErr *Error
	if errors.As(err, &apiErr) {
		return apiErr.Code
	}
	return CodeInvalidLaunch
}
