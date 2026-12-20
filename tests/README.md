# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors

# TeraLab test suite

This directory holds the distributable test layers for the v1.6 stability
program: 772 named cases across nine phases. Nothing in the fast, CLI, or mock
layers needs root, Docker, the network, or a live TeraLab host; every case runs
inside a temporary directory that is removed on exit. Only Phase 8 touches a
host, and it does so inside a disposable Debian 13 VM created from a cloud
image outside the repository.

The program plan lives outside the repository; this file documents how to run
and extend what is implemented.

## Quick start

```sh
# Phase runner: implemented fast layers (TAP output, per-phase counts)
tests/ci/run-all.sh --fast
tests/ci/run-all.sh --phase 0
tests/ci/run-all.sh --inventory

# Shared evidence module (unittest, also TAP through the phase runner)
python3 -m unittest tests/ci/live_evidence_test.py

# The original workflow-tool checks
bash tests/ci/workflow-tools.sh

# The whole local gate (runs the above plus PHP, Go, UI, and policy suites)
scripts/test-all.sh --fast
scripts/test-all.sh --jobs 8

# Phase 8 against a real Debian 13 VM (slow, opt-in). Without the variable
# the phase reports SKIPs and fails: a skipped phase never passes.
TERALAB_VM_TESTS=1 tests/ci/run-all.sh --phase 8
```

`run-all.sh` flags: `--fast` (phases 0, 1, 2, 4, 6, 7), `--vm` (phase 3 with
namespace support and phase 8 when `TERALAB_VM_TESTS=1`), `--live` (phase 5),
`--phase LIST` (`0`, `0-2,4`), `--jobs N` (concurrent phases, default
min(cpus, 5)), `--inventory` (implemented vs planned counts). A single selected
phase keeps its internal parallelism; multiple selected phases run concurrently
while each phase's own case groups stay serial.
A phase is implemented when `ci/phase<N>/run.sh` exists; it must also declare
its floor in `ci/phase<N>/minimum`. A phase without either exits 2, and a
phase that runs fewer *executed* (non-skipped) cases than its declared
minimum fails the run, and a phase that executes zero cases always fails.

## Layout

| Path | Purpose |
|---|---|
| `ci/lib.sh` | assertions, temp dirs, fake PATH, call recording, JSON helpers, timeout helper |
| `ci/inventory.tsv` | generated aggregate of every implemented case: ID, phase, group, title, layer, runtime, requirement, mutation note, owner |
| `ci/build-inventory.sh` | rebuilds the aggregate from the `ci/phase*/inventory.tsv` fragments |
| `ci/run-all.sh` | phase runner with TAP output and per-phase minimums |
| `ci/tap_runner.py` | unittest-to-TAP wrapper used by the phase runner |
| `ci/phase<N>/` | one directory per phase: `run.sh`, `minimum`, `inventory.tsv`, case scripts |
| `ci/live_evidence_test.py` | unit tests for `scripts/lib/live_evidence.py` |
| `ci/mock-live-server.mjs` | loopback mock `/api/v2`, `/ui/`, console and capture WebSocket/stream endpoints |
| `ci/live-mjs.test.mjs` | `node:test` cases for `ui/e2e/lib/` against the mock, including P5-CAP capture scenarios |
| `ci/fixtures/` | stamps, evidence, fake `/proc`, fake docker output, synthetic logs, legacy oracle |
| `ci/shims/` | fake `systemctl`, `curl`, `docker`, `df`, `du`, `apt-get`, `dpkg`, `tar`, `runuser`, `ip`, `journalctl`, `getent` |
| `vm/provision.sh` | disposable Debian 13 VM lifecycle (TCG, hostfwd only) |
| `vm/run-scenarios.sh` | the 30 Phase 8 scenarios over SSH |

## Layers and phases

| Layer | Runs | Root | Host | Phases |
|---|---|---|---|---|
| L0 static | shellcheck, `bash -n`, Python compile, inventory, policy | no | no | 0, 7 |
| L1 pure unit | harness self-tests, evidence module, sourced shell functions | no | no | 0, 1 |
| L2 CLI process | scripts with temp roots and shims | no | no | 2, 3, 4, 6, 7 |
| L3 mock integration | mock API/WS, mocked live harness | no | no | 5 |
| L4 VM | disposable Debian 13 | yes | VM | 8 |
| L5 live host | real `/opt/teralab` | yes | live | `scripts/live-check.sh` |

| Phase | Scope | Cases | Floor |
|---|---|---:|---:|
| 0 | Harness, testability, evidence-module equivalence | 41 | 30 |
| 1 | Deploy stamp / live evidence truth table | 100 | 100 |
| 2 | `deploy-local` preflight, provenance, refusals | 122 | 120 |
| 3 | `deploy-local` lifecycle, failures, rollback, signals | 101 | 100 |
| 4 | `live-check` modes, suites, verify, cleanup | 100 | 100 |
| 5 | `live.mjs` mock integration (API, labs, capture, evidence) | 134 | 133 |
| 6 | Diagnostics redaction, no-mutation, output sections | 83 | 80 |
| 7 | `test-all.sh`, CI, and meta-tests | 62 | 60 |
| 8 | Debian 13 VM integration | 30 | 30 |
| **Core total** | | **772** | **753** |

Phase 9 (RPM/Arch) is conditional and is not part of the v1.6 gate.

Phase 0 groups: `HARN` (12, the harness itself), `EQ` (18, evidence/stamp
contract and equivalence against the frozen pre-refactor validator
`ci/fixtures/legacy_validate.py`), `STAT` (10, L0 gates and the runner/CI
wiring).

## Adding a case

1. Pick the next free ID for the phase/group, e.g. `P1-EV-041` (scheme
   `P<phase>-<group>-<nnn>`).
2. Add one row to that phase's `ci/phase<N>/inventory.tsv` with all nine
   columns, then run `ci/build-inventory.sh` to regenerate the aggregate.
   Keep the ID, the phase column, and the layer consistent; `P0-STAT-005`/`006`
   check the aggregate's shape.
3. Implement the case in the phase runner for that layer. One case is one
   named scenario with a precondition, an action, an expected status, an
   expected output fragment or JSON field, and an expected state change —
   including "no change".
4. Assert the absence of side effects as well as the outcome. A refused
   deploy must not write a stamp or a backup; `--verify` must not write.
5. Run `tests/ci/run-all.sh --phase <n>` and confirm the count and the TAP
   line.
6. Mutation-check critical branches: invert the relevant production branch
   locally, confirm the case fails, revert, and record the mutation in the
   inventory. Do not commit the mutation.
7. Add the committed fixture files under `ci/fixtures/` only when they are
   synthetic and byte-exact for the parser under test.

Duplicate parameter variants only count when they take a different branch or
assert a different outcome.

## Harness API (`ci/lib.sh`)

Source it from a test script; never execute it. It sets
`TERALAB_TEST_MODE=1` for deploy fixtures and exports the call files. The
live-check fixture runner does not pass deploy test mode through.

- Assertions: `ok`, `fail`, `skip`, `ci_summary`, `tap_plan`.
- Assertions with diagnostics: `assert_eq`, `assert_ne`, `assert_ok`,
  `assert_fail`, `assert_status`, `assert_file`, `assert_no_file`,
  `assert_contains`, `assert_not_contains`, `assert_json`.
- Temp dirs: `ci_init` (creates `CI_WORK` and installs the EXIT trap),
  `ci_new_tmp` (sets `CI_NEW_TMP`; do not wrap it in `$(...)`).
- Shims: `ci_install_shims DIR`, `ci_use_shims DIR`.
- Calls: `ci_calls`, `ci_call_count`, `ci_calls_reset`, `ci_has_call`,
  `ci_no_call`, `ci_expect_calls`, `ci_shim_failures`.
- JSON: `ci_json_set`, `ci_json_get`, `ci_json_del`, `ci_json_has`.
- Timeouts: `ci_run_with_timeout SECONDS CMD...` (returns 124 on timeout and
  kills the whole process group).

## Fake host contract (`ci/shims/`)

Every shim appends `command<TAB>arg...` to `$TERALAB_TEST_CALLS` and never
touches the host.

| Variable | Effect |
|---|---|
| `TERALAB_TEST_EXIT` / `TERALAB_TEST_EXIT_<CMD>` | exit status (default 0) |
| `TERALAB_TEST_STDOUT` / `_<CMD>` | stdout line, or `@file:PATH` |
| `TERALAB_TEST_STDERR` / `_<CMD>` | stderr line, or `@file:PATH` |
| `TERALAB_TEST_EXPECT` | ordered glob expectations, consumed top-down; mismatch exits 98 |
| `TERALAB_TEST_EXPECT_STRICT=1` | fail when a call arrives after the expectations are empty |
| `TERALAB_TEST_FORBIDDEN` | space-separated command names that must never run; exits 97 |

`_<CMD>` is the upper-case command name with `-` replaced by `_`
(`TERALAB_TEST_STDOUT_DF`, `TERALAB_TEST_EXIT_APT_GET`).

## Deploy fixture overrides

In disposable deploy fixtures, `scripts/deploy-local.sh` honours the fake
`/proc` root and command overrides below **only** when `TERALAB_TEST_MODE=1`.

| Variable | Default |
|---|---|
| `TERALAB_PROC_ROOT` | `/proc` |
| `TERALAB_SYSTEMCTL` | `systemctl` |
| `TERALAB_DOCKER` | `docker` |
| `TERALAB_CURL` | `curl` |
| `TERALAB_DF` | `df` |
| `TERALAB_DU` | `du` |
| `TERALAB_RUNUSER` | `runuser` |
| `TERALAB_APT_GET` | `apt-get` |
| `TERALAB_DPKG` | `dpkg-query` |
| `TERALAB_DPKG_DEB`, `TERALAB_TAR`, `TERALAB_GETENT` | `dpkg-deb`, `tar`, `getent` |

Safety rules that stay in force in test mode: a root deploy still refuses the
production `/opt/teralab`, `/var/lib/teralab`, `/var/backups`, and evidence
directory; `TERALAB_TEST_MODE` never authorises a real deploy to those paths.

When sourcing `deploy-local.sh` from a test, set `DRY_RUN=1` (or a temp
`EVIDENCE_DIR`) before calling a function that can call `die`, so a failure
record is not written outside the temp directory.

When asserting a production refusal (for example the fixed-path rule), unset
`TERALAB_TEST_MODE` for that invocation so the production branch is exercised.

## Live-check fixtures and clocks

The authoritative `scripts/live-check.sh` modes (smoke, full, and `--verify`)
refuse enabled `TERALAB_TEST_MODE` and reject `TERALAB_TEST_NOW`,
`TERALAB_SYSTEMCTL`, `TERALAB_CURL`, and `TERALAB_NPM` even when set to empty
values. `--validate-only` checks an explicit evidence/stamp pair offline; it
does not produce merge-gate evidence. The evidence helper CLI uses the real
UTC clock, including for offline validation.

For deterministic evidence tests, pass an explicit `now` to the in-process
verifier or use the fixed-clock adapter (`ci/fixtures/evidence_clock.py`)
inside a disposable fixture. The adapter takes an explicit ISO-8601 timestamp.
Phase 3 uses it for deploy stamp and failure writes; `TERALAB_TEST_NOW` there
is read by the fixture shim, not by either production CLI. Phase 4 uses the
adapter for its evidence helper calls, with `P4_NOW` as the default fixture
time and `P4_CLOCK` for per-case changes.

## Flake policy

- No retries in unit, static, or mock layers. A failing case is a bug.
- Live and VM network cases get at most one retry; the evidence records
  `attempts` and the original failure. `scripts/test-all.sh` only retries the
  UI mock E2E, and prints that it is doing so.
- A flaky case is fixed or quarantined within 48 hours with an issue link. A
  quarantined case does not count toward the release minimum.
- No `sleep`-based synchronisation where an event can be awaited. Timeouts
  kill the whole process group. Use explicit clocks in disposable fixtures
  instead of waiting for wall-clock time. For cases that exercise the real
  CLI clock, generate fixture timestamps relative to current UTC.
- Unique temp directories, cleanup traps, no shared ports. No real `/var`,
  `/opt`, `/etc`, or Docker state in unit tests.

## Fixtures

All fixture data is synthetic. `ci/fixtures/stamp/` and
`ci/fixtures/evidence/` are structural fixtures: their timestamps are fixed,
so they deliberately do not pass the freshness gate. Cases that exercise
freshness or ordering generate a pair at run time. Synthetic log lines are
built inside the Phase 6 cases from obvious placeholders, never a real
credential. The JSON fixtures in `ci/fixtures/stamp/` and
`ci/fixtures/evidence/` exist so `P0-EQ-017` parses every committed document;
a case that needs a specific field value builds it at run time.

Redaction removes `Bearer` tokens first, then `key=value` / `key: value`
fragments (`password`, `token`, `secret`, `csrf`, `authorization`, `cookie`)
whether the value is bare, single-quoted, double-quoted, or inside JSON. A new
evidence field is untrusted until a redaction case covers it; never rely on
redaction to keep a fixture safe.

## CI and local wiring

`scripts/test-all.sh` runs `tests/evidence-module` and `tests/phase-0` in every
mode, the shared shellcheck list, and in full mode the stability fast and mock
layers. `--fast` skips the latter two because the `workflow-tools` CI job
already runs them.

## Parallelism

`scripts/test-all.sh` runs the UI mock E2E alone first because it is the longest
and most contention-sensitive suite. The remaining independent suites then run
in a bounded pool with `--jobs N` (default min(cpus, 6));
`TERALAB_TEST_JOBS` overrides the default. Other suites run at lower priority.
Suite output is buffered per suite and emitted in declaration order with the
usual per-suite elapsed times. ShellCheck files are checked one file per worker via
`scripts/shellcheck-parallel.sh`; `composer test` in `api/` uses
`api/scripts/phpunit_parallel.py` to distribute test files across workers and
merge the JUnit reports. `helper/build` cross-platform targets and selected
phase groups also run concurrently.

The `workflow-tools` CI job runs Phase 0, shellchecks every `tests/ci/*.sh`,
runs the remaining fast phases with `run-all.sh --phase 1,2,4,6,7` (phase 0 is
not repeated), and runs the Phase 5 mock
suite with `node --test`. Phase 3 and Phase 8 are host/VM layers: run them
before a merge, not on every push. CI publishes a per-phase count because
`run-all.sh` prints one line per phase and fails any phase below its floor.
