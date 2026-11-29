# Phase 3 — deploy-local lifecycle, failure, rollback

<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

100 named cases that exercise the real `scripts/deploy-local.sh` lifecycle
without touching the host: success ordering, post-install failures, rollback,
idempotency, and signals/timeouts.

## Run

```sh
tests/ci/phase3/run.sh                 # TAP on stdout, nonzero on failure
tests/ci/run-all.sh --phase 3          # same, through the phase runner
```

The runner refuses to start when unprivileged user namespaces are
unavailable. It never falls back to the live `/opt/teralab`, `/var/lib/teralab`,
`/etc/teralab`, or `/var/backups` paths.

## How the fake host works

Each case builds a throw-away *world* under `$TERALAB_TEST_TMP` (default
`${TMPDIR:-/tmp}`) containing:

| Path | Role |
|---|---|
| `repo/` | fake git checkout with `TERALAB_VERSION`, `scripts/test-all.sh`, `packaging/teralab/build-deb.sh`, `scripts/check-install-perms.sh` |
| `root/`, `data/`, `backups/`, `evidence/` | installed tree, runtime state, backup and evidence directories |
| `etc-ateralab/` | configuration fixture bind-mounted over `/etc/teralab` |
| `home/.local/go/bin/` | shim directory and the recording `python3` wrapper |
| `bin/` | second shim directory used by the rollback unit |

`unshare -rm` creates a private user and mount namespace. The caller is root
*inside* it, which is what makes `chown`, `find -user root`, the 0600 backups,
and the root-owner post-check run their real code. It is not host root: the
caller's uid owns every file outside the namespace, and `/etc/teralab`,
`/opt/teralab`, and `/var/backups` are bind mounts of world directories that
vanish with the process.

The shims in `shims/` replace `systemctl`, `curl`, `apt-get`, `dpkg-query`,
`dpkg-deb`, `runuser`, `tar`, `df`, `du`, `docker`, `date`, and (for the
rollback unit only) `stat`. They append every invocation to
`TERALAB_TEST_CALLS`, add a semantic tag to `TERALAB_TEST_ORDER`, can fail or
pause at a named stage, and record `PREMATURE` if a pass stamp exists while a
post-install check runs.

Test-mode overrides are the production ones from `scripts/deploy-local.sh`
(`TERALAB_SYSTEMCTL`, `TERALAB_CURL`, ...) and are honoured only when
`TERALAB_TEST_MODE=1`.

## Adding a case

1. Add the expected ID to `inventory.tsv` with all nine columns: ID, phase,
   group, title, layer, runtime, requirement or risk, mutation note, owner.
2. Add the case to the matching section (`success.sh`, `post.sh`,
   `rollback.sh`, `idempotency.sh`, `signals.sh`) using the section helper, or
   a plain `if ...; then ok "P3-..."; else fail "P3-..."; fi`.
3. Assert the observable effect and the absence of the unwanted side effect
   (stamp, mirror, failure record, host sentinel).
4. Record the mutation that must make the case fail; verify it locally and do
   not commit the mutation.
5. Run `tests/ci/phase3/run.sh`. It fails when an ID is missing, duplicated,
   unexpected, or when fewer cases than `minimum` ran.

## Known limits recorded by the cases

- `P3-IDEM-011`: there is no concurrency lock; two operators can deploy at the
  same time.
- The rollback cases call the sourced `do_rollback()` (see
  `rollback-unit.sh`), because `TERALAB_TEST_MODE=1` refuses a real rollback
  on the production paths. The real CLI path belongs to the VM/live layer.
