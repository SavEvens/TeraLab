// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/capture"
	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"github.com/SavEvens/TeraLab/agent/internal/token"
)

func captureTestServer(t *testing.T) *Server {
	t.Helper()
	binary := filepath.Join(t.TempDir(), "dumpcap")
	if err := os.WriteFile(binary, []byte("#!/bin/sh\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	manager := capture.NewManager(capture.Config{
		Dumpcap: binary, TShark: binary,
		Logger: slog.New(slog.NewTextHandler(io.Discard, nil)),
	})
	t.Cleanup(manager.Shutdown)
	return &Server{capture: manager}
}

// Regression: a reserved loopback port can be stolen before the internal
// console gateway rebinds. The gateway must retry with a fresh port instead of
// failing agent startup with EADDRINUSE.
func TestStartConsoleGatewayRetriesEADDRINUSE(t *testing.T) {
	occupied, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer occupied.Close()
	occupiedAddr := occupied.Addr().String()

	previous := reserveLoopbackAddr
	t.Cleanup(func() { reserveLoopbackAddr = previous })
	calls := 0
	reserveLoopbackAddr = func() (string, error) {
		calls++
		if calls == 1 {
			return occupiedAddr, nil
		}
		return freeLoopbackAddr()
	}

	logger := slog.New(slog.NewTextHandler(io.Discard, nil))
	cfg := config.Config{ConsoleAllowedOrigins: []string{"http://capture.test"}}
	server := &Server{
		cfg: cfg, logger: logger,
		manager: engine.NewManager(cfg, logger),
		tokens:  token.New(),
	}
	addr, err := server.startConsoleGateway()
	if err != nil {
		t.Fatalf("startConsoleGateway: %v", err)
	}
	defer server.console.Shutdown(context.Background())
	if addr == occupiedAddr || calls < 2 {
		t.Fatalf("retry did not happen: addr=%q occupied=%q calls=%d", addr, occupiedAddr, calls)
	}
}

func postCaptureJSON(t *testing.T, handler http.HandlerFunc, body string) *httptest.ResponseRecorder {
	t.Helper()
	request := httptest.NewRequest(http.MethodPost, "/v1/capture", strings.NewReader(body))
	recorder := httptest.NewRecorder()
	handler(recorder, request)
	return recorder
}

func TestCaptureHandlersRejectUnknownFieldsAndTrailingJSON(t *testing.T) {
	server := captureTestServer(t)
	handlers := map[string]http.HandlerFunc{
		"open":     server.handleCaptureOpen,
		"exchange": server.handleCaptureExchange,
		"stop":     server.handleCaptureStop,
	}
	bodies := map[string]string{
		"open":     `{"lab_id":"lab-1","node_id":"node-1","user_id":"user-1","interface_index":0,"evil":true}`,
		"exchange": `{"launch_id":"launch-1","launch_code":"x","code_verifier":"y","extra":1}`,
		"stop":     `{"id":"0123456789abcdef0123456789abcdef","node_id":"node-1","user_id":"user-1","interface_index":0,"role":"admin"}`,
	}
	for name, handler := range handlers {
		t.Run(name+" unknown field", func(t *testing.T) {
			recorder := postCaptureJSON(t, handler, bodies[name])
			if recorder.Code != http.StatusBadRequest {
				t.Fatalf("status = %d, body = %s", recorder.Code, recorder.Body.String())
			}
			if !strings.Contains(recorder.Body.String(), `"code":"invalid_request"`) &&
				!strings.Contains(recorder.Body.String(), `"code":"invalid_exchange"`) {
				t.Fatalf("wrong error: %s", recorder.Body.String())
			}
		})
		t.Run(name+" trailing json", func(t *testing.T) {
			recorder := postCaptureJSON(t, handler, `{} {}`)
			if recorder.Code != http.StatusBadRequest {
				t.Fatalf("status = %d, body = %s", recorder.Code, recorder.Body.String())
			}
		})
	}
}

func TestCaptureHandlersValidateAndMapErrors(t *testing.T) {
	server := captureTestServer(t)
	recorder := postCaptureJSON(t, server.handleCaptureOpen,
		`{"lab_id":"lab-1","node_id":"node-1","user_id":"user\n1","interface_index":0}`)
	if recorder.Code != http.StatusBadRequest || !strings.Contains(recorder.Body.String(), "invalid_request") {
		t.Fatalf("invalid user: status=%d body=%s", recorder.Code, recorder.Body.String())
	}

	recorder = postCaptureJSON(t, server.handleCaptureStop,
		`{"id":"0123456789abcdef0123456789abcdef","node_id":"node-1","user_id":"user-1","interface_index":0}`)
	if recorder.Code != http.StatusNotFound {
		t.Fatalf("unknown capture: status=%d body=%s", recorder.Code, recorder.Body.String())
	}

	cases := []struct {
		name string
		err  error
		code int
		want string
	}{
		{name: "capacity", err: capture.ErrCapacity, code: http.StatusTooManyRequests, want: "capture_limit"},
		{name: "unavailable", err: capture.ErrUnavailable, code: http.StatusServiceUnavailable, want: "capture_unavailable"},
		{name: "ownership", err: capture.ErrOwnership, code: http.StatusNotFound, want: "not_found"},
		{name: "proof", err: capture.ErrInvalidProof, code: http.StatusBadRequest, want: "invalid_exchange"},
		{name: "unknown", err: errors.New("internal detail"), code: http.StatusInternalServerError, want: "capture_failed"},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			recorder := httptest.NewRecorder()
			writeCaptureError(recorder, testCase.err, "exchange")
			if recorder.Code != testCase.code || !strings.Contains(recorder.Body.String(), testCase.want) {
				t.Fatalf("status=%d body=%s", recorder.Code, recorder.Body.String())
			}
			if strings.Contains(recorder.Body.String(), "internal detail") {
				t.Fatalf("internal error leaked: %s", recorder.Body.String())
			}
		})
	}
}
