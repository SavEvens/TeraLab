// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strconv"
	"strings"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"github.com/SavEvens/TeraLab/agent/internal/network"
)

// The console endpoint must never carry the capability in the URL. The token
// travels in Sec-WebSocket-Protocol; only the bare path is exposed so proxy
// access logs and browser history cannot capture it.
func TestConsoleWebSocketURLHasNoToken(t *testing.T) {
	tests := []struct {
		path string
		want string
	}{
		{path: "/ws", want: "ws://127.0.0.1:8091/ws"},
		{path: "/vnc", want: "ws://127.0.0.1:8091/vnc"},
		{path: "/tcp", want: "ws://127.0.0.1:8091/tcp"},
	}
	for _, test := range tests {
		t.Run(test.path, func(t *testing.T) {
			got := consoleWebSocketURL("127.0.0.1:8091", test.path)
			if got != test.want {
				t.Fatalf("consoleWebSocketURL = %q, want %q", got, test.want)
			}
			if strings.ContainsAny(got, "?#") {
				t.Fatalf("console WebSocket URL must not carry a query or fragment: %q", got)
			}
		})
	}
}

func TestValidConsoleUserID(t *testing.T) {
	tests := []struct {
		name string
		id   string
		want bool
	}{
		{name: "empty", id: "", want: true},
		{name: "uuid", id: "3f2504e0-4f89-11d3-9a0c-0305e82c3301", want: true},
		{name: "maximum length", id: strings.Repeat("u", 128), want: true},
		{name: "too long", id: strings.Repeat("u", 129), want: false},
		{name: "newline", id: "user\ninjected", want: false},
		{name: "nul", id: "user\x00", want: false},
		{name: "delete", id: "user\x7f", want: false},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			if got := validConsoleUserID(test.id); got != test.want {
				t.Fatalf("validConsoleUserID(%q) = %v, want %v", test.id, got, test.want)
			}
		})
	}
}

// Large payloads must carry Content-Length. Without it the Go server falls
// back to chunked encoding, which the Unix-socket PHP client cannot decode.
func TestWriteJSONSetsContentLengthForLargePayloads(t *testing.T) {
	nodes := make([]map[string]any, 0, 64)
	for index := 0; index < 64; index++ {
		nodes = append(nodes, map[string]any{
			"id":     strings.Repeat("n", 48),
			"lab_id": strings.Repeat("l", 36),
			"state":  "running",
			"taps":   []string{"tl0000000000001", "tl0000000000002"},
		})
	}
	recorder := httptest.NewRecorder()
	writeJSON(recorder, http.StatusOK, apiResponse{OK: true, Result: map[string]any{"nodes": nodes}})

	body := recorder.Body.Bytes()
	if len(body) <= 2048 {
		t.Fatalf("payload should be large enough to trigger chunking, got %d bytes", len(body))
	}
	if got := recorder.Header().Get("Content-Length"); got != strconv.Itoa(len(body)) {
		t.Fatalf("content-length = %q, want %d", got, len(body))
	}
	var decoded map[string]any
	if err := json.Unmarshal(body, &decoded); err != nil {
		t.Fatalf("body is not valid JSON: %v", err)
	}
	if decoded["ok"] != true {
		t.Fatalf("unexpected payload: %v", decoded)
	}
}

func TestWriteJSONEncodesErrors(t *testing.T) {
	recorder := httptest.NewRecorder()
	writeJSON(recorder, http.StatusNotFound, apiResponse{OK: false, Error: &apiError{Code: "not_found", Message: "missing"}})

	if recorder.Code != http.StatusNotFound {
		t.Fatalf("status = %d", recorder.Code)
	}
	if !strings.Contains(recorder.Body.String(), `"code":"not_found"`) {
		t.Fatalf("unexpected body: %s", recorder.Body.String())
	}
}

// The maintenance endpoint must pass the live lab ids through to the engine
// keep-set, and must treat a missing body as "no lab pruning".
func TestServeCleanupStalePassesLabIDs(t *testing.T) {
	cases := []struct {
		name    string
		body    string
		want    []string
		wantNil bool
	}{
		{name: "absent body", body: "", wantNil: true},
		{name: "blank body", body: "\n", wantNil: true},
		{name: "lab list", body: `{"lab_ids":["lab-a","lab-b"]}`, want: []string{"lab-a", "lab-b"}},
		{name: "explicit empty list", body: `{"lab_ids":[]}`, want: []string{}},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			called := false
			var got []string
			request := httptest.NewRequest(http.MethodPost, "/maintenance/reconcile", strings.NewReader(testCase.body))
			recorder := httptest.NewRecorder()

			serveCleanupStale(recorder, request, func(labIDs []string) (engine.ReconcileResult, error) {
				called = true
				got = labIDs

				return engine.ReconcileResult{RemovedDirs: []string{"/run/lab-stale"}}, nil
			})

			if recorder.Code != http.StatusOK {
				t.Fatalf("status = %d, body = %s", recorder.Code, recorder.Body.String())
			}
			if !called {
				t.Fatal("reconcile was not called")
			}
			if (got == nil) != testCase.wantNil || !slices.Equal(got, testCase.want) {
				t.Fatalf("lab ids = %#v (nil = %t), want %#v (nil = %t)", got, got == nil, testCase.want, testCase.wantNil)
			}
			if !strings.Contains(recorder.Body.String(), "/run/lab-stale") {
				t.Fatalf("result not reported: %s", recorder.Body.String())
			}
		})
	}
}

func TestParseEnsureNetworksAcceptsLegacyAndHostPayloads(t *testing.T) {
	payload := labEnsureRequest{LabID: "lab-1", Networks: []labEnsureNetwork{
		{ID: "0", Name: "LAN"},
		{ID: "1", Name: "OVSLAN", Type: network.NetworkTypeOVS},
		{ID: "3", Name: "Uplink", Type: network.NetworkTypeHost, Uplink: "br0"},
		{ID: "4"}, // name is optional; the agent does not use it
	}}
	specs, err := parseEnsureNetworks(payload)
	if err != nil {
		t.Fatalf("parse: %v", err)
	}
	want := []network.Network{
		{ID: "0", Name: "LAN", Type: network.NetworkTypeBridge},
		{ID: "1", Name: "OVSLAN", Type: network.NetworkTypeOVS},
		{ID: "3", Name: "Uplink", Type: network.NetworkTypeHost, Uplink: "br0"},
		{ID: "4", Type: network.NetworkTypeBridge},
	}
	if !slices.Equal(specs, want) {
		t.Fatalf("specs = %#v, want %#v", specs, want)
	}
}

func TestParseEnsureNetworksRejectsInvalidCombinations(t *testing.T) {
	tests := []struct {
		name string
		net  labEnsureNetwork
		want string
	}{
		{name: "unknown type", net: labEnsureNetwork{ID: "1", Name: "N", Type: "cloud"}, want: "unknown type"},
		{name: "host without uplink", net: labEnsureNetwork{ID: "1", Name: "N", Type: "host"}, want: "requires an uplink"},
		{name: "uplink on bridge", net: labEnsureNetwork{ID: "1", Name: "N", Uplink: "br0"}, want: "may not set an uplink"},
		{name: "uplink on ovs", net: labEnsureNetwork{ID: "1", Name: "N", Type: "ovs", Uplink: "br0"}, want: "may not set an uplink"},
		{name: "missing id", net: labEnsureNetwork{Name: "N"}, want: "network id"},
		{name: "invalid id", net: labEnsureNetwork{ID: "a/b", Name: "N"}, want: "network id"},
		{name: "overlong id", net: labEnsureNetwork{ID: strings.Repeat("a", 65), Name: "N"}, want: "network id"},
		{name: "control in name", net: labEnsureNetwork{ID: "1", Name: "bad\nname"}, want: "invalid name"},
		{name: "overlong name", net: labEnsureNetwork{ID: "1", Name: strings.Repeat("n", 129)}, want: "invalid name"},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			_, err := parseEnsureNetworks(labEnsureRequest{Networks: []labEnsureNetwork{test.net}})
			if err == nil || !strings.Contains(err.Error(), test.want) {
				t.Fatalf("expected %q, got %v", test.want, err)
			}
		})
	}
}

func postLabEnsure(t *testing.T, body string) *httptest.ResponseRecorder {
	t.Helper()
	request := httptest.NewRequest(http.MethodPost, "/v1/lab.ensure", strings.NewReader(body))
	recorder := httptest.NewRecorder()
	(&Server{}).handleLabEnsure(recorder, request)

	return recorder
}

func TestHandleLabEnsurePassesSpecsToManager(t *testing.T) {
	original := ensureLab
	t.Cleanup(func() { ensureLab = original })
	var gotLabID string
	var gotSpecs []network.Network
	ensureLab = func(_ *engine.Manager, labID string, specs []network.Network) (map[string]string, error) {
		gotLabID = labID
		gotSpecs = specs

		return map[string]string{"3": "tl1234b000001"}, nil
	}

	body := `{"lab_id":"lab-1","networks":[{"id":"0","name":"LAN"},{"id":"3","name":"Uplink","type":"host","uplink":"br0"}]}`
	recorder := postLabEnsure(t, body)
	if recorder.Code != http.StatusOK {
		t.Fatalf("status = %d, body = %s", recorder.Code, recorder.Body.String())
	}
	if gotLabID != "lab-1" {
		t.Fatalf("lab id = %q", gotLabID)
	}
	want := []network.Network{
		{ID: "0", Name: "LAN", Type: network.NetworkTypeBridge},
		{ID: "3", Name: "Uplink", Type: network.NetworkTypeHost, Uplink: "br0"},
	}
	if !slices.Equal(gotSpecs, want) {
		t.Fatalf("specs = %#v, want %#v", gotSpecs, want)
	}
	if !strings.Contains(recorder.Body.String(), `"tl1234b000001"`) {
		t.Fatalf("bridge map not returned: %s", recorder.Body.String())
	}
}

func TestHandleLabEnsureBackwardCompatibleAndRejectsInvalid(t *testing.T) {
	original := ensureLab
	t.Cleanup(func() { ensureLab = original })
	var gotSpecs []network.Network
	ensureLab = func(_ *engine.Manager, _ string, specs []network.Network) (map[string]string, error) {
		gotSpecs = specs

		return map[string]string{"1": "tl1234b000001"}, nil
	}

	legacy := postLabEnsure(t, `{"lab_id":"lab-1","networks":[{"id":"1","name":"LAN"}]}`)
	if legacy.Code != http.StatusOK {
		t.Fatalf("legacy payload status = %d, body = %s", legacy.Code, legacy.Body.String())
	}
	if len(gotSpecs) != 1 || gotSpecs[0].Type != network.NetworkTypeBridge || gotSpecs[0].Uplink != "" {
		t.Fatalf("legacy payload was not normalized to a bridge: %#v", gotSpecs)
	}

	idOnly := postLabEnsure(t, `{"lab_id":"lab-1","networks":[{"id":"2"}]}`)
	if idOnly.Code != http.StatusOK {
		t.Fatalf("id-only payload status = %d, body = %s", idOnly.Code, idOnly.Body.String())
	}
	if len(gotSpecs) != 1 || gotSpecs[0].ID != "2" || gotSpecs[0].Type != network.NetworkTypeBridge {
		t.Fatalf("id-only payload was not normalized to a bridge: %#v", gotSpecs)
	}

	for _, body := range []string{
		`{"lab_id":"lab-1","networks":[{"id":"1","name":"N","type":"cloud"}]}`,
		`{"lab_id":"lab-1","networks":[{"id":"1","name":"N","type":"host"}]}`,
		`{"lab_id":"lab-1","networks":[{"id":"1","name":"N","uplink":"br0"}]}`,
	} {
		recorder := postLabEnsure(t, body)
		if recorder.Code != http.StatusBadRequest {
			t.Fatalf("status = %d for %s, want 400", recorder.Code, body)
		}
		if !strings.Contains(recorder.Body.String(), `"code":"invalid_request"`) {
			t.Fatalf("unexpected error body for %s: %s", body, recorder.Body.String())
		}
	}
}

// ensureLabErrorNetwork runs the real network layer against a fake sysfs and
// fake command runner, so the handler mapping is exercised with the actual
// validation/operational error classification.
func ensureLabErrorNetwork(
	t *testing.T,
	uplink string,
	prepare func(*testing.T, string, *network.Manager),
) error {
	t.Helper()
	sys := t.TempDir()
	links := &network.Manager{
		SysClassNet: sys,
		Backend:     network.BackendLinux,
		HostUplinks: map[string]bool{uplink: true},
		Run:         func(string, ...string) ([]byte, error) { return nil, nil },
	}
	if err := os.MkdirAll(filepath.Join(sys, network.BridgeName("lab-1", "3"), "bridge"), 0o755); err != nil {
		t.Fatal(err)
	}
	if prepare != nil {
		prepare(t, sys, links)
	}
	_, err := links.EnsureLab("lab-1", []network.Network{{
		ID: "3", Name: "Uplink", Type: network.NetworkTypeHost, Uplink: uplink,
	}})

	return err
}

func TestHandleLabEnsureMapsHostUplinkValidationTo422(t *testing.T) {
	original := ensureLab
	t.Cleanup(func() { ensureLab = original })
	mkdir := func(parts ...string) func(*testing.T, string, *network.Manager) {
		return func(t *testing.T, sys string, _ *network.Manager) {
			t.Helper()
			if err := os.MkdirAll(filepath.Join(append([]string{sys}, parts...)...), 0o755); err != nil {
				t.Fatal(err)
			}
		}
	}
	tests := []struct {
		name    string
		uplink  string
		prepare func(*testing.T, string, *network.Manager)
	}{
		{name: "not allowlisted", uplink: "br0", prepare: func(_ *testing.T, _ string, m *network.Manager) {
			m.HostUplinks = map[string]bool{}
		}},
		{name: "missing bridge", uplink: "br0"},
		{name: "not a bridge", uplink: "br0", prepare: mkdir("br0")},
		{name: "loopback", uplink: "lo", prepare: mkdir("lo", "bridge")},
		{name: "owned link", uplink: "tlbr0000000", prepare: mkdir("tlbr0000000", "bridge")},
		{name: "invalid name", uplink: "br 0", prepare: mkdir("br 0", "bridge")},
		{name: "OVS host bridge", uplink: "pnet0", prepare: mkdir("pnet0")},
	}
	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			err := ensureLabErrorNetwork(t, test.uplink, test.prepare)
			if err == nil {
				t.Fatal("expected a host-uplink validation error")
			}
			var invalid *network.HostUplinkError
			if !errors.As(err, &invalid) {
				t.Fatalf("network layer did not classify the failure: %v", err)
			}
			ensureLab = func(_ *engine.Manager, _ string, _ []network.Network) (map[string]string, error) {
				return nil, err
			}
			body := `{"lab_id":"lab-1","networks":[{"id":"3","name":"Uplink","type":"host","uplink":"` +
				test.uplink + `"}]}`
			recorder := postLabEnsure(t, body)
			if recorder.Code != http.StatusUnprocessableEntity {
				t.Fatalf("status = %d, want 422 (body %s)", recorder.Code, recorder.Body.String())
			}
			if !strings.Contains(recorder.Body.String(), `"code":"invalid_host_uplink"`) {
				t.Fatalf("unexpected error code: %s", recorder.Body.String())
			}
			for _, want := range []string{`network \"3\"`, test.uplink} {
				if !strings.Contains(recorder.Body.String(), want) {
					t.Fatalf("error message %q lacks %q", recorder.Body.String(), want)
				}
			}
			if strings.Contains(recorder.Body.String(), "/sys/") {
				t.Fatalf("error leaked host paths: %s", recorder.Body.String())
			}
		})
	}
}

func TestHandleLabEnsureMapsOperationalFailureTo500(t *testing.T) {
	original := ensureLab
	t.Cleanup(func() { ensureLab = original })
	err := ensureLabErrorNetwork(t, "br0", func(t *testing.T, sys string, links *network.Manager) {
		t.Helper()
		if err := os.MkdirAll(filepath.Join(sys, "br0", "bridge"), 0o755); err != nil {
			t.Fatal(err)
		}
		links.Run = func(name string, args ...string) ([]byte, error) {
			if name == "ip" && len(args) >= 2 && args[0] == "link" && args[1] == "add" {
				return []byte("Operation not permitted"), errors.New("exit status 1")
			}
			return nil, nil
		}
	})
	if err == nil {
		t.Fatal("expected an operational ip failure")
	}
	var invalid *network.HostUplinkError
	if errors.As(err, &invalid) {
		t.Fatalf("ip failure must not be a validation error: %v", err)
	}
	ensureLab = func(_ *engine.Manager, _ string, _ []network.Network) (map[string]string, error) {
		return nil, err
	}

	recorder := postLabEnsure(t, `{"lab_id":"lab-1","networks":[{"id":"3","name":"Uplink","type":"host","uplink":"br0"}]}`)
	if recorder.Code != http.StatusInternalServerError {
		t.Fatalf("status = %d, want 500 (body %s)", recorder.Code, recorder.Body.String())
	}
	if !strings.Contains(recorder.Body.String(), `"code":"network_failed"`) ||
		!strings.Contains(recorder.Body.String(), "create uplink pair") {
		t.Fatalf("operational failure was not reported clearly: %s", recorder.Body.String())
	}
}

func TestServeCleanupStaleRejectsMalformedBody(t *testing.T) {
	called := false
	request := httptest.NewRequest(http.MethodPost, "/maintenance/reconcile", strings.NewReader(`{"lab_ids":"oops"}`))
	recorder := httptest.NewRecorder()

	serveCleanupStale(recorder, request, func([]string) (engine.ReconcileResult, error) {
		called = true

		return engine.ReconcileResult{}, nil
	})

	if recorder.Code != http.StatusBadRequest {
		t.Fatalf("status = %d, want 400", recorder.Code)
	}
	if called {
		t.Fatal("reconcile must not run for a malformed body")
	}
	if !strings.Contains(recorder.Body.String(), `"code":"invalid_request"`) {
		t.Fatalf("unexpected body: %s", recorder.Body.String())
	}
}
