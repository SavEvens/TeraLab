// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

// newProbeTestReader builds a console reader with queued output and a closable
// session, without a pty or a read goroutine.
func newProbeTestReader(node *Node, chunks ...string) *consoleReader {
	reader := &consoleReader{
		node:    node,
		session: &PTYSession{node: node, done: make(chan struct{})},
		chunks:  make(chan []byte, 16),
		closed:  make(chan struct{}),
	}
	for _, chunk := range chunks {
		reader.chunks <- []byte(chunk)
	}

	return reader
}

func newProbeTestNode() *Node {
	return &Node{
		Spec:        Spec{ID: "node1", Name: "R1", Engine: "iol"},
		Done:        make(chan struct{}),
		consoleDone: make(chan struct{}),
	}
}

func testProbeLogger() *slog.Logger {
	return slog.New(slog.NewTextHandler(io.Discard, nil))
}

// waitProbeDone waits for a probe to finish and fails the test if it is still
// running after the guard. It never sleeps, so completion is event-driven.
func waitProbeDone(t *testing.T, done <-chan struct{}, what string) {
	t.Helper()

	select {
	case <-done:
	case <-time.After(3 * time.Second):
		t.Fatalf("%s did not finish", what)
	}
}

func TestConsoleProbeMarksReadyAndRunsPostBootOnce(t *testing.T) {
	tests := []struct {
		name   string
		chunks []string
	}{
		{
			name:   "prompt alone",
			chunks: []string{"R1#"},
		},
		{
			name:   "prompt followed by chatter",
			chunks: []string{"R1#\r\n%LINK-3-UPDOWN: Interface Ethernet0/0, changed state to up\r\n"},
		},
	}

	for _, test := range tests {
		t.Run(test.name, func(t *testing.T) {
			node := newProbeTestNode()
			var attaches atomic.Int32
			var callbacks atomic.Int32
			probe := &consoleProbe{
				node:       node,
				logger:     testProbeLogger(),
				budget:     time.Second,
				retryDelay: time.Millisecond,
				maxDelay:   time.Millisecond,
				attach: func() (*consoleReader, error) {
					attaches.Add(1)

					return newProbeTestReader(node, test.chunks...), nil
				},
				afterReady: func(*consoleReader) { callbacks.Add(1) },
			}

			done := make(chan struct{})
			go func() {
				defer close(done)
				probe.run(context.Background())
			}()
			waitProbeDone(t, done, "console probe")

			if !node.Ready.Load() {
				t.Fatal("a prompt must mark the node ready")
			}
			if got := callbacks.Load(); got != 1 {
				t.Fatalf("post-boot callback ran %d times, want 1", got)
			}

			// A retry (or a second probe) after readiness must not replay the
			// post-boot step or attach another console session.
			retryDone := make(chan struct{})
			go func() {
				defer close(retryDone)
				probe.run(context.Background())
			}()
			waitProbeDone(t, retryDone, "idle probe after ready")

			if got := callbacks.Load(); got != 1 {
				t.Fatalf("post-boot callback ran %d times after a second probe, want 1", got)
			}
			if got := attaches.Load(); got != 1 {
				t.Fatalf("a ready node attached %d console probes, want 1", got)
			}
		})
	}
}

func TestConsoleProbeRetriesAfterAttemptBudgetExpires(t *testing.T) {
	node := newProbeTestNode()
	var attempts atomic.Int32
	var callbacks atomic.Int32
	var overlapped atomic.Bool
	var previous *consoleReader

	probe := &consoleProbe{
		node:       node,
		logger:     testProbeLogger(),
		budget:     25 * time.Millisecond,
		retryDelay: 5 * time.Millisecond,
		maxDelay:   10 * time.Millisecond,
		attach: func() (*consoleReader, error) {
			attempt := attempts.Add(1)
			if previous != nil {
				select {
				case <-previous.closed:
				default:
					overlapped.Store(true)
				}
			}
			var reader *consoleReader
			if attempt == 1 {
				// The first attempt sees no prompt at all and its budget
				// expires while the node is still running.
				reader = newProbeTestReader(node)
			} else {
				reader = newProbeTestReader(node,
					"R1#\r\n%SYS-5-CONFIG_I: Configured from console by console\r\n")
			}
			previous = reader

			return reader, nil
		},
		afterReady: func(*consoleReader) { callbacks.Add(1) },
	}

	done := make(chan struct{})
	go func() {
		defer close(done)
		probe.run(context.Background())
	}()
	waitProbeDone(t, done, "retrying console probe")

	if !node.Ready.Load() {
		t.Fatal("a later attempt that sees a prompt must make the node ready")
	}
	if got := attempts.Load(); got < 2 {
		t.Fatalf("probe made %d attempts, want at least 2", got)
	}
	if got := callbacks.Load(); got != 1 {
		t.Fatalf("post-boot callback ran %d times, want 1 after retries", got)
	}
	if overlapped.Load() {
		t.Fatal("two probe sessions were attached at the same time")
	}
	select {
	case <-previous.closed:
	default:
		t.Fatal("the probe left a console session attached after readiness")
	}
}

func TestConsoleProbeRetriesAfterAttachFailure(t *testing.T) {
	node := newProbeTestNode()
	var attempts atomic.Int32
	var callbacks atomic.Int32

	probe := &consoleProbe{
		node:       node,
		logger:     testProbeLogger(),
		budget:     time.Second,
		retryDelay: time.Millisecond,
		maxDelay:   time.Millisecond,
		attach: func() (*consoleReader, error) {
			if attempts.Add(1) == 1 {
				return nil, errors.New("node console is not available")
			}

			return newProbeTestReader(node, "R1#"), nil
		},
		afterReady: func(*consoleReader) { callbacks.Add(1) },
	}

	done := make(chan struct{})
	go func() {
		defer close(done)
		probe.run(context.Background())
	}()
	waitProbeDone(t, done, "console probe after attach failure")

	if !node.Ready.Load() {
		t.Fatal("a recovered attach must be allowed to mark the node ready")
	}
	if got := attempts.Load(); got != 2 {
		t.Fatalf("probe made %d attempts, want 2", got)
	}
	if got := callbacks.Load(); got != 1 {
		t.Fatalf("post-boot callback ran %d times, want 1", got)
	}
}

// stopTrigger releases one of the lifecycle signals the probe must observe.
type stopTrigger struct {
	name string
	stop func(node *Node, cancel context.CancelFunc)
}

func probeStopTriggers() []stopTrigger {
	return []stopTrigger{
		{name: "context cancelled", stop: func(_ *Node, cancel context.CancelFunc) { cancel() }},
		{name: "node stopped", stop: func(node *Node, _ context.CancelFunc) { close(node.Done) }},
		{name: "console closed", stop: func(node *Node, _ context.CancelFunc) { close(node.consoleDone) }},
	}
}

func TestConsoleProbeStopsDuringAttemptBudget(t *testing.T) {
	for _, trigger := range probeStopTriggers() {
		t.Run(trigger.name, func(t *testing.T) {
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()

			node := newProbeTestNode()
			var callbacks atomic.Int32
			attached := make(chan struct{})
			var attachedOnce sync.Once
			probe := &consoleProbe{
				node:       node,
				logger:     testProbeLogger(),
				budget:     time.Hour,
				retryDelay: time.Hour,
				maxDelay:   time.Hour,
				attach: func() (*consoleReader, error) {
					attachedOnce.Do(func() { close(attached) })

					return newProbeTestReader(node), nil
				},
				afterReady: func(*consoleReader) { callbacks.Add(1) },
			}

			done := make(chan struct{})
			go func() {
				defer close(done)
				probe.run(ctx)
			}()

			select {
			case <-attached:
			case <-time.After(3 * time.Second):
				t.Fatal("probe did not attach a console session")
			}
			trigger.stop(node, cancel)
			waitProbeDone(t, done, "cancelled probe")

			if node.Ready.Load() {
				t.Fatal("a cancelled probe must not mark the node ready")
			}
			if got := callbacks.Load(); got != 0 {
				t.Fatalf("post-boot callback ran %d times, want 0", got)
			}
		})
	}
}

func TestConsoleProbeStopsDuringRetryBackoff(t *testing.T) {
	for _, trigger := range probeStopTriggers() {
		t.Run(trigger.name, func(t *testing.T) {
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()

			node := newProbeTestNode()
			var callbacks atomic.Int32
			first := make(chan *consoleReader, 1)
			probe := &consoleProbe{
				node:       node,
				logger:     testProbeLogger(),
				budget:     5 * time.Millisecond,
				retryDelay: time.Hour,
				maxDelay:   time.Hour,
				attach: func() (*consoleReader, error) {
					reader := newProbeTestReader(node)
					first <- reader

					return reader, nil
				},
				afterReady: func(*consoleReader) { callbacks.Add(1) },
			}

			done := make(chan struct{})
			go func() {
				defer close(done)
				probe.run(ctx)
			}()

			var reader *consoleReader
			select {
			case reader = <-first:
			case <-time.After(3 * time.Second):
				t.Fatal("probe did not attach a console session")
			}
			select {
			case <-reader.closed:
			case <-time.After(3 * time.Second):
				t.Fatal("probe did not finish the first attempt")
			}

			trigger.stop(node, cancel)
			waitProbeDone(t, done, "probe cancelled during backoff")

			if node.Ready.Load() {
				t.Fatal("a cancelled probe must not mark the node ready")
			}
			if got := callbacks.Load(); got != 0 {
				t.Fatalf("post-boot callback ran %d times, want 0", got)
			}
		})
	}
}
