// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"context"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"reflect"
	"strconv"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/SavEvens/TeraLab/agent/internal/capture"
	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"github.com/SavEvens/TeraLab/agent/internal/token"
)

// TestMain lets this package's test binary stand in for the capture exec
// wrapper so server shutdown tests can run a harmless unprivileged child.
func TestMain(m *testing.M) {
	if len(os.Args) > 1 && os.Args[1] == capture.ExecSubcommand {
		if err := capture.RunExec(os.Args[2:]); err != nil {
			os.Exit(1)
		}
		os.Exit(0)
	}
	os.Exit(m.Run())
}

type serverShutdownResolver struct {
	target engine.CaptureTarget
}

func (r *serverShutdownResolver) CaptureTarget(nodeID string, _ int) (engine.CaptureTarget, error) {
	target := r.target
	target.NodeID = nodeID
	return target, nil
}

func (r *serverShutdownResolver) TouchCaptureActivity(string) {}

func completePID(raw []byte) (int, bool) {
	if len(raw) < 2 || raw[len(raw)-1] != '\n' {
		return 0, false
	}
	digits := raw[:len(raw)-1]
	for _, digit := range digits {
		if digit < '0' || digit > '9' {
			return 0, false
		}
	}
	pid, err := strconv.Atoi(string(digits))
	if err != nil || pid <= 0 {
		return 0, false
	}
	return pid, true
}

// waitForFile waits for the shell-created pid file to contain one complete,
// newline-terminated positive pid rather than merely existing (the shell opens
// and truncates the file before writing the pid).
func waitForFile(t *testing.T, path string, timeout time.Duration) {
	t.Helper()
	deadline := time.Now().Add(timeout)
	for {
		if raw, err := os.ReadFile(path); err == nil {
			if _, ok := completePID(raw); ok {
				return
			}
		}
		if !time.Now().Before(deadline) {
			t.Fatalf("file %s did not contain a complete positive pid before deadline", path)
		}
		time.Sleep(10 * time.Millisecond)
	}
}

// Regression: shell `echo $$ > file` creates/truncates the pid file before
// writing. waitForFile must not accept empty, partial or invalid content.
func TestWaitForFileRequiresCompletePositivePID(t *testing.T) {
	cases := []struct {
		name    string
		initial string
	}{
		{name: "empty file", initial: ""},
		{name: "partial digits without newline", initial: "123"},
		{name: "non numeric", initial: "not-a-pid\n"},
		{name: "zero pid", initial: "0\n"},
	}
	for _, testCase := range cases {
		t.Run(testCase.name, func(t *testing.T) {
			path := filepath.Join(t.TempDir(), "dumpcap.pid")
			if err := os.WriteFile(path, []byte(testCase.initial), 0o600); err != nil {
				t.Fatal(err)
			}
			done := make(chan struct{})
			go func() {
				defer close(done)
				waitForFile(t, path, 2*time.Second)
			}()
			select {
			case <-done:
				t.Fatalf("waitForFile accepted incomplete/invalid pid %q", testCase.initial)
			case <-time.After(100 * time.Millisecond):
			}
			if err := os.WriteFile(path, []byte("4242\n"), 0o600); err != nil {
				t.Fatal(err)
			}
			select {
			case <-done:
			case <-time.After(2 * time.Second):
				t.Fatal("waitForFile did not return after a complete positive pid")
			}
		})
	}
}

// Regression MED-32: cancelling the agent must stop admissions and cancel
// active captures before waiting on HTTP shutdown, so a live raw stream does
// not stall the 5s shutdown context or skip workdir/process cleanup.
func TestAgentShutdownCancelsActiveCapturePromptly(t *testing.T) {
	parent := t.TempDir()
	t.Setenv("TMPDIR", parent)
	pidFile := filepath.Join(parent, "dumpcap.pid")
	dumpcap := filepath.Join(parent, "dumpcap")
	script := fmt.Sprintf("#!/bin/sh\nprintf 'HEADER!'\necho $$ > '%s'\ntrap 'exit 0' INT TERM\nwhile :; do sleep 0.02; done\n", pidFile)
	if err := os.WriteFile(dumpcap, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	tshark := filepath.Join(parent, "tshark")
	if err := os.WriteFile(tshark, []byte("#!/bin/sh\nexit 0\n"), 0o755); err != nil {
		t.Fatal(err)
	}

	logger := slog.New(slog.NewTextHandler(io.Discard, nil))
	resolver := &serverShutdownResolver{target: engine.CaptureTarget{
		LabID:  "lab-1",
		NodeID: "node-1",
		LabUID: uint32(os.Geteuid()),
		LabGID: uint32(os.Getegid()),
	}}
	captureManager := capture.NewManager(capture.Config{
		Dumpcap:  dumpcap,
		TShark:   tshark,
		Resolver: resolver,
		Logger:   logger,
	})
	t.Cleanup(captureManager.Shutdown)

	frontAddr, err := freeLoopbackAddr()
	if err != nil {
		t.Fatal(err)
	}
	cfg := config.Config{
		SocketPath:            filepath.Join(parent, "s"),
		SocketGID:             -1,
		SocketMode:            0o600,
		ConsoleAddr:           frontAddr,
		ConsoleAllowedOrigins: []string{"http://capture.test"},
		RunDir:                filepath.Join(parent, "run"),
		StateDir:              filepath.Join(parent, "state"),
		ImagesDir:             filepath.Join(parent, "images"),
		VMUser:                "teralab-vm",
		NetworkBackend:        "linux",
		DisableCgroups:        true,
	}
	server := &Server{
		cfg:     cfg,
		logger:  logger,
		manager: engine.NewManager(cfg, logger),
		tokens:  token.New(),
		capture: captureManager,
	}

	runCtx, cancelRun := context.WithCancel(context.Background())
	defer cancelRun()
	runResult := make(chan error, 1)
	go func() { runResult <- server.Run(runCtx) }()

	deadline := time.Now().Add(3 * time.Second)
	for {
		select {
		case err := <-runResult:
			t.Fatalf("server exited before becoming ready: %v", err)
		default:
		}
		connection, dialErr := net.DialTimeout("tcp", frontAddr, 50*time.Millisecond)
		if dialErr == nil {
			_ = connection.Close()
			break
		}
		if time.Now().After(deadline) {
			t.Fatalf("server listener did not start: %v", dialErr)
		}
		time.Sleep(10 * time.Millisecond)
	}

	opened, err := captureManager.Open(capture.OpenRequest{
		LabID: "lab-1", NodeID: "node-1", InterfaceIndex: 0, UserID: "user-1",
	})
	if err != nil {
		t.Fatalf("open capture: %v", err)
	}
	requestCtx, cancelRequest := context.WithCancel(context.Background())
	defer cancelRequest()
	request, err := http.NewRequestWithContext(requestCtx, http.MethodPost,
		"http://"+frontAddr+capture.StreamPath, nil)
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set(capture.StreamHeader, opened.Token)
	response, err := http.DefaultClient.Do(request)
	if err != nil {
		t.Fatalf("start raw capture: %v", err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		t.Fatalf("capture status = %d, want 200", response.StatusCode)
	}
	header := make([]byte, len("HEADER!"))
	if _, err := io.ReadFull(response.Body, header); err != nil {
		t.Fatalf("read capture header: %v", err)
	}
	waitForFile(t, pidFile, 2*time.Second)
	rawPID, err := os.ReadFile(pidFile)
	if err != nil {
		t.Fatal(err)
	}
	var pid int
	if _, err := fmt.Sscanf(string(rawPID), "%d", &pid); err != nil || pid <= 0 {
		t.Fatalf("parse dumpcap pid %q: %v", rawPID, err)
	}
	t.Cleanup(func() {
		if pid > 0 {
			_ = syscall.Kill(-pid, syscall.SIGKILL)
			_ = syscall.Kill(pid, syscall.SIGKILL)
		}
	})

	started := time.Now()
	cancelRun()
	select {
	case runErr := <-runResult:
		if runErr != nil {
			t.Fatalf("server Run: %v", runErr)
		}
	case <-time.After(8 * time.Second):
		t.Fatal("server did not shut down within 8s")
	}
	elapsed := time.Since(started)
	if elapsed > 2*time.Second {
		t.Fatalf("server shutdown took %s with an active capture, want prompt cancellation", elapsed)
	}
	waitForCondition := time.Now().Add(time.Second)
	for {
		if err := syscall.Kill(pid, 0); err == nil {
			if time.Now().After(waitForCondition) {
				t.Fatalf("capture child %d survived agent shutdown", pid)
			}
			time.Sleep(10 * time.Millisecond)
			continue
		}
		break
	}
	workdir := filepath.Join(parent, "teralab-capture", "capture-"+opened.ID)
	if _, err := os.Lstat(workdir); !os.IsNotExist(err) {
		t.Fatalf("capture workdir was not cleaned after shutdown: %v", err)
	}
}

type shutdownRecorder struct {
	mu    sync.Mutex
	steps []string
}

func (r *shutdownRecorder) add(step string) {
	r.mu.Lock()
	r.steps = append(r.steps, step)
	r.mu.Unlock()
}

func (r *shutdownRecorder) snapshot() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return append([]string(nil), r.steps...)
}

type fakeCaptureLifecycle struct{ recorder *shutdownRecorder }

func (f *fakeCaptureLifecycle) Shutdown() { f.recorder.add("capture.Shutdown") }

type fakeGatewayLifecycle struct {
	name     string
	recorder *shutdownRecorder
}

func (f *fakeGatewayLifecycle) StopAdmissions() {
	f.recorder.add(f.name + ".StopAdmissions")
}
func (f *fakeGatewayLifecycle) Shutdown(context.Context) error {
	f.recorder.add(f.name + ".Shutdown")
	return nil
}

type fakeAPIShutdown struct{ recorder *shutdownRecorder }

func (f *fakeAPIShutdown) Shutdown(context.Context) error {
	f.recorder.add("api.Shutdown")
	return nil
}

type fakeEngineLifecycle struct{ recorder *shutdownRecorder }

func (f *fakeEngineLifecycle) Shutdown() { f.recorder.add("engine.Shutdown") }

func TestShutdownResourcesStopsAdmissionsAndCancelsBeforeHTTPServers(t *testing.T) {
	recorder := &shutdownRecorder{}
	shutdownResources(
		context.Background(),
		&fakeCaptureLifecycle{recorder: recorder},
		&fakeGatewayLifecycle{name: "stream", recorder: recorder},
		&fakeGatewayLifecycle{name: "console", recorder: recorder},
		&fakeAPIShutdown{recorder: recorder},
		&fakeEngineLifecycle{recorder: recorder},
	)
	want := []string{
		"capture.Shutdown",
		"stream.StopAdmissions",
		"console.StopAdmissions",
		"api.Shutdown",
		"stream.Shutdown",
		"console.Shutdown",
		"engine.Shutdown",
	}
	if got := recorder.snapshot(); !reflect.DeepEqual(got, want) {
		t.Fatalf("shutdown order = %v, want %v", got, want)
	}
}
