# TeraLab

TeraLab is a self-hosted network lab platform. It designs, runs and saves
topologies built from QEMU, Cisco IOL, Dynamips and VPCS nodes, with a Vue
web UI, a PHP API and a Go agent that owns the engine processes.

TeraLab is derived from UNetLab 1.0.2-2 and is licensed AGPL-3.0-or-later.
See `PROVENANCE.md`, `NOTICE` and `LICENSES/` for the lineage and the
third-party licences.

## Requirements

- Debian 13 (trixie) with Apache 2.4 and PHP 8.4 (`pdo_sqlite`, `mbstring`)
- Go 1.27+ to build the agent (and the optional separate helper module)
- Node 20+ to build the web UI
- QEMU/KVM (`qemu-system-x86_64`, `qemu-img`)
- `tshark` and `wireshark-common` for live capture (`dumpcap`, `tshark`); separate
  GPL-2.0 programs, never linked into TeraLab

Cisco IOL and Dynamips are separate programs: TeraLab never redistributes
vendor images, IOS files or IOU/`iourc` credentials. Users supply those.

## Install

```sh
sudo packaging/teralab/install.sh
```

The installer is idempotent, keeps `/etc/teralab` and `/var/lib/teralab`,
and is the supported upgrade path. See `docs/INSTALL.md` and
`docs/UPGRADE.md`.

## Layout

| Path | Purpose |
|---|---|
| `api/` | PHP 8.4 Slim API (v2 plus the v1 compatibility adapter) |
| `agent/` | Go agent: engines, port mapping, console/capture gateway |
| `ui/` | Vue 3 + Vite web UI with the browser capture analyzer |
| `helper/` | Optional per-user capture helper (separate Go module) |
| `html/` | Document root: Vue build, templates, icons and the About page |
| `packaging/` | Installer, Dynamips package and separate helper packaging metadata |
| `scripts/` | CI, release and development gates |
| `tests/` | Shared CI configuration |
| `docs/` | Published user documentation |

## Live capture

A write-authorized client or a browser user can capture one connected interface
on a running node and stream Wireshark-compatible pcapng. API clients pipe the
raw stream to `wireshark -k -i -`; the browser shows live dissected packets,
details, hex and a pcapng export. An optional, separate **Open in desktop
Wireshark** action uses the per-user helper in `helper/` to relay the
authenticated stream to a local Wireshark over loopback — it is not a browser
extension, and no session credential is handed to the helper. See
`docs/INSTALL.md` for server requirements and the client-helper section, and
`docs/API.md` for the API contract.

## Tests

```sh
cd api && composer test && composer stan
cd agent && go test ./... && go test -race ./...
cd ui && npm test && npm run build
cd helper && go vet ./... && go test ./... && go test -race ./...
sh packaging/helper/build.sh
```

Release gates:

```sh
./scripts/teralab-project-init.sh --check
./scripts/check-artifact-policy.sh
./scripts/check-licence-headers.sh
./scripts/check-secrets.sh
```

## Documentation

- `docs/INSTALL.md` — installation and first-run setup
- `docs/API.md` — API quick reference; `docs/openapi.yaml` — OpenAPI draft
- `docs/LAB-FORMAT.md` — the portable `.unl` lab format and EVE-NG import
- `docs/SBOM.md` — dependency inventory

## Licence

TeraLab code is AGPL-3.0-or-later. Files derived from UNetLab 1.0.2-2 remain
BSD-3-Clause with their original notices. QEMU, Dynamips, IOUtools and the
Linux kernel are separate GPLv2 components and are not linked into this work.
