<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab Capture Helper client packaging

This directory contains **metadata and scripts only** for the separate,
per-user TeraLab Capture Helper. No installer, binary, signature, certificate
or signing key is stored here. Generated artifacts go to `helper/build/`
(ignored by the repository).

The helper is optional, runs without elevated privileges, and is not a browser
extension, Windows service, root daemon, setuid/setcap program, or privileged
helper. Wireshark is a separate user installation and is never bundled.

## Build

From the repository root (Go 1.27+, standard library only):

```sh
sh packaging/helper/build.sh                 # all targets
GOOS=windows GOARCH=amd64 sh packaging/helper/build.sh
GOOS=darwin GOARCH=arm64 sh packaging/helper/build.sh
GOOS=linux GOARCH=amd64 sh packaging/helper/build.sh
```

`build.sh` writes to `helper/build/<os>-<arch>/`. It never signs or publishes.

## Per-user installers

- `windows/install.ps1` / `windows/uninstall.ps1`: current-user install into
  `%LOCALAPPDATA%\TeraLab\CaptureHelper`, optional current-user Startup entry,
  no service and no administrator requirement.
- `macos/build-app.sh`, `macos/install-user.sh`, `macos/uninstall.sh`,
  `macos/Info.plist`, `macos/launchagent.plist`: per-user `.app` bundle,
  optional LaunchAgent in `~/Library/LaunchAgents`, signing/notarisation from
  environment-provided credentials only.
- `linux/install-user.sh`, `linux/uninstall-user.sh`,
  `linux/teralab-capture-helper.service`: per-user binary in `~/.local/bin`,
  optional `systemd --user` unit, no root service, setuid, setcap or sudo.

Signing identities and notarisation credentials are supplied by the release
environment (`TERALAB_MACOS_SIGNING_IDENTITY`, `TERALAB_MACOS_NOTARY_PROFILE`,
`TERALAB_WINDOWS_SIGNING_CERT`). They are never committed, logged or embedded
in an artifact by these scripts.

## Updates and source offer

Updates are manual or package-manager driven. There is no update beacon,
auto-updater, telemetry or phone-home. Helper source and build instructions
are published with the corresponding TeraLab source offer.
