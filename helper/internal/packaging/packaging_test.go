// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Package packaging contains metadata and static assertions for the separate
// per-user helper packages. No installer is executed and no artifact is built
// into the repository.
package packaging

import (
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

func packageRoot(t *testing.T) string {
	t.Helper()
	_, file, _, ok := runtime.Caller(0)
	if !ok {
		t.Fatal("cannot locate test source")
	}
	return filepath.Clean(filepath.Join(filepath.Dir(file), "..", "..", ".."))
}

func readFile(t *testing.T, parts ...string) string {
	t.Helper()
	path := filepath.Join(append([]string{packageRoot(t)}, parts...)...)
	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("read %s: %v", path, err)
	}
	return string(data)
}

var expectedFiles = [][]string{
	{"packaging", "helper", "README.md"},
	{"packaging", "helper", "build.sh"},
	{"packaging", "helper", "windows", "metadata.json"},
	{"packaging", "helper", "windows", "install.ps1"},
	{"packaging", "helper", "windows", "uninstall.ps1"},
	{"packaging", "helper", "macos", "metadata.json"},
	{"packaging", "helper", "macos", "Info.plist"},
	{"packaging", "helper", "macos", "launchagent.plist"},
	{"packaging", "helper", "macos", "build-app.sh"},
	{"packaging", "helper", "macos", "install-user.sh"},
	{"packaging", "helper", "macos", "uninstall.sh"},
	{"packaging", "helper", "linux", "metadata.json"},
	{"packaging", "helper", "linux", "teralab-capture-helper.service"},
	{"packaging", "helper", "linux", "install-user.sh"},
	{"packaging", "helper", "linux", "uninstall-user.sh"},
}

func TestMetadataFilesCarrySPDXHeaders(t *testing.T) {
	t.Parallel()
	for _, parts := range expectedFiles {
		body := readFile(t, parts...)
		if !strings.Contains(body, "SPDX-License-Identifier") || !strings.Contains(body, "AGPL-3.0-or-later") {
			t.Errorf("%v is missing the AGPL-3.0-or-later SPDX header", parts)
		}
	}
}

func TestPerUserStartupMetadata(t *testing.T) {
	t.Parallel()
	windows := readFile(t, "packaging", "helper", "windows", "install.ps1")
	if !strings.Contains(windows, "$Startup") || !strings.Contains(windows, "$env:LOCALAPPDATA") ||
		!strings.Contains(windows, "IsInRole") {
		t.Fatal("Windows installer must be optional-startup, current-user and non-elevated")
	}
	macOS := readFile(t, "packaging", "helper", "macos", "install-user.sh")
	launchAgent := readFile(t, "packaging", "helper", "macos", "launchagent.plist")
	if !strings.Contains(macOS, "TERALAB_HELPER_STARTUP") || !strings.Contains(macOS, "$HOME/Library/LaunchAgents") ||
		!strings.Contains(launchAgent, "com.teralab.capture-helper") {
		t.Fatal("macOS startup must be an optional per-user LaunchAgent")
	}
	unit := readFile(t, "packaging", "helper", "linux", "teralab-capture-helper.service")
	linux := readFile(t, "packaging", "helper", "linux", "install-user.sh")
	if !strings.Contains(unit, "WantedBy=default.target") || !strings.Contains(linux, "systemctl --user") ||
		!strings.Contains(linux, "foreground command") {
		t.Fatal("Linux startup must be optional systemd --user with a documented foreground command")
	}
}

func TestNoPrivilegedServiceOrSigningKeys(t *testing.T) {
	t.Parallel()
	forbidden := map[string]string{
		"windows/install.ps1":             "New-Service",
		"windows/install.ps1 (sc)":        "sc.exe",
		"windows/install.ps1 (elevation)": "Start-Process -Verb RunAs",
		"linux/service (root)":            "User=root",
		"linux/service (setuid)":          "setuid",
		"linux/service (setcap)":          "setcap",
		"linux/install (sudo)":            "sudo ",
		"macos/install (sudo)":            "sudo ",
	}
	files := map[string]string{
		"windows/install.ps1":             readFile(t, "packaging", "helper", "windows", "install.ps1"),
		"windows/install.ps1 (sc)":        readFile(t, "packaging", "helper", "windows", "install.ps1"),
		"windows/install.ps1 (elevation)": readFile(t, "packaging", "helper", "windows", "install.ps1"),
		"linux/service (root)":            readFile(t, "packaging", "helper", "linux", "teralab-capture-helper.service"),
		"linux/service (setuid)":          readFile(t, "packaging", "helper", "linux", "teralab-capture-helper.service"),
		"linux/service (setcap)":          readFile(t, "packaging", "helper", "linux", "teralab-capture-helper.service"),
		"linux/install (sudo)":            readFile(t, "packaging", "helper", "linux", "install-user.sh"),
		"macos/install (sudo)":            readFile(t, "packaging", "helper", "macos", "install-user.sh"),
	}
	for name, body := range files {
		if strings.Contains(strings.ToLower(body), strings.ToLower(forbidden[name])) {
			t.Errorf("%s contains privileged marker %q", name, forbidden[name])
		}
	}
	for _, parts := range expectedFiles {
		body := readFile(t, parts...)
		lower := strings.ToLower(body)
		for _, marker := range []string{"-----begin private key-----", ".pfx", ".p12", "api_key="} {
			if strings.Contains(lower, marker) {
				t.Errorf("%v contains signing material %q", parts, marker)
			}
		}
	}
	app := readFile(t, "packaging", "helper", "macos", "build-app.sh")
	if !strings.Contains(app, "TERALAB_MACOS_SIGNING_IDENTITY") || !strings.Contains(app, "TERALAB_MACOS_NOTARY_PROFILE") {
		t.Fatal("macOS signing/notarisation must come from the environment")
	}
	if !strings.Contains(app, "ditool -c -k") {
		t.Fatal("notarisation must submit a zip of the signed bundle")
	}
}

func TestUninstallAndManualUpdates(t *testing.T) {
	t.Parallel()
	for _, osName := range []string{"windows", "macos", "linux"} {
		metadata := readFile(t, "packaging", "helper", osName, "metadata.json")
		var parsed struct {
			Uninstall string `json:"uninstall"`
			Update    string `json:"update"`
			Artifact  string `json:"artifact"`
		}
		if err := json.Unmarshal([]byte(metadata), &parsed); err != nil {
			t.Fatal(err)
		}
		if parsed.Uninstall == "" || parsed.Artifact == "" || !strings.Contains(parsed.Update, "manual") {
			t.Errorf("%s metadata must document uninstall, artifact and manual update", osName)
		}
		body := readFile(t, "packaging", "helper", osName, parsed.Uninstall)
		if !strings.Contains(strings.ToLower(body), "remov") &&
			!strings.Contains(strings.ToLower(body), "remove-item") {
			t.Errorf("%s uninstall script does not remove current-user files", osName)
		}
	}
	readme := readFile(t, "packaging", "helper", "README.md")
	if !strings.Contains(readme, "no update beacon") || !strings.Contains(readme, "source offer") {
		t.Fatal("packaging docs must state manual updates and source offer")
	}
}

func TestCrossPlatformBuilds(t *testing.T) {
	t.Parallel()
	goBinary, err := exec.LookPath("go")
	if err != nil {
		t.Skip("Go toolchain is not available")
	}
	root := packageRoot(t)
	cases := []struct{ goos, goarch, name string }{
		{"windows", "amd64", "teralab-capture-helper.exe"},
		{"darwin", "arm64", "teralab-capture-helper"},
		{"linux", "amd64", "teralab-capture-helper"},
	}
	for _, tc := range cases {
		t.Run(tc.goos+"/"+tc.goarch, func(t *testing.T) {
			t.Parallel()
			output := filepath.Join(t.TempDir(), tc.name)
			command := exec.Command(goBinary, "build", "-trimpath", "-o", output, "./cmd/teralab-capture-helper")
			command.Dir = filepath.Join(root, "helper")
			command.Env = append(os.Environ(), "GOOS="+tc.goos, "GOARCH="+tc.goarch, "CGO_ENABLED=0")
			if combined, err := command.CombinedOutput(); err != nil {
				t.Fatalf("cross-build failed: %v\n%s", err, combined)
			}
			info, err := os.Stat(output)
			if err != nil || info.Size() == 0 {
				t.Fatalf("artifact missing or empty: %v", err)
			}
		})
	}
}

func TestBuildOutputsAreIgnored(t *testing.T) {
	t.Parallel()
	script := readFile(t, "packaging", "helper", "build.sh")
	if !strings.Contains(script, "$MODULE_DIR/build/") {
		t.Fatal("build script must write to helper/build/")
	}
	gitignore, err := os.ReadFile(filepath.Join(packageRoot(t), ".gitignore"))
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(gitignore), "\nbuild/") {
		t.Fatal("helper build output directory must stay ignored")
	}
}
