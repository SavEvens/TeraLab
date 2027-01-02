# Provenance — TeraLab v1.7-dev

## Official lineage

    UNetLab 1.0.2-2 (commit 8ef51974b448318697e5dd18a4e10496f2f56b39)
        -> TeraLab v1.1.0
        -> TeraLab v1.7-dev

- Upstream: https://github.com/dainok/unetlab
- Upstream version: 1.0.2-2
- Upstream commit: 8ef51974b448318697e5dd18a4e10496f2f56b39
- Upstream licence: BSD-3-Clause
- TeraLab version: 1.7-dev
- TeraLab code licence: AGPL-3.0-or-later

## Verification

```sh
git cat-file -e 8ef51974b448318697e5dd18a4e10496f2f56b39^{commit}
git show 8ef51974b448318697e5dd18a4e10496f2f56b39:VERSION   # 1.0.2-2
git show 8ef51974b448318697e5dd18a4e10496f2f56b39:LICENSE   # BSD-3-Clause
git merge-base --is-ancestor 8ef51974b448318697e5dd18a4e10496f2f56b39 HEAD
```

## Modification policy

- New TeraLab files: AGPL-3.0-or-later.
- Modified BSD-3 files: retain the BSD-3 notice, add a prominent modification
  notice and date, and identify the AGPLv3 modifications.
- No upstream copyright or licence notice may be removed.
- No code, assets, CSS, templates, lab files or metadata may be copied from an
  external reference deployment.
- The QEMU/Dynamips/IOUtools/kernel components remain separate GPLv2 packages.
- Live capture adds no vendored Wireshark material. TShark/dumpcap/Wireshark
  (GPL-2.0-or-later) and libpcap (BSD-3-Clause) are separate Debian
  packages/processes; the agent executes the programs but never links their
  code into the AGPL work. No Wireshark source, executable, library, artwork
  or logo is imported or bundled, and the name is used descriptively only.
- The optional per-user TeraLab Capture Helper (`helper/`, AGPL-3.0-or-later,
  standard library only) and its packaging metadata (`packaging/helper/`) are
  new TeraLab code distributed separately from the server package. Generated
  binaries/installers stay in ignored build directories and signing keys are
  never committed.

## CI test tooling

`tests/ci/fixtures/evidence_clock.py` is original TeraLab test tooling,
licensed AGPL-3.0-or-later. It runs the evidence helper with a fixed clock
in a disposable test fixture and uses only the Python standard library,
adding no third-party dependency.

## Replaced upstream assets

Two upstream UNetLab favicon binaries were replaced in place on 2026-11-30
(licence path A). The replacement artwork is original TeraLab artwork by the
project owner, licensed AGPL-3.0-or-later, copyright TeraLab contributors.
The prior BSD-3-Clause originals remain retrievable from the upstream commit
`8ef51974b448318697e5dd18a4e10496f2f56b39`; nothing else about the upstream
licence, notices, or the surrounding files changes.

| Path | Previous origin | Replaced | New origin |
|------|-----------------|----------|------------|
| `html/favicon.ico` | UNetLab 1.0.2-2, BSD-3-Clause | 2026-11-30 | TeraLab original artwork, AGPL-3.0-or-later |
| `html/themes/default/images/favicon.ico` | UNetLab 1.0.2-2, BSD-3-Clause | 2026-11-30 | TeraLab original artwork, AGPL-3.0-or-later |

The new icon assets (`html/themes/default/images/favicon.svg`,
`favicon-16x16.ico`, `favicon-32x32.ico`, `favicon-96x96.ico`,
`apple-touch-icon.png`) are TeraLab original artwork under
AGPL-3.0-or-later.

## 2026-12-08 favicon artwork refresh

On 2026-12-08 the favicon artwork was refreshed in place from
`~/teralab-favicon.svg`. This is original TeraLab artwork by the project
owner, licensed AGPL-3.0-or-later, copyright TeraLab contributors. Only the
title was renamed to `TeraLab` and the unused `xmlns:xlink` declaration was
removed; geometry, palette, the `0 0 32 32` viewBox and the artwork's
transparent regions are unchanged. The ICO rasters and the 180 x 180
apple-touch icon were regenerated from that SVG, and the copies at
`html/favicon.ico` and `ui/public/favicon.ico` remain byte-identical to the
theme `favicon.ico`.

The previous 2026-11-30 TeraLab artwork remains retrievable at commit
`71e38f2`. The earlier upstream BSD-3-Clause originals remain retrievable at
commit `8ef51974b448318697e5dd18a4e10496f2f56b39`; no upstream notice or
licence is changed by this refresh.

## Vendored third-party libraries in the legacy UI

The legacy UI under `html/themes/default/` vendors a small number of
third-party libraries alongside the UNetLab-derived code. Their original
licences apply; they are not relicensed. Where the upstream files carry
a source header, it is retained (Bootstrap CSS/JS, bootstrap-select
JS/CSS, and the jQuery banner); the Bootstrap fonts and `npm.js` carry
none. EJS is the exception: `ejs.js` has no upstream header, so its MIT
text is collected in `LICENSES/MIT.txt` below and the in-file TeraLab
comment names Edward Benson and the MIT licence.

| Component | Version / snapshot | Licence | Vendored paths |
|-----------|--------------------|---------|----------------|
| Bootstrap | 3.4.1 (updated 2026-12-09 from 3.3.5) | MIT, Copyright (c) 2011-2019 Twitter, Inc. | `bootstrap/css/bootstrap.css`, `bootstrap.min.css` (+ maps), `bootstrap-theme.css`, `bootstrap-theme.min.css` (+ maps), `bootstrap/js/bootstrap.js`, `bootstrap.min.js`, `npm.js`, `bootstrap/fonts/glyphicons-halflings-regular.*` under `html/themes/default/` |
| jQuery | 1.11.3 | MIT, jQuery Foundation and other contributors | `bootstrap/js/jquery-1.11.3.min.js` |
| bootstrap-select | 1.7.5 | MIT, Copyright (c) 2013-2015 bootstrap-select | `bootstrap/js/bootstrap-select.min.js`, `bootstrap/css/bootstrap-select.min.css` |
| EJS (Embedded JavaScript) | Unversioned snapshot (see evidence below) | MIT, Copyright (c) 2007 Edward Benson | `js/ejs.js` |

Bootstrap 3.4.1 was taken from the official upstream release zip
`https://github.com/twbs/bootstrap/releases/download/v3.4.1/bootstrap-3.4.1-dist.zip`
(SHA-256
`d49793cf773cbd393ac2cf340c3b4ddab5365fa7c292098ac07e12eab3efd92e`),
extracted outside the repository and copied into place. The 3.4.1
`bootstrap.min.css` / `bootstrap-theme.min.css` files reference
`bootstrap.min.css.map` / `bootstrap-theme.min.css.map` via
`sourceMappingURL`, so those two maps were added alongside the existing
maps. The glyphicons fonts and `npm.js` are byte-identical between
3.3.5 and the 3.4.1 dist zip. Compatibility was checked briefly:
Bootstrap 3.4.1 requires jQuery >= 1.9.1 and < 4, which vendored jQuery
1.11.3 satisfies, and bootstrap-select 1.7.5 targets the Bootstrap 3
plugin/layout APIs that 3.4.1 retains.

bootstrap-select 1.7.5 CSS fix (2026-12-09): the previously vendored
`bootstrap/css/bootstrap-select.min.css` was a saved GitHub HTML page
(56,390 bytes, SHA-256
`80205fad673639f5e6512bb97002e710631c4c68938c180ac3bded28013e69fd`),
not CSS. It was replaced with
`dist/css/bootstrap-select.min.css` from the official
<https://github.com/silviomoreto/bootstrap-select> (now
snapappointments/bootstrap-select) v1.7.5 tag, fetched from
`https://raw.githubusercontent.com/silviomoreto/bootstrap-select/v1.7.5/dist/css/bootstrap-select.min.css`
(5,887 bytes, SHA-256
`1822b0890c319a18f98007d303dded1b823d838c8a7f52d762830a88a25e1f28`;
MIT header retained). The matching upstream
`dist/js/bootstrap-select.min.js` is byte-identical to the vendored JS
(SHA-256 `9d4f1f85125e49dea84f389d273bd568ee7126b5a9441f44a209c5a0e39ab69e`),
confirming both files are the same v1.7.5 release.

EJS provenance evidence: the vendored `js/ejs.js` carries no licence
header. Before the modification below it was byte-identical (SHA-256
`a727c42eef9f8344f01c42ce3c0dcdb283a689a1bde90290ee78d48d0fe3d0b3`,
13,277 bytes) to `src/ejs.js` in
<https://github.com/CodeOfficer/embeddedjs> at commit
`5a5903c5b007ac976ec9b983a69a0be474fb88ff` (2009-10-28, "new, faster
version, extracted from JMVC"); the file is unchanged at
`a377bf2d1c18b2e8194e8c458d36d8c57cf09b32` and
`23793433adf1034ef2a14b1e5b3215bae8ae582a` in that repository. Its
`license.txt` at those commits reads "EJS - Embedded JavaScript /
Copyright (c) 2007 Edward Benson" followed by the MIT permission text
(reproduced in `LICENSES/MIT.txt`). This is Edward Benson's original
client-side EJS, not the later tj/mde Node.js EJS. On 2026-12-09
TeraLab contributors modified only the extension matcher in
`set_options` to regex-escape the whole template extension (the
previous `.replace(/\./, '\.')` was a no-op); that modification is
licensed AGPL-3.0-or-later and is noted at the fix in the file. The
surrounding vendored code remains MIT-licensed as above.

## Remote MCP PHP dependency (v1.7 development)

The remote MCP server in `api/src/Mcp/` uses the official PHP MCP SDK,
`mcp/sdk` v0.10.0, from
<https://github.com/modelcontextprotocol/php-sdk> at tag `v0.10.0`
(commit `5701e69b3f8dcbaf481f8d1ee28a8796a0b7807f`; Packagist
`mcp/sdk` v0.10.0, distributed hash pinned in `api/composer.lock`). It is
Apache-2.0 for new contributions, with historical MIT-licensed contributions
retained under MIT as described in the bundled `LICENSE`. Its transitive
`opis/*` packages are Apache-2.0 and the remaining transitive packages are
MIT-licensed; see `docs/SBOM.md` for the inventory and `LICENSES/Apache-2.0.txt`
and `LICENSES/MIT.txt` for the texts. The dependency was selected from the
official project release and package registry metadata, not from any external
reference deployment. `composer audit --locked` runs in the dependency-audit
CI job.

## External references

External reference deployments are used only as behavioural/UX references.
They are not upstreams, not version ancestors, and not sources of code,
assets, or version numbers.
