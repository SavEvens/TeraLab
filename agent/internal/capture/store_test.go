// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"errors"
	"fmt"
	"sync"
	"testing"
	"time"
)

func testBinding() Binding {
	return Binding{
		ID:             "0123456789abcdef0123456789abcdef",
		LabID:          "lab-1",
		NodeID:         "node-1",
		UserID:         "user-1",
		InterfaceIndex: 0,
		Mode:           ModeRaw,
		Options:        Options{MaxPackets: 10, MaxBytes: 1024, MaxSeconds: 30, Snaplen: 0},
	}
}

func advanceClock(clock *time.Time, by time.Duration) func() time.Time {
	return func() time.Time { return clock.Add(by) }
}

func TestRawCapabilityExpiryAndSingleUse(t *testing.T) {
	now := time.Unix(1700000000, 0)
	clock := &now
	store := newStoreAt(func() time.Time { return *clock })

	issued, err := store.IssueRaw(testBinding())
	if err != nil {
		t.Fatalf("IssueRaw: %v", err)
	}
	if !validEncodedValue(issued.Capability) || !validCaptureID(issued.ID) {
		t.Fatalf("invalid issued shapes: id=%q capability=%q", issued.ID, issued.Capability)
	}
	got, ok := store.ConsumeRaw(issued.Capability)
	if !ok || got.ID != issued.ID {
		t.Fatalf("first consume failed: %#v %v", got, ok)
	}
	if _, ok := store.ConsumeRaw(issued.Capability); ok {
		t.Fatal("capability was replayed")
	}
	if _, ok := store.ConsumeRaw("not-a-capability"); ok {
		t.Fatal("malformed capability was accepted")
	}

	second, err := store.IssueRaw(testBinding())
	if err != nil {
		t.Fatalf("second IssueRaw: %v", err)
	}
	*clock = now.Add(DefaultTTL + time.Second)
	if _, ok := store.ConsumeRaw(second.Capability); ok {
		t.Fatal("expired capability was accepted")
	}
}

func TestRawCapabilityRevocation(t *testing.T) {
	store := newStoreAt(time.Now)
	binding := testBinding()
	byNode, err := store.IssueRaw(binding)
	if err != nil {
		t.Fatal(err)
	}
	other := binding
	other.ID = "11111111111111111111111111111111"
	other.NodeID = "node-2"
	byUser := binding
	byUser.ID = "22222222222222222222222222222222"
	byUser.UserID = "user-2"
	byCapture := binding
	byCapture.ID = "33333333333333333333333333333333"
	var otherPending, userPending, capturePending Pending
	if otherPending, err = store.IssueRaw(other); err != nil {
		t.Fatal(err)
	}
	if userPending, err = store.IssueRaw(byUser); err != nil {
		t.Fatal(err)
	}
	if capturePending, err = store.IssueRaw(byCapture); err != nil {
		t.Fatal(err)
	}

	store.RevokeNode("node-1")
	if _, ok := store.ConsumeRaw(byNode.Capability); ok {
		t.Fatal("node revocation did not remove the capability")
	}
	if _, ok := store.ConsumeRaw(otherPending.Capability); !ok {
		t.Fatal("node revocation removed another node's capability")
	}
	store.RevokeUser("user-2")
	if _, ok := store.ConsumeRaw(userPending.Capability); ok {
		t.Fatal("user revocation did not remove the capability")
	}
	store.RevokeCapture(byCapture.ID)
	if _, ok := store.ConsumeRaw(capturePending.Capability); ok {
		t.Fatal("capture revocation did not remove the capability")
	}
}

func TestDesktopLaunchBindingAndS256Proof(t *testing.T) {
	store := newStoreAt(time.Now)
	binding := testBinding()
	binding.Mode = ModeAnalyzer
	verifier := "correct-verifier-correct-verifier-correct-verifier-1234"
	challenge := S256Challenge(verifier)

	code, err := store.IssueLaunch(binding, "launch-123456", challenge)
	if err != nil {
		t.Fatalf("IssueLaunch: %v", err)
	}
	if _, err := store.Exchange("launch-123456", code, "wrong-verifier-wrong-verifier-wrong-verifier-1234"); !errors.Is(err, ErrInvalidProof) {
		t.Fatalf("wrong proof: %v", err)
	}
	exchanged, err := store.Exchange("launch-123456", code, verifier)
	if err != nil {
		t.Fatalf("Exchange: %v", err)
	}
	if exchanged.ID != binding.ID || exchanged.UserID != "user-1" || exchanged.NodeID != "node-1" ||
		exchanged.InterfaceIndex != 0 || exchanged.Mode != ModeAnalyzer {
		t.Fatalf("binding was not preserved: %#v", exchanged)
	}
	if !validEncodedValue(exchanged.Capability) {
		t.Fatal("exchange did not issue a valid raw capability")
	}
	if _, ok := store.ConsumeRaw(exchanged.Capability); !ok {
		t.Fatal("exchanged capability cannot be consumed")
	}
	if _, err := store.Exchange("launch-123456", code, verifier); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("launch replay: %v", err)
	}
	if _, ok := store.ConsumeRaw(exchanged.Capability); ok {
		t.Fatal("exchanged capability was replayed")
	}
}

func TestDesktopLaunchExpiryReplayAndFailedProofInvalidation(t *testing.T) {
	now := time.Unix(1700000000, 0)
	clock := &now
	store := newStoreAt(func() time.Time { return *clock })
	binding := testBinding()
	verifier := "valid-verifier-valid-verifier-valid-verifier-0001"
	challenge := S256Challenge(verifier)

	code, err := store.IssueLaunch(binding, "launch-expiring", challenge)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := store.Exchange("launch-expiring", code, "other-verifier-other-verifier-other-verifier-0001"); !errors.Is(err, ErrInvalidProof) {
		t.Fatalf("bad proof: %v", err)
	}
	*clock = now.Add(DefaultTTL + time.Second)
	if _, err := store.Exchange("launch-expiring", code, verifier); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("expired launch: %v", err)
	}

	*clock = now
	code, err = store.IssueLaunch(binding, "launch-failures", challenge)
	if err != nil {
		t.Fatal(err)
	}
	for attempt := 0; attempt < maxLaunchFailures; attempt++ {
		if _, err := store.Exchange("launch-failures", code, "other-verifier-other-verifier-other-verifier-0001"); !errors.Is(err, ErrInvalidProof) {
			t.Fatalf("bad proof %d: %v", attempt, err)
		}
	}
	if _, err := store.Exchange("launch-failures", code, verifier); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("launch should be invalid after repeated failures: %v", err)
	}

	if _, err := store.IssueLaunch(binding, "x", challenge); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("short launch id accepted: %v", err)
	}
	if _, err := store.IssueLaunch(binding, "launch-bad-challenge", "not-a-challenge"); !errors.Is(err, ErrInvalidLaunch) {
		t.Fatalf("bad challenge accepted: %v", err)
	}
}

// Regression for the unsynchronized counts/sweep race. On the parent commit
// counts() iterates s.raw and s.launches without s.mu while other goroutines
// insert/delete entries, so -race reports a data race and the runtime can
// abort with "concurrent map iteration and map write".
func TestProbeCountsSweepRace(t *testing.T) {
	store := newStoreAt(time.Now)
	const readers, writers = 8, 8
	stop := make(chan struct{})
	var wg sync.WaitGroup
	for index := 0; index < readers; index++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for {
				select {
				case <-stop:
					return
				default:
					store.counts("user-1", "node-1", 0)
				}
			}
		}()
	}
	for index := 0; index < writers; index++ {
		wg.Add(1)
		go func(worker int) {
			defer wg.Done()
			verifier := fmt.Sprintf("race-verifier-race-verifier-race-verifier-%04d", worker)
			challenge := S256Challenge(verifier)
			for attempt := 0; attempt < 250; attempt++ {
				binding := testBinding()
				binding.ID = fmt.Sprintf("%032x", worker*1000+attempt)
				if issued, err := store.IssueRaw(binding); err == nil && attempt%2 == 0 {
					store.ConsumeRaw(issued.Capability)
				}
				if attempt%7 == 0 {
					store.Cleanup()
				}
				launchID := fmt.Sprintf("launch-race-%d-%d", worker, attempt)
				if code, err := store.IssueLaunch(binding, launchID, challenge); err == nil {
					_, _ = store.Exchange(launchID, code, verifier)
				}
			}
		}(index)
	}
	time.Sleep(60 * time.Millisecond)
	close(stop)
	wg.Wait()
}

func TestStorePendingBounds(t *testing.T) {
	store := newStoreAt(time.Now)
	for index := 0; index < MaxPendingEntries; index++ {
		binding := testBinding()
		binding.ID = captureIDForTest(index)
		if _, err := store.IssueRaw(binding); err != nil {
			t.Fatalf("issue %d: %v", index, err)
		}
	}
	binding := testBinding()
	binding.ID = "ffffffffffffffffffffffffffffffff"
	if _, err := store.IssueRaw(binding); !errors.Is(err, ErrCapacity) {
		t.Fatalf("global pending cap not enforced: %v", err)
	}
	store.Cleanup()
}

func captureIDForTest(index int) string {
	return fmt.Sprintf("%032x", index)
}
