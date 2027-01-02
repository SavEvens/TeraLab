# Licence map

- `LICENSE` — GNU AGPLv3 for TeraLab original code (v1.7-dev).
- `BSD-3-Clause.txt` — exact UNetLab 1.0.2-2 BSD-3-Clause text.
- `MIT.txt` — MIT licence text for the vendored Bootstrap, jQuery,
  bootstrap-select and EJS snapshot in the legacy theme. It is not a
  consolidated notice file for the bundled PHP Composer packages; each
  package's package-specific copyright and permission notices are retained in
  its upstream `LICENSE` and, where present, `NOTICE` file under
  `api/vendor/<vendor>/<package>/` (see `docs/SBOM.md` for the package list).
  Those files remain under their respective licences; see `NOTICE` and
  `PROVENANCE.md`.
- `Apache-2.0.txt` — Apache License 2.0 text and the `mcp/sdk` licensing
  notice. `mcp/sdk` (and the `opis/*` PHP dependencies) are Apache-2.0;
  existing `mcp/sdk` contributions whose authors have not relicensed remain
  MIT as described in the bundled file's licence notice. Bundled `mcp/sdk`
  documentation contributions are CC-BY-4.0 per that notice.
- UNetLab-derived files remain BSD-3-Clause. See `NOTICE` and `PROVENANCE.md`.
- QEMU, Dynamips, IOUtools and the Linux kernel are separate GPLv2 components,
  not relicensed by this project.
