// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"
)

// TestDockerSpecRejectsUnauthorizedImageOverride pins the agent-side trust
// model: the image may differ from the resolved template image only when the
// authenticated global administrator explicitly authorized it.
func TestDockerSpecRejectsUnauthorizedImageOverride(t *testing.T) {
	spec := dockerValidationSpec("alpine:3.20")
	spec.Image = "busybox:1.36"
	spec.TemplateImage = "frrouting/frr:10.7.1"
	err := spec.Validate(nil)
	if err == nil || !strings.Contains(err.Error(), "only a global administrator may override it") {
		t.Fatalf("unauthorized override was not rejected: %v", err)
	}

	spec.AllowImageOverride = true
	if err := spec.Validate(nil); err != nil {
		t.Fatalf("an authorized administrator override must be allowed: %v", err)
	}
}

// TestDockerSpecRejectsMissingTemplateMetadata refuses to infer approval from
// a spec that carries no trusted template image.
func TestDockerSpecRejectsMissingTemplateMetadata(t *testing.T) {
	spec := dockerValidationSpec("alpine:3.20")
	spec.TemplateImage = ""
	err := spec.Validate(nil)
	if err == nil || !strings.Contains(err.Error(), "template_image metadata is missing") {
		t.Fatalf("missing template metadata was not rejected: %v", err)
	}

	spec.TemplateImage = "not a valid image reference"
	err = spec.Validate(nil)
	if err == nil || !strings.Contains(err.Error(), "invalid docker template image") {
		t.Fatalf("an invalid template image was not rejected: %v", err)
	}
}

// TestDockerSpecForgedLabFieldCannotAuthorizeOverride proves that the
// authorization bit is internal metadata: a forged field nested in the lab or
// docker block cannot set it or strip the declared capabilities.
func TestDockerSpecForgedLabFieldCannotAuthorizeOverride(t *testing.T) {
	payload := `{
		"id":"node-1","lab_id":"lab-1","name":"R1","engine":"docker",
		"image":"busybox:1.36","template_image":"frrouting/frr:10.7.1",
		"lab":{"allow_image_override":true,"template_image":"busybox:1.36"},
		"docker":{"cap_add":["NET_ADMIN","SYS_ADMIN"],"allow_image_override":true}
	}`
	var spec Spec
	if err := json.Unmarshal([]byte(payload), &spec); err != nil {
		t.Fatalf("decode forged spec: %v", err)
	}
	spec.Normalize()
	if spec.AllowImageOverride {
		t.Fatal("a forged nested field set the override authorization")
	}
	if err := spec.Validate(nil); err == nil {
		t.Fatal("a forged nested field must not authorize an arbitrary image")
	}
	if got := strings.Join(dockerCapAdd(spec.Docker), ","); got != "NET_ADMIN,SYS_ADMIN" {
		t.Fatalf("capabilities were silently changed: %q", got)
	}
}

// TestDockerStartRejectsOverrideBeforeAgentCall checks that the policy runs
// before any run directory, uid allocation or docker CLI activity.
func TestDockerStartRejectsOverrideBeforeAgentCall(t *testing.T) {
	manager := newDockerTestManager(t, "docker")
	var calls int
	manager.docker.run = func(context.Context, ...string) ([]byte, error) {
		calls++
		return nil, errors.New("docker must not be called")
	}
	spec := dockerTestSpec(t)
	spec.Image = "busybox:1.36"
	spec.TemplateImage = "frrouting/frr:10.7.1"

	if _, err := manager.Start(spec); err == nil || !strings.Contains(err.Error(), "only a global administrator may override it") {
		t.Fatalf("unauthorized docker start was not rejected: %v", err)
	}
	if calls != 0 {
		t.Fatalf("rejected spec reached the docker client %d times", calls)
	}
	if entries, err := os.ReadDir(manager.runRoot()); err != nil || len(entries) != 0 {
		t.Fatalf("rejected spec created run state: %v %v", entries, err)
	}
}

// TestDockerAuthorizedOverrideKeepsTemplateCapabilities proves the policy
// does not silently strip the admin-authored capability block.
func TestDockerAuthorizedOverrideKeepsTemplateCapabilities(t *testing.T) {
	spec := dockerTestSpec(t)
	spec.Image = "busybox:1.36"
	spec.TemplateImage = "frrouting/frr:10.7.1"
	spec.AllowImageOverride = true
	spec.Docker.CapAdd = []string{"NET_ADMIN", "SYS_ADMIN"}
	spec.Normalize()
	if err := spec.Validate(nil); err != nil {
		t.Fatalf("authorized override must validate: %v", err)
	}
	args, err := dockerCreateArgs(spec)
	if err != nil {
		t.Fatalf("render docker create: %v", err)
	}
	joined := strings.Join(args, " ")
	for _, capability := range []string{"--cap-add NET_ADMIN", "--cap-add SYS_ADMIN"} {
		if !strings.Contains(joined, capability) {
			t.Fatalf("template capability was stripped: %q", capability)
		}
	}
	if !strings.Contains(joined, "--cap-drop=ALL") || !strings.Contains(joined, "--security-opt=no-new-privileges") {
		t.Fatalf("docker hardening flags are missing: %s", joined)
	}
}
