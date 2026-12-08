// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"encoding/json"
	"os"
	"os/exec"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestInfoReportsReadyOnlyWhileRunning(t *testing.T) {
	manager := testConsoleManager(t)
	node := &Node{
		Spec:  Spec{ID: "node1", Name: "R1", Engine: "iol"},
		State: "running",
	}
	node.Ready.Store(true)

	info := manager.info(node)
	if !info.Ready {
		t.Fatal("a ready running node must report ready")
	}
	data, err := json.Marshal(info)
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(data), `"ready":true`) {
		t.Fatalf("ready must be serialised, got %s", data)
	}

	node.State = "stopped"
	if manager.info(node).Ready {
		t.Fatal("a stopped node must not report ready")
	}
}

func TestPumpPTYReadinessPerEngine(t *testing.T) {
	tests := []struct {
		engine    string
		wantReady bool
	}{
		{engine: "qemu", wantReady: true},
		{engine: "iol", wantReady: false},
		{engine: "vpcs", wantReady: false},
		{engine: "dynamips", wantReady: false},
		// Docker readiness comes from the start-time probe (or the running
		// container when no probe is declared), never from console chatter.
		{engine: "docker", wantReady: false},
	}

	for _, test := range tests {
		t.Run(test.engine, func(t *testing.T) {
			manager := testConsoleManager(t)
			reader, writer, err := os.Pipe()
			if err != nil {
				t.Fatal(err)
			}
			node := &Node{
				Spec:        Spec{ID: "node1", Name: "R1", Engine: test.engine},
				PTY:         reader,
				State:       "running",
				consoleDone: make(chan struct{}),
				subscribers: map[chan []byte]struct{}{},
			}
			manager.nodes["node1"] = node
			go manager.pumpPTY(node)

			if _, err := writer.Write([]byte("booting\r\n")); err != nil {
				t.Fatal(err)
			}

			deadline := time.Now().Add(2 * time.Second)
			for {
				node.historyMu.Lock()
				seen := len(node.history) > 0
				node.historyMu.Unlock()
				if seen {
					break
				}
				if time.Now().After(deadline) {
					t.Fatal("console output was not pumped")
				}
				time.Sleep(5 * time.Millisecond)
			}

			if got := node.Ready.Load(); got != test.wantReady {
				t.Fatalf("Ready = %v, want %v after console output", got, test.wantReady)
			}

			_ = writer.Close()
			select {
			case <-node.consoleDone:
			case <-time.After(2 * time.Second):
				t.Fatal("pump did not stop after pty close")
			}
		})
	}
}

// TestDockerInfoReadyFollowsTheProbe pins the API-visible readiness semantics
// for a container node: a declared probe must succeed before info reports
// ready, and stopping the node still clears it.
func TestDockerInfoReadyFollowsTheProbe(t *testing.T) {
	manager := testConsoleManager(t)
	node := &Node{
		Spec: Spec{
			ID:     "docker-1",
			Name:   "R1",
			Engine: "docker",
			Docker: &DockerOptions{
				ReadyCommand:        []string{"/usr/bin/vtysh", "-c", "show daemons"},
				ReadyTimeoutSeconds: 10,
			},
		},
		State: "running",
	}
	manager.nodes[node.Spec.ID] = node

	if manager.info(node).Ready {
		t.Fatal("a docker node must not report ready before its probe passes")
	}
	node.Ready.Store(true)
	if !manager.info(node).Ready {
		t.Fatal("a docker node must report ready after its probe passes")
	}
	node.State = "stopped"
	if manager.info(node).Ready {
		t.Fatal("a stopped docker node must not report ready")
	}
}

// overlapDetector records writes that enter it while another write is running.
type overlapDetector struct {
	mu      sync.Mutex
	active  int
	overlap int
}

func (d *overlapDetector) Write(buffer []byte) (int, error) {
	d.mu.Lock()
	d.active++
	if d.active > 1 {
		d.overlap++
	}
	d.mu.Unlock()

	time.Sleep(2 * time.Millisecond)

	d.mu.Lock()
	d.active--
	d.mu.Unlock()

	return len(buffer), nil
}

func TestPTYSessionWritesAreSerialised(t *testing.T) {
	node := &Node{}
	detector := &overlapDetector{}
	sessions := []*PTYSession{
		{node: node, writeTo: detector},
		{node: node, writeTo: detector},
	}

	var group sync.WaitGroup
	for _, session := range sessions {
		for index := 0; index < 4; index++ {
			group.Add(1)
			go func(writer *PTYSession) {
				defer group.Done()
				if _, err := writer.Write([]byte("configure terminal\r")); err != nil {
					t.Errorf("write: %v", err)
				}
			}(session)
		}
	}
	group.Wait()

	if detector.overlap != 0 {
		t.Fatalf("%d console writes overlapped", detector.overlap)
	}
}

func TestPTYSessionWriteWithoutTargetFails(t *testing.T) {
	session := &PTYSession{node: &Node{}}

	if _, err := session.Write([]byte("show version\n")); err == nil {
		t.Fatal("writing to a detached session must fail")
	}
}

// TestReadyResetsWhenEngineProcessExits pins the readiness lifecycle: a ready
// node becomes not-ready when its engine process exits, and the lifecycle
// channel closes so a console probe can stop promptly.
func TestReadyResetsWhenEngineProcessExits(t *testing.T) {
	manager := testConsoleManager(t)

	command := exec.Command("true")
	if err := command.Start(); err != nil {
		t.Fatalf("start helper process: %v", err)
	}
	node := &Node{
		Spec:        Spec{ID: "node1", Name: "R1", Engine: "iol"},
		Cmd:         command,
		State:       "running",
		Done:        make(chan struct{}),
		consoleDone: make(chan struct{}),
		subscribers: map[chan []byte]struct{}{},
	}
	manager.nodes[node.Spec.ID] = node
	node.Ready.Store(true)

	manager.wait(node)

	if node.State != "stopped" {
		t.Fatalf("state = %q, want stopped", node.State)
	}
	if node.Ready.Load() {
		t.Fatal("ready must reset when the engine process exits")
	}
	select {
	case <-node.Done:
	default:
		t.Fatal("process exit must close the node lifecycle channel")
	}
}

// TestStartConsoleProbeMarksReadyOnPromptBeforeChatter runs the manager-level
// probe over a real pty stream. The prompt is terminated by a bare carriage
// return (real console output uses CR as well as CRLF) and is followed by
// syslog chatter; a matcher that normalizes CR away only sees one long line.
func TestStartConsoleProbeMarksReadyOnPromptBeforeChatter(t *testing.T) {
	manager := testConsoleManager(t)
	pipeReader, pipeWriter, err := os.Pipe()
	if err != nil {
		t.Fatal(err)
	}
	node := &Node{
		Spec:        Spec{ID: "node1", Name: "R1", Engine: "iol"},
		PTY:         pipeReader,
		State:       "running",
		Done:        make(chan struct{}),
		consoleDone: make(chan struct{}),
		subscribers: map[chan []byte]struct{}{},
	}
	manager.nodes[node.Spec.ID] = node
	go manager.pumpPTY(node)
	t.Cleanup(func() {
		_ = pipeWriter.Close()
		_ = pipeReader.Close()
	})

	var calls atomic.Int32
	callback := make(chan struct{})
	var callbackOnce sync.Once
	manager.startConsoleProbe(node, func(*consoleReader) {
		calls.Add(1)
		callbackOnce.Do(func() { close(callback) })
	})

	if _, err := pipeWriter.Write([]byte(
		"R1#\r%LINK-3-UPDOWN: Interface Ethernet0/0, changed state to up\r\n" +
			"%LINEPROTO-5-UPDOWN: Line protocol on Interface Ethernet0/0, changed state to up\r\n",
	)); err != nil {
		t.Fatal(err)
	}

	select {
	case <-callback:
	case <-time.After(2 * time.Second):
		t.Fatal("a prompt followed by console chatter must mark the console ready")
	}
	if !node.Ready.Load() {
		t.Fatal("the node must report ready after the prompt")
	}
	if got := calls.Load(); got != 1 {
		t.Fatalf("post-boot callback ran %d times, want 1", got)
	}
}
