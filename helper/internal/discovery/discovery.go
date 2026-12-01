// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package discovery finds a compatible, user-installed desktop Wireshark.
// It never bundles Wireshark, never accepts a browser- or server-supplied
// executable, and never exposes a discovered path to the browser.
package discovery

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"regexp"
	"runtime"
	"strconv"
	"strings"
)

const (
	// MinMajor is the oldest Wireshark major release with the TCP@ capture
	// interface used by the helper relay.
	MinMajor = 3
	// BinaryName is the PATH lookup name (PATHEXT applies on Windows).
	BinaryName = "wireshark"
)

var versionPattern = regexp.MustCompile(`(?i)\bwireshark[ \t]+([0-9]+)\.([0-9]+)(?:\.([0-9]+))?`)

// Config holds the injectable environment used by tests. Nil fields use the
// real operating system facilities.
type Config struct {
	Override string
	GOOS     string
	LookPath func(string) (string, error)
	Stat     func(string) (os.FileInfo, error)
	Version  func(context.Context, string) (string, error)
	Paths    func(string) []string
}

// Discovery resolves one compatible local executable.
type Discovery struct {
	cfg Config
}

// New fills in the real OS operations for any nil injectable field.
func New(cfg Config) *Discovery {
	if cfg.GOOS == "" {
		cfg.GOOS = runtime.GOOS
	}
	if cfg.LookPath == nil {
		cfg.LookPath = exec.LookPath
	}
	if cfg.Stat == nil {
		cfg.Stat = os.Stat
	}
	if cfg.Version == nil {
		cfg.Version = runVersion
	}
	if cfg.Paths == nil {
		cfg.Paths = StandardPaths
	}
	return &Discovery{cfg: cfg}
}

// Result reports only compatibility and a version string to callers. Path is
// used solely to build the local exec.Cmd and is never serialised.
type Result struct {
	Path       string
	Version    string
	Compatible bool
}

// StandardPaths returns the per-OS installation locations checked before PATH.
func StandardPaths(goos string) []string {
	switch goos {
	case "windows":
		return []string{
			`C:\Program Files\Wireshark\wireshark.exe`,
			`C:\Program Files (x86)\Wireshark\wireshark.exe`,
		}
	case "darwin":
		return []string{`/Applications/Wireshark.app/Contents/MacOS/Wireshark`}
	case "linux":
		return []string{
			"/usr/bin/wireshark",
			"/usr/local/bin/wireshark",
			"/opt/wireshark/bin/wireshark",
		}
	default:
		return nil
	}
}

// Find checks the explicit user override first, then standard locations, then
// PATH. It accepts the first executable reporting a compatible version.
func (d *Discovery) Find(ctx context.Context) Result {
	candidates := make([]string, 0, 6)
	if d.cfg.Override != "" {
		candidates = append(candidates, d.cfg.Override)
	} else {
		candidates = append(candidates, d.cfg.Paths(d.cfg.GOOS)...)
		if found, err := d.cfg.LookPath(BinaryName); err == nil && found != "" {
			candidates = append(candidates, found)
		}
	}
	for _, candidate := range candidates {
		info, err := d.cfg.Stat(candidate)
		if err != nil || info == nil || info.IsDir() {
			continue
		}
		output, err := d.cfg.Version(ctx, candidate)
		if err != nil {
			continue
		}
		version, compatible := ParseVersion(output)
		if !compatible {
			continue
		}
		return Result{Path: candidate, Version: version, Compatible: true}
	}
	return Result{}
}

// ParseVersion accepts a Wireshark --version banner and enforces the minimum
// compatible major version. TShark and unrelated programs are rejected.
func ParseVersion(output string) (string, bool) {
	match := versionPattern.FindStringSubmatch(output)
	if match == nil {
		return "", false
	}
	major, err := strconv.Atoi(match[1])
	if err != nil || major < MinMajor {
		return "", false
	}
	minor := match[2]
	patch := match[3]
	if patch == "" {
		patch = "0"
	}
	return majorString(major) + "." + minor + "." + patch, true
}

func majorString(major int) string {
	return strconv.Itoa(major)
}

func runVersion(ctx context.Context, path string) (string, error) {
	cmd := exec.CommandContext(ctx, path, "--version")
	output, err := cmd.Output()
	if err != nil {
		return "", fmt.Errorf("check wireshark version: %w", err)
	}
	return string(output), nil
}

// Arguments is the complete, fixed argv for a Wireshark capture relay. The
// browser and server contribute no path or argument except the ephemeral port.
func Arguments(port int) []string {
	return []string{"-k", "-i", "TCP@127.0.0.1:" + strconv.Itoa(port)}
}

// Command builds the direct (non-shell) process. SysProcAttr is left nil: no
// elevation, no platform-specific privileged launch, no run-as wrapper.
func Command(path string, port int) (*exec.Cmd, error) {
	if path == "" {
		return nil, fmt.Errorf("no compatible wireshark executable")
	}
	args := Arguments(port)
	return exec.Command(path, args...), nil
}

// DescribeVersion is a safe, path-free description for diagnostics. It is not
// sent to the browser.
func DescribeVersion(result Result) string {
	if !result.Compatible {
		return "wireshark unavailable"
	}
	return "wireshark " + strings.TrimSpace(result.Version)
}
