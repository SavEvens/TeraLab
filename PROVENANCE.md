# Provenance — TeraLab v1.6-dev

## Official lineage

    UNetLab 1.0.2-2 (commit 8ef51974b448318697e5dd18a4e10496f2f56b39)
        -> TeraLab v1.1.0
        -> TeraLab v1.6-dev

- Upstream: https://github.com/dainok/unetlab
- Upstream version: 1.0.2-2
- Upstream commit: 8ef51974b448318697e5dd18a4e10496f2f56b39
- Upstream licence: BSD-3-Clause
- TeraLab version: 1.6-dev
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

## External references

External reference deployments are used only as behavioural/UX references.
They are not upstreams, not version ancestors, and not sources of code,
assets, or version numbers.
