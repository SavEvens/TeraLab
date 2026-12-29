// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package launcher

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/base64"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/helper/internal/apierr"
	"github.com/SavEvens/TeraLab/helper/internal/discovery"
	"github.com/SavEvens/TeraLab/helper/internal/exchange"
	"github.com/SavEvens/TeraLab/helper/internal/origin"
	"github.com/SavEvens/TeraLab/helper/internal/relay"
	"github.com/SavEvens/TeraLab/helper/internal/token"
)

const (
	fakeVerifier = "QUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUE"
	fakeCode     = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8"
	fakeToken    = "WlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlpaWlo"
	fakePayload  = "\x0a\x0d\x0d\xa4FAKE-PCAPNG-DATA"
)

func fakeOrigins(t *testing.T, base string) origin.Set {
	t.Helper()
	set, err := origin.NewSet([]string{base})
	if err != nil {
		t.Fatal(err)
	}
	return set
}

func fakeDiscovery(t *testing.T) (*discovery.Discovery, string) {
	t.Helper()
	directory := t.TempDir()
	path := filepath.Join(directory, "wireshark")
	if err := os.WriteFile(path, []byte("#!/bin/sh\n"), 0o700); err != nil {
		t.Fatal(err)
	}
	return discovery.New(discovery.Config{
		Override: path,
		Version: func(context.Context, string) (string, error) {
			return "Wireshark 4.2.0", nil
		},
	}), path
}

func fakeStreamServer(t *testing.T, exchangeStatus int) (*httptest.Server, chan string) {
	t.Helper()
	requests := make(chan string, 16)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		requests <- r.URL.Path + ":" + string(body)
		switch r.URL.Path {
		case exchange.ExchangePath:
			if exchangeStatus != http.StatusOK {
				w.WriteHeader(exchangeStatus)
				_, _ = io.WriteString(w, `{"error":"denied","token":"`+fakeToken+`"}`)
				return
			}
			_, _ = io.WriteString(w, `{"id":"0123456789abcdef0123456789abcdef","token":"`+fakeToken+`",`+
				`"expires_in":60,"format":"pcapng","stream_method":"POST",`+
				`"stream_path":"/capture/stream","stream_header":"X-TeraLab-Capture-Token",`+
				`"audit":{"note":"never logged"}}`)
		case exchange.StreamPath:
			if len(r.Header.Values(exchange.StreamHeader)) != 1 || r.Header.Get(exchange.StreamHeader) != fakeToken {
				t.Errorf("unexpected raw stream token headers: %v", r.Header.Values(exchange.StreamHeader))
			}
			// The corrected server authorises token-only POSTs; an Origin, if
			// present, would be allowlist-checked. The helper sends none.
			if r.Header.Get("Origin") != "" {
				t.Errorf("raw stream request carried Origin %q", r.Header.Get("Origin"))
			}
			if r.URL.RawQuery != "" {
				t.Error("capability must never appear in a URL")
			}
			_, _ = io.WriteString(w, fakePayload)
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	return server, requests
}

// TestFakeWiresharkHelperProcess is a real child process used as a fake GUI.
// It connects exactly once to the helper's TCP@ port, reads the relayed bytes
// and writes them outside the repository for byte-for-byte assertions.
func TestFakeWiresharkHelperProcess(t *testing.T) {
	if os.Getenv("GO_WANT_FAKE_WIRESHARK") != "1" {
		return
	}
	connection, err := net.Dial("tcp", "127.0.0.1:"+os.Getenv("FAKE_WIRESHARK_PORT"))
	if err != nil {
		os.Exit(2)
	}
	data, err := io.ReadAll(connection)
	_ = connection.Close()
	if err != nil {
		os.Exit(3)
	}
	if err := os.WriteFile(os.Getenv("FAKE_WIRESHARK_OUT"), data, 0o600); err != nil {
		os.Exit(4)
	}
	if err := os.WriteFile(os.Getenv("FAKE_WIRESHARK_ARGV"),
		[]byte(os.Getenv("FAKE_WIRESHARK_EXPECTED_ARGV")), 0o600); err != nil {
		os.Exit(5)
	}
}

// TestNoopWiresharkHelperProcess exits without connecting, for accept-timeout
// tests that must not launch a real GUI.
func TestNoopWiresharkHelperProcess(t *testing.T) {
	if os.Getenv("GO_WANT_NOOP_WIRESHARK") != "1" {
		return
	}
}

func TestLaunchFakeGUIEndToEnd(t *testing.T) {
	t.Parallel()
	server, requests := fakeStreamServer(t, http.StatusOK)
	defer server.Close()

	finder, executable := fakeDiscovery(t)
	origins := fakeOrigins(t, server.URL)
	client := exchange.NewClient(server.Client(), origins)
	service := relay.New(relay.Config{AcceptTimeout: 3 * time.Second})
	output := filepath.Join(t.TempDir(), "received.pcapng")
	argvFile := filepath.Join(t.TempDir(), "argv.txt")
	observed := make(chan []string, 1)

	var logBuffer bytes.Buffer
	launchService := New(Config{
		Discovery: finder,
		Exchange:  client,
		Relay:     service,
		Logger:    slog.New(slog.NewTextHandler(&logBuffer, nil)),
		Exec: func(path string, port int) (*exec.Cmd, error) {
			if path != executable {
				t.Errorf("browser/server selected the executable: %q", path)
			}
			args := discovery.Arguments(port)
			observed <- args
			command := exec.Command(os.Args[0], "-test.run=^TestFakeWiresharkHelperProcess$")
			command.Env = append(os.Environ(),
				"GO_WANT_FAKE_WIRESHARK=1",
				"FAKE_WIRESHARK_PORT="+strconv.Itoa(port),
				"FAKE_WIRESHARK_OUT="+output,
				"FAKE_WIRESHARK_ARGV="+argvFile,
				"FAKE_WIRESHARK_EXPECTED_ARGV="+strings.Join(args, " "),
			)
			if command.SysProcAttr != nil {
				t.Error("launch must not request elevated privileges")
			}
			return command, nil
		},
	})

	sum := sha256.Sum256([]byte(fakeVerifier))
	challenge := base64.RawURLEncoding.EncodeToString(sum[:])
	if challenge != token.Challenge(fakeVerifier) {
		t.Fatal("test challenge does not match S256 proof")
	}
	handle, err := launchService.Launch(context.Background(), Proof{
		LaunchID: "launch-id-1234", LaunchCode: fakeCode, ServerBase: server.URL,
		Verifier: fakeVerifier, Challenge: challenge,
	})
	if err != nil {
		t.Fatal(err)
	}
	select {
	case <-handle.Done():
		if err := handle.Err(); err != nil {
			t.Fatalf("relay failed: %v", err)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("relay did not finish")
	}
	// The relay completes when the socket closes; the fake GUI may need a few
	// more scheduling ticks to flush its own output file.
	var received []byte
	deadline := time.Now().Add(3 * time.Second)
	for {
		received, err = os.ReadFile(output)
		if err == nil && string(received) == fakePayload {
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("fake Wireshark received %q (%v), want %q", received, err, fakePayload)
		}
		time.Sleep(5 * time.Millisecond)
	}
	argv := <-observed
	wantArgv := []string{"-k", "-i", "TCP@127.0.0.1:" + strconv.Itoa(handle.Port)}
	if strings.Join(argv, " ") != strings.Join(wantArgv, " ") {
		t.Fatalf("argv = %v, want %v", argv, wantArgv)
	}
	writtenArgv, err := os.ReadFile(argvFile)
	if err != nil || string(writtenArgv) != strings.Join(wantArgv, " ") {
		t.Fatalf("fake process argv = %q, %v", writtenArgv, err)
	}
	first := <-requests
	second := <-requests
	if !strings.Contains(first, exchange.ExchangePath) || !strings.Contains(first, fakeCode) ||
		!strings.Contains(first, fakeVerifier) || !strings.Contains(second, exchange.StreamPath) {
		t.Fatalf("unexpected server requests: %q, %q", first, second)
	}
	for _, secret := range []string{fakeCode, fakeVerifier, fakeToken, "never logged"} {
		if strings.Contains(logBuffer.String(), secret) {
			t.Fatalf("secret %q appeared in helper log", secret)
		}
	}
}

// TestLaunchReportsStreamCopyFailure pins that the background relay error is
// retained on the handle instead of being reported as a successful stream.
func TestLaunchReportsStreamCopyFailure(t *testing.T) {
	t.Parallel()
	const partial = "partial-pcapng"
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case exchange.ExchangePath:
			_, _ = io.WriteString(w, `{"id":"0123456789abcdef0123456789abcdef","token":"`+fakeToken+`",`+
				`"expires_in":60,"format":"pcapng","stream_method":"POST",`+
				`"stream_path":"/capture/stream","stream_header":"X-TeraLab-Capture-Token"}`)
		case exchange.StreamPath:
			w.Header().Set("Content-Type", "application/x-pcapng")
			w.Header().Set("Content-Length", "100")
			w.WriteHeader(http.StatusOK)
			_, _ = io.WriteString(w, partial)
			w.(http.Flusher).Flush()
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer server.Close()

	finder, _ := fakeDiscovery(t)
	client := exchange.NewClient(server.Client(), fakeOrigins(t, server.URL))
	client.StreamHTTP = exchange.NewStreamHTTPClient()
	output := filepath.Join(t.TempDir(), "received.pcapng")
	argvFile := filepath.Join(t.TempDir(), "argv.txt")
	launchService := New(Config{
		Discovery: finder,
		Exchange:  client,
		Relay:     relay.New(relay.Config{AcceptTimeout: 3 * time.Second}),
		Exec: func(_ string, port int) (*exec.Cmd, error) {
			args := discovery.Arguments(port)
			command := exec.Command(os.Args[0], "-test.run=^TestFakeWiresharkHelperProcess$")
			command.Env = append(os.Environ(),
				"GO_WANT_FAKE_WIRESHARK=1",
				"FAKE_WIRESHARK_PORT="+strconv.Itoa(port),
				"FAKE_WIRESHARK_OUT="+output,
				"FAKE_WIRESHARK_ARGV="+argvFile,
				"FAKE_WIRESHARK_EXPECTED_ARGV="+strings.Join(args, " "),
			)
			return command, nil
		},
	})
	sum := sha256.Sum256([]byte(fakeVerifier))
	handle, err := launchService.Launch(context.Background(), Proof{
		LaunchID: "launch-id-1234", LaunchCode: fakeCode, ServerBase: server.URL,
		Verifier: fakeVerifier, Challenge: base64.RawURLEncoding.EncodeToString(sum[:]),
	})
	if err != nil {
		t.Fatal(err)
	}
	select {
	case <-handle.Done():
		if !apierr.Is(handle.Err(), apierr.CodeRelayFailed) {
			t.Fatalf("relay error = %v, want relay_failed", handle.Err())
		}
	case <-time.After(5 * time.Second):
		t.Fatal("relay did not finish after stream copy failure")
	}
}

func TestLaunchErrorMapping(t *testing.T) {
	t.Parallel()
	t.Run("wireshark-missing", func(t *testing.T) {
		t.Parallel()
		server, requests := fakeStreamServer(t, http.StatusOK)
		defer server.Close()
		finder := discovery.New(discovery.Config{
			LookPath: func(string) (string, error) { return "", os.ErrNotExist },
			Stat:     func(string) (os.FileInfo, error) { return nil, os.ErrNotExist },
		})
		service := New(Config{
			Discovery: finder,
			Exchange:  exchange.NewClient(server.Client(), fakeOrigins(t, server.URL)),
			Relay:     relay.New(relay.Config{}),
		})
		_, err := service.Launch(context.Background(), Proof{LaunchID: "launch-id-1234", LaunchCode: fakeCode, Verifier: fakeVerifier, ServerBase: server.URL})
		if !apierr.Is(err, apierr.CodeWiresharkMissing) || len(requests) != 0 {
			t.Fatalf("error = %v, requests = %d", err, len(requests))
		}
	})
	t.Run("exchange-failed", func(t *testing.T) {
		t.Parallel()
		server, _ := fakeStreamServer(t, http.StatusBadRequest)
		defer server.Close()
		finder, _ := fakeDiscovery(t)
		listens := 0
		service := New(Config{
			Discovery: finder,
			Exchange:  exchange.NewClient(server.Client(), fakeOrigins(t, server.URL)),
			Relay: relay.New(relay.Config{Listen: func(network, address string) (net.Listener, error) {
				listens++
				return nil, os.ErrClosed
			}}),
		})
		_, err := service.Launch(context.Background(), Proof{LaunchID: "launch-id-1234", LaunchCode: fakeCode, Verifier: fakeVerifier, ServerBase: server.URL})
		if !apierr.Is(err, apierr.CodeExchangeFailed) || listens != 0 {
			t.Fatalf("error = %v, relay listens = %d", err, listens)
		}
	})
	t.Run("relay-failed", func(t *testing.T) {
		t.Parallel()
		server, _ := fakeStreamServer(t, http.StatusOK)
		defer server.Close()
		finder, _ := fakeDiscovery(t)
		service := New(Config{
			Discovery: finder,
			Exchange:  exchange.NewClient(server.Client(), fakeOrigins(t, server.URL)),
			Relay: relay.New(relay.Config{Listen: func(string, string) (net.Listener, error) {
				return nil, os.ErrPermission
			}}),
		})
		_, err := service.Launch(context.Background(), Proof{LaunchID: "launch-id-1234", LaunchCode: fakeCode, Verifier: fakeVerifier, ServerBase: server.URL})
		if !apierr.Is(err, apierr.CodeRelayFailed) {
			t.Fatalf("error = %v", err)
		}
	})
	t.Run("accept-timeout", func(t *testing.T) {
		t.Parallel()
		server, _ := fakeStreamServer(t, http.StatusOK)
		defer server.Close()
		finder, _ := fakeDiscovery(t)
		service := New(Config{
			Discovery: finder,
			Exchange:  exchange.NewClient(server.Client(), fakeOrigins(t, server.URL)),
			Relay:     relay.New(relay.Config{AcceptTimeout: 25 * time.Millisecond}),
			Exec: func(string, int) (*exec.Cmd, error) {
				command := exec.Command(os.Args[0], "-test.run=^TestNoopWiresharkHelperProcess$")
				command.Env = append(os.Environ(), "GO_WANT_NOOP_WIRESHARK=1")
				return command, nil
			},
		})
		_, err := service.Launch(context.Background(), Proof{LaunchID: "launch-id-1234", LaunchCode: fakeCode, Verifier: fakeVerifier, ServerBase: server.URL})
		if !apierr.Is(err, apierr.CodeRelayFailed) {
			t.Fatalf("error = %v", err)
		}
	})
}
