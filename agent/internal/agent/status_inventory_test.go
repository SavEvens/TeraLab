// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package agent

import (
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	"github.com/SavEvens/TeraLab/agent/internal/config"
	"github.com/SavEvens/TeraLab/agent/internal/engine"
	"github.com/SavEvens/TeraLab/agent/internal/network"
	"github.com/SavEvens/TeraLab/agent/internal/system"
)

func statusTestQEMUBinary(t *testing.T) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "qemu-test")
	script := "#!/bin/sh\n" +
		"if [ \"$1\" = \"--version\" ] || [ \"$1\" = \"-v\" ]; then echo 'QEMU test 1.0'; exit 0; fi\n" +
		"exec sleep 30\n"
	if err := os.WriteFile(path, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	return path
}

func statusTestDockerBinary(t *testing.T, nodeID, labID, image string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "docker-test")
	script := `#!/bin/sh
case "$1" in
image) exit 0 ;;
inspect)
  if [ "$2" = "teralab-` + nodeID + `" ]; then
    echo "Error: No such object: $2" >&2
    exit 1
  fi
  echo '[{"Id":"fakeid","Config":{"Image":"` + image + `","Labels":{"teralab.node":"` + nodeID + `","teralab.lab":"` + labID + `"}},"HostConfig":{"Memory":536870912,"NanoCpus":1000000000,"CapAdd":["CHOWN","DAC_OVERRIDE","FSETID","FOWNER","MKNOD","NET_RAW","SETGID","SETUID","SETFCAP","SETPCAP","NET_BIND_SERVICE","SYS_CHROOT","KILL","AUDIT_WRITE"],"CapDrop":["ALL"]},"State":{"Status":"running","Running":true,"Pid":4242,"ExitCode":0},"NetworkSettings":{}}]'
  ;;
create) echo fakeid ;;
cp) cat >/dev/null; exit 0 ;;
start|stop|rm|exec) exit 0 ;;
*) exit 0 ;;
esac
`
	if err := os.WriteFile(path, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	return path
}

func statusServer(t *testing.T, dockerBinary string) (*Server, config.Config) {
	t.Helper()
	cfg := config.Config{
		RunDir:         t.TempDir(),
		StateDir:       t.TempDir(),
		ImagesDir:      t.TempDir(),
		CgroupRoot:     t.TempDir(),
		DisableCgroups: true,
		DisableKVM:     true,
		QEMUBinary:     statusTestQEMUBinary(t),
		QEMUImg:        "/bin/true",
		VPCSBinary:     filepath.Join(t.TempDir(), "missing-vpcs"),
		DynamipsBinary: filepath.Join(t.TempDir(), "missing-dynamips"),
		DockerBinary:   dockerBinary,
		NetworkBackend: network.BackendLinux,
		VMUser:         "teralab-vm",
		AllowRootVM:    true,
	}
	manager := engine.NewManager(cfg, slog.New(slog.NewTextHandler(io.Discard, nil)))
	t.Cleanup(manager.Shutdown)
	return &Server{cfg: cfg, manager: manager}, cfg
}

func requestSystemStatusResult(t *testing.T, server *Server) map[string]any {
	t.Helper()
	recorder := httptest.NewRecorder()
	request := httptest.NewRequest(http.MethodGet, "/v1/system/status", nil)
	server.handleSystemStatus(recorder, request)
	if recorder.Code != http.StatusOK {
		t.Fatalf("status = %d, body = %s", recorder.Code, recorder.Body.String())
	}
	var decoded map[string]any
	if err := json.Unmarshal(recorder.Body.Bytes(), &decoded); err != nil {
		t.Fatalf("decode system status: %v", err)
	}
	if decoded["ok"] != true {
		t.Fatalf("unexpected response: %v", decoded)
	}
	result, ok := decoded["result"].(map[string]any)
	if !ok {
		t.Fatalf("result is not an object: %v", decoded)
	}
	return result
}

func statusNodesByID(t *testing.T, result map[string]any) map[string]map[string]any {
	t.Helper()
	raw, ok := result["nodes"].([]any)
	if !ok {
		t.Fatalf("nodes is not a JSON array: %#v", result["nodes"])
	}
	nodes := make(map[string]map[string]any, len(raw))
	for _, entry := range raw {
		node, ok := entry.(map[string]any)
		if !ok {
			t.Fatalf("node entry is not an object: %#v", entry)
		}
		id, _ := node["id"].(string)
		nodes[id] = node
	}
	return nodes
}

func TestSystemStatusImageInventoryEmpty(t *testing.T) {
	server, _ := statusServer(t, "/bin/false")
	result := requestSystemStatusResult(t, server)
	if got := result["image_inventory_version"]; got != float64(1) {
		t.Fatalf("image_inventory_version = %#v, want 1", got)
	}
	raw, ok := result["nodes"].([]any)
	if !ok {
		t.Fatalf("nodes = %#v, want non-null empty JSON array", result["nodes"])
	}
	if len(raw) != 0 {
		t.Fatalf("empty agent reported nodes: %#v", raw)
	}
}

func TestSystemStatusImageInventoryMixedNodes(t *testing.T) {
	dockerBinary := statusTestDockerBinary(t, "docker-empty", "lab-1", "alpine:3.20")
	server, cfg := statusServer(t, dockerBinary)

	primary := filepath.Join(cfg.ImagesDir, "base.qcow2")
	primaryReal := filepath.Join(cfg.ImagesDir, "base-target.qcow2")
	iso := filepath.Join(cfg.ImagesDir, "boot.iso")
	kernel := filepath.Join(cfg.ImagesDir, "kernel")
	initrd := filepath.Join(cfg.ImagesDir, "initrd")
	extraDisk := filepath.Join(cfg.ImagesDir, "extra.qcow2")
	stoppedImage := filepath.Join(cfg.ImagesDir, "stopped.qcow2")
	for _, path := range []string{primaryReal, iso, kernel, initrd, extraDisk, stoppedImage} {
		if err := os.WriteFile(path, []byte("fixture"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Symlink(primaryReal, primary); err != nil {
		t.Fatal(err)
	}

	mixed := engine.Spec{
		ID:     "qemu-mixed",
		LabID:  "lab-1",
		Name:   "QEMU mixed",
		Engine: "qemu",
		Image:  primary,
		ISO:    iso,
		Kernel: kernel,
		Initrd: initrd,
		Disks: []engine.DiskSpec{
			{Slot: "virtiob", Image: extraDisk},
			{Slot: "virtioc", SizeGB: 5},
		},
	}
	mixed.Normalize()
	if _, err := server.manager.Start(mixed); err != nil {
		t.Fatalf("start mixed qemu: %v", err)
	}

	stopped := engine.Spec{
		ID:     "qemu-stopped",
		LabID:  "lab-1",
		Name:   "QEMU stopped",
		Engine: "qemu",
		Image:  stoppedImage,
	}
	stopped.Normalize()
	if _, err := server.manager.Start(stopped); err != nil {
		t.Fatalf("start stopped qemu: %v", err)
	}
	if err := server.manager.Stop(stopped.ID); err != nil {
		t.Fatalf("stop qemu: %v", err)
	}

	pull := false
	docker := engine.Spec{
		ID:            "docker-empty",
		LabID:         "lab-1",
		Name:          "Docker empty",
		Engine:        "docker",
		Image:         "alpine:3.20",
		TemplateImage: "alpine:3.20",
		Docker:        &engine.DockerOptions{Pull: &pull},
	}
	docker.Normalize()
	if _, err := server.manager.Start(docker); err != nil {
		t.Fatalf("start docker empty: %v", err)
	}

	result := requestSystemStatusResult(t, server)
	if got := result["image_inventory_version"]; got != float64(1) {
		t.Fatalf("image_inventory_version = %#v, want 1", got)
	}
	nodes := statusNodesByID(t, result)
	if len(nodes) != 3 {
		t.Fatalf("status nodes = %d, want 3: %#v", len(nodes), nodes)
	}
	for id, node := range nodes {
		state, _ := node["state"].(string)
		if state != "running" && state != "stopped" {
			t.Fatalf("node %s state = %#v, want running/stopped", id, node["state"])
		}
		if _, ok := node["images"].([]any); !ok {
			t.Fatalf("node %s images = %#v, want JSON array", id, node["images"])
		}
	}

	wantMixed := []string{primaryReal, iso, kernel, initrd, extraDisk}
	var gotMixed []string
	for _, value := range nodes["qemu-mixed"]["images"].([]any) {
		gotMixed = append(gotMixed, value.(string))
	}
	if !reflect.DeepEqual(gotMixed, wantMixed) {
		t.Fatalf("mixed node images = %#v, want %#v", gotMixed, wantMixed)
	}
	wantStopped := []string{stoppedImage}
	var gotStopped []string
	for _, value := range nodes["qemu-stopped"]["images"].([]any) {
		gotStopped = append(gotStopped, value.(string))
	}
	if !reflect.DeepEqual(gotStopped, wantStopped) {
		t.Fatalf("stopped node images = %#v, want %#v", gotStopped, wantStopped)
	}
	if got := nodes["docker-empty"]["images"].([]any); len(got) != 0 {
		t.Fatalf("docker images = %#v, want []", got)
	}

	// The ordinary node status route must not expose host image paths.
	recorder := httptest.NewRecorder()
	request := httptest.NewRequest(http.MethodGet, "/v1/node.status?id=qemu-mixed", nil)
	server.handleNodeStatus(recorder, request)
	if recorder.Code != http.StatusOK {
		t.Fatalf("node status = %d, body = %s", recorder.Code, recorder.Body.String())
	}
	body := recorder.Body.String()
	if strings.Contains(body, `"images"`) || strings.Contains(body, primaryReal) || strings.Contains(body, filepath.Base(primaryReal)) {
		t.Fatalf("node status leaked image inventory paths: %s", body)
	}
}

func TestSystemStatusImageInventoryStoppedUnresolvedYieldsEmpty(t *testing.T) {
	server, cfg := statusServer(t, "/bin/false")
	image := filepath.Join(cfg.ImagesDir, "vanished.qcow2")
	if err := os.WriteFile(image, []byte("fixture"), 0o600); err != nil {
		t.Fatal(err)
	}
	spec := engine.Spec{
		ID:     "qemu-vanish",
		LabID:  "lab-1",
		Name:   "QEMU vanish",
		Engine: "qemu",
		Image:  image,
	}
	spec.Normalize()
	if _, err := server.manager.Start(spec); err != nil {
		t.Fatalf("start qemu: %v", err)
	}
	if err := server.manager.Stop(spec.ID); err != nil {
		t.Fatalf("stop qemu: %v", err)
	}
	if err := os.Remove(image); err != nil {
		t.Fatal(err)
	}
	result := requestSystemStatusResult(t, server)
	if got := result["image_inventory_version"]; got != float64(1) {
		t.Fatalf("stopped unresolved image blocked complete inventory: version=%#v", got)
	}
	nodes := statusNodesByID(t, result)
	raw, ok := nodes["qemu-vanish"]["images"].([]any)
	if !ok {
		t.Fatalf("node inventory entry lacks images list: %#v", nodes["qemu-vanish"])
	}
	if len(raw) != 0 {
		t.Fatalf("stopped node with unresolved image images = %#v, want []", raw)
	}
}

func TestSystemStatusImageInventoryRunningUnresolvedOmitsMarker(t *testing.T) {
	server, cfg := statusServer(t, "/bin/false")
	image := filepath.Join(cfg.ImagesDir, "running-vanish.qcow2")
	if err := os.WriteFile(image, []byte("fixture"), 0o600); err != nil {
		t.Fatal(err)
	}
	spec := engine.Spec{
		ID:     "qemu-running-vanish",
		LabID:  "lab-1",
		Name:   "QEMU running vanish",
		Engine: "qemu",
		Image:  image,
	}
	spec.Normalize()
	if _, err := server.manager.Start(spec); err != nil {
		t.Fatalf("start qemu: %v", err)
	}
	if err := os.Remove(image); err != nil {
		t.Fatal(err)
	}
	result := requestSystemStatusResult(t, server)
	if _, present := result["image_inventory_version"]; present {
		t.Fatalf("running unresolved image still advertised completeness: %#v", result["image_inventory_version"])
	}
}

func TestSystemStatusBuilderFailsClosedOnUnknownNodeState(t *testing.T) {
	status := system.Status{Nodes: []engine.NodeInfo{{
		ID:                     "unknown",
		State:                  "paused",
		Images:                 []string{"/var/lib/teralab/images/qemu/a.qcow2"},
		ImageInventoryComplete: true,
	}}}
	payload := buildSystemStatus(status)
	if payload.ImageInventoryVersion != 0 {
		t.Fatalf("unknown node state advertised inventory completeness: %+v", payload)
	}
	encoded, err := json.Marshal(payload)
	if err != nil {
		t.Fatal(err)
	}
	var decoded map[string]any
	if err := json.Unmarshal(encoded, &decoded); err != nil {
		t.Fatal(err)
	}
	if _, present := decoded["image_inventory_version"]; present {
		t.Fatalf("marker was serialised for unknown node state: %s", encoded)
	}
}
