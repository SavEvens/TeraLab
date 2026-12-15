<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab release notes

## Debian package

The v1.6 release line adds a Debian 13 amd64 package, published as a single
artifact: `teralab_<version>_amd64.deb`. It contains the API, the built UI, the
agent, the built-in templates and the documentation. Install or upgrade it with
`sudo apt-get install ./teralab_<version>_amd64.deb`; see `INSTALL.md` and
`UPGRADE.md`.

- The package's `postinst` applies the same host state as the source
  installer. `install.sh` (copy/build) and `apply-state.sh` (state) are the one
  implementation for both paths.
- PHP-FPM is the packaged SAPI. The package enables it in Apache and disables
  mod_php if the host had it enabled, reporting the result.
- The package is built with nfpm, MIT-licensed build tooling. nfpm is pinned
  and checksum-verified at build time; it is not distributed and adds no
  runtime dependency.
- GitHub Actions builds the package on every change and publishes it as a
  workflow artifact; an annotated `v<version>` tag attaches the same package to
  a draft GitHub Release for owner review.
- Source installs are unchanged: `packaging/teralab/install.sh` still produces
  the same layout and remains the upgrade path for existing checkouts.

# TeraLab v1.6.0 release notes

- Release date: 2026-12-14
- Previous release: v1.5.8 (promotes v1.6.0-rc3 to final)
- Status: stable final release — annotated tag `v1.6.0`
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause;
  vendored legacy-UI libraries remain MIT-licensed (see below)

v1.6.0 is the stable TeraLab v1.6 release. It adds host network uplinks, a
Docker image/template policy, live packet capture and the optional desktop
capture helper, YAML lab authoring, standalone network objects with
direct-link rendering, demo guests with optional Turnstile verification,
service-identity hardening and the Debian package. It also changes runtime
deletion and reclamation, token/metadata contracts, legacy-UI escaping, and
the editor, session and console workflows. Existing labs remain readable and
exportable and the `.unl` format is unchanged. Two database migrations are new
since v1.5.8 (see [Compatibility and upgrade](#compatibility-and-upgrade)).

The final release promotes v1.6.0-rc3. There are **no functional behaviour
changes since v1.6.0-rc3**: the rc3-to-final delta is limited to version
numbers, release metadata, documentation and test expectations.

## Security

- Legacy-UI DOM-XSS escaping at addressed sinks: a shared `escapeHtml()`
  helper escapes dynamic server/form values in message severity/text, modal
  titles and properties, node names, context-menu title/names/ids, the node
  form, picture name/map/URL attributes, lab-preview and lab list/info fields,
  form-builder and node-list values, the lab-open data path, node interface
  capture entries, custom shape/text HTML, server error messages and the
  node-id status-icon class. Regression tests cover the helper and each
  addressed site. Caller-built HTML remains HTML; this is not a claim that no
  other dynamic-HTML sites remain in the legacy UI.
- Vendored Bootstrap is updated from 3.3.5 to 3.4.1, addressing CVE-2018-14040,
  CVE-2018-14041, CVE-2018-14042, CVE-2018-20677 and CVE-2019-8331 in the
  vendored copy; vendored jQuery remains 1.11.3. The invalid bootstrap-select
  CSS is replaced with the genuine upstream v1.7.5 file and the EJS
  template-extension match now regex-escapes the complete extension. The MIT
  licence texts and provenance are recorded in `LICENSES/MIT.txt`, `NOTICE`,
  `PROVENANCE.md` and the Debian copyright file.
- The API runs as the dedicated `teralab-api` user under a PHP-FPM pool, not
  `www-data`; the agent stays the only privileged process. First-run setup is
  operator-gated by a one-time `/etc/teralab/setup.token` with rate limits.
  Packaged Apache configuration sends browser security headers and a CSP, and
  the agent socket, configuration and data tree have a documented
  ownership/mode matrix.
- Public health no longer reports the exact PHP version; `/system/status` is
  administrator-only; engine listings drop `binary`; non-admin image list/show
  responses omit `path` and `backing_file`; non-admin system settings omit the
  Turnstile secret and administrator operational limits. `scopes: []` on token
  creation is rejected (422), console capabilities are body-only with a
  60-second expiry, and `X-Forwarded-Proto` is trusted only from configured
  proxies.
- Stale-CSRF recovery refreshes the token once and replays only the rejected
  mutation; expired sessions redirect to login with the route preserved, warn
  before discarding a dirty draft and never silently retry the mutation.

## Features and behaviour changes

- **Host network uplink.** A lab network can use `type: host` with an
  operator-owned Linux-bridge `uplink` allowlisted through
  `TERALAB_HOST_UPLINKS`. TeraLab manages only its own deterministic `tl*`
  veth port; it does not create or change the bridge, NAT, routes, DHCP,
  firewall rules or physical NICs. Only global administrators may add,
  re-bind, re-type or delete a host network; EVE-NG export maps host networks
  to `pnet0..pnet9`.
- **Docker image and template policy.** A node's `type` must match its
  template's `kind`, Docker image references are validated at authoring, and
  only global administrators may author a custom image; other callers use an
  empty reference or an exact string match of the selected template's image.
  The policy runs on create, save, `.unl`/YAML import, YAML apply, duplicate,
  snapshot restore, full-lab start and single-node start. Legacy labs are not
  rewritten.
- **Runtime reclamation and deletion.** Deleting a stopped lab stops and wipes
  every engine node before Trash; running labs remain refused and are never
  killed. Restoring brings back topology/config with fresh runtime and
  snapshots deleted on trash stay deleted. Failed starts release only
  identities with no run state. Slots leaked by older builds or previously
  trashed labs require one administrator
  `POST /api/v2/maintenance/reconcile` after upgrade.
- **Standalone networks and direct links.** Declared networks are kept with
  zero, one or many attachments; standalone networks survive save/import/apply
  and are no longer pruned. A two-attachment `bridge`/`ovs` network between two
  devices renders as one direct device-to-device link with both port labels.
  The editor gains Add network, Attach to network, a network inspector and
  network assets under `html/images/icons/`; imported network metadata and
  types are preserved and run as isolated bridges.
- **Live packet capture and capture helper.** An authorized client or browser
  editor can capture one connected interface on one running node and receive
  Wireshark-compatible pcapng with bounded packet/byte/time limits; the
  single-use capability expires after 60 seconds and travels in a header or
  WebSocket subprotocol, never a URL. The browser analyzer provides live
  dissected rows, details, hex, counters, statistics and pcapng export. The
  optional per-user TeraLab Capture Helper opens captures in a locally
  installed Wireshark over a one-shot authenticated loopback relay with PKCE,
  needs no elevation and is not part of the server package.
- **YAML labs, demo guests and users.** YAML labs can be imported and authored
  in the editor, with per-engine startup-config documentation; Docker and FRR
  template options are supported; KSM memory deduplication is an opt-in
  installer flag. Demo guest entry is available with optional Turnstile
  verification, guest identity rows (`users.guest`, migration 009), per-lab
  quotas, a capacity floor and an idle sweeper. Administrators manage users,
  roles, expiry and self-service password change from **System → Users**.
- **Editor, session and console workflows.** Start lab repairs mixed labs by
  starting only stopped nodes; console Reconnect requests a fresh capability;
  IOL readiness recognises prompts in the boot stream and the agent runs IOL
  with `CAP_FOWNER`; the editor improves node/link dialogs, undo/redo,
  inspector, fit/minimap, 404 handling, timezone settings, wipe confirmations
  and removed-node cleanup. Web GUI shell layout keeps the sidebar and its
  “System online” footer pinned while only the main pane scrolls, and the
  background gradients no longer tile on tall views.
- **Authoring limits.** The per-lab cap of 64 nodes, the per-lab cap of 64
  networks and the per-node cap of 16 interfaces are removed; topology size
  remains bounded by the existing field/body/YAML byte limits. RAM validation
  uses one shared policy (64–131072 MiB; 8192 MiB for Dynamips; omission/null
  defaults to 512 MiB) and returns specific 422 errors instead of silent
  clamping. Re-importing a `.unl` file adds a best-effort numeric display-name
  suffix on name collisions.
- **Debian package and service identities.** The Debian 13 amd64 package
  contains the API, built UI, agent, templates and documentation; PHP-FPM is
  the packaged SAPI, Apache sends the browser headers and CSP, and the package
  `postinst` applies the same host state as the source installer through
  `install.sh` and `apply-state.sh`. The package owns `/opt/teralab`;
  configuration and data live in `/etc/teralab` and `/var/lib/teralab`.

## API changes

Compared with v1.5.8, the public v2 surface gains host-network `type`/`uplink`
fields, live capture routes and proxies, demo guest/Turnstile routes, YAML
compile/import/apply routes, administrative user lifecycle endpoints and
`GET /api/v2/system/demo/status` / `POST /api/v2/system/demo/sweep`. Lab lists
add nullable `owner_username`; `counts.networks` and `network_list` include
zero-attachment networks; health adds `setup.required`; settings are filtered
for non-admins. The `.unl` format is unchanged and no endpoint was removed.
`docs/API.md` and `docs/openapi.yaml` are the authoritative v1.6.0 contract.

## Compatibility and upgrade

- Final identifiers: Debian package version `1.6.0-1`
  (`teralab_1.6.0-1_amd64.deb` plus `.sha256`, Debian 13 amd64); API and UI
  version `1.6.0`. The stable APT suite is `trixie`; prerelease builds use
  `trixie-prerelease` and Debian `~rcN` versions that sort before the final.
- No functional change, new API route, database migration, `.unl` format
  change or installer-behaviour change since v1.6.0-rc3. Since v1.5.8 there
  are two forward-only migrations introduced in v1.6.0-rc1, and none in
  rc2, rc3 or the final release:
  - `009_guest_users.sql` adds `users.guest` and the `users_guest` index.
  - `010_user_role_default.php` changes the default role for new accounts
    from `admin` to `user`; existing users keep their stored role. It writes a
    `VACUUM INTO` database backup to
    `<data_dir>/backups/users-role-default-<UTC>-<rand>.sdb` (mode `0600`)
    before rebuilding the table; keep that backup until the upgrade is
    confirmed.
- Stop running labs and back up `/etc/teralab` and `/var/lib/teralab` before
  upgrading. Do not run older code against the migrated database; for a
  rollback restore the configuration and data backup. Run the one-time
  administrator runtime reconcile after upgrading. See the
  [upgrade guide](UPGRADE.md).

## Known limitations

- Host uplinks support Linux host bridges only; OVS host bridges are rejected,
  allowlist changes require an agent restart, there is no VLAN tagging on the
  uplink, and the legacy HTML UI can display but not author host networks.
  EVE-NG re-save drops the binding and leaves an isolated `pnetN`.
- Docker image overrides are exact-string matches only, with no equivalent-tag
  or registry normalisation; legacy labs are not rewritten. RAM values that
  were previously clamped now return 422.
- Capture capabilities are single-use and expire after 60 seconds; an
  interrupted stream cannot be replayed. The desktop helper needs a
  user-installed Wireshark, is not part of the server package, and signing or
  notarisation of its installers needs release-environment credentials that
  are never committed.
- The 010 table rebuild writes a database backup before changing the schema;
  a rollback requires restoring that backup or the operator backup. Runtime
  slots leaked by older builds are not migrated automatically and need the
  one-time administrator reconcile.
- Standalone networks and direct-link rendering are editor/API presentation
  changes; imported metadata is preserved but no new VLAN or routing behaviour
  is added. KSM is optional and needs a compatible kernel/systemd.
- Legacy HTML UI escaping covers the addressed sinks only; caller-built HTML
  remains HTML. The legacy UI keeps its existing compatibility role.

## Licensing and provenance

Licence is AGPL-3.0-or-later; UNetLab-derived files keep their BSD-3-Clause
notices with modification dates and AGPL notices where modified. `LICENSE`,
`NOTICE`, `PROVENANCE.md`, `LICENSES/README.md` and `docs/SBOM.md` are current
for final v1.6.0. Dependency changes in the v1.6 line are pinned:
`gorilla/websocket` `v1.5.4-0.20240701034025-d67f41855da4` with
`golang.org/x/net v0.63.0` (indirect), Vitest 5.1.2 with a patched
`minimatch` 11.0.10 override, and a separate stdlib-only helper Go module.
Wireshark/TShark/dumpcap (GPL-2.0-or-later) and libpcap (BSD-3-Clause) remain
separate packages/processes, as do QEMU, Dynamips, IOL, VPCS, Open vSwitch,
Docker and the kernel. No vendor image, firmware, Wireshark artwork or logo is
bundled. The annotated `v1.6.0` tag is created once on the validated release
commit and never moved.

## Validation

Verified in the final v1.6.0 tree (metadata-only delta from v1.6.0-rc3):

- API: affected version/config/API/OpenAPI tests pass (38 tests, 754
  assertions); PHPStan reports no errors.
- UI: 471 unit tests in 20 files pass; the production build succeeds; the mock
  E2E run is green (`UI_E2E_OK`) with the final `1.6.0` version assertion.
- CI harness: live-evidence module 18 tests; phase 1 — 100 cases; phase 0 —
  41 cases; phase 7 — 62 cases; workflow-tools PASS; artifact-policy test PASS.
- Release gate: `./scripts/teralab-project-init.sh --check` passes on the
  committed release tree (`release checks OK`).
- Deploy and live-check results are recorded outside the repository for the
  exact final candidate and are not claimed in this document.

# TeraLab v1.6.0-rc3 release notes

- Release date: 2026-12-12
- Previous release: v1.6.0-rc2
- Status: release candidate — the third and final v1.6.0 release candidate,
  superseding v1.6.0-rc2; this is not the final `v1.6.0` release
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause;
  vendored legacy-UI libraries remain MIT-licensed (see v1.6.0-rc2 below)

v1.6.0-rc3 is the final release candidate for v1.6.0. It adds the remaining
legacy-UI escaping fixes and removes the last authored-topology caps, and it
fixes the web GUI shell layout. No new API route, database migration, `.unl`
format change or installer-behaviour change is introduced since rc2. For the
full v1.6.0 feature list, see the v1.6.0-rc1 notes below.

## Security: additional legacy-UI escaping

- Four follow-up changes escape additional dynamic values at addressed
  legacy-UI DOM-XSS sinks with the shared `escapeHtml()` helper: server error
  messages in ERROR modals, lab list and lab-info values, form-builder and
  node-list values, and context-menu names/ids (CodeQL #48/#49/#53/#54).
  Regression tests cover each addressed site.
- This is an additional set of sinks, not a claim that the legacy UI has no
  remaining dynamic-HTML sites. Caller-built HTML remains HTML; only the
  dynamic values interpolated at the addressed sites are escaped.

## Authored-topology caps

- The per-lab cap of 64 networks and the per-node cap of 16 interfaces are
  removed. Labs with more than 64 networks and nodes with more than 16
  interfaces are accepted on JSON create/save, YAML import/apply and `.unl`
  import. Imported nodes are no longer truncated to 16 interfaces, and the
  `port_limit` import warning is gone.
- Topology size remains bounded by the existing field/body/YAML byte limits.
  The editor network picker and the Inspector Ethernet field no longer clamp
  counts to the removed caps.

## Web GUI shell

- The sidebar and its "System online" footer stay pinned to the viewport while
  only the main pane scrolls, so a long lab/appliance list no longer pushes the
  footer below the fold. The page background gradients are anchored to the
  viewport (`background-attachment: fixed`, no repeat), so they no longer tile
  when a view is taller than the window.

## Compatibility and upgrade

- Debian package version: `1.6.0~rc3-1`
  (`teralab_1.6.0~rc3-1_amd64.deb`, Debian 13 amd64). API version:
  `1.6.0-rc3`.
- Since v1.6.0-rc2 there is **no new API route, database migration, `.unl`
  format change or installer-behaviour change** (verified over the complete
  rc2-to-rc3 range). The API behaviour changes are the removed
  network/interface caps described above. The two migrations introduced in
  v1.6.0-rc1 since v1.5.8 still apply when upgrading from v1.5.8; see the
  [upgrade guide](UPGRADE.md).
- Stop running labs and back up `/etc/teralab` and `/var/lib/teralab` before
  upgrading.
- This is the final release candidate. The v1.6.0 final release is expected to
  differ only in version and release metadata; any functional change requires
  a new release candidate.

## Known limitations

- The v1.6.0-rc1 limitations still apply in full; the main ones are: host
  uplinks are Linux-bridge only, allowlist changes need an agent restart, the
  legacy HTML UI can display but not author host networks, and an EVE-NG
  re-save drops the binding; Docker image overrides are exact-string matches;
  capture capabilities are single-use, expire after 60 seconds and cannot be
  replayed, and the desktop helper needs a user-installed Wireshark and
  release-environment credentials for signing/notarisation; the 010 table
  rebuild writes a database backup and runtime slots leaked by older builds
  need one administrator reconcile; standalone networks and direct links do
  not add VLAN or routing behaviour; KSM is optional and needs a compatible
  kernel/systemd.
- This is still a release candidate. Deploy and live-validation evidence is
  recorded outside the repository for the exact candidate and is not claimed
  in this document.

## Licensing and provenance

No new dependency and no new upstream-derived code since v1.6.0-rc2. The
vendored legacy-UI libraries remain MIT-licensed and are recorded in
`LICENSES/MIT.txt`, `NOTICE`, `PROVENANCE.md` and the Debian copyright file.
The UNetLab-derived legacy-UI files modified by the XSS fixes remain
BSD-3-Clause and retain their original notices plus the AGPL modification
notice. TShark/dumpcap and libpcap remain separate distribution packages; the
capture helper remains a separate stdlib-only Go module. `LICENSE`, `NOTICE`,
`PROVENANCE.md`, `LICENSES/README.md` and `docs/SBOM.md` change only in their
current-version strings.

## Validation

Verified in the release tree:

- API: `composer test` — 798 tests, 7013 assertions; PHPStan reports no errors.
- Go: `go test ./...` passes (10 packages ok; `cmd/teralab-agent` has no test
  files) and `go vet ./...` is clean.
- UI: 471 unit tests in 20 files pass; the production build succeeds; the mock
  E2E run is green (`UI_E2E_OK`) with the final `1.6.0-rc3` version assertion.
- CI harness: live-evidence module 18 tests; phase 1 — 100 cases; workflow
  tools PASS; legacy-UI escaping and vendored-library node tests — 40 tests;
  artifact-policy test PASS.
- Release gate: `./scripts/teralab-project-init.sh --check` passes
  (`release checks OK`).
- Deploy and live-check results are recorded outside the repository for the
  exact candidate and are not claimed here.

# TeraLab v1.6.0-rc2 release notes

- Release date: 2026-12-10
- Previous release: v1.6.0-rc1
- Status: release candidate — the second v1.6.0 release candidate, superseding
  v1.6.0-rc1; this is not the final `v1.6.0` release
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause;
  vendored legacy-UI libraries remain MIT-licensed (see below)

v1.6.0-rc2 is a security-and-maintenance update to the v1.6.0 release-candidate
line. It escapes dynamic values at addressed legacy-UI DOM-XSS sinks, updates
the vendored Bootstrap copy, repairs two vendored legacy files, records the
vendored MIT licences, and removes the per-lab cap of 64 nodes. See the
[changelog](CHANGELOG.md) for the short rc1-to-rc2 summary.

## Security: legacy-UI escaping

- A shared `escapeHtml()` helper (`html/themes/default/js/escape.js`, loaded
  before the legacy theme scripts) now escapes dynamic server/form values at
  the addressed DOM-XSS sinks in the legacy theme: message severity/text, modal
  titles and properties, node names, the context-menu title, the node form,
  picture name/map/URL attributes, lab-preview fields, the lab-open data path,
  node interface capture entries and custom shape/text HTML, plus the node id
  interpolated into the status-icon class. Caller-built HTML (modal
  body/footer, context-menu body, picture image-map markup) is intentionally
  left as HTML; only the dynamic values interpolated into it at those sites are
  escaped, with regression tests for the helper and each site.
- The per-lab cap of 64 nodes is removed: labs with more than 64 nodes
  (for example 100 nodes) are now accepted on JSON create/save, YAML
  import/apply and `.unl` import. The 64-network and 16-interface
  per-node caps are unchanged.
- Fix an editor crash: selecting a node with an ISO attached crashed
  the Inspector (an undefined helper in its ISO warning branch), so
  the inspector and its image picker never rendered for such nodes.
  The helper is restored; the unmapped-ISO warning now appears only
  when the stored ISO matches no ISO image.

## Vendored libraries and licensing

- Vendored Bootstrap is updated from 3.3.5 to the official 3.4.1 distribution
  files (CSS, JS, theme and source maps). The vendored copy addresses
  CVE-2018-14040, CVE-2018-14041, CVE-2018-14042, CVE-2018-20677 and
  CVE-2019-8331. Vendored jQuery remains 1.11.3, which satisfies Bootstrap
  3.4.1's jQuery requirement.
- The vendored `bootstrap-select.min.css` (previously a saved HTML page, not
  CSS) is replaced with the genuine upstream bootstrap-select v1.7.5 CSS; the
  vendored JS was already byte-identical to that release.
- The vendored EJS `set_options` helper now regex-escapes the complete
  template extension before building its match pattern (the previous replace
  was a no-op and left other metacharacters unescaped).
- The MIT licence texts for Bootstrap, jQuery, bootstrap-select and the EJS
  snapshot are collected in `LICENSES/MIT.txt`, with provenance recorded in
  `NOTICE`, `PROVENANCE.md` and the Debian copyright file. The vendored files
  remain MIT-licensed and are not relicensed; vendored-library regression tests
  cover the shipped files.

## Project and release infrastructure

- A **Publish release** workflow (`workflow_dispatch`) validates a release tag,
  verifies exactly one `.deb` and one `.sha256` asset, un-drafts the release
  idempotently and dispatches the APT repository publish; the maintainer flow
  is documented in `INSTALL.md` and covered by workflow-contract tests.
- The top-level README is rewritten for v1.6.0 and moved from `README` to
  `README.md`; the artifact policy allows the tracked `README.md`.
- The legacy-UI escaping tests and vendored-library tests are wired into the
  test gate and CI fixture checkouts.

## Upgrade and compatibility

- Debian package version: `1.6.0~rc2-1` (`teralab_1.6.0~rc2-1_amd64.deb`,
  Debian 13 amd64). API version: `1.6.0-rc2`.
- Since v1.6.0-rc1 there is **no new API route, database migration, `.unl`
  format change or installer-behaviour change** (verified over the complete
  rc1-to-rc2 range). The one API behaviour change is validation: the
  64-node-per-lab cap is removed, as described above. The two migrations
  introduced in v1.6.0-rc1 since v1.5.8 still apply when upgrading from
  v1.5.8; see the [upgrade guide](UPGRADE.md).
- Before upgrading, stop running labs and back up `/etc/teralab` and
  `/var/lib/teralab`, as described in the [upgrade guide](UPGRADE.md).

# TeraLab v1.6.0-rc1 release notes

- Release date: 2026-12-09
- Previous release: v1.5.8
- Status: release candidate — annotated tag `v1.6.0-rc1`, attached to a draft
  prerelease for owner review; this is not the final `v1.6.0` release
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

v1.6 adds host network uplinks, a Docker image/template policy, live packet
capture, YAML lab authoring, standalone network objects with direct-link
rendering, demo guests, service-identity hardening and a Debian package. It
also changes runtime deletion and reclamation, token/metadata contracts, and
the editor, session and console workflows. Existing labs remain readable and
exportable and the `.unl` format is unchanged. Two database migrations are new
since v1.5.8 — see [Upgrade and migration](#upgrade-and-migration).

## Host network uplink

A lab network can now use `type: host` with a top-level `uplink` binding to an
operator-owned Linux bridge on the agent host (`TERALAB_HOST_UPLINKS`). This is
an L2 extension only: no NAT, routing, DHCP server, firewall change or physical
NIC takeover. TeraLab adds and removes only its own deterministic `tl*` veth
port; the host bridge and its other ports, addresses and routes are untouched.
Lab STP/LLDP/LACP frames pass through the uplink, so operators should use a
dedicated bridge or VLAN and treat lab guests as untrusted on that segment.

- Only authenticated global administrators may add, re-bind, re-type or delete
  a host network. Editors may preserve an unchanged admin-provided binding,
  rename/move it and attach interfaces, and may start and export the lab.
  YAML/`.unl` import, apply, duplicate and snapshot restore are admin-only when
  a host network is present; trash restore stays allowed. Demo guest labs
  reject host networks for every role. A single `NetworkUplinkPolicy` enforces
  this from the authenticated role, never from a lab or request field.
- The API validates uplink format (1–15 bytes, `^[A-Za-z0-9][A-Za-z0-9_.-]*$`,
  not `lo`/`tl*`) and checks the agent allowlist only for new or changed
  bindings (`422` for an unconfigured name, `503` if the agent is unreachable).
  Start/ensure re-validate; a stale binding fails start with a clear `422`
  until an administrator re-binds it. Binding changes appear as
  `uplink_changes` details on the existing audit entries.
- EVE-NG export maps host networks to `pnet0..pnet9`, keeps `uplink` with a
  warning comment, and rejects labs with more than ten host networks (`422`).
  Re-import restores the binding for an admin; an EVE-NG re-save drops it and
  becomes an isolated `pnetN`.
- YAML apply and snapshot restore apply the same binding-diff check as canvas
  save, so an editor cannot delete an administrator's host network with a
  host-free document or a pre-host snapshot. The network controller and start
  path share one payload builder, so imported types run as bridges in both. A
  typed agent 422 for a stale/unallowlisted uplink stays 422 with an
  actionable message (503 remains for an unreachable agent), and demo guests
  are refused at start even with an edit grant on a lab that has a host
  network.
- Known limits: Linux host bridges only (OVS host bridges are rejected),
  allowlist changes require an agent restart, there is no VLAN tagging on the
  uplink in this release, and the legacy HTML UI can display but not author
  host networks.

## Docker image and template policy

- A node's `type` must now match its selected template's `kind`; mismatches
  return 422 for every role at authoring and at start. Docker image references
  are validated at authoring (422 when malformed). Only authenticated global
  administrators may author a custom container image; editors, users, guests
  and lab-local editors/admins must use an empty image or an exact string match
  of the selected template's `options.docker.image` (403 otherwise). No
  equivalent-tag or alternate-registry normalisation is performed.
- The policy runs on create, save, `.unl`/YAML import, YAML apply, duplicate,
  snapshot restore, full-lab start and single-node start. Start re-resolves
  templates so later template edits and pre-policy labs cannot bypass it.
  Rejected requests cause no file write, network creation, UID allocation,
  pull or agent call.
- Legacy labs remain readable and exportable; their images are not silently
  rewritten. Non-admin authoring or start of a legacy override fails with an
  actionable message, and kind mismatches refuse start for every role. The
  agent spec now carries `template_image` (resolved template) and
  `allow_image_override` (authenticated global role); neither can be set from
  a lab, XML or client field. FRR's shipped capabilities are unchanged.
- Administrator-authored registries/tags remain trusted. Pin a digest in a
  template where immutable image references are needed; no new registry
  allowlist is introduced.

## Runtime reclamation, deletion and confirmation

- Deleting a stopped lab now stops and wipes every engine node before the file
  is moved to Trash, snapshots are deleted or trash metadata is written. Only
  definitive agent 404s are tolerated; any other error aborts the delete with
  a message naming how many nodes were already wiped and no rollback claim.
  Running labs are never deleted or killed, and DELETE does not invoke global
  maintenance reconcile. `delete_labs=true` on user deletion inherits the
  same semantics; restored labs start from saved topology/config with fresh
  runtime, and snapshots deleted on trash stay deleted.
- Stopping still preserves per-lab runtime state and its slot. Failed starts
  in the Go agent release only identities that no longer have run state. The
  default 64-slot pool is unchanged. Slots leaked by older builds or already
  trashed labs need one administrator maintenance reconcile after upgrade;
  there is no automatic migration claim.
- The editor now confirms lab, single-node and bulk Wipe actions before any
  save or API call, and keeps a cancelled topology conflict recoverable via a
  persistent Resolve control. These are UI-only changes with no API contract
  change.
- Saving a lab after deleting an engine node stops and wipes only that node's
  runtime state after the new revision is written and XML-validated.
  Surviving nodes (including renamed ones) stay running and declared networks
  and their remaining attachments are kept. Agent 404s are tolerated. If
  cleanup fails after the write, the API returns an explicit 500 saying the
  new revision was saved and naming the node; it is not a rollback. The
  operator can stop/wipe that node or reconcile run state from maintenance.

## Metadata, scopes and transport

- Public health no longer reports the exact PHP version, and now reports
  `setup.required`; `/system/status` is administrator-only. Engine listings
  drop binary paths for every role, and non-admin image list/show responses
  omit `path` and `backing_file` while keeping portable reference/hash/format/
  size/template/catalogue access.
- An explicitly empty token scope list now returns 422 and creates no token
  row; omitted scopes still default to `read,write`.
- A declared cross-site `GET /api/v2/auth/me` returns the current user without
  rotating or returning a CSRF token; same-origin/reload rotation and all
  mutation CSRF checks are unchanged. `X-Forwarded-Proto` is trusted only from
  configured proxies for both cookie `Secure` detection and capture exchange.
- Exact `/` and `/index.html` redirect (302) to `/ui/`. Plain HTTP cannot offer
  Secure cookies or HSTS: production uses TLS at the terminator with HSTS
  there. IOL ELF uploads remain an administrator trust boundary executed under
  an unprivileged per-lab UID.
- Console examples now use the implemented 60-second `expires_in`; the bearer
  is intentionally replayable within its TTL for reconnects, while query
  tokens and foreign/null `Origin` consoles are rejected.
- The System menu shows Host, Logs, Backup, Users and Demo only to
  administrators. Editors, users and demo guests see Settings, Tokens and
  About; a deep link to a hidden tab falls back to Settings. The Settings tab
  shows only the Account block for those roles. `GET /api/v2/system/settings`
  returns the full map only to administrators; other roles get the same map
  without `turnstile_secret_key` and the eleven administrator-only operational
  limits (`session_ttl`, `max_upload_bytes`, `retention_*`,
  `maintenance_interval_seconds`, `backup_max_*`). Writes remain admin-only.
- FRR's stock image can print a missing `vtysh.conf` and `processing failure
  11` line even when the submitted config applied; only those exact messages
  are benign. QEMU keeps `-no-reboot`, so an ASAv clone/licence reboot leaves
  the node stopped rather than rebooting it.

## Standalone networks and direct links

- A declared network is kept with zero, one or many attached interfaces until
  it is explicitly deleted. Standalone networks survive create, save, import
  and apply. Deleting a node detaches only that node's interfaces; deleting an
  ordinary spoke edge detaches only that interface; deleting a network detaches
  every interface that used it. A node interface belongs to at most one
  network; attaching or moving it replaces its previous attachment.
- Imported `pnet*`, `nat0`, `internal` and `cloud` networks are preserved and
  rendered, and still run as isolated bridges. The Add network dialog offers
  only `bridge` and `ovs`; `visibility` is preserved metadata, never a way to
  hide a network in the editor.
- `counts.networks` and the lab `network_list` describe every declared network;
  standalone networks are no longer pruned. The `.unl` format is unchanged;
  only `network_id` references to networks the lab does not declare are
  cleared.

### Two-endpoint direct links

- A `bridge` or `ovs` network with exactly two attached interfaces on two
  different devices renders as one direct device-to-device edge with both port
  labels, and its network node is hidden. This applies to declared networks
  and to networks generated from `links`.
- The network stays in the lab payload and in the Table; no `visibility` or
  other network metadata changes. Attaching a third interface makes the
  network node visible again with one spoke per interface. Zero- and
  one-attachment networks, two interfaces on the same device, and imported
  types stay visible.
- Deleting the direct link detaches both interfaces and removes the now-empty
  network object. Deleting a connected device detaches only that device; the
  peer stays attached and the network becomes visible with one attachment.

### Editor network workflow

- **+ Add network** in the top bar and **Add network** on the canvas context
  menu open a picker with an optional name, a count and the `bridge`/`ovs`
  type. The picker enforces the 64-network cap and warns that OVS runs as an
  isolated Linux bridge.
- **Attach to network…** on a node and **Attach node…** on a network open the
  same dialog, defaulting to a free interface. An already-attached interface
  can be moved to another network.
- Network nodes are selectable, draggable, undoable, and included in fit,
  presentation and the minimap. Each attached interface is drawn as a spoke
  edge with its port tag beside the device, except a two-endpoint `bridge`/`ovs`
  network, which is drawn as one direct device-to-device link (see
  [Two-endpoint direct links](#two-endpoint-direct-links)).
- The network inspector edits the name and type (an imported type stays
  visible and preserved), shows the attachment count, and deletes the
  network. Deleting a device no longer deletes its networks. Adding a link
  between two devices is unchanged: zero attached ends create a network at the
  midpoint, one end attaches the peer, and two different networks merge the
  target into the source. Attachment is dialog-first; there are no
  per-interface drag handles.

### Network icon assets

The shipped LAN and cloud images are now copied into `html/images/icons/` as
`lan.png`, `lan-segment.png` and `cloud.png`. Network icons use the same
`IconPolicy` allowlist as node and template icons, so the compiler's default
network icon (`lan.png`) is accepted when a parsed lab is saved again. The
legacy HTML UI keeps using `/images/lan.png` and `/images/cloud.png`; the
editor renders the same assets from `/images/icons/<name>`.

## Live packet capture and the desktop helper

- A write-authorized API client or a browser editor can capture one connected
  interface on one running node and receive Wireshark-compatible pcapng with
  bounded packet/byte/time limits. The capability is single-use, short-lived
  and travels in a header or WebSocket subprotocol, never in a URL. Creation
  requires the effective lab editor role; read-only users and tokens cannot
  create or stop captures.
- The browser analyzer shows live dissected rows, details, hex, counters and a
  pcapng export; statistics come from a server-side, unprivileged TShark
  process. No JavaScript dissector or server capture archive is added.
- An optional per-user TeraLab Capture Helper launches a locally installed
  Wireshark through a one-shot, authenticated loopback relay with PKCE. It is
  not a browser extension, needs no elevation, and never receives the session
  cookie, CSRF token, API token or raw capability. Browser capture remains
  available without it.
- Packaging: the server `.deb` now depends on `tshark` and `wireshark-common`
  (12 runtime dependencies). Apache proxies `/ws/capture` and
  `/capture/stream` to the loopback agent; the stream proxy disables connection
  reuse/retries and uses a 3900-second inactivity timeout. The agent unit adds
  `AF_PACKET` and the dumpcap/tshark paths. No setuid dumpcap, setcap or
  Wireshark desktop group is enabled, and neither the helper nor the Wireshark
  GUI is part of the server package.
- Licensing: Wireshark/TShark/dumpcap (GPL-2.0-or-later) and libpcap
  (BSD-3-Clause) are separate distribution packages/processes, never linked or
  bundled into the AGPL agent. `NOTICE`, `PROVENANCE.md`, `docs/SBOM.md` and the
  package copyright record this and the helper's separate build/runtime
  dependencies. No Wireshark source, executable, artwork or logo is included.

## Editor, session and console changes

### Editor data, validation and removed-node cleanup

- Lab lists now show the current owner's username in an additive nullable
  `owner_username` field alongside the unchanged `owner` user id. The username
  is resolved in batches from the users table; a missing or deleted account
  shows no username. Imported `author` text is never used for ownership or its
  display label, and owner actions still follow the id.
- RAM is now validated by one shared policy for direct API nodes, `.unl`
  imports and YAML: 64–131072 MiB, 8192 MiB for Dynamips, with omission/null
  defaulting to 512 MiB. Integers and integer-form strings are accepted;
  booleans, fractions, non-numeric values, explicit zero, negatives and
  over-max values return a field/node-specific 422. Silent clamping is gone:
  direct API and import clients that relied on it now receive 422 instead of
  a different stored value. The Go agent's checks and the separate demo RAM
  cap are unchanged.
- Re-importing the same `.unl` file now adds the selected numeric filename
  suffix to the display name as best-effort collision clarity (for example
  `smoke-iol-qemu-2`). First imports, lab ids and Create's intentional
  duplicate names are unchanged; this is not a global uniqueness guarantee.

### Editor refinements

- Undo and Redo lead the top-bar action group, before **+ Add node**, and keep
  their `Ctrl+Z`/`Ctrl+Y` tooltips and disabled states.
- The **Toggle inspector** button is removed. The floating Inspector is always
  available and shows the selected device, the selected network, or the
  “Select a node” hint when nothing is selected.
- Hovering a device icon reveals a link badge. Drag it onto another device to
  open the device-to-device link dialog with both ends selected, or drop it on
  a network to open **Attach to network** with the network and device selected.
  The drag is available in every lab and uses an inline SVG chain-link glyph,
  so no Nerd Font or web font is required.

### Session and mutation recovery

- A valid session whose CSRF token went stale (for example after another tab
  opened or reloaded the UI) now refreshes the token from `GET /auth/me` and
  replays the rejected mutation once. The refresh is shared by concurrent
  requests, and only the exact `403 Invalid CSRF token.` rejection triggers
  it, so permission errors and failed logins are unchanged.
- An expired session (`401`) now redirects to login with the current route in
  `next`. A dirty editor warns before the redirect discards its in-memory
  draft; Cancel keeps the draft in the tab. The failed mutation is never
  reported as saved and is not retried automatically after expiry.
- With stale CSRF no longer masking the request, a stale lab revision reaches
  the existing revision-conflict dialog, which still offers Reload remote and
  Overwrite with mine without silent overwrite.

### Starting labs and recovering consoles

- **Start lab** repairs a mixed lab: nodes that are already running are left
  alone and only stopped nodes are started. A healthy node is never restarted
  or rolled back because a peer was already running.
- Opening the console of a node that has never been started now reports that
  the node is not running and asks you to start the lab, instead of leaking the
  agent's internal “node not found”. A node that is not part of the lab keeps
  the existing lab-node not-found response.
- **Reconnect** in a telnet or VNC console now requests a fresh short-lived
  capability through the existing node-console endpoint instead of retrying
  the expired or revoked one. The new token is applied together with its
  WebSocket path, console kind and VNC password, so the tab keeps its identity
  and never combines a new capability with stale connection settings.
- The Reconnect button is disabled and relabelled while the request is in
  flight. A failed request leaves the tab visibly disconnected and recoverable.
  Activating an existing console tab no longer allocates and discards another
  capability, so it does not consume the five-pending-token limit per node. An
  unexpected network close keeps retrying the still-valid capability with
  backoff; a rejected handshake stops that loop and points at Reconnect.
- IOL readiness now recognises a prompt as it arrives in the boot console
  stream and retries after a missed prompt, so later console logging no longer
  hides an observed prompt. Readiness still requires a usable prompt and
  resets when the node stops. The obsolete “close and reopen the console”
  instruction is replaced by “Reconnect for a new token; verify the allowed
  origin if a refreshed handshake is still rejected.” No console token is
  ever placed in a WebSocket URL or a log.

### Navigation, first-run setup and assets

- Opening a lab that no longer exists returns to Labs instead of showing an
  enabled editor with revision 1. A transient load failure shows Retry and Back
  to Labs; authoring controls, dialogs and editing shortcuts are active only
  after the complete lab load succeeds.
- Unknown application URLs now render a 404 page with a link back to Labs
  inside the normal authenticated shell; known routes and login redirects are
  unchanged. The Add node dialog closes with Escape from its focused search
  field as well as its close button and backdrop.
- Administrator timezone options always include UTC and any stored value the
  browser does not enumerate (for example `Etc/UTC`), so saving settings no
  longer blanks a valid stored timezone.
- The Vue application declares and serves its own `favicon.ico` at
  `/ui/favicon.ico`, copied unchanged from the existing project asset. Browser
  and Apple touch favicons now use refreshed TeraLab original artwork:
  transparent-background ICO rasters and a white-backed 180 x 180 apple-touch
  icon. `/ui/favicon.ico` remains byte-identical to `/favicon.ico`.

### Documentation

- The Inspector's config field is now engine-aware: IOL reads “applied on
  first boot”, other non-Docker engines read “not applied by this engine”,
  and the action is named **Download config**. Stored text and engine
  behaviour are unchanged. `docs/LAB-YAML.md`, `docs/API.md` and
  `docs/openapi.yaml` add the per-engine startup-config matrix and spell out
  that QEMU `ready` means console output, not a usable prompt (IOL/VPCS use
  the prompt probe; Docker uses its declared probe or the running container).
- `docs/INSTALL.md` notes that ASAv images may reboot once on clone detection
  and that a persistently rebooting image needs vendor identity/licence
  re-provisioning outside TeraLab; no vendor-specific code was added.

## Service identities, demo guests and platform changes

- The API now runs as a dedicated `teralab-api` system user under a PHP-FPM
  pool, not as `www-data`; the agent secret, configuration and data tree have
  a documented ownership/mode matrix. First-run setup is operator-gated by a
  one-time `/etc/teralab/setup.token` (`root:teralab 0640`) with rate limits,
  and packaged Apache configuration sends browser security headers and CSP.
  The Debian package owns `/opt/teralab`; see `INSTALL.md` and `UPGRADE.md`.
- Demo guest entry is available with optional Turnstile verification, with
  per-lab guest quotas, a capacity floor and an idle sweeper. Guest identities
  are ordinary `users` rows with `guest = 1` (migration 009). User lifecycle
  management and
  self-service password change are available in the System → Users tab.
- YAML labs can be imported and authored in the editor; Docker nodes and
  FRR daemon/config template options are supported. The agent runs IOL with
  `CAP_FOWNER` so its per-lab socket directories can be chmodded after chown,
  which restores IOL starts under the hardened unit. KSM memory deduplication
  is available as an opt-in installer flag.
- The Debian package is published as `teralab_1.6.0~rc1-1_amd64.deb` for this
  release candidate; source installs keep using `packaging/teralab/install.sh`.

## API changes

Compared with v1.5.8, the public v2 surface gains these routes and fields;
`docs/API.md` and `docs/openapi.yaml` are the authoritative contract:

- New live capture routes: `POST`/`DELETE
  /api/v2/labs/{id}/nodes/{id}/interfaces/{index}/captures`,
  `POST /api/v2/capture/desktop/exchange`, plus `/capture/stream` and
  `/ws/capture` proxies. Responses carry a single-use capability, an
  `expires_in` of 60 seconds and a pcapng stream contract.
- New demo guest entry and Turnstile flow, `GET /api/v2/system/demo/status`,
  `POST /api/v2/system/demo/sweep`, YAML compile/import/apply routes, and the
  administrative user lifecycle endpoints.
- `GET /api/v2/health` drops the exact PHP version and adds `setup.required`.
  `GET /api/v2/system/status` is administrator-only. Engine listings drop
  `binary`; non-admin image list/show responses omit `path` and
  `backing_file`. `GET /api/v2/system/settings` is filtered for non-admins.
- Lab lists add the nullable `owner_username` field. `counts.networks` and
  `network_list` now include zero-attachment networks. Lab/interface payloads
  accept the host network `type`/`uplink` fields (authorization is from the
  authenticated role, not the request). RAM violations now return a specific
  422 instead of being silently clamped.
- `scopes: []` on token creation is rejected (422); omitted scopes still
  default to `read,write`. Console capabilities are returned as a body field
  with a 60-second expiry instead of appearing in a WebSocket URL.
- The `.unl` format and the v1/v2 request/response shapes are otherwise
  unchanged; there is no removed endpoint. Strict semver parsers may need to
  accept the prerelease version string `1.6.0-rc1` from `/api/v2/version` and
  `/api/v2/health`.

## Upgrade and migration

- Two migrations are new since v1.5.8 and run forward-only at API startup:
  `009_guest_users.sql` adds `users.guest` (INTEGER NOT NULL DEFAULT 0) and the
  `users_guest` index; `010_user_role_default.php` changes the `users.role`
  default from `'admin'` to `'user'`. Existing users keep their stored role;
  only newly created accounts are affected, and fresh installs get the
  `user` default from the updated `001_initial.sql`.
- SQLite cannot alter a column default in place, so 010 performs the documented
  table rebuild: it first writes a `VACUUM INTO` backup to
  `<data_dir>/backups/users-role-default-<UTC>-<rand>.sdb` (mode `0600`), then
  copies every row into a replacement table, drops and renames it, and
  verifies `PRAGMA foreign_key_check` outside the migrator's wrapping
  transaction so foreign keys are not cascaded. Keep that backup until the
  upgrade is confirmed. If `users.role` already defaults to `'user'` and the
  database passes the foreign-key check, the migration is a no-op.
- No `.unl` lab-format change is involved. Stop the agent and the web tier,
  back up `/etc/teralab` and `/var/lib/teralab`, install `1.6.0~rc1-1` (or
  check out `v1.6.0-rc1` for a source install) and start the agent; see
  `UPGRADE.md`. Do not run older code against the migrated database — restore
  the backup for a rollback. One administrator maintenance reconcile is needed
  to reclaim runtime slots leaked by older builds; deletion does not invoke
  global reconcile.

## Known limitations

- Host uplinks are Linux host bridges only: OVS host bridges are rejected,
  allowlist changes need an agent restart, there is no VLAN tagging on the
  uplink, and the legacy HTML UI can display but not author host networks.
  EVE-NG re-save drops the binding and leaves an isolated `pnetN`. LabsView's
  Duplicate action is not client-gated for host labs (the summary has no host
  indicator); the API refuses it with 403.
- Docker image overrides are exact-string matches only, with no
  equivalent-tag or registry normalisation. Legacy labs are not rewritten;
  non-admin authoring/start of a legacy override fails with an actionable
  error. RAM values that were previously clamped now return 422.
- Capture capabilities are single-use and expire after 60 seconds; an
  interrupted stream cannot be replayed. The desktop helper needs a
  user-installed Wireshark, is not part of the server package, and signing or
  notarisation of its installers needs release-environment credentials that
  are never committed.
- The 010 table rebuild writes a database backup before changing the schema;
  a rollback requires restoring that or the operator backup. Runtime slots
  leaked by older builds are not migrated automatically.
- Standalone networks and direct-link rendering are editor/API presentation
  changes; imported network metadata is preserved but no new VLAN or routing
  behaviour is added. KSM is optional and needs a compatible kernel/systemd.
- This is a release candidate: the annotated tag `v1.6.0-rc1` is attached to a
  draft prerelease. Live-lab validation and the deployment/live merge gate are
  not asserted by this note (see Validation).

## Licensing and provenance

Licence is AGPL-3.0-or-later; UNetLab-derived files keep their BSD-3-Clause
notices with modification dates and AGPL notices where modified. `LICENSE`,
`NOTICE`, `PROVENANCE.md`, `LICENSES/README.md` and `docs/SBOM.md` are current
for this release. Dependency changes in this line are pinned: `gorilla/websocket`
`v1.5.4-0.20240701034025-d67f41855da4` with `golang.org/x/net v0.63.0`
(indirect), Vitest 5.1.2 with a patched `minimatch` 11.0.10 override, and a
separate stdlib-only helper Go module. Wireshark/TShark/dumpcap
(GPL-2.0-or-later) and libpcap (BSD-3-Clause) remain separate
packages/processes, as do QEMU, Dynamips, IOL, VPCS, Open vSwitch, Docker and
the kernel. No vendor image, firmware, Wireshark artwork or logo is bundled.
Owner approval for prerelease tags (`vMAJOR.MINOR.PATCH-rcN`) is recorded in
the v1.6.0-rc1 plan; the tag is annotated and never moved.

## Validation

Results actually run on the final rc1 validation tree:

- API: `composer test` — 791 tests, 6975 assertions; PHPStan reports no errors.
- UI: 468 unit tests pass, the production build succeeds, and the mock E2E run
  is green with the final `1.6.0-rc1` version assertion in place.
- Favicon suite: 14 tests pass, including the palette/no-xlink and Apache
  alias assertions.
- CI harness: evidence module 18 tests; phase0 41 cases; phase1 100 cases;
  phase7 62 cases; workflow-tools PASS; shellcheck PASS.
- OpenAPI contract test: `cd api && vendor/bin/phpunit tests/OpenApiTest.php`
  — OK, 7 tests, 420 assertions.
- Release gate: `./scripts/teralab-project-init.sh --check` — OK (`release
  checks OK`, exit 0).

No deploy, live-check or live-lab result is claimed in these notes.

# TeraLab v1.5.8 release notes

- Release date: 2026-11-21
- Previous release: v1.5.7
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

v1.5.8 changes the user interface only. There is no API change, no database
migration, no lab-format change and no new dependency. The browser client
already had every endpoint these changes call; the release wires the editor and
the Images page to them properly.

## Adding a node starts from the template's image

When a template has at least one mapped image, adding a node from the template
picker now fills the node's image field immediately:

- With one mapping, the node gets that image's reference.
- With several mappings, the node gets the mapping whose display name sorts
  first, so the result is stable across adds; the Inspector still lets you pick
  another mapped image.
- A template without a mapping keeps the old behaviour: an empty image field
  and the usual hint that an image still has to be chosen.
- Text and picture nodes never receive an image, even if a mapping exists for
  their template.

The same rule applies to every copy when several nodes are added at once.

## Inspector lists the template's mapped images

The image selector in the Inspector now offers only the images mapped to the
node's template, as long as the template has at least one mapping. Templates
without a mapping keep the previous list: every image of the node's engine kind.

- A node value that is not in that list is preserved and still shown as
  `⚠ <reference> (not mapped to this template)`, so an existing lab does not
  lose an image silently when a template mapping changes.
- The ISO selector is unchanged.

## One rename dialog for display name and reference

The Images page no longer uses two `window.prompt` flows. A single **Rename**
dialog edits both fields:

- The display name and the lab-facing reference are prefilled with the current
  values.
- Both fields are validated inline before Save is enabled: the display name
  must be non-empty, at most 128 characters and free of control characters; the
  reference must be a single name — no spaces (including non-breaking and
  other Unicode spaces), no control characters, no `/` or `\`, no `..`, at most
  128 characters. Both limits are byte lengths, matching the API.
- Only the fields that actually changed are sent. The dialog calls the existing
  `PATCH /api/v2/images/{id}` through `renameImage` and `setImageReference`.
- A 409 "Another image already uses that reference." is shown as an error toast.
  If the display name was already stored by the first of the two requests, the
  dialog stays open with the rejected reference and the row behind it is
  refreshed, so the half-applied rename is visible.

## API changes

None. No endpoint, request field or response shape changed, and no new endpoint
was added. The rename and template-mapping endpoints pre-date this release.

- `PATCH /api/v2/images/{id}` with `name` or `reference` is API-tested in
  `api/tests/Phase1ApiTest.php` (`PATCH` rename) and the reference rules in
  `api/tests/ImageReferenceTest.php`, `ImageReferencesTest.php` and
  `ImageStoreTest.php`, including the duplicate-reference 409.
- The template mapping used by the picker and the Inspector is the existing
  `images.template` field and `PUT /api/v2/images/{id}/template`.
- Nothing here is a breaking change.

## Upgrade and migration

v1.5.8 is a patch release. There is no database migration, no `.unl` lab-format
change, no change to the `/var/lib/teralab` layout and no server-side change
beyond the version string. The normal upgrade path in `docs/UPGRADE.md` — stop
the agent, back up `/etc/teralab` and `/var/lib/teralab`, check out `v1.5.8`,
run `packaging/teralab/install.sh`, start the agent — applies unchanged. No
backup step is added or removed by this release.

Existing labs are unaffected: node image values stay as stored, and the new
prefill only applies to nodes added after the upgrade.

## Known limitations

- The prefill is deterministic, not "last used": with several mappings the
  first display name wins. Change the image in the Inspector if another mapping
  is wanted.
- All copies of a batch add get the same prefilled image.
- Inspector scoping relies on the image's `template` field. An image with no
  template is only offered for templates that have no mapping of their own.
- The rename dialog is not transactional. When both fields change it sends two
  `PATCH` requests; if the second fails, the display name is already stored and
  the dialog stays open on the rejected reference.
- The `⚠ <reference> (not mapped to this template)` option only exists while
  the node keeps that value; selecting another image discards it.

## Licensing and provenance

No new dependency, no new upstream-derived code and no modified BSD-3-Clause
file. `LICENSE`, `NOTICE`, `PROVENANCE.md`, `LICENSES/README.md` and
`docs/SBOM.md` change only in their version strings.

## Validation

Verified in the release tree:

- UI unit tests: 40 tests in 2 files pass (`npm test`).
- UI production build: `npm run build` succeeds.
- Mock-server end-to-end run: `UI_E2E_OK` with no page errors. The run asserts
  that a node added from the mapped template carries `base.qcow2`, that the
  Inspector of that node lists only the mapped image (the extra image mapped to
  another template is absent), that an IOL node from an unmapped template keeps
  an empty image, and that the rename dialog is prefilled with the current name
  and reference.
- PHP suite: 141 tests, 1309 assertions; PHPStan reports no errors. Unchanged
  by this release.
- Go: no Go file changed in this release.

The browser checks above run against the mock server in `ui/e2e/`. No live
installation was validated for this release; the release note claims are
limited to that harness and the unit tests.

# TeraLab v1.5.7 release notes

- Release date: 2026-11-21
- Previous release: v1.5.6
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Reconcile reclaims the run directory of a deleted lab

`POST /api/v2/maintenance/reconcile` did not reclaim the run directory of a lab
that had been started and then deleted. This was found during live validation
right after the v1.5.6 deployment.

The agent keeps a node in its in-memory map after the node stops, and the
reconcile sweep treated every entry in that map as live. A stopped node
therefore still counted as a live member of its lab, its lab directory was
treated as protected, and the directory was skipped by the sweep that is
supposed to remove labs missing from the keep-set.

Only `running` nodes now protect a lab directory:

- A node in state `stopped` no longer keeps its lab directory alive. The lab
  directory is reclaimed with the rest of the directories outside the
  keep-set.
- State left on disk for a node that is not running is cleaned as stale: a
  matching process (if any) is killed, and its taps, cgroup and state file are
  removed.
- A `running` node still protects its lab directory even when the lab is absent
  from the keep-set, so an in-flight lab is never swept mid-run.
- Directories of labs the agent never remembered were already reclaimed; this
  release closes the primary case, the lab the agent started itself.

Two regression tests cover both sides:
`TestReconcileRemovesLabDirectoryOfStoppedNode` (lab directory, node directory
and cgroup of a stopped node are removed) and
`TestReconcileKeepsRunningNodeLabDirectory` (a running node's lab survives).

## Behaviour changes

- A lab whose nodes are all stopped no longer pins its run directory. Its run
  directory is reclaimed on the next reconcile once the lab is gone from the
  keep-set, which is what deleting a lab already advertised.
- Nothing else is pruned more aggressively: labs that still exist are in the
  keep-set, and running nodes are protected regardless.

## API changes

None. The endpoint, its request body and the `ReconcileResult` fields
(`killed_processes`, `removed_links`, `removed_dirs`, `removed_cgroups`) are
unchanged; only the agent's decision about which directories are live changed.
No breaking change.

## Upgrade and migration

v1.5.7 is a patch release. There is no database migration, no `.unl` lab-format
change and no change to the `/var/lib/teralab` layout. The normal upgrade path
in `docs/UPGRADE.md` — stop the agent, back up `/etc/teralab` and
`/var/lib/teralab`, check out `v1.5.7`, run
`packaging/teralab/install.sh`, start the agent — applies unchanged. No backup
step is added or removed by this release.

## Known limitations

- Reconcile only reclaims. It does not delete labs from the API database, and
  it does not remove image files referenced by a reclaimed lab.
- The keep-set comes from the API. Running reconcile while the API cannot read
  the live lab list is still refused by the endpoint, as in v1.5.6.
- Reconcile does not change the agent's in-memory node list. A stopped node
  stays in it until it is wiped, as before; it simply no longer protects a lab
  directory.

## Licensing and provenance

No new dependency and no new upstream-derived code. No BSD-3-Clause file was
modified. `LICENSE`, `NOTICE`, `PROVENANCE.md`, `LICENSES/README.md` and
`docs/SBOM.md` change only in their version strings.

## Validation

Verified in the release tree:

- PHP suite: 141 tests, 1309 assertions; PHPStan reports no errors.
- Go: all packages pass uncached (`go test -count=1 ./...`), including `-race`
  for the `engine` and `agent` packages; both new reconcile tests pass.
- UI: only version strings changed in `ui/`. UI tests and the production build
  were not re-run for this release and are unchanged from v1.5.6.
- Release gate green: `scripts/teralab-project-init.sh --check` (artifact
  policy, licence headers, PHP lint, secret scan, shellcheck).

Live check after deployment: start a lab, delete it, call
`POST /api/v2/maintenance/reconcile`, and confirm the lab's run directory is
listed in `removed_dirs`.

# TeraLab v1.5.6 release notes

- Release date: 2026-11-21
- Previous release: v1.5.5
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## IOL embedded-config fidelity

Two long-standing IOL boot problems are fixed in the agent; neither was an IOL
bug, both are standard IOS behaviour.

- **Layer-2 VLANs are applied.** IOS keeps VLAN 1–1005 in the VLAN database
  (`vlan.dat`), and in the default VTP server mode the `vlan` lines of a
  startup configuration are ignored. For the L2 image the agent now inserts
  `vtp mode transparent` before the first VLAN definition in the generated
  startup config, so the VLANs are part of the configuration and are created on
  boot. The rest of the file is byte-identical, and the insertion is idempotent.
- **IPv6-only interfaces come up.** IOS does not restore `no shutdown` from a
  startup config for an interface that has an IPv6 address and no IPv4 address.
  After boot the agent replays `no shutdown` on exactly those interfaces over
  the existing console fan-out, once the device answers with a prompt. It never
  overrides an explicit `shutdown`, and it skips the replay with a log line when
  the configuration sets an `enable` password (the replay cannot enter
  configuration mode without credentials). The replay is bounded at 60 s; a
  timeout is a warning and never fails the node start.

IOL applies the embedded configuration on a node's **first boot**; NVRAM saved
on the device wins afterwards. Editing a saved lab's config therefore still
requires a **wipe** before the change takes effect.

## QEMU parameters from templates and users

The engine no longer chooses machine, NIC, CPU, accelerator or disk interface
itself when a template or node provides them. Templates may set structured
options — `qemu_nic`, `qemu_machine`, `qemu_arch`, `qemu_cpu`, `qemu_accel`,
`qemu_disk_interface` — and a node can override each one. The legacy
`qemu_options` string is still parsed: known flags fill only empty structured
fields, engine-owned flags are dropped, and the remaining arguments go through
an allow-list before QEMU sees them.

- The Catalyst 8000V template now selects `vmxnet3` (`e1000` is not a supported
  C8000V vNIC); `virtio` maps to `virtio-net-pci`; PAN-OS keeps `e1000`
  explicitly.
- A template that sets nothing still gets `e1000`, so existing guests keep
  their model.
- The API validates options when a template is saved and when a node spec is
  built; the agent validates again before start. Unsafe extras (paths, sockets,
  host devices, unknown flags) are rejected rather than passed to QEMU.
- The effective QEMU command line is logged once per node start.

## LACP on the Linux bridge

LACP EtherChannels now form on the default Linux bridge backend without OVS
and without a patched kernel. The bridge-level `group_fwd_mask` cannot forward
LACP, so the agent writes a per-port mask to
`/sys/class/net/<bridge>/brif/<tap>/group_fwd_mask`: `0x5` by default (STP +
LACP). This needs Linux ≥ 4.15, where the per-port mask only reserves MAC pause
frames.

`TERALAB_BRIDGE_GROUP_FWD_MASK` overrides the value (`0` disables the per-port
write and restores strict 802.1D filtering; malformed values are rejected when
the agent loads its configuration). A kernel or backend without the attribute
logs one warning per bridge and continues — forwarding failures never block a
lab from starting.

## Lifecycle and topology

- **A network must have at least two attached interfaces.** Deleting a node now
  detaches the surviving peer, removes the network object and clears dangling
  `network_id` references. The editor applies the rule immediately on delete,
  port-count shrink and template change; `create`, `save` and `import` enforce
  it as the authority, so an API client cannot persist a dead link. Segments
  shared by three or more nodes keep their remaining members.
- **Per-node `ready`.** `GET /api/v2/labs/{id}/nodes` now reports `ready` next
  to `state`. It turns true when the console can be driven — an IOL or VPCS
  prompt was seen, or a QEMU guest produced console output — and false again
  when the node stops. `running` still means only that the engine process is
  up.
- **SQLite busy handling.** `busy_timeout` rises from 5 s to 15 s, and
  idempotent writes (session last-seen, audit insert, lab-lock upsert, snapshot
  insert) retry a bounded number of times on `SQLITE_BUSY`/`database is
  locked`. Non-busy errors are rethrown immediately, and writes that allocate
  external resources are never retried.
- **Orphan run directories can be reclaimed.** `POST /api/v2/maintenance/reconcile`
  now sends the live lab ids as a keep-set, so the agent removes run directories
  that belong to no existing lab (trash excluded) while never removing a
  directory that still holds a live node. The raw agent endpoint also accepts
  an explicit empty list, which prunes every non-live lab directory; without a
  body (and on the agent's own startup pass) lab directories are left alone
  because the lab set is unknown then.

## Documentation

- `docs/LAB-FORMAT.md` gains **What the engines apply at boot**: IOL first-boot
  and NVRAM behaviour, VTP-transparent VLANs, the IPv6 admin replay, the setup
  dialog, the `running`/`ready` distinction and QEMU guest configuration.
- `docs/INSTALL.md` explains the per-port forwarding knob for EtherChannel and
  LACP, and the QEMU parameter keys, the C8000V `vmxnet3` requirement and the
  `e1000` fallback.
- `docs/API.md` documents `cpu_usage_percent`, `ready` and the link invariant.

## Compatibility notes

- **No database migration and no `.unl` format change.** Labs and the
  `/var/lib/teralab` layout are unchanged; the normal upgrade backup in
  `docs/UPGRADE.md` is sufficient.
- **QEMU parameters are resolved from the template when a node starts**, so
  editing a template affects the next start of its nodes; the resolved values
  are not written into the lab file. A node's `qemu_*` attributes override the
  template.
- **Legacy `qemu_options` is still accepted** and is parsed and validated as
  before. The built-in templates were migrated to the structured keys so the
  two mechanisms do not drift.
- **`e1000` remains the fallback** when a template sets no NIC, so existing labs
  behave as before unless their template or node asks for another model.
- **IOL config edits need a wipe**, because NVRAM wins after the first boot.
- **Existing labs are pruned on their next save or import**; there is no
  separate bulk topology sweep in this release. Opening and saving a lab cleans
  dangling and single-ended networks.
- **Run-directory pruning uses the live lab set.** The maintenance endpoint
  sends the live lab ids (trash excluded) as the keep-set; trashed or deleted
  labs' run directories are reclaimed.
- **`ready` is additive.** Clients that ignore the new field keep working, and
  the v1 and v2 request and response shapes are otherwise unchanged.
- Per-port forwarding also lets BPDUs cross the emulated segment, which models a
  real cable; the knob restores the strict behaviour.

## Licensing and provenance

No new dependency and no new upstream-derived code; three existing BSD-3-Clause
templates (`csr1000v`, `paloalto`, `vwaas`) were modified and now carry the
required modification date and AGPL notice for the modifications, keeping their
original notices. `LICENSE`, `NOTICE`,
`PROVENANCE.md`, `LICENSES/README.md` and `docs/SBOM.md` change only in their
version strings.

## Validation

Verified in the release tree:

- PHP suite: 141 tests, 1309 assertions; PHPStan reports no errors.
- Go: all packages pass, including `-race` for the engine, network and agent
  packages.
- UI: 32 tests pass and the production build succeeds; the mock e2e
  passes when run alone (`UI_E2E_OK`).
- Release gate green: `scripts/teralab-project-init.sh --check` (artifact
  policy, licence headers, PHP lint, secret scan, shellcheck).

Live-lab validation (IOL L2/IPv6 labs, C8000V interfaces, LACP EtherChannel and
a delete-node repro) is pending the v1.5.6 deployment.

# TeraLab v1.5.5 release notes

- Release date: 2026-11-20
- Previous release: v1.5.4
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Editor chrome

The Align buttons, the Validate button and the Save button are removed from
the editor. The pane context-menu Validate entry and the validation panel went
with them.

Saving is unchanged: autosave (1 s debounce), Ctrl+S, the save-state
indicator, the conflict modal, and the silent saves before start, stop and wipe
all remain. Problems are still reported where they block work — import warnings
and node-start errors are unchanged. There is no standalone topology
validation until passive validation on save lands as a follow-up.

## Add link in the top bar

"+ Add link" now sits next to "+ Add node" in the top bar and is always
enabled. The link dialog validates the selection itself ("Choose two nodes and
interfaces", "Pick two different nodes"), so there is nothing to disable.

## Add several copies of a template at once

The template picker has a **Count** field: 1 to 20 copies of a template can be
added in one action. The copies cascade in a grid from the click point (or the
viewport centre), and one undo step removes the whole batch. Add text and Add
picture keep adding a single element.

## Zoom controls and minimap

The Vue Flow zoom controls and the minimap are no longer covered by the bottom
toolbar or the status bar, and they stay clear of the console dock, including
after the dock is resized. With the console open they sit above it.

## Resizable console dock

The console dock has a drag handle on its top edge. Drag it, press Up/Down
while it is focused, or double-click it to return to the default. The height is
clamped to 140 px – 75 vh and stored per user in the browser (`localStorage`,
key `teralab.console-h.<user>`). It is applied through the `--console-h` CSS
variable, which the editor chrome and the Vue Flow panels now follow; the
default is the previous 332 px, so nothing moves until someone drags. The
height is a browser preference only — nothing is stored on the server.

## No resize frames in the device console

The telnet console no longer sends `{"type":"resize",…}` frames — neither on
open nor on fit-driven terminal resizes.

The agent still understands the frame: the serial console bridge consumes a
strictly shaped resize control frame — a JSON object with exactly `type`
(`"resize"`), `cols` (1–1024) and `rows` (1–256), all integers — applies it to
the node's PTY with `pty.Setsize`, and never forwards it. Every other frame,
including binary traffic, plain text, malformed JSON, extra keys and
out-of-range values, passes through byte-for-byte. The VNC and TCP bridges are
unchanged (raw passthrough). No client can write control JSON into a device
console again.

## System page: operational status only

The System → Host tab no longer shows the raw host-JSON card or the duplicated
version badge. Engines that are not installed and interfaces that are down use
a neutral grey dot; red is reserved for real errors. A new **CPU usage** card
shows a measured percentage.

## CPU usage in the host status

The agent's host status gains `cpu_usage_percent`: two `/proc/stat` samples
about 250 ms apart, bounded by the request context, reported to one decimal
place. It is `0` when sampling is unavailable (for example off Linux, or when
`/proc/stat` cannot be read), and the two-sample wait adds roughly 250 ms to a
host-status call. The Load 1/5/15 card keeps bare unitless load averages.

## About page: licence and provenance only

About is now a pure licence/provenance display: components are listed by name
and licence with no status colours. Product, Licence, the source link, the
no-warranty notices and the version badge all remain. The System page no longer
duplicates the version; About and the header badge are where it shows.

## Compatibility notes

- No API shape change: the v1 and v2 endpoints keep their request and response
  shapes. The only addition is `cpu_usage_percent` in the agent host-status
  payload consumed by the System page; `docs/API.md` is unchanged in this
  release.
- The reported product version is now `1.5.5`.
- No database migration and no lab-format change: labs, image references and
  the `/var/lib/teralab` layout are unchanged. There is nothing to migrate and
  no additional backup is required beyond the normal upgrade backup described
  in `docs/UPGRADE.md`.
- Removing the Validate button is intentional. Import warnings and node-start
  errors still surface problems; passive validation on save is a follow-up.
- The console height is a per-user browser preference, not part of a lab or an
  account. Clearing site data restores the 332 px default.
- The System page no longer shows the version; About does, next to the
  unchanged header badge.
- The mock e2e threshold (10 s for 100 nodes) is pre-existing, and the suite
  can flake on a concurrently loaded host.

## Licensing and provenance

No new dependency and no upstream-derived code. The About cleanup keeps every
AGPL-required notice (product, licence, source link, no-warranty text); it only
removes status colouring. `LICENSE`, `NOTICE`, `PROVENANCE.md` and `LICENSES/`
change only in their version strings.

## Validation

Verified on the running stack:

- The host status reported `cpu_usage_percent` (for example `2`), and the
  System CPU usage card rendered it with a `%`.
- A resize control frame sent to a real IOL console was consumed: the device
  output showed only the following `show clock` command, with no JSON.
- The Test lab starts normally.
- PHP suite: 105 tests, 1116 assertions, PHPStan clean.
- Go: all packages, including `-race` for the console, system and engine
  packages.
- UI: 24 tests and a successful build.
- Mock e2e passes when run alone (`UI_E2E_OK`, about 8.9–9.8 s). The 10 s
  threshold for 100 nodes is pre-existing, and a concurrently loaded host can
  make the suite flake.

# TeraLab v1.5.4 release notes

- Release date: 2026-11-20
- Previous release: v1.5.3
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Adopt an existing `/opt/unetlab/addons` tree in place

A host migrating from UNetLab, EVE-NG or PNetLab usually already has its images
under `/opt/unetlab/addons`, often tens or hundreds of GiB. TeraLab can now
register those images **without copying or re-uploading a single byte**.

Recognised layouts:

- `qemu/<folder>/` — one appliance per folder; the primary disk is
  `hda.qcow2`, else the first `*.qcow2`. Further disks and ISO files become
  separate entries.
- `iol/bin/*.bin` — IOL images.
- `dynamips/*.image`, `*.bin` — Dynamips IOS images.
- `docker/` — skipped: there is no Docker engine integration.

For each selected file TeraLab creates a symlink inside the official store,
`/var/lib/teralab/images/<kind>/<id>/<basename>`, pointing at the existing
addon file. The database row points at that store path and is marked
`external = 1`. The addons tree is never modified.

Reference rules follow the public UNetLab/EVE-NG conventions: a QEMU node's
`image` attribute resolves to the addon **folder name** (so a lab with
`image="csr1000vng"` matches), and IOL/Dynamips references use the filename.
Secondary files use `<folder>-<basename>`. Each image gets a template
suggestion (exact id match after lowercasing, else the longest template id
that is a prefix of the folder or file name), which the administrator confirms
or overrides in the dry run.

Ways to run it:

- **UI:** Images → Adopt images… — admin only: dry run, per-file status,
  template selection, confirm, per-file import summary, then the list shows a
  "linked" badge and an "Unlink" action.
- **API:** `POST /api/v2/images/import` with `root`, `dry_run` (default
  `true`), `files`, and optional `templates`; admin role plus CSRF and
  authentication; audited as `image.import`.
- **CLI:** `sudo php /opt/teralab/packaging/teralab/import-legacy.php
  --legacy-addons=/opt/unetlab/addons`. The path defaults to
  `/opt/unetlab/addons`, `--legacy-db` is optional when `--legacy-addons` is
  given, and the CLI runs as root, so files unreadable by `www-data` still
  import.

### Security model

- The agent accepts a resolved path only under the primary image store or an
  approved extra root. The new colon-separated `TERALAB_IMAGE_EXTRA_ROOTS`
  variable lists those roots (systemd default: `/opt/unetlab/addons`); relative
  paths are rejected at startup, extra roots are never scanned automatically,
  and a non-existent root is inert. A store symlink pointing outside all
  approved roots is still rejected.
- Every selected file is re-validated to resolve under the scanned root before
  its store link is created.
- `iourc` and any licence-looking file are never registered.
- The import endpoint is administrator-only.
- Uploads keep the existing single-root rules; nothing changes for them.

### Removing a linked image

Unlinking (delete) removes the database row and the store-side symlink only.
The legacy addon file is never deleted. The running-node and lab-reference
guards apply to linked images as before.

### Quota and backup

Linked images consume no store space and are excluded from the store quota
sum (`external = 1`). Backup export/restore round-trips the `external` flag;
on restore, linked rows whose target is missing on the new host are skipped and
counted.

### Fixes

- Deleting or unlinking an image that is only used by stopped nodes no longer
  fails with "in use by a running node"; the guard now considers running nodes
  only. The lab-file reference guard is unchanged.

### Limitations

- Adoption computes a SHA-256 checksum; large images take time. The UI imports
  per selection, the CLI has no runtime limit.
- Files that `www-data` cannot read are reported as `unreadable`; fix
  permissions or use the root CLI path.
- Docker addons are skipped.
- QEMU images with a backing file are adopted with a warning (uploads still
  reject backing files).
- If the addons tree is moved or removed, linked nodes fail to start with a
  clear file-not-found error; unlink and re-adopt. Re-adopting a dangling row
  currently reports `duplicate` until the stale row is unlinked.
- **Compatibility note:** on a TeraLab host `/opt/unetlab` is normally a
  symlink to `/opt/teralab`. A tree created at `/opt/unetlab/addons` then lives
  inside the install tree, and the installer's `rsync --delete` replaces it on
  upgrade. The intended migration case is a host with a real `/opt/unetlab`
  directory; if the addons tree is elsewhere, add its path to
  `TERALAB_IMAGE_EXTRA_ROOTS`.

### API and upgrade notes

- New endpoint `POST /api/v2/images/import` (administrator only).
- The image representation gains `external` (`0` or `1`).
- Migration `008_external_images.sql` adds the `external` column and an index.
  This is the only automatic database change; there is no lab-format change.
- `import-legacy.php` behaviour change: `--legacy-db` is now optional when
  `--legacy-addons` is supplied.

### Licensing and provenance

No new dependency and no upstream-derived code: `NOTICE`, `PROVENANCE.md`,
`LICENSES/` and the device templates are unchanged apart from version strings.

## Validation

Verified on the running stack:

- API dry run reported `new 4, unreadable 1, skipped 2`; template suggestions
  were `csr1000vng → csr1000v`, `vios-adventerprisek9-m → vios`, and
  `c7200.image → c7200`; `iol/bin/iourc` was skipped as a licence file; a
  mode-000 qcow2 was reported `unreadable`.
- Import: 4/4 `imported` with `external = 1`; store links resolved to
  `/opt/unetlab/addons/...`; a byte-identical pair was reported `duplicate`.
- Unlink (`DELETE /api/v2/images/{id}`) removed the row and the store link;
  the target files stayed intact.
- CLI `import-legacy.php --legacy-addons=/opt/unetlab/addons` reported
  `existing 4` and imported the root-only-readable file (`imported 1`).
- An EVE-NG-format lab with `image="csr1000vng"` imported with zero warnings;
  a QEMU node using it stayed running with its process alive (store
  directories are created `0755`, like uploads, so the `teralab-vm` QEMU
  process can open the link).
- PHP suite: 102 tests, 1095 assertions, PHPStan clean. Go: all packages,
  including `-race`. UI: 23 tests and a successful build. Release gate green.

# TeraLab v1.5.3 release notes

- Release date: 2026-11-20
- Previous release: v1.5.2
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Twelve new built-in device templates

The built-in catalogue grows from 52 to 64 entries. All twelve new templates
are metadata only (`schema: 1` YAML), TeraLab-authored under
AGPL-3.0-or-later, and reuse existing icons. No vendor template, icon, image,
firmware or licence material is bundled.

Cisco Catalyst 8000V and Firepower:

- `c8000v` — Catalyst 8000V edge router: 4 vCPU, 8 GiB RAM, 4 NICs, telnet.
- `ftd7` — Firepower Threat Defense 7 (FTDv): 4 vCPU, 8 GiB RAM, 6 NICs, VNC.
- `fmc7` — Firepower Management Center 7 (FMCv): 4 vCPU, 28 GiB RAM, 1 NIC,
  VNC.

Legacy Viptela ids:

- `vtmgmt` — vManage: 4 vCPU, 32 GiB RAM, 2 NICs, telnet.
- `vtsmart` — vSmart: 4 vCPU, 8 GiB RAM, 2 NICs, telnet.
- `vtbond` — vBond: 2 vCPU, 4 GiB RAM, 2 NICs, telnet.
- `vtedge` — vEdge: 1 vCPU, 1 GiB RAM, 5 NICs, telnet.

Catalyst SD-WAN ids (best-effort naming compatibility with current Cisco
product names):

- `catmanager` — Catalyst SD-WAN Manager (formerly vManage): 4 vCPU, 32 GiB.
- `catcontrol` — Catalyst SD-WAN Controller (formerly vSmart): 4 vCPU, 8 GiB.
- `catvalid` — Catalyst SD-WAN Validator (formerly vBond): 2 vCPU, 4 GiB.
- `catvedge` — Catalyst SD-WAN Edge (formerly vEdge): 1 vCPU, 1 GiB, 5 NICs.
- `catc8k` — Catalyst 8000V SD-WAN Edge (cEdge): 4 vCPU, 8 GiB, 4 NICs.

`catc1k` was in the approved plan but is not shipped: Cisco has no Catalyst
1000V virtual platform, and the plan explicitly allows dropping it.

## Known limitation: templates are metadata only

The engine does not consume the template `options` block yet. NIC model and
QEMU arguments beyond the generic QEMU path are therefore not applied in this
release. Starting FTD and FMC, which need VNC and a vendor-specific disk
layout, and multi-disk SD-WAN Manager nodes, is **not yet guaranteed**. The
metadata is correct and forward-compatible; the engine work is deferred.

High RAM defaults are deliberate vendor floors, not typos: `fmc7` (28 GiB)
and `vtmgmt`/`catmanager` (32 GiB). A host must have enough memory to start
those nodes.

No UI badge and no port-naming options are added in this release.

## Licensing and provenance

- Every new template is TeraLab-authored `AGPL-3.0-or-later` with an SPDX
  header; none is derived from UNetLab, EVE-NG or a vendor template.
- SD-WAN ids are best-effort naming compatibility only; no vendor template,
  icon, image or licence material was copied.
- `fortinet.yaml` and the existing BSD-3-Clause templates are untouched.

## Compatibility notes

- No API schema, lab format or database migration changed.
- `GET /api/v2/templates` now returns the 64 built-in templates (plus any
  custom templates installed).
- The OpenAPI document only has its version bumped.

## Validation

- `64 templates checked, 0 problems` from the template schema check.
- PHP suite: 84 tests, 874 assertions; PHPStan clean.
- Release gate green.
- On the deployed pre-release API, `GET /api/v2/templates` returned 64
  entries with all 12 new ids present, and `catc1k` returned `404`.

# TeraLab v1.5.2 release notes

- Release date: 2026-11-20
- Previous release: v1.5.1
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## A failed node start no longer destroys a running lab's network

v1.5.1 called `lab.cleanup` on any per-node start failure. That included the
harmless "node is already running" error, so starting a node that was up deleted
every bridge and tap of the lab while its engines kept running. The result was
confusing: interfaces still reported `up/up` and still answered L1 keepalives,
but ARP, CDP and ping were dead because the links underneath were gone.

- **Fixed:** a failed per-node start, including "node is already running", no
  longer cleans up the lab. Only the node that failed is affected.
- **Fixed:** the full-lab start rollback removes lab links only when no node of
  the lab is still running. A failed rollback stop no longer costs a live node
  its links.
- **Fixed:** the agent's `lab.cleanup` and the reconcile sweep keep the taps
  **and bridges** of running nodes; links that are actually removed are logged
  at WARN.
- **Fixed:** failed node actions (`lab.node.start|stop|wipe`) are written to the
  audit log with result `error` and the agent's message, so a destructive
  failure is visible after the fact.
- **Host firewall:** the installer now enables `teralab-firewall.service`, which
  allows forwarded IP traffic between TeraLab lab bridges (IPv4, plus IPv6
  when `ip6tables` is available). On Docker hosts `br_netfilter` and a
  `FORWARD` policy of `DROP` otherwise drop lab traffic while
  ARP and CDP still pass, so labs looked connected but could not ping. The
  single rule is scoped to `tl*` and leaves `docker0` untouched.

### UI

- The editor offers only the controls that are valid for the current node
  state: a running node offers Stop, a stopped node offers Start/Wipe.
- Node state is refreshed after every node action and after lab start/stop, so
  the controls follow reality instead of a stale snapshot.
- Bulk actions skip nodes that are not eligible for the action.

### Compatibility notes

- No database migration and no lab-format change. `docs/LAB-FORMAT.md` is
  unchanged and v1.5.1 labs need no conversion.
- No API shape change; the OpenAPI document only has its version bumped. The
  only API-visible difference is the additional audit-log entries for failed
  node actions.
- A lab that lost connectivity under v1.5.1 needs only a stop and a start to
  rebuild its bridge and taps. Engine nvram, including configured IP addresses,
  lives in the run directory and survives the restart. See `docs/UPGRADE.md`.
- Known limitation carried over from v1.5.1: legacy labs are rewritten as format
  v2 on their first save, including autosave, and that rewrite is one-way.
  Back up `/var/lib/teralab` before upgrading if you may need to roll back.
- Cloud/NAT/OVS networks are still preserved but run as isolated bridges, and
  Docker/EVE-NG switch nodes still import without starting (unchanged from
  v1.5.1).

## Validation

- Covered by PHP API and service tests, Go agent tests (including the new
  cleanup regression test), UI unit tests, and the mock UI E2E run; release gate
  run at packaging time.
- Verified live on the release host:
  - starting an already-running node returns `400` and leaves all 5 lab links
    in place;
  - the maintenance reconcile keeps the links of a running lab;
  - failed node actions appear in the audit log with result `error`;
  - a lab broken by v1.5.1 recovers with a stop and start;
  - IOL↔IOL ping succeeds 5/5 once the lab bridge firewall rule is present.

# TeraLab v1.5.1 release notes

- Release date: 2026-11-20
- Previous release: v1.5.0
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Portable lab format and EVE-NG import

TeraLab now saves labs in a portable format that is a superset of the modern
EVE-NG `.unl` file:

- **Import** accepts legacy TeraLab/UNetLab files, modern EVE-NG labs and the
  new TeraLab format. EVE-NG base64 startup configs are decoded, IOL interface
  ids are reconstructed, cloud/NAT/OVS network types are preserved, and
  EVE-NG text objects become text nodes.
- **Save** always writes the new format (`format="2"`): EVE-NG's lab
  structure, interface numbering, network types and base64 configs, plus a
  TeraLab-only `<extensions>` block for future features. EVE-NG ignores the
  extension block and the TeraLab attributes, so an export can be opened in
  EVE-NG.
- **No absolute paths**: images, ISOs, kernels and initrds are stored as
  portable references (a single name). A writer guard makes path leakage
  impossible. Legacy labs are normalized on load and rewritten on save.
- **Import report**: warnings for unmapped images, unsupported node types,
  cloud/NAT/OVS networks, reconstructed interfaces and the 16-port limit.
  The lab list shows the file format (EVE-NG, legacy, v2).
- Unknown EVE-NG node/interface/network attributes and object blocks are
  preserved when the editor saves a lab.

### Images

- Every image has an editable **reference** (Images page) used by lab files.
  New uploads use the file name as the reference; collisions get `-2`, `-3`.
- Deleting an image referenced by any lab is refused.
- Unmapped references are flagged in the Inspector and in lab validation.

### IOL port numbering

IOL numbers four ports per adapter; TeraLab assumed 16, so interfaces after
the fourth were wired to non-existent ports (`Ethernet0/4`, …). Interface
encoding, NETMAP lines, `-e` (now the adapter count) and link keepalives were
corrected. A six-port node now comes up with `Ethernet0/0–0/3` and
`Ethernet1/0–1/1` all `up/up` and six CDP neighbours.

### Compatibility notes

- Legacy labs are rewritten as format v2 on their first save, including the
  editor's autosave. Older TeraLab releases cannot read v2 image references;
  back up `/var/lib/teralab` before upgrading if you need to roll back.
- Cloud/NAT/OVS networks are preserved but run as isolated bridges; TeraLab
  does not modify host networking.
- Docker and EVE-NG Ethernet-switch nodes import but do not start.
- Nodes are limited to 16 interfaces; larger imported nodes are truncated
  with a warning.

### Repository cleanup

- Removed the retired legacy PHP UI (`html/includes`), the C engine wrappers
  (`wrappers/`), the per-node configuration scripts, and the old OVF, Plymouth,
  Windows, patch, baseline and `IOUtools` assets. The Go agent owns engine
  processes; `html/api.php`, templates, icons and the About page remain.
- The `labs/Featured` sample lab was removed; the legacy round-trip test now
  uses inline XML.

## Validation

- PHP 79 tests / 855 assertions; Go suites; UI 17 unit tests; mock UI E2E
  including the import report and format badge; release gate and CI green.
- Live on the installed stack: EVE-NG fixture import (configs decoded, cloud
  preserved, warnings), export with no absolute paths, re-import identical;
  legacy Test lab duplicated and rewritten as v2; six-port IOL lab with all
  six interfaces `up/up` and six CDP neighbours.

# TeraLab v1.5.0 release notes

- Release date: 2026-11-20
- Previous release: v1.4.6
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## IOL interface link state

IOL interfaces now follow the topology. After `no shutdown`:

- an interface with a link drawn reports `up/up`
- an interface without a link reports `down/down` (line protocol down)

This replaces the limitation documented in v1.4.4, where every IOL interface
reported `up/up` because the IOL binary's layer-1 keepalive messages were never
answered. The agent now impersonates the NETMAP peer on IOL's separate
layer-1 keepalive channel:

- IOL exposes `/tmp/netl1<uid>/L1<instance>` datagram sockets for keepalives,
  independent of the netio data channel.
- The agent answers keepalives only for interfaces that have a bridge attached
  and sends one keepalive per second per linked interface. Unlinked interfaces
  receive nothing, so IOS takes the line protocol down.
- The mechanism is enabled only when the image advertises `-l` in its usage
  output (probed at node start, as the engine user). Images without `-l` keep
  the previous behaviour.
- Stale endpoints are removed before start, so a crashed run does not leave a
  socket that would break the next start.

Interface numbering follows IOL's own encoding (unit/port in the high nibble,
bay in the low nibble), so `Ethernet0/0` is `0x00`, `Ethernet0/1` `0x10`, and
so on.

### Behaviour change

Labs that relied on unlinked IOL ports staying `up/up` will now see them go
`down/down` after `no shutdown`, which is the intended modelling. Loopback
interfaces are unaffected. An IOS `reload` inside a running node can leave the
node's layer-1 endpoint stale (the IOL process does not rebind it); restart
the node to restore link state.

Protocol reference: GNS3 issue #14 and PR #2826 (GPL-3.0 project). Only the
wire format and socket layout were used; the implementation is independent Go
code. See `agent/internal/engine/iol_l1.go`.

## Validation

- Go tests cover keepalive encoding, echo filtering (linked vs unlinked),
  rejected messages, periodic sends, stale socket removal and cleanup.
- Live on IOL 17.16.1a L3: two linked nodes, `Ethernet0/0` left `up/up`
  while `Ethernet0/1` (unlinked, `no shutdown`) reported `down/down` after
  more than a minute; CDP over the link still worked; stop removed both the
  responder and engine endpoints.
- PHP 64 tests / 740 assertions; UI 15 tests; release gate and CI green.

# TeraLab v1.4.6 release notes

- Release date: 2026-11-20
- Previous release: v1.4.5
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Fix

- The agent now sets `Content-Length` on JSON responses. Go switches large
  responses (such as the system status with running nodes) to chunked
  transfer encoding, which the Unix-socket PHP client cannot decode; the API
  then reported `The agent returned an invalid response.`
- This restores the v1.4.5 labs **Status** column and the **■ Stop** action on
  real deployments, and the System page's host status.

## Validation

- Go test covers a >2 KiB payload: `Content-Length` is present and the body is
  valid JSON.
- Verified live: `GET /api/v2/labs` reports the running lab, the System host
  page returns node data, and the Stop action is shown only while running.

# TeraLab v1.4.5 release notes

- Release date: 2026-11-20
- Previous release: v1.4.4
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Editor

- **Add link dialog**: links are created by choosing the node *and interface*
  on each end (`e0/0`, `e0/1`, `eth1`, …). Ends can be swapped before
  creating. Both drag-to-connect and the node/canvas context menus open the
  same dialog.
- **Add node menu**: the toggleable device palette is gone. A single
  “+ Add node” button opens a template menu split into **Ready to deploy**
  (an image is mapped to the template) and **Needs an image** (no mapping
  yet). Search, text, and picture objects live in the same menu.
- **Link rendering**: links now stop at the node body instead of the outer
  node box, and each end carries a compact interface tag. Shared segments are
  chained in canvas order so links no longer cut across intermediate nodes.
  Interface tags keep a constant screen size while zooming.
- New IOL ports are named `Ethernet0/0`, `Ethernet0/1`, … and shown as
  `e0/0`, `e0/1` in the link dialog and on the link ends.
- The zoom indicator now reports the real value, and per-lab viewport
  persistence works again.

## Labs

- The labs table has a **Status** column derived from the agent's running
  nodes (`GET /api/v2/labs` now returns `running` and `running_nodes`).
- A **■ Stop** action appears only while a lab is running; the list refreshes
  every 15 seconds so status stays current.

## Validation

- PHP 64 tests / 740 assertions; Go suites; UI 15 unit tests; UI E2E; release
  gate and CI green.
- E2E covers: grouped Add node menu, explicit interface selection, interface
  tags on link ends, running status and the conditional stop button.

# TeraLab v1.4.4 release notes

- Release date: 2026-11-19
- Previous release: v1.4.3
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Fixes

- **Node icons**: Apache now serves the legacy `/images` and `/themes` trees.
  IOL/QEMU/VPCS template icons load instead of showing broken-image boxes.
  The installer writes both aliases.
- **IOL iourc**: the IOL process now points at the per-node copy of `iourc`
  inside its run directory, so `iouc`/licence lookup works for the
  unprivileged `teralab-vm` user.

## IOL link-state limitation

IOL layer-1 link state is a firmware limitation, not a topology bug. The
binary exposes `-l` (layer-1 keepalives), but enabling it makes every port time
out and drop — including connected ports — because the IOU fabric peer does
not implement the keepalive handshake. GNS3 has the same open issue.

TeraLab therefore keeps `-l` disabled: unconnected IOL ports still isolate
traffic (no bridge/tap path), which lets IP SLA/reachability failover work, but
Cisco IOS may report `up/up` after `no shutdown` even when no link is drawn.
For true interface-state failover labs, use QEMU/VPCS nodes or shut the
interfaces explicitly. This is documented rather than hidden.

## Validation

- Icons: `/images/icons/Router.png` and `/themes/...` return 200 on the
  installed Apache.
- IOL starts with the per-node `iourc`; no `Could not open iourc` warning.
- PHP 63 tests / 732 assertions; Go suites; UI 9 tests; release gate and CI green.

# TeraLab v1.4.3 release notes

- Release date: 2026-11-19
- Previous release: v1.4.2
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Editor

- **Right-click context menus**: canvas (add node/text/picture, paste, fit,
  validate, presentation), node (console, start/stop/wipe, add link to another
  node, configure, duplicate, delete), and link (delete link, rename network).
- **Icon-first nodes**: each node is a device icon with its name underneath,
  status LED, and hover/selection glow instead of a rectangular card.
- **No per-port link dots**: nodes expose one source and one target connection
  handle; links automatically use the first free interface. Port counts remain
  editable in the inspector.
- Straight links, a line grid, and hidden edge-update handles for a cleaner
  GNS3/EVE-NG-like canvas.
- **Console fix**: xterm/noVNC now size below a compact action row, so the
  bottom terminal line (the command being typed) is no longer clipped.
- **About page**: `/ui/about` shows product, version, licence, source link,
  components, and the no-warranty notice. `/about.php` is also aliased.

## Validation

- Browser E2E covers canvas/node/link context menus, deleting a link and
  re-adding it through the node menu, the About page, and terminal bounds.
- PHP 63 tests / 732 assertions; UI 9 tests; release gate and CI green.

# TeraLab v1.4.2 release notes

- Release date: 2026-11-19
- Previous release: v1.4.1
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Fixes

- **IOL executable permissions**: uploaded IOL/Dynamips binaries are stored
  mode 0755 and their directories mode 0755, so the unprivileged `teralab-vm`
  user can traverse and execute them. QEMU/ISO images are mode 0644 so engines
  can read them.
- **Existing uploads are repaired**: the agent adds the exec bit when an IOL
  image lacks it, and the installer normalizes image directory/file modes on
  upgrade.
- The previous 293 MB IOL image started successfully; both IOL nodes reached
  running state and the console showed the `Router>` prompt.

## Validation

- Go agent tests include executable-mode repair.
- PHP image-store tests assert IOL exec and traversal bits.
- PHP 63 tests / 732 assertions; release gate and CI green.

# TeraLab v1.4.1 release notes

- Release date: 2026-11-19
- Previous release: v1.4.0
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause

## Fixes

- **Large image uploads**: the installer now writes
  `upload_max_filesize = 4G`, `post_max_size = 4G`, and related limits for
  Apache mod_php, PHP-FPM, and CLI. Previously PHP discarded uploads above the
  2 MB/8 MB defaults before TeraLab saw them.
- **App upload default**: `max_upload_bytes` now defaults to 2 GiB instead of
  32 MiB, configurable in System → Settings.
- **Actionable errors**: when a multipart body is dropped by PHP, image,
  template, and lab uploads return 413 explaining which PHP limits to raise
  instead of “A multipart file field is required”.

## Validation

- A real 244 MB IOL image uploaded through `/api/v2/images` with HTTP 201 in
  6.4 s, was listed with its SHA-256, and was deleted cleanly.
- PHP: 62 tests / 728 assertions; PHPStan level 6.
- Release gate and CI green.

# TeraLab v1.4.0 release notes

- Release date: 2026-11-19
- Previous release: v1.3.0
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause
- Source: https://github.com/SavEvens/TeraLab

## Highlights

- **Lab snapshots**: create, list, restore, and delete topology/config
  checkpoints (runtime memory is excluded).
- **System workspace**: host load/disk/engines/physical interfaces, API and
  agent log tails, runtime settings, backup/restore, and API tokens.
- **Settings** apply immediately to new sessions and uploads: timezone,
  session TTL, maximum upload size, and default console.
- **Backup** archives the SQLite database, labs, custom templates, settings,
  and image metadata. Restore covers labs/templates/settings/metadata and
  stages the database for the next API bootstrap, keeping a pre-restore copy.
- **API tokens**: scoped read/read-write bearer tokens, hashed at rest,
  revocable, with CSRF bypass only for token-authenticated requests.
- **Bulk node actions**: start/stop/wipe a selection directly from the editor.
- **Reliability**: the agent now has `CAP_KILL` plus fail-fast stop timeouts;
  startup reconciliation reaps orphan engines, taps, cgroups, and run dirs.

## Validation

- PHP: 61 tests / 723 assertions; PHPStan level 6.
- Go: agent tests including capabilities, reconciliation, cgroup usage, and
  host interface enumeration.
- UI: 8 Vitest tests; build; browser E2E with snapshots and the System page.
- OpenAPI 3.1 draft updated and validated.
- Release gate and CI green.

## Known limits

- NAT/cloud uplinks alter host networking and remain gated on explicit owner
  approval; physical interfaces are visible in System but not attached to labs.
- Database restore is applied at the next API request; stop lab workloads first.
- Image URL import and loopback telnet remain optional/May items.
- Headless editor panning remains below 60 fps under software rendering; the
  60 fps target is a client-GPU acceptance criterion.

# TeraLab v1.3.0 release notes

- Release date: 2026-11-19
- Previous release: v1.2.0
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause
- Source: https://github.com/SavEvens/TeraLab

## Highlights

- **New synthwave interface**: deep indigo surfaces, cyan/magenta accents,
  compact monospace chrome, neon topology grid, and a minimal GNS3-inspired
  layout with floating device palette, inspector, toolbar, and console dock.
- **Full-bleed editor**: presentation mode, status bar (nodes/links/zoom/save),
  per-user/lab viewport persistence, box selection, and keyboard palette access.
- **Images**: upload progress, metadata inspection, rename, template mapping,
  and editor image/ISO pickers.
- **Templates**: YAML preview panel, built-in/custom library, import/export,
  duplicate, and schema validation.
- **Consoles**: xterm telnet and noVNC tabs with reconnect/backoff, clipboard,
  fullscreen, and route-persistent tabs.
- **Errors**: API request IDs are surfaced in user-facing messages.
- **API contract**: OpenAPI 3.1 draft in `docs/openapi.yaml`, validated in CI.
- **UX benchmark**: journey timings and targets were measured for this release.

## Validation

- PHP: 56 tests / 603 assertions; PHPStan level 6.
- UI: 8 Vitest tests; production build; mock browser E2E (`UI_E2E_OK`).
- Measured UX: login 1.3 s, editor open 0.9 s, 50 nodes 1.42 s, console 0.31 s;
  real-stack 100 nodes open in 1.5 s. Headless panning measured 53–54 fps
  (61 fps idle baseline under software rendering); 60 fps remains the
  client-GPU acceptance target.
- Accessibility: labelled controls, focus-visible outlines, table fallback,
  keyboard shortcuts, and palette Enter/Space activation.

## Compatibility

- `.unl`, v1 API routes, v1.2 data layout, and the installer are unchanged.
- The legacy jQuery UI remains at `/`; the SPA is at `/ui/`.


- Release date: 2026-11-17
- Previous release: v1.1.0 (UNetLab 1.0.2-2 baseline)
- Licence: AGPL-3.0-or-later; UNetLab-derived files remain BSD-3-Clause
- Source: https://github.com/SavEvens/TeraLab

## Highlights

- **Debian 13 modernization**: PHP 8.4, QEMU 10, current packages, no legacy
  runtime workarounds.
- **Vue 3 UI** at `/ui/`: lab list, topology editor (palette, inspector, links,
  undo/redo, copy/paste, snap/grid, minimap, validation), autosave with
  revision-conflict handling, and an accessible table fallback.
- **Consoles**: xterm.js telnet and noVNC VNC tabs, persisted across routes,
  with short-lived node-bound tokens.
- **Lab lifecycle**: create/save/duplicate/move/delete, import/export `.unl`,
  start/stop/wipe with rollback, running-lab locks, per-lab permissions,
  audit events, trash with 30-day restore.
- **Images**: content-addressed store, validation/checksums, upload/list/
  rename/template mapping/delete UI, and image/ISO pickers in the editor.
- **Templates**: 52 built-in YAML templates plus custom templates in
  `/etc/teralab/templates`, with import/export/duplicate and schema validation.
- **Jobs and notifications**: persisted job records, status polling,
  safe cancellation of queued jobs, and UI progress toasts.
- **Networking**: deterministic lab bridges/taps, Linux bridge and OVS
  backends, LLDP/LACP validation, cleanup and crash reconciliation.
- **Engines**: QEMU, VPCS, IOL, and Dynamips as separate processes/packages;
  IOL startup-config injection is supported.
- **Installer and upgrade**: idempotent installer, systemd agent unit, Apache
  `/api`, `/ui`, and `/ws/*` wiring, v1.1 user/lab import with Argon2id
  rehash-on-login, and INSTALL/UPGRADE/API/SBOM documentation.

## Compatibility

- `.unl` labs, folders, and the v1 API core surface are preserved.
- `html/api.php` serves the v2 API and legacy v1 routes used by the old UI.
- The legacy jQuery UI remains at `/`; the new SPA is at `/ui/`.
- Upstream `VERSION` stays `1.0.2-2` for provenance; product version is
  `TERALAB_VERSION` (`1.2.0`).

## Validation

- PHP: 53 tests / 409 assertions; PHPStan level 6.
- UI: 8 Vitest tests; production build; mock browser E2E (`UI_E2E_OK`).
- Go: `go vet` and `go test ./...`.
- Real-stack browser E2E through installed Apache `/ui/`:
  version 1.2.0, HTTP login without a Secure cookie, template import/export,
  image upload/rename/map, drag-drop `.unl` import, noVNC, telnet `VPCS`,
  100-node open in 2.36 s at 60 fps (`APACHE_UI_E2E_OK`).
- IOL startup-config: `Configured from unix:startup-config`, prompt `TESTCFG>`.
- Release gate: `scripts/teralab-project-init.sh --check` passes.
- CI: all jobs green on `main`, including API/agent tests, UI build/E2E,
  licence, artifact, secret, ShellCheck, Dynamips package, and release gate.

## Known limits

- Live Dynamips IOS boot was not validated because no licensed IOS image is
  available; the package, adapter, and CI build are validated.
- Cloud/physical interface mapping, NAT, image URL import, API tokens, and
  logs/backup/settings are scheduled for v1.4 by the plan.
- Lab start/stop/wipe run synchronously; job records and polling exist, but
  there is no background worker yet for very large labs.
- QEMU, Dynamips, IOL/IOUtools, VPCS, Open vSwitch, and the kernel remain
  separate programs with their own licences; no vendor images are bundled.

## Upgrade

See `docs/UPGRADE.md`. Back up `/etc/teralab` and `/var/lib/teralab`, check out
`v1.2.0`, and re-run `packaging/teralab/install.sh`. v1.1 users and labs can be
imported with `packaging/teralab/import-legacy.php`; passwords are rehashed
with Argon2id on first login.
