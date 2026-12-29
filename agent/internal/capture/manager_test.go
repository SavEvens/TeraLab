// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"errors"
	"io"
	"log/slog"
	"strings"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/engine"
)

func TestOpenIssuesRawCapabilityWithoutProcess(t *testing.T) {
	manager, resolver := newTestManager(t)
	starter := &recordingStarter{}
	manager.starter = starter.startProcess

	result, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	if !validCaptureID(result.ID) || !validEncodedValue(result.Token) {
		t.Fatalf("invalid result: %#v", result)
	}
	if result.ExpiresIn != 60 || result.Format != "pcapng" || result.StreamPath != StreamPath ||
		result.StreamHeader != StreamHeader || result.Subprotocol != SubprotocolPrefix+result.Token {
		t.Fatalf("wrong stream contract: %#v", result)
	}
	if result.Limits.MaxPackets != 100000 || result.Limits.MaxBytes != 16<<20 || result.Limits.MaxSeconds != 300 {
		t.Fatalf("wrong defaults: %#v", result.Limits)
	}
	if starter.starts() != 0 {
		t.Fatal("capture.open started a process")
	}
	if resolver.activityTouches() != 0 {
		t.Fatal("capture.open touched node activity")
	}

	session, err := manager.StartSession(result.Token, ModeRaw)
	if err != nil {
		t.Fatalf("StartSession: %v", err)
	}
	if session.Binding.ID != result.ID || resolver.activityTouches() != 1 {
		t.Fatalf("session binding/activity wrong: %#v", session.Binding)
	}
}

func TestOpenRejectsInvalidOptionsUserAndID(t *testing.T) {
	cases := []struct {
		name   string
		mutate func(*OpenRequest)
	}{
		{name: "empty user", mutate: func(r *OpenRequest) { r.UserID = "" }},
		{name: "control user", mutate: func(r *OpenRequest) { r.UserID = "user\n1" }},
		{name: "long user", mutate: func(r *OpenRequest) { r.UserID = strings.Repeat("u", 129) }},
		{name: "empty lab", mutate: func(r *OpenRequest) { r.LabID = "" }},
		{name: "bad lab", mutate: func(r *OpenRequest) { r.LabID = "bad lab" }},
		{name: "bad node", mutate: func(r *OpenRequest) { r.NodeID = "../node" }},
		{name: "negative index", mutate: func(r *OpenRequest) { r.InterfaceIndex = -1 }},
		{name: "filter too long", mutate: func(r *OpenRequest) { r.CaptureFilter = strings.Repeat("a", 1025) }},
		{name: "filter control", mutate: func(r *OpenRequest) { r.CaptureFilter = "icmp\n-w /etc/passwd" }},
		{name: "snaplen low", mutate: func(r *OpenRequest) { r.Snaplen = 63 }},
		{name: "snaplen high", mutate: func(r *OpenRequest) { r.Snaplen = 262145 }},
		{name: "packets zero explicit negative", mutate: func(r *OpenRequest) { r.MaxPackets = -1 }},
		{name: "packets high", mutate: func(r *OpenRequest) { r.MaxPackets = 100001 }},
		{name: "bytes high", mutate: func(r *OpenRequest) { r.MaxBytes = (64 << 20) + 1 }},
		{name: "seconds high", mutate: func(r *OpenRequest) { r.MaxSeconds = 3601 }},
		{name: "bad delivery", mutate: func(r *OpenRequest) { r.Delivery = "magic" }},
		{name: "desktop missing challenge", mutate: func(r *OpenRequest) { r.Delivery = "desktop"; r.LaunchID = "launch-123" }},
		{name: "desktop bad method", mutate: func(r *OpenRequest) {
			r.Delivery = "desktop"
			r.LaunchID = "launch-123"
			r.CodeChallenge = "AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"
			r.CodeChallengeMethod = "plain"
		}},
		{name: "launch fields on raw", mutate: func(r *OpenRequest) { r.LaunchID = "launch-123" }},
		{name: "bad labels", mutate: func(r *OpenRequest) { r.Labels.Node = "R1\nmore" }},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			manager, _ := newTestManager(t)
			request := validOpenRequest()
			testCase.mutate(&request)
			if _, err := manager.Open(request); !errors.Is(err, ErrInvalidRequest) {
				t.Fatalf("error = %v, want invalid request", err)
			}
		})
	}
}

func TestOpenDesktopReturnsLaunchCodeOnly(t *testing.T) {
	manager, _ := newTestManager(t)
	starter := &recordingStarter{}
	manager.starter = starter.startProcess
	verifier := "desktop-verifier-desktop-verifier-desktop-verifier-0001"
	request := validOpenRequest()
	request.Delivery = "desktop"
	request.LaunchID = "launch-desktop-01"
	request.CodeChallenge = S256Challenge(verifier)
	request.CodeChallengeMethod = "S256"

	result, err := manager.Open(request)
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	if result.Token != "" || result.Subprotocol != "" || result.WSPath != "" {
		t.Fatalf("desktop response leaked stream capability: %#v", result)
	}
	if !validEncodedValue(result.LaunchCode) || result.ExchangePath != ExchangePath || result.LaunchID != request.LaunchID {
		t.Fatalf("wrong desktop response: %#v", result)
	}
	if starter.starts() != 0 {
		t.Fatal("desktop launch started a process")
	}
}

func TestExchangeValidatesProofAndReturnsAudit(t *testing.T) {
	manager, _ := newTestManager(t)
	verifier := "exchange-verifier-exchange-verifier-exchange-verifier-01"
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-1", InterfaceIndex: 0,
		Delivery: "desktop", LaunchID: "launch-exchange-1",
		CodeChallenge: S256Challenge(verifier), CodeChallengeMethod: "S256",
	})
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	if _, err := manager.Exchange(ExchangeRequest{
		LaunchID: opened.LaunchID, LaunchCode: opened.LaunchCode,
		CodeVerifier: "wrong-verifier-wrong-verifier-wrong-verifier-0001",
	}); !errors.Is(err, ErrInvalidProof) {
		t.Fatalf("wrong proof: %v", err)
	}
	result, err := manager.Exchange(ExchangeRequest{
		LaunchID: opened.LaunchID, LaunchCode: opened.LaunchCode, CodeVerifier: verifier,
	})
	if err != nil {
		t.Fatalf("Exchange: %v", err)
	}
	if result.ID != opened.ID || !validEncodedValue(result.Token) || result.StreamHeader != StreamHeader {
		t.Fatalf("wrong exchange result: %#v", result)
	}
	if result.Audit.LabID != "lab-1" || result.Audit.NodeID != "node-1" ||
		result.Audit.UserID != "user-1" || result.Audit.InterfaceIndex != 0 {
		t.Fatalf("wrong audit metadata: %#v", result.Audit)
	}
	if _, err := manager.Exchange(ExchangeRequest{
		LaunchID: opened.LaunchID, LaunchCode: opened.LaunchCode, CodeVerifier: verifier,
	}); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("exchange replay: %v", err)
	}
	if _, ok := manager.store.ConsumeRaw(result.Token); !ok {
		t.Fatal("exchange capability is not single-use")
	}
}

func TestOpenRejectsCrossLabAndUnavailablePrograms(t *testing.T) {
	manager, resolver := newTestManager(t)
	resolver.err = engine.ErrCaptureTargetNotFound
	request := validOpenRequest()
	if _, err := manager.Open(request); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("bad target: %v", err)
	}
	resolver.err = nil
	resolver.target.LabID = "lab-2"
	if _, err := manager.Open(request); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("cross-lab binding: %v", err)
	}

	missing := NewManager(Config{
		Dumpcap: "/nonexistent/dumpcap", TShark: "/nonexistent/tshark",
		Resolver: resolver, Logger: slog.New(slog.NewTextHandler(io.Discard, nil)),
	})
	defer missing.Shutdown()
	resolver.target.LabID = "lab-1"
	if _, err := missing.Open(validOpenRequest()); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("missing programs: %v", err)
	}
}

func TestAnalyzerRefusesRootLabIdentity(t *testing.T) {
	manager, resolver := newTestManager(t)
	resolver.target.LabUID = 0
	resolver.target.LabGID = 0
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatalf("raw open must still work: %v", err)
	}
	if _, err := manager.StartSession(opened.Token, ModeAnalyzer); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("analyzer session with root identity was accepted: %v", err)
	}

	// Defense in depth: startStream also fails closed even if a session was
	// somehow prepared with a zero identity.
	request := validOpenRequest()
	request.UserID = "user-root-check"
	opened, err = manager.Open(request)
	if err != nil {
		t.Fatal(err)
	}
	session, err := manager.StartSession(opened.Token, ModeRaw)
	if err != nil {
		t.Fatal(err)
	}
	session.Mode = ModeAnalyzer
	session.Target.LabUID = 0
	session.Target.LabGID = 0
	if _, err := manager.startStream(session); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("startStream launched a root dissector: %v", err)
	}
}

func TestDesktopLaunchNeedsOnlyDumpcap(t *testing.T) {
	manager, _ := newTestManager(t)
	manager.cfg.TShark = "/nonexistent/tshark"
	verifier := "desktop-only-verifier-desktop-only-verifier-0001"
	opened, err := manager.Open(OpenRequest{
		LabID: "lab-1", NodeID: "node-1", UserID: "user-1", InterfaceIndex: 0,
		Delivery: "desktop", LaunchID: "launch-only-dumpcap",
		CodeChallenge: S256Challenge(verifier), CodeChallengeMethod: "S256",
	})
	if err != nil {
		t.Fatalf("desktop open must not require tshark: %v", err)
	}
	exchanged, err := manager.Exchange(ExchangeRequest{
		LaunchID: opened.LaunchID, LaunchCode: opened.LaunchCode, CodeVerifier: verifier,
	})
	if err != nil {
		t.Fatalf("exchange: %v", err)
	}
	if _, err := manager.StartSession(exchanged.Token, ModeRaw); err != nil {
		t.Fatalf("desktop stream must start with dumpcap only: %v", err)
	}
}

func TestCapacityLimits(t *testing.T) {
	t.Run("per interface", func(t *testing.T) {
		manager, _ := newTestManager(t)
		if _, err := manager.Open(validOpenRequest()); err != nil {
			t.Fatal(err)
		}
		if _, err := manager.Open(validOpenRequest()); !errors.Is(err, ErrInterfaceCapacity) {
			t.Fatalf("per-interface cap: %v", err)
		}
	})
	t.Run("per user", func(t *testing.T) {
		manager, _ := newTestManager(t)
		for index := 0; index < MaxPerUser; index++ {
			request := validOpenRequest()
			request.NodeID = []string{"node-1", "node-2"}[index]
			if _, err := manager.Open(request); err != nil {
				t.Fatalf("open %d: %v", index, err)
			}
		}
		request := validOpenRequest()
		request.NodeID = "node-3"
		if _, err := manager.Open(request); !errors.Is(err, ErrUserCapacity) {
			t.Fatalf("per-user cap: %v", err)
		}
	})
	t.Run("global", func(t *testing.T) {
		manager, _ := newTestManager(t)
		for index := 0; index < MaxActiveCaptures; index++ {
			request := validOpenRequest()
			request.UserID = "user-" + string(rune('A'+index))
			request.NodeID = "node-" + string(rune('A'+index))
			if _, err := manager.Open(request); err != nil {
				t.Fatalf("open %d: %v", index, err)
			}
		}
		request := validOpenRequest()
		request.UserID = "overflow"
		request.NodeID = "overflow"
		if _, err := manager.Open(request); !errors.Is(err, ErrCapacity) {
			t.Fatalf("global cap: %v", err)
		}
	})
	t.Run("active sessions count", func(t *testing.T) {
		manager, _ := newTestManager(t)
		opened, err := manager.Open(validOpenRequest())
		if err != nil {
			t.Fatal(err)
		}
		if _, err := manager.StartSession(opened.Token, ModeRaw); err != nil {
			t.Fatal(err)
		}
		if _, err := manager.Open(validOpenRequest()); !errors.Is(err, ErrInterfaceCapacity) {
			t.Fatalf("active session was not counted: %v", err)
		}
	})
}

func TestOwnerOnlyStopAndInvalidate(t *testing.T) {
	manager, _ := newTestManager(t)
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	session, err := manager.StartSession(opened.Token, ModeRaw)
	if err != nil {
		t.Fatal(err)
	}
	stop := StopRequest{ID: opened.ID, NodeID: "node-1", InterfaceIndex: 0, UserID: "attacker"}
	if err := manager.Stop(stop); !errors.Is(err, ErrOwnership) {
		t.Fatalf("wrong user stopped capture: %v", err)
	}
	stop.NodeID = "node-2"
	if err := manager.Stop(stop); !errors.Is(err, ErrOwnership) {
		t.Fatalf("wrong node stopped capture: %v", err)
	}
	if session.Reason() != "" {
		t.Fatalf("failed stop changed session reason: %q", session.Reason())
	}
	stop.UserID = "user-1"
	stop.NodeID = "node-1"
	if err := manager.Stop(stop); err != nil {
		t.Fatalf("owner stop: %v", err)
	}
	if session.Reason() != EndUser {
		t.Fatalf("reason = %q, want user", session.Reason())
	}
	if err := manager.Stop(stop); !errors.Is(err, ErrNotFound) {
		t.Fatalf("second stop: %v", err)
	}
}

func TestInvalidateNodeAndShutdownStopSessions(t *testing.T) {
	manager, _ := newTestManager(t)
	first, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	session, err := manager.StartSession(first.Token, ModeRaw)
	if err != nil {
		t.Fatal(err)
	}
	manager.InvalidateNode("node-1")
	if session.Reason() != EndNodeStopped {
		t.Fatalf("node invalidation reason = %q", session.Reason())
	}
	manager.InvalidateNode("node-1") // idempotent

	secondRequest := validOpenRequest()
	secondRequest.UserID = "user-2"
	second, err := manager.Open(secondRequest)
	if err != nil {
		t.Fatal(err)
	}
	other, err := manager.StartSession(second.Token, ModeRaw)
	if err != nil {
		t.Fatal(err)
	}
	manager.Shutdown()
	if other.Reason() != EndAgentShutdown {
		t.Fatalf("shutdown reason = %q", other.Reason())
	}
	if globalPending(manager) != 0 {
		t.Fatal("shutdown left pending entries")
	}
}

// MED-32: shutdown stops capture admissions immediately and is idempotent.
func TestManagerShutdownStopsAdmissionsAndIsIdempotent(t *testing.T) {
	manager, _ := newTestManager(t)
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	manager.Shutdown()
	manager.Shutdown()
	if _, err := manager.Open(validOpenRequest()); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("Open after shutdown = %v, want ErrUnavailable", err)
	}
	if _, err := manager.StartSession(opened.Token, ModeRaw); !errors.Is(err, ErrUnavailable) {
		t.Fatalf("StartSession after shutdown = %v, want ErrUnavailable", err)
	}
}

func TestStartSessionAcceptsEitherModeOnce(t *testing.T) {
	manager, _ := newTestManager(t)
	opened, err := manager.Open(validOpenRequest())
	if err != nil {
		t.Fatal(err)
	}
	// The same capability can be redeemed as a WebSocket analyzer stream...
	if _, err := manager.StartSession(opened.Token, ModeAnalyzer); err != nil {
		t.Fatalf("analyzer start: %v", err)
	}
	// ...but never twice, in either mode.
	if _, err := manager.StartSession(opened.Token, ModeRaw); !errors.Is(err, ErrInvalidCapability) {
		t.Fatalf("replay: %v", err)
	}
}
