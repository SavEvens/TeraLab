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
	if !strings.Contains(app, `/usr/bin/ditto -c -k --keepParent "$BUNDLE" "$OUTPUT/TeraLab Capture Helper.zip"`) {
		t.Fatal("notarisation must zip the signed bundle with /usr/bin/ditto")
	}
	if !strings.Contains(app, `/usr/bin/xcrun notarytool submit "$OUTPUT/TeraLab Capture Helper.zip"`) {
		t.Fatal("notarisation must submit with /usr/bin/xcrun")
	}
	if !strings.Contains(app, `/usr/bin/codesign --force --deep --sign "$TERALAB_MACOS_SIGNING_IDENTITY" "$BUNDLE"`) {
		t.Fatal("signing must use /usr/bin/codesign")
	}
	for _, override := range []string{"TERALAB_MACOS_DITTO", "TERALAB_MACOS_XCRUN", "TERALAB_MACOS_CODESIGN"} {
		if strings.Contains(app, override) {
			t.Fatalf("production script must not accept test tool-path override %s", override)
		}
	}
	if strings.Contains(app, "ditool") {
		t.Fatal("macOS does not provide /usr/bin/ditool")
	}
}

func TestMacOSBuildAppUsesDittoWithExpectedArguments(t *testing.T) {
	t.Parallel()
	productionScript := readFile(t, "packaging", "helper", "macos", "build-app.sh")
	for _, command := range []string{
		`/usr/bin/codesign --force --deep --sign "$TERALAB_MACOS_SIGNING_IDENTITY" "$BUNDLE"`,
		`/usr/bin/ditto -c -k --keepParent "$BUNDLE" "$OUTPUT/TeraLab Capture Helper.zip"`,
		`/usr/bin/xcrun notarytool submit "$OUTPUT/TeraLab Capture Helper.zip"`,
	} {
		if !strings.Contains(productionScript, command) {
			t.Fatalf("production build script is missing exact command %q", command)
		}
	}

	repository := t.TempDir()
	shimDir := filepath.Join(t.TempDir(), "bin")
	if err := os.MkdirAll(shimDir, 0o755); err != nil {
		t.Fatal(err)
	}
	logPath := filepath.Join(t.TempDir(), "shim.log")
	writeShim := func(name, body string) {
		t.Helper()
		path := filepath.Join(shimDir, name)
		if err := os.WriteFile(path, []byte("#!/bin/sh\nset -eu\n"+body), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	for _, tool := range []string{"codesign", "ditto", "xcrun"} {
		if count := strings.Count(productionScript, "/usr/bin/"+tool); count != 1 {
			t.Fatalf("production script references /usr/bin/%s %d times, want exactly once", tool, count)
		}
	}
	writeShim("ditto", `{
  printf 'ditto'
  for arg in "$@"; do printf '\037%s' "$arg"; done
  printf '\n'
} >> "$SHIM_LOG"
`)
	writeShim("xcrun", `{
  printf 'xcrun'
  for arg in "$@"; do printf '\037%s' "$arg"; done
  printf '\n'
} >> "$SHIM_LOG"
`)
	writeShim("codesign", `{
  printf 'codesign'
  for arg in "$@"; do printf '\037%s' "$arg"; done
  printf '\n'
} >> "$SHIM_LOG"
`)
	writeShim("go", `out=""
previous=""
for arg in "$@"; do
  if [ "$previous" = "-o" ]; then out="$arg"; fi
  previous="$arg"
done
if [ -n "$out" ]; then
  mkdir -p "$(dirname "$out")"
  : > "$out"
fi
printf 'go\n' >> "$SHIM_LOG"
`)

	// Execute only an isolated fixture copy so the production script keeps its
	// fixed /usr/bin tool paths. The fixture copy redirects those paths to the
	// argument-recording shims for this non-macOS host.
	fixtureScript := productionScript
	for _, tool := range []string{"codesign", "ditto", "xcrun"} {
		fixtureScript = strings.ReplaceAll(fixtureScript, "/usr/bin/"+tool, filepath.Join(shimDir, tool))
	}
	scriptPath := filepath.Join(repository, "packaging", "helper", "macos", "build-app.sh")
	infoPath := filepath.Join(repository, "packaging", "helper", "macos", "Info.plist")
	for path, content := range map[string]string{
		scriptPath: fixtureScript,
		infoPath:   readFile(t, "packaging", "helper", "macos", "Info.plist"),
	} {
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(content), 0o755); err != nil {
			t.Fatal(err)
		}
	}
	command := exec.Command("sh", scriptPath)
	environment := make([]string, 0, len(os.Environ())+8)
	for _, entry := range os.Environ() {
		if strings.HasPrefix(entry, "TERALAB_MACOS_") || strings.HasPrefix(entry, "SHIM_LOG=") {
			continue
		}
		environment = append(environment, entry)
	}
	environment = append(environment,
		"PATH="+shimDir+":"+os.Getenv("PATH"),
		"SHIM_LOG="+logPath,
		"TERALAB_MACOS_SIGNING_IDENTITY=",
		"TERALAB_MACOS_NOTARY_PROFILE=test-notary-profile",
	)
	command.Env = environment
	combined, err := command.CombinedOutput()
	if err != nil {
		t.Fatalf("build-app.sh fixture failed: %v\n%s", err, combined)
	}
	rawLog, err := os.ReadFile(logPath)
	if err != nil {
		t.Fatal(err)
	}
	bundle := filepath.Join(repository, "helper", "build", "darwin-app", "TeraLab Capture Helper.app")
	archive := filepath.Join(repository, "helper", "build", "darwin-app", "TeraLab Capture Helper.zip")
	var calls [][]string
	for _, line := range strings.Split(strings.TrimSpace(string(rawLog)), "\n") {
		if line == "" {
			continue
		}
		calls = append(calls, strings.Split(line, "\x1f"))
	}
	wantDitto := []string{"ditto", "-c", "-k", "--keepParent", bundle, archive}
	wantXcrun := []string{"xcrun", "notarytool", "submit", archive, "--keychain-profile", "test-notary-profile", "--wait"}
	var sawDitto, sawXcrun bool
	for _, call := range calls {
		switch call[0] {
		case "ditto":
			sawDitto = true
			if strings.Join(call, "\x1f") != strings.Join(wantDitto, "\x1f") {
				t.Fatalf("ditto arguments = %q, want %q", call, wantDitto)
			}
		case "xcrun":
			sawXcrun = true
			if strings.Join(call, "\x1f") != strings.Join(wantXcrun, "\x1f") {
				t.Fatalf("xcrun arguments = %q, want %q", call, wantXcrun)
			}
		case "codesign":
			t.Fatalf("unsigned build invoked codesign: %q", call)
		}
	}
	if !sawDitto || !sawXcrun {
		t.Fatalf("notarisation calls missing: sawDitto=%v sawXcrun=%v log=%q", sawDitto, sawXcrun, rawLog)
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
