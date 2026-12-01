// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package config

import (
	"os"
	"path/filepath"
	"testing"
)

func TestDefaults(t *testing.T) {
	t.Parallel()
	settings := Default()
	if settings.BindHost != "127.0.0.1" || settings.Port != 17654 {
		t.Fatalf("unexpected defaults: %+v", settings)
	}
	if len(settings.Origins) != 0 {
		t.Fatal("helper must not ship default enrolment")
	}
	settings.Origins = []string{"https://lab.example.com"}
	runtime, err := Resolve(settings)
	if err != nil {
		t.Fatal(err)
	}
	if runtime.BindAddress != "127.0.0.1:17654" {
		t.Fatalf("bind address = %q", runtime.BindAddress)
	}
	if runtime.HandshakeTTL.Seconds() != 30 || runtime.RateFailures != 8 || runtime.MaxBodyBytes != 4096 {
		t.Fatalf("unexpected runtime defaults: %+v", runtime)
	}
}

func TestResolveRejectsNonLoopbackBind(t *testing.T) {
	t.Parallel()
	for _, bind := range []struct {
		host string
		port int
	}{
		{"0.0.0.0", 17654}, {"192.168.1.10", 17654}, {"localhost", 17654},
		{"::1", 17654}, {"127.0.0.1", 17655}, {"127.0.0.2", 17654},
	} {
		settings := Default()
		settings.BindHost = bind.host
		settings.Port = bind.port
		settings.Origins = []string{"https://lab.example.com"}
		if _, err := Resolve(settings); err == nil {
			t.Errorf("accepted bind %v", bind)
		}
	}
}

func TestResolveRequiresExactOrigins(t *testing.T) {
	t.Parallel()
	for _, origins := range [][]string{
		nil, {""}, {"https://*.example.com"}, {"https://lab.example.com/path"},
	} {
		settings := Default()
		settings.Origins = origins
		if _, err := Resolve(settings); err == nil {
			t.Errorf("accepted origins %v", origins)
		}
	}
}

func TestResolveRejectsHostileWiresharkOverride(t *testing.T) {
	t.Parallel()
	settings := Default()
	settings.Origins = []string{"https://lab.example.com"}
	settings.WiresharkPath = "/usr/bin/wireshark\n--evil"
	if _, err := Resolve(settings); err == nil {
		t.Fatal("control character in executable path must be rejected")
	}
}

func TestLoadStrictSettingsFile(t *testing.T) {
	t.Parallel()
	directory := t.TempDir()
	valid := filepath.Join(directory, "settings.json")
	content := `{"origins":["https://lab.example.com"],"wireshark_path":"/opt/wireshark/bin/wireshark"}`
	if err := os.WriteFile(valid, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	runtime, err := Load(valid)
	if err != nil {
		t.Fatal(err)
	}
	if !runtime.Origins.Contains("https://lab.example.com") || runtime.WiresharkPath == "" {
		t.Fatalf("unexpected runtime: %+v", runtime)
	}
	unknown := filepath.Join(directory, "unknown.json")
	if err := os.WriteFile(unknown, []byte(`{"origins":["https://lab.example.com"],"args":["--evil"]}`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := Load(unknown); err == nil {
		t.Fatal("unknown settings field must be rejected")
	}
	if _, err := Load(""); err == nil {
		t.Fatal("missing settings path must be rejected")
	}
}
