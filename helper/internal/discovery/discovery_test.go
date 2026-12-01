// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package discovery

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"
)

func TestStandardPathsPerOS(t *testing.T) {
	t.Parallel()
	cases := map[string]string{
		"windows": `C:\Program Files\Wireshark\wireshark.exe`,
		"darwin":  "/Applications/Wireshark.app/Contents/MacOS/Wireshark",
		"linux":   "/usr/bin/wireshark",
	}
	for goos, want := range cases {
		paths := StandardPaths(goos)
		if len(paths) == 0 || paths[0] != want {
			t.Errorf("%s paths = %v, want first %q", goos, paths, want)
		}
	}
	if len(StandardPaths("plan9")) != 0 {
		t.Fatal("unknown OS should rely on PATH only")
	}
}

func TestFindPrefersUserOverride(t *testing.T) {
	t.Parallel()
	calls := []string{}
	finder := New(Config{
		GOOS:     "linux",
		Override: "/chosen/wireshark",
		LookPath: func(string) (string, error) { return "/path/wireshark", nil },
		Stat: func(name string) (os.FileInfo, error) {
			calls = append(calls, name)
			if name == "/chosen/wireshark" {
				return fakeInfo{}, nil
			}
			return nil, os.ErrNotExist
		},
		Version: func(_ context.Context, name string) (string, error) {
			calls = append(calls, "version:"+name)
			return "Wireshark 4.2.4 (v4.2.4-0)\n", nil
		},
	})
	result := finder.Find(context.Background())
	if !result.Compatible || result.Path != "/chosen/wireshark" || result.Version != "4.2.4" {
		t.Fatalf("unexpected result: %+v", result)
	}
	if len(calls) != 2 || calls[0] != "/chosen/wireshark" || calls[1] != "version:/chosen/wireshark" {
		t.Fatalf("override should bypass standard/PATH search, calls = %v", calls)
	}
}

func TestFindSearchesStandardThenPath(t *testing.T) {
	t.Parallel()
	var checked []string
	finder := New(Config{
		GOOS:     "linux",
		LookPath: func(string) (string, error) { return "/usr/local/bin/wireshark", nil },
		Stat: func(name string) (os.FileInfo, error) {
			checked = append(checked, name)
			if name == "/usr/local/bin/wireshark" {
				return fakeInfo{}, nil
			}
			return nil, os.ErrNotExist
		},
		Version: func(_ context.Context, _ string) (string, error) { return "Wireshark 3.6.2", nil },
	})
	result := finder.Find(context.Background())
	if !result.Compatible || result.Path != "/usr/local/bin/wireshark" {
		t.Fatalf("unexpected result: %+v", result)
	}
	if len(checked) == 0 || checked[len(checked)-1] != "/usr/local/bin/wireshark" {
		t.Fatalf("PATH candidate was not checked last: %v", checked)
	}
}

func TestFindMissingAndIncompatible(t *testing.T) {
	t.Parallel()
	finder := New(Config{
		GOOS:     "linux",
		LookPath: func(string) (string, error) { return "", errors.New("not found") },
		Stat:     func(string) (os.FileInfo, error) { return nil, os.ErrNotExist },
	})
	if finder.Find(context.Background()).Compatible {
		t.Fatal("missing wireshark must not be reported as installed")
	}
	finder = New(Config{
		GOOS:     "linux",
		Override: "/opt/fake",
		Stat:     func(string) (os.FileInfo, error) { return fakeInfo{}, nil },
		Version:  func(context.Context, string) (string, error) { return "TShark 4.0.0", nil },
	})
	if finder.Find(context.Background()).Compatible {
		t.Fatal("tshark is not desktop wireshark")
	}
}

func TestParseVersionCompatibility(t *testing.T) {
	t.Parallel()
	cases := []struct {
		output string
		want   string
		ok     bool
	}{
		{"Wireshark 4.4.1 (v4.4.1-0)\n", "4.4.1", true},
		{"Wireshark 3.0.0", "3.0.0", true},
		{"Wireshark 2.9.0", "", false},
		{"TShark 4.0.0", "", false},
		{"garbage", "", false},
		{"Wireshark 4", "", false},
	}
	for _, tc := range cases {
		version, ok := ParseVersion(tc.output)
		if ok != tc.ok || version != tc.want {
			t.Errorf("ParseVersion(%q) = %q, %v; want %q, %v", tc.output, version, ok, tc.want, tc.ok)
		}
	}
}

func TestArgumentsAreExactAndNoShell(t *testing.T) {
	t.Parallel()
	args := Arguments(41234)
	want := []string{"-k", "-i", "TCP@127.0.0.1:41234"}
	if len(args) != len(want) {
		t.Fatalf("argv = %v", args)
	}
	for i := range want {
		if args[i] != want[i] {
			t.Fatalf("argv = %v, want %v", args, want)
		}
	}
	command, err := Command(filepath.Join("/opt", "wireshark"), 41234)
	if err != nil {
		t.Fatal(err)
	}
	if command.Path != filepath.Join("/opt", "wireshark") || command.Args[0] != command.Path {
		t.Fatalf("unexpected command: %+v", command)
	}
	if len(command.Args) != 4 || command.Args[1] != "-k" || command.Args[2] != "-i" ||
		command.Args[3] != "TCP@127.0.0.1:41234" {
		t.Fatalf("unexpected argv: %v", command.Args)
	}
	if command.SysProcAttr != nil {
		t.Fatal("launch must not use elevated or platform-specific attributes")
	}
	if _, err := Command("", 41234); err == nil {
		t.Fatal("empty executable must be rejected")
	}
}

func TestRealVersionRunnerIsDirect(t *testing.T) {
	t.Parallel()
	if runtime.GOOS == "windows" {
		t.Skip("fake shell executable is a POSIX fixture")
	}
	directory := t.TempDir()
	script := filepath.Join(directory, "wireshark")
	body := "#!/bin/sh\nprintf 'Wireshark 4.2.0\\n'\n"
	if err := os.WriteFile(script, []byte(body), 0o700); err != nil {
		t.Fatal(err)
	}
	finder := New(Config{Override: script})
	result := finder.Find(context.Background())
	if !result.Compatible || result.Version != "4.2.0" {
		t.Fatalf("real version runner failed: %+v", result)
	}
	if strings.Contains(DescribeVersion(result), script) {
		t.Fatal("diagnostic must not contain local paths")
	}
}

type fakeInfo struct{}

func (fakeInfo) Name() string       { return "wireshark" }
func (fakeInfo) Size() int64        { return 0 }
func (fakeInfo) Mode() os.FileMode  { return 0o755 }
func (fakeInfo) ModTime() time.Time { return time.Time{} }
func (fakeInfo) IsDir() bool        { return false }
func (fakeInfo) Sys() any           { return nil }
