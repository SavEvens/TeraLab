<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab v1.7-dev software bill of materials

This inventory covers distributed TeraLab code and its direct dependencies,
including the v1.7 remote MCP server dependency graph.

QEMU, Dynamips, IOL/IOUtools, VPCS, Open vSwitch, Docker, and the kernel are
separate programs; none is linked into the AGPLv3 TeraLab code.

## First-party code

| Component | Licence | Notes |
|---|---|---|
| TeraLab (api, agent, ui, scripts, docs) | AGPL-3.0-or-later | New code |
| UNetLab-derived PHP/HTML files | BSD-3-Clause | Notices retained; modifications marked |
| Legacy templates and assets | BSD-3-Clause | Repaired/templated where noted |

## PHP runtime dependencies (`api/composer.lock`)

| Package | Licence | Use |
|---|---|---|
| slim/slim, slim/psr7 | MIT | HTTP app and PSR-7 |
| php-di/php-di | MIT | Container |
| monolog/monolog | MIT | Logging |
| symfony/yaml | MIT | Built-in/custom template parsing |
| psr/http-message, psr/http-factory, psr/http-server-handler, psr/http-server-middleware, psr/container, psr/log | MIT | PSR interfaces |
| mcp/sdk v0.10.0 | Apache-2.0 (with historical MIT portions; see bundled LICENSE; bundled docs contributions CC-BY-4.0) | Official PHP MCP SDK for the remote MCP server (`2026-07-28` stateless Streamable HTTP) |
| opis/json-schema, opis/string, opis/uri | Apache-2.0 | JSON Schema validation used by `mcp/sdk` |
| php-http/discovery | MIT | PSR-17/18 discovery used by `mcp/sdk` |
| phpdocumentor/reflection-docblock, phpdocumentor/type-resolver, phpdocumentor/reflection-common, phpstan/phpdoc-parser | MIT | DocBlock/schema reflection used by `mcp/sdk` |
| doctrine/deprecations, webmozart/assert | MIT | Transitive dependencies of phpdocumentor |
| psr/clock, psr/event-dispatcher, psr/http-client | MIT | Transitive PSR interfaces used by `mcp/sdk` |
| symfony/uid, symfony/polyfill-uuid | MIT | UUID values used by `mcp/sdk` |
| nikic/fast-route | BSD-3-Clause | Routing |
| fig/http-message-util | MIT | HTTP utilities |
| ralouphie/getallheaders | MIT | Header polyfill |
| phpstan/phpstan (dev) | MIT | Static analysis |
| phpunit/phpunit and dependencies (dev) | BSD-3-Clause / MIT | Tests |

Exact versions and hashes: `api/composer.lock`.

## Go agent dependencies (`agent/go.mod`)

| Module | Licence | Use |
|---|---|---|
| github.com/creack/pty v1.1.24 | MIT | PTY consoles |
| github.com/gorilla/websocket v1.5.4-0.20240701034025-d67f41855da4 | BSD-2-Clause | Console gateway; upgraded from v1.5.3 and pinned to the GO-2026-6278 fix commit |
| golang.org/x/net v0.63.0 | BSD-3-Clause | Indirect dependency added by the pinned gorilla/websocket (HTTP proxy dialer) |
| golang.org/x/sys v0.50.0 | BSD-3-Clause | TUN/TAP ioctls |

## Capture helper dependencies (`helper/go.mod`, separate module)

The optional per-user desktop helper is a separate Go module
(`github.com/SavEvens/TeraLab/helper`, Go 1.27) with **no third-party Go
dependencies** (standard library only). It is not part of the server package
and never links into the AGPL agent.

| Component | Licence | Use |
|---|---|---|
| TeraLab Capture Helper (`helper/`) | AGPL-3.0-or-later | Optional unprivileged desktop application |
| Go standard library (build/runtime) | BSD-3-Clause | Stdlib only; `helper/go.mod` has no `require` entries |

Helper packaging is metadata/scripts only under `packaging/helper/`. Generated
binaries and installers go to the ignored `helper/build/` directory and are not
distributed with the server `.deb`. Per-user Windows/macOS/Linux installers and
optional startup entries are described in `packaging/helper/README.md`; signing
and notarisation credentials come from the release environment and are never
committed. Wireshark is a separate user-installed program under GPL-2.0, is not
bundled with the helper, and no Wireshark artwork or logo is imported.

## UI dependencies (`ui/package-lock.json`)

| Package | Licence | Use |
|---|---|---|
| vue, vue-router | MIT | SPA shell and routing |
| @vue-flow/core, background, controls, minimap | MIT | Topology canvas |
| @xterm/xterm, @xterm/addon-fit | MIT | Telnet console |
| @novnc/novnc | MPL-2.0 | VNC console client (unmodified, source available upstream) |
| vite, @vitejs/plugin-vue, @vue/test-utils | MIT | Build/test tooling |
| jsdom 27.4.0 (upgraded from 26.1.0; range `^27.1.0`) with parse5 8.1.1 | MIT; updated test-only transitive graph also uses MIT-0, BSD-2-Clause, BSD-3-Clause, BlueOak-1.0.0 and CC0-1.0 | Patched test-only DOM for Vitest for GHSA-wp8c-jm64-5g84; not shipped |
| vitest 5.1.2 (upgraded from 3.2.0) | MIT | Unit test runner (dev/test only) |
| playwright-core | Apache-2.0 | Browser E2E (dev/test only) |
| ws 8.23.4 (patched from 8.23.0; range `^8.18.0`) | MIT | Mock WebSocket in E2E (dev/test only); current dev advisories fixed |
| js-beautify 2.0.3 (transitive, dev/test) with `editorconfig` 4.0.1, `glob` 15.0.21 and `minimatch` 11.0.33 overrides | MIT | Patched transitive test-tool graph (including `minimatch` GHSA-p9q2-3w37-w9wr and current `glob` advisories); `@isaacs/nonrecursive-glob-match` 1.1.15 and `path-scurry` 4.1.8 are BlueOak-1.0.0, `brace-expansion` 5.1.6 is MIT; `minipass` removed; not shipped |

The jsdom 27.4.0 update adds the test-only transitive packages
`@acemir/cssom` (MIT), `@asamuzakjp/dom-selector` and
`@asamuzakjp/nwsapi` (MIT), `bidi-js` (MIT), `css-tree` (MIT),
`@exodus/bytes` (MIT), `@csstools/css-syntax-patches-for-csstree` (MIT-0),
`require-from-string` (MIT), `data-urls`'s `whatwg-mimetype` 5.0.0 (MIT) and
`mdn-data` (CC0-1.0), and updates its CSS, URL and cookie helpers under MIT,
MIT-0, BSD-2-Clause, BSD-3-Clause and BlueOak-1.0.0. These packages are
dev/test-only and are not part of the production bundle.

## Vendored legacy-UI libraries (static files, not npm dependencies)

The legacy theme under `html/themes/default/` ships vendored static
JavaScript/CSS files. They are **not** npm dependencies, are not managed
through `ui/package.json`, and are not linked into the AGPLv3 code; each
retains its upstream MIT licence. The collected MIT text is
`LICENSES/MIT.txt`; upstream versions, copyright holders and provenance
evidence are recorded in `PROVENANCE.md` and `NOTICE`.

| Component | Licence | Use |
|---|---|---|
| Bootstrap 3.4.1 | MIT | Legacy-theme CSS/JS (`bootstrap/css/`, `bootstrap/js/`, incl. theme and source maps) |
| jQuery 1.11.3 | MIT | `bootstrap/js/jquery-1.11.3.min.js`; satisfies Bootstrap 3.4.1's jQuery requirement |
| bootstrap-select 1.7.5 | MIT | `bootstrap/js/bootstrap-select.min.js`, `bootstrap/css/bootstrap-select.min.css` |
| EJS (Embedded JavaScript), unversioned snapshot | MIT | `js/ejs.js` (client-side EJS snapshot; see `PROVENANCE.md`) |

TeraLab's own legacy-theme helper `js/escape.js` is first-party
AGPL-3.0-or-later code, not a vendored library.

## Build tooling (not distributed)

The Debian package is generated by nfpm on the build host. nfpm is build
tooling only: it is MIT-licensed, pinned and checksum-verified by
`packaging/teralab/build-deb.sh`, and it is neither shipped in the package nor
part of the runtime dependency set. Composer, Go and Node/npm remain
build-host tools as well.

| Component | Licence | Use |
|---|---|---|
| nfpm (build host only) | MIT | Generates the `.deb`; not distributed |
| actions/upload-artifact, actions/download-artifact (CI only) | MIT | Publish and hand off the built .deb on GitHub Actions; not distributed |

Both artifact actions are pinned to full commit SHAs and add no runtime
dependency.

Dependency audits run in CI as build tooling, not runtime components:
`composer audit --locked` for the PHP graph, `npm audit --omit=dev` plus a full
`npm audit` for the UI toolchain, and `govulncheck` (pinned to v1.10.0) for the
Go agent module graph. The `dependency-audit` CI job enforces these on pushes to
the project branches and on every pull request, and a weekly scheduled workflow
repeats them so new
advisories are noticed between releases. None of these tools is installed or
distributed by the TeraLab package; the UI production build has no Node.js
runtime dependency.

No runtime dependency is added by the nfpm build step. The package's runtime
dependencies are Debian packages declared by `nfpm.yaml` and are separate
processes, not linked into TeraLab:

| Package | Licence | Use |
|---|---|---|
| `apache2` | Apache-2.0 | HTTP server; vhost proxies PHP to the teralab FPM pool |
| `php8.4-fpm`, `php8.4-cli`, `php8.4-sqlite3`, `php8.4-mbstring`, `php8.4-xml` | PHP-3.01 | API runtime and CLI tooling |
| `qemu-system-x86`, `qemu-utils` | GPL-2.0-or-later | Engine and image tooling (separate programs) |
| `logrotate` | GPL-2.0-or-later | Runtime log rotation |
| `acl` | GPL-2.0-or-later (tools), LGPL-2.1-or-later (libacl) | `setfacl` for the `teralab-vm`/image traverse ACLs and the Apache FastCGI socket ACL |
| `tshark`, `wireshark-common` | GPL-2.0-or-later | Live capture: `dumpcap` (privileged raw frames only) and `tshark` (unprivileged dissector); separate processes |
| `libpcap0.8t64` (transitive) | BSD-3-Clause | Packet capture library used by the separate Wireshark programs; not linked into TeraLab |

## System components (separate processes/packages)

| Component | Licence | Form |
|---|---|---|
| QEMU 10 | GPL-2.0 | Distribution package |
| Dynamips 0.2.23 | GPL-2.0 | Separate `teralab-dynamips` package built from pinned source |
| IOL/IOUtools | User-supplied | Not redistributed; user supplies `.bin` and `iourc` |
| VPCS 0.5b2 | BSD-3-Clause | Distribution package |
| Open vSwitch 3.5 (optional) | Apache-2.0 | Distribution package |
| Linux kernel/OVMF | GPL-2.0 / BSD | Distribution packages |
| TShark / dumpcap (Wireshark) | GPL-2.0-or-later | Distribution packages, executed by the agent; no source, binary or artwork is bundled |
| libpcap | BSD-3-Clause | Transitive library of TShark/dumpcap; separate package/process boundary |

The Docker CLI is executed by the agent as a separate program; it is not
linked into TeraLab and is not distributed with it, so it is not a bundled
dependency.

FRR container images (for example `quay.io/frrouting/frr`) are pulled by the
agent at runtime on the operator's instruction. FRRouting is GPLv2 upstream
software and runs as a separate container process; it is never bundled or
linked into TeraLab, and no image is redistributed with it.

## Notices and source offer

- `NOTICE`, `PROVENANCE.md`, `LICENSES/` in the repository.
- GPLv2 text: `LICENSES/GPL-2.0.txt`.
- Dynamips corresponding source: pinned URL and checksum recorded in
  `packaging/dynamips/copyright` and `packaging/dynamips/build.sh`.
- TeraLab source: https://github.com/SavEvens/TeraLab
- About page: `/about.php`; version API: `/api/v2/version`.

No vendor IOS/firmware images, test records, or research artifacts are part of
this distribution.
