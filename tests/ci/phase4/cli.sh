#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Phase 4 CLI/mode cases: argument parsing, mode selection, password sources,
# and output paths for scripts/live-check.sh. No host contact is real; the
# suite runner is the fake npm in bin/npm.
set -Eeuo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck disable=SC1091
source "$HERE/../lib.sh"
# shellcheck disable=SC1091
source "$HERE/common.sh"

p4_init

# --- P4-CLI-001: default mode is smoke --------------------------------
p4_case_dir cli-001
p4_start P4-CLI-001 "default mode runs the smoke suite"
p4_live cli-001
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" pass true
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_expect_contains "$P4_NPM_CALLS" "run e2e:live"
p4_expect_not_contains "$P4_NPM_CALLS" "run e2e:apache"
p4_finish

# --- P4-CLI-002: explicit --smoke -------------------------------------
p4_case_dir cli-002
p4_start P4-CLI-002 "--smoke selects the smoke suite explicitly"
p4_live cli-002 --smoke
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_expect_json_absent "$(p4_evidence_path)" suites.full
p4_expect_contains "$P4_NPM_CALLS" "run e2e:live"
p4_finish

# --- P4-CLI-003: --full runs both suites ------------------------------
p4_case_dir cli-003
p4_start P4-CLI-003 "--full runs the smoke and full suites"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live cli-003 --full
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" suites.smoke.pass true
p4_expect_json "$(p4_evidence_path)" suites.full.pass true
p4_expect_contains "$P4_NPM_CALLS" "run e2e:live"
p4_expect_contains "$P4_NPM_CALLS" "run e2e:apache"
p4_finish

# --- P4-CLI-004: last mode flag wins ----------------------------------
p4_case_dir cli-004
p4_start P4-CLI-004 "the last mode flag wins (--full --smoke is smoke)"
p4_live cli-004 --full --smoke
p4_expect_rc 0
p4_expect_json_absent "$(p4_evidence_path)" suites.full
p4_expect_not_contains "$P4_NPM_CALLS" "run e2e:apache"
p4_finish

# --- P4-CLI-005: --require-full in full mode --------------------------
p4_case_dir cli-005
p4_start P4-CLI-005 "--require-full is accepted with --full"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live cli-005 --full --require-full
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" suites.full.pass true
p4_finish

# --- P4-CLI-006: --require-full escalates smoke -----------------------
p4_case_dir cli-006
p4_start P4-CLI-006 "--require-full escalates a smoke run to full"
p4_env_set TERALAB_TEST_IMAGE "$P4_IMG"
p4_env_set TERALAB_TEST_ISO "$P4_ISO"
p4_live cli-006 --smoke --require-full
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" suites.full.pass true
p4_expect_contains "$P4_NPM_CALLS" "run e2e:apache"
p4_finish

# --- P4-CLI-007: --timeout accepts a positive integer -----------------
p4_case_dir cli-007
p4_start P4-CLI-007 "--timeout accepts a positive integer"
p4_live cli-007 --timeout 30
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" pass true
p4_finish

# --- P4-CLI-008: --timeout rejects a non-numeric value ----------------
p4_case_dir cli-008
p4_start P4-CLI-008 "--timeout rejects a non-numeric value"
p4_live cli-008 --timeout not-a-number
p4_expect_rc 1
p4_expect_err "must be a positive integer"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-CLI-009: --timeout without a value ----------------------------
p4_case_dir cli-009
p4_start P4-CLI-009 "--timeout without a value exits 2 before host contact"
p4_live cli-009 --timeout
p4_expect_rc 2
p4_expect_err "requires a value"
p4_expect_no_file "$(p4_evidence_path)"
if [ -s "$P4_CALLS" ]; then
	p4_fail_note "argument parsing contacted the host"
fi
p4_finish

# --- P4-CLI-010: --out writes to an absolute path ---------------------
p4_case_dir cli-010
p4_start P4-CLI-010 "--out writes evidence to an absolute override path"
mkdir -p "$P4_WORK/cli-010-out"
p4_live cli-010 --out "$P4_WORK/cli-010-out/evidence.json"
p4_expect_rc 0
p4_expect_file "$P4_WORK/cli-010-out/evidence.json"
p4_expect_json "$P4_WORK/cli-010-out/evidence.json" pass true
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-CLI-011: --out must be absolute -------------------------------
p4_case_dir cli-011
p4_start P4-CLI-011 "--out rejects a relative path"
p4_live cli-011 --out relative-evidence.json
p4_expect_rc 1
p4_expect_err "--out must be absolute"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

# --- P4-CLI-012: --out must be outside the repository -----------------
p4_case_dir cli-012
p4_start P4-CLI-012 "--out rejects a path inside the repository"
p4_live cli-012 --out "$CI_REPO/p4-out-should-not-exist.json"
p4_expect_rc 1
p4_expect_err "--out must be outside the repository"
p4_expect_no_file "$CI_REPO/p4-out-should-not-exist.json"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-CLI-013: --url trailing slash is normalised -------------------
p4_case_dir cli-013
p4_start P4-CLI-013 "--url strips the trailing slash in the evidence URL"
p4_live cli-013 --url "http://127.0.0.1/"
p4_expect_rc 0
p4_expect_json "$(p4_evidence_path)" url "http://127.0.0.1"
p4_expect_contains "$P4_CALLS" "http://127.0.0.1/api/v2/health"
p4_finish

# --- P4-CLI-014: --url rejects a non-http scheme ----------------------
p4_case_dir cli-014
p4_start P4-CLI-014 "--url rejects a non-http(s) scheme"
p4_live cli-014 --url "ftp://example.invalid"
p4_expect_rc 1
p4_expect_err "URL must start with http:// or https://"
p4_expect_no_file "$(p4_evidence_path)"
if [ -s "$P4_CALLS" ]; then
	p4_fail_note "the rejected URL still contacted the host"
fi
p4_finish

# --- P4-CLI-015: password file supplies the password ------------------
p4_case_dir cli-015
p4_start P4-CLI-015 "the password file supplies the suite password"
p4_env_set P4_NPM_RECORD "$P4_WORK/cli-015.record"
p4_live cli-015
p4_expect_rc 0
p4_expect_contains "$P4_WORK/cli-015.record" "password=$P4_PASSWORD"
p4_finish

# --- P4-CLI-016: environment password --------------------------------
p4_case_dir cli-016
p4_start P4-CLI-016 "TERALAB_ADMIN_PASSWORD supplies the suite password"
p4_env_set TERALAB_ADMIN_PASSWORD "P4-synthetic-env-password"
p4_env_set P4_NPM_RECORD "$P4_WORK/cli-016.record"
p4_invoke cli-016 "$P4_REPO" --evidence-dir "$P4_EV" --smoke
p4_expect_rc 0
p4_expect_contains "$P4_WORK/cli-016.record" "password=P4-synthetic-env-password"
p4_finish

# --- P4-CLI-017: password file wins over the environment --------------
p4_case_dir cli-017
p4_start P4-CLI-017 "the password file wins over the environment password"
p4_env_set TERALAB_ADMIN_PASSWORD "P4-synthetic-env-password"
p4_env_set P4_NPM_RECORD "$P4_WORK/cli-017.record"
p4_live cli-017
p4_expect_rc 0
p4_expect_contains "$P4_WORK/cli-017.record" "password=$P4_PASSWORD"
p4_expect_not_contains "$P4_WORK/cli-017.record" "password=P4-synthetic-env-password"
p4_finish

# --- P4-CLI-018: no password source -----------------------------------
p4_case_dir cli-018
p4_start P4-CLI-018 "a missing password source is rejected"
p4_invoke cli-018 "$P4_REPO" --evidence-dir "$P4_EV" --smoke
p4_expect_rc 1
p4_expect_err "no password source"
p4_expect_no_file "$(p4_evidence_path)"
p4_expect_no_pass_evidence "$(p4_evidence_path)"
p4_finish

# --- P4-CLI-019: --help -------------------------------------------------
p4_case_dir cli-019
p4_start P4-CLI-019 "--help documents the modes and exits 0"
p4_live cli-019 --help
p4_expect_rc 0
p4_expect_out "Usage: scripts/live-check.sh"
p4_expect_out "--verify"
p4_expect_out "--require-full"
if [ -s "$P4_CALLS" ]; then
	p4_fail_note "--help contacted the host"
fi
p4_finish

# --- P4-CLI-020: unknown option ---------------------------------------
p4_case_dir cli-020
p4_start P4-CLI-020 "an unknown option exits 2 and prints usage"
p4_live cli-020 --not-a-real-option
p4_expect_rc 2
p4_expect_err "unknown option"
p4_expect_err "Usage: scripts/live-check.sh"
p4_expect_no_file "$(p4_evidence_path)"
p4_finish

ci_summary
