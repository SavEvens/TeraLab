<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab changelog

Short, cumulative record of changes between releases. For the full
v1.5.8-to-v1.6.0 feature list, see [Release notes](RELEASE-NOTES.md).

## v1.6.0 — 2026-12-14

Previous release: v1.6.0-rc3 (stable predecessor: v1.5.8)

Final v1.6.0 release. It promotes v1.6.0-rc3 to a stable release with no
functional behaviour changes since rc3: the delta is version numbers,
release metadata, documentation and test expectations only. Debian package
`1.6.0-1`; API and UI version `1.6.0`.

### Upgrade and compatibility

- No new API route, database migration, `.unl` format change or
  installer-behaviour change since v1.6.0-rc3. The two migrations
  introduced in v1.6.0-rc1 since v1.5.8 still apply when upgrading from
  v1.5.8.
- Stop running labs and back up `/etc/teralab` and `/var/lib/teralab`
  before upgrading; see the [upgrade guide](UPGRADE.md).
- For the full v1.5.8-to-v1.6.0 feature, security and compatibility list,
  see the [v1.6.0 release notes](RELEASE-NOTES.md).

## v1.6.0-rc3 — 2026-12-12

Previous release: v1.6.0-rc2

Third and final v1.6.0 release candidate; supersedes v1.6.0-rc2 and is not
the final v1.6.0 release.

### Security

- Escape additional dynamic values at addressed legacy-UI DOM-XSS sinks
  with the shared `escapeHtml()` helper: server error messages in ERROR
  modals, lab list and lab-info values, form-builder and node-list
  values, and context-menu names/ids (CodeQL #48/#49/#53/#54).
  Regression tests cover each addressed site. This is an additional set
  of sinks; it is not a claim that the legacy UI has no remaining
  dynamic-HTML sites. Caller-built HTML remains HTML; only the dynamic
  values interpolated at the addressed sites are escaped.

### Behaviour changes

- Remove the per-lab cap of 64 networks and the per-node cap of 16
  interfaces: labs with more than 64 networks and nodes with more than
  16 interfaces are now accepted on JSON create/save, YAML
  import/apply and `.unl` import (imported nodes are no longer
  truncated, and the `port_limit` import warning is gone). Topology
  size remains bounded by the existing field/body/YAML byte limits.
  The editor network picker and the Inspector Ethernet field no
  longer clamp counts to the removed caps.
- Fix the web GUI shell layout: the sidebar and its "System online"
  footer now stay pinned to the viewport while only the main pane
  scrolls, so a long lab/appliance list no longer pushes the footer
  below the fold. The page background gradients are anchored to the
  viewport and no longer repeat when a view is taller than the
  window.

### Upgrade and compatibility

- No new API route, database migration, `.unl` format change or
  installer-behaviour change since v1.6.0-rc2. The API behaviour
  changes are the removed network/interface caps described above.
- This is the final release candidate: the v1.6.0 final release is
  expected to differ only in version and release metadata. Any
  functional change after rc3 requires a new release candidate.
- Stop running labs and back up `/etc/teralab` and `/var/lib/teralab`
  before upgrading; see the [upgrade guide](UPGRADE.md).

## v1.6.0-rc2 — 2026-12-10

Previous release: v1.6.0-rc1

Second v1.6.0 release candidate; supersedes v1.6.0-rc1 and is not the
final v1.6.0 release.

### Security

- Escape dynamic server/form values at the addressed legacy-UI DOM-XSS
  sinks with a shared `escapeHtml()` helper, including modal titles and
  properties, node names, the node form, picture attributes, lab-preview
  fields and the node-id status-icon class. Regression tests cover the
  helper and each addressed site.
- Caller-built HTML in the legacy theme is unchanged; only dynamic values
  interpolated into it at the addressed sites are escaped.
- Remove the per-lab cap of 64 nodes: labs with more than 64 nodes
  (for example 100 nodes) are now accepted on JSON create/save, YAML
  import/apply and `.unl` import. The 64-network and 16-interface
  per-node caps are unchanged.
- Fix an editor crash: selecting a node with an ISO attached crashed
  the Inspector (an undefined helper in its ISO warning branch), so
  the inspector and its image picker never rendered for such nodes.
  The helper is restored; the unmapped-ISO warning now appears only
  when the stored ISO matches no ISO image.

### Vendored libraries and licensing

- Update vendored Bootstrap from 3.3.5 to the official 3.4.1 files,
  addressing CVE-2018-14040, CVE-2018-14041, CVE-2018-14042,
  CVE-2018-20677 and CVE-2019-8331 in the vendored copy. jQuery remains
  at 1.11.3.
- Replace the saved-HTML bootstrap-select CSS with the genuine upstream
  v1.7.5 file.
- Fix EJS template-extension matching by regex-escaping the complete
  extension.
- Collect the vendored MIT texts in `LICENSES/MIT.txt` and record
  provenance in `NOTICE`, `PROVENANCE.md` and the Debian copyright file;
  add vendored-library regression tests. Vendored files remain
  MIT-licensed.

### Project and release infrastructure

- Add the **Publish release** workflow that un-drafts a reviewed GitHub
  release and dispatches the APT repository publish, with
  workflow-contract tests and maintainer documentation in `INSTALL.md`.
- Rewrite the top-level README for v1.6.0 and move it to `README.md`.
- Wire the legacy-UI and vendored-library tests into the gate and CI
  fixture checkouts.

### Upgrade and compatibility

- Debian package `1.6.0~rc2-1`; API version `1.6.0-rc2`.
- No new API route, database migration, `.unl` format change or
  installer-behaviour change since v1.6.0-rc1. The one API behaviour
  change is the removed 64-node-per-lab cap described above. The
  v1.6.0-rc1 migrations since v1.5.8 still apply when upgrading from
  v1.5.8.
- Stop running labs and back up `/etc/teralab` and `/var/lib/teralab`
  before upgrading; see the [upgrade guide](UPGRADE.md).
