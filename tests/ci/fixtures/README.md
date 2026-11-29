<!--
SPDX-License-Identifier: AGPL-3.0-or-later
Copyright (C) 2026 TeraLab contributors
-->

# Test fixtures

Every file here is synthetic test data written for TeraLab and licensed
`AGPL-3.0-or-later`, the same as the rest of the repository. No vendor image,
no real credential, no lab capture, and no third-party asset is stored here.

The files deliberately carry **no SPDX header**: most are byte-exact parser
input (`/proc` `comm` files, `docker ps` output, log lines, JSON documents),
and adding a comment line would change what the parser under test sees.
`scripts/check-licence-headers.sh` exempts this directory for that reason; the
exemption covers data files only, never source code.

Fixtures are small and reviewed. Cabinet rules:

- placeholders only (`hunter2`, `abc123`, `deadbeef`, `mock-csrf-stub`);
- no real hostnames, addresses, tokens, keys, or paths outside the documented
  defaults;
- JSON fixtures are parsed by `tests/ci/live_evidence_test.py`
  (`P0-EQ-017`), so a malformed file fails the suite;
- a new fixture needs a case that reads it, or it does not belong here.

`legacy_validate.py` is TeraLab's own frozen pre-refactor validator, kept as
the equivalence oracle for Phase 0 (`P0-EQ-001..018`). It is not upstream code.
