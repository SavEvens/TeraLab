<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Capture Helper dependency audit

The helper module (`helper/go.mod`) has **no third-party Go dependencies**.
Only the Go standard library is used; the module `go` directive pins the
minimum toolchain version (1.27) and release builds use `-trimpath` with
`CGO_ENABLED=0`. There is no vendored code, no generated binary, and no
network fetch at build time beyond the pinned toolchain.

| Dependency | Type | Version pin | Licence | Notes |
|---|---|---|---|---|
| Go standard library (`crypto/*`, `net/http`, `net`, `os/exec`, `encoding/json`, `log/slog`, `context`, `sync`, `time`) | build/runtime | Go toolchain 1.27+ | BSD-3-Clause (Go) | Provided by the Go distribution, not copied into the repository. |
| desktop Wireshark | external user installation | user-managed, major version 3+ required for `TCP@` | GPL-2.0-or-later | Separate process, discovered locally, never bundled, linked, or installed by the helper. No logo or endorsement. |
| OS signing/notarisation tools (`signtool`, `codesign`, `xcrun notarytool`) | release tooling | platform SDK | platform tools | Invoked by release scripts with environment-provided credentials; no key or certificate committed. |

No dependency adds telemetry, an updater, a service, a browser extension, or a
privileged component. Every helper source file and packaging file carries the
`SPDX-License-Identifier: AGPL-3.0-or-later` header. Audit this table whenever
a dependency is added; an incompatible licence blocks the change under the
project's licensing rules.
