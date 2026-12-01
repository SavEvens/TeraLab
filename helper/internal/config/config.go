// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package config loads the helper's local, per-user settings. The helper has
// no default origin enrolment and no network telemetry: an explicit JSON
// settings file is required before the loopback API starts.
package config

import (
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/origin"
)

const (
	// LoopbackHost is the only bind address the helper may use.
	LoopbackHost = "127.0.0.1"
	// HelperPort is the fixed port the browser client contacts.
	HelperPort = 17654

	maxBodyBytes       = 4096
	handshakeTTL       = 30 * time.Second
	requestTimeout     = 10 * time.Second
	acceptTimeout      = 8 * time.Second
	rateWindow         = 60 * time.Second
	maxRateFailures    = 8
	maxSettingsFileLen = 64 * 1024
)

// Settings is the on-disk configuration. It holds no credentials and no
// server-provided values: only enrolled browser origins and an optional,
// user-chosen Wireshark executable.
type Settings struct {
	Origins       []string `json:"origins"`
	WiresharkPath string   `json:"wireshark_path,omitempty"`
	BindHost      string   `json:"bind_host,omitempty"`
	Port          int      `json:"port,omitempty"`

	HandshakeTTLSeconds int `json:"handshake_ttl_seconds,omitempty"`
	RequestTimeoutSecs  int `json:"request_timeout_seconds,omitempty"`
	AcceptTimeoutSecs   int `json:"accept_timeout_seconds,omitempty"`
	MaxBodyBytes        int `json:"max_body_bytes,omitempty"`
	RateLimitFailures   int `json:"rate_limit_failures,omitempty"`
}

// Runtime is the validated, resolved form of Settings.
type Runtime struct {
	Origins        origin.Set
	WiresharkPath  string
	BindAddress    string
	HandshakeTTL   time.Duration
	RequestTimeout time.Duration
	AcceptTimeout  time.Duration
	MaxBodyBytes   int64
	RateWindow     time.Duration
	RateFailures   int
}

// Default returns safe development defaults. Origins are intentionally empty.
func Default() Settings {
	return Settings{
		BindHost:            LoopbackHost,
		Port:                HelperPort,
		HandshakeTTLSeconds: int(handshakeTTL / time.Second),
		RequestTimeoutSecs:  int(requestTimeout / time.Second),
		AcceptTimeoutSecs:   int(acceptTimeout / time.Second),
		MaxBodyBytes:        maxBodyBytes,
		RateLimitFailures:   maxRateFailures,
	}
}

// Load reads a strict JSON settings file. An empty path is an error: silently
// starting with no enrolment would make the helper unusable or insecure.
func Load(path string) (Runtime, error) {
	if path == "" {
		return Runtime{}, fmt.Errorf("helper settings file is required")
	}
	file, err := os.Open(path)
	if err != nil {
		return Runtime{}, fmt.Errorf("open helper settings: %w", err)
	}
	defer file.Close()

	settings := Default()
	decoder := json.NewDecoder(file)
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&settings); err != nil {
		return Runtime{}, fmt.Errorf("decode helper settings: %w", err)
	}
	if info, err := file.Stat(); err == nil && info.Size() > maxSettingsFileLen {
		return Runtime{}, fmt.Errorf("helper settings file is too large")
	}
	return Resolve(settings)
}

// Resolve validates settings and fills defaults. It refuses any non-loopback
// bind and any port other than the fixed helper port.
func Resolve(settings Settings) (Runtime, error) {
	if settings.BindHost == "" {
		settings.BindHost = LoopbackHost
	}
	if settings.Port == 0 {
		settings.Port = HelperPort
	}
	if settings.BindHost != LoopbackHost || settings.Port != HelperPort {
		return Runtime{}, fmt.Errorf("capture helper may only bind 127.0.0.1:17654")
	}
	origins, err := origin.NewSet(settings.Origins)
	if err != nil {
		return Runtime{}, err
	}
	if settings.HandshakeTTLSeconds == 0 {
		settings.HandshakeTTLSeconds = int(handshakeTTL / time.Second)
	}
	if settings.RequestTimeoutSecs == 0 {
		settings.RequestTimeoutSecs = int(requestTimeout / time.Second)
	}
	if settings.AcceptTimeoutSecs == 0 {
		settings.AcceptTimeoutSecs = int(acceptTimeout / time.Second)
	}
	if settings.MaxBodyBytes == 0 {
		settings.MaxBodyBytes = maxBodyBytes
	}
	if settings.RateLimitFailures == 0 {
		settings.RateLimitFailures = maxRateFailures
	}
	if settings.HandshakeTTLSeconds < 1 || settings.HandshakeTTLSeconds > 120 ||
		settings.RequestTimeoutSecs < 1 || settings.RequestTimeoutSecs > 60 ||
		settings.AcceptTimeoutSecs < 1 || settings.AcceptTimeoutSecs > 60 ||
		settings.MaxBodyBytes < 128 || settings.MaxBodyBytes > 16384 ||
		settings.RateLimitFailures < 1 || settings.RateLimitFailures > 1000 {
		return Runtime{}, fmt.Errorf("helper settings are outside their accepted bounds")
	}
	if strings.ContainsAny(settings.WiresharkPath, "\x00\r\n") {
		return Runtime{}, fmt.Errorf("invalid wireshark_path setting")
	}
	return Runtime{
		Origins:        origins,
		WiresharkPath:  settings.WiresharkPath,
		BindAddress:    fmt.Sprintf("%s:%d", LoopbackHost, HelperPort),
		HandshakeTTL:   time.Duration(settings.HandshakeTTLSeconds) * time.Second,
		RequestTimeout: time.Duration(settings.RequestTimeoutSecs) * time.Second,
		AcceptTimeout:  time.Duration(settings.AcceptTimeoutSecs) * time.Second,
		MaxBodyBytes:   int64(settings.MaxBodyBytes),
		RateWindow:     rateWindow,
		RateFailures:   settings.RateLimitFailures,
	}, nil
}
