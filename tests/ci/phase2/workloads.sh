#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# P2-RUN-001..020: running lab engines and Docker container guards.
set -Eeuo pipefail

run_workloads() {
	# P2-RUN-001: a QEMU process under DATA blocks the deploy.
	p2_case_begin P2-RUN-001
	p2_clean_repo
	lab="$(p2_make_lab_dir qemu-1)"
	p2_make_engine 4242 qemu-system-x86_64 "$lab"
	p2_deploy_dry
	p2_assert_refused P2-RUN-001 "qemu under DATA blocks the deploy" \
		"lab engines are running under $P2_DATA: qemu-system-x86_64(4242)"

	# P2-RUN-002: a VPCS process under DATA blocks the deploy.
	p2_case_begin P2-RUN-002
	p2_clean_repo
	lab="$(p2_make_lab_dir vpcs-1)"
	p2_make_engine 4243 vpcs "$lab"
	p2_deploy_dry
	p2_assert_refused P2-RUN-002 "vpcs under DATA blocks the deploy" "vpcs(4243)"

	# P2-RUN-003: a Dynamips process under DATA blocks the deploy.
	p2_case_begin P2-RUN-003
	p2_clean_repo
	lab="$(p2_make_lab_dir dyn-1)"
	p2_make_engine 4244 dynamips "$lab"
	p2_deploy_dry
	p2_assert_refused P2-RUN-003 "dynamips under DATA blocks the deploy" "dynamips(4244)"

	# P2-RUN-004: an IOU wrapper process under DATA blocks the deploy.
	p2_case_begin P2-RUN-004
	p2_clean_repo
	lab="$(p2_make_lab_dir iou-1)"
	p2_make_engine 4245 iouyap "$lab"
	p2_deploy_dry
	p2_assert_refused P2-RUN-004 "iouyap under DATA blocks the deploy" "iouyap(4245)"

	# P2-RUN-005: an IOL binary process under DATA blocks the deploy.
	p2_case_begin P2-RUN-005
	p2_clean_repo
	lab="$(p2_make_lab_dir iol-1)"
	p2_make_engine 4246 i86bi-linux-l2-ipbasek9 "$lab"
	p2_deploy_dry
	p2_assert_refused P2-RUN-005 "IOL binary under DATA blocks the deploy" "i86bi-linux-l2-ipbasek9(4246)"

	# P2-RUN-006: a cwd exactly equal to DATA blocks the deploy.
	p2_case_begin P2-RUN-006
	p2_clean_repo
	p2_make_engine 4247 qemu-system-x86_64 "$P2_DATA"
	p2_deploy_dry
	p2_assert_refused P2-RUN-006 "engine cwd equal to DATA blocks the deploy" "qemu-system-x86_64(4247)"

	# P2-RUN-007: an engine working outside DATA is ignored.
	p2_case_begin P2-RUN-007
	p2_clean_repo
	mkdir -p "$P2_CASE/outside"
	p2_make_engine 4248 qemu-system-x86_64 "$P2_CASE/outside"
	p2_deploy_dry
	p2_assert_allowed P2-RUN-007 "engine outside DATA is ignored" "DRY RUN preflight OK"

	# P2-RUN-008: a sibling path sharing the DATA prefix is not "under DATA".
	p2_case_begin P2-RUN-008
	p2_clean_repo
	mkdir -p "$P2_DATA-other"
	p2_make_engine 4249 qemu-system-x86_64 "$P2_DATA-other"
	p2_deploy_dry
	p2_assert_allowed P2-RUN-008 "DATA sibling prefix is not under DATA" "DRY RUN preflight OK"

	# P2-RUN-009: a cwd behind a symlink chain is resolved before matching.
	p2_case_begin P2-RUN-009
	p2_clean_repo
	lab="$(p2_make_lab_dir chain)"
	ln -sfn "$lab" "$P2_CASE/cwd-link"
	p2_make_engine 4250 qemu-system-x86_64 "$P2_CASE/cwd-link"
	p2_deploy_dry
	p2_assert_refused P2-RUN-009 "symlinked cwd chain is followed" \
		"lab engines are running under $P2_DATA: qemu-system-x86_64(4250)"

	# P2-RUN-010: every matching engine is named in the refusal.
	p2_case_begin P2-RUN-010
	p2_clean_repo
	lab1="$(p2_make_lab_dir multi-1)"
	lab2="$(p2_make_lab_dir multi-2)"
	p2_make_engine 4251 qemu-system-x86_64 "$lab1"
	p2_make_engine 4252 vpcs "$lab2"
	p2_deploy_dry
	p2_assert_refused P2-RUN-010 "all matching engines are listed" \
		"qemu-system-x86_64(4251) vpcs(4252)"

	# P2-RUN-011: an unreadable comm file is skipped (fail-open).
	p2_case_begin P2-RUN-011
	p2_clean_repo
	lab="$(p2_make_lab_dir hidden)"
	p2_make_engine 4253 qemu-system-x86_64 "$lab"
	chmod 0000 "$P2_PROC/4253/comm"
	p2_deploy_dry
	chmod 0644 "$P2_PROC/4253/comm"
	p2_assert_allowed P2-RUN-011 "unreadable comm is skipped" "DRY RUN preflight OK"

	# P2-RUN-012: an unreadable /proc root is treated as empty (fail-open).
	p2_case_begin P2-RUN-012
	p2_clean_repo
	chmod 0000 "$P2_PROC"
	p2_deploy_dry
	chmod 0755 "$P2_PROC"
	p2_assert_allowed P2-RUN-012 "unreadable /proc root is treated as empty" "DRY RUN preflight OK"

	# P2-RUN-013: a missing DATA directory skips the engine scan.
	p2_case_begin P2-RUN-013
	p2_clean_repo
	p2_run_cli --dry-run --source "$P2_REPO" --root "$P2_ROOT" \
		--data "$P2_CASE/absent-data" --backup-dir "$P2_BACKUP" \
		--evidence-dir "$P2_EVIDENCE"
	p2_assert_allowed P2-RUN-013 "missing DATA skips the engine scan" "DRY RUN preflight OK"

	# P2-RUN-014: a host without Docker skips the container guard.
	p2_case_begin P2-RUN-014
	p2_clean_repo
	export TERALAB_DOCKER="$P2_CASE/no-such-docker"
	p2_deploy_dry
	p2_assert_allowed P2-RUN-014 "missing Docker skips the container guard" "docker is not available"

	# P2-RUN-015: a denied docker ps is reported and skipped.
	p2_case_begin P2-RUN-015
	p2_clean_repo
	export TERALAB_TEST_EXIT_DOCKER=1
	p2_deploy_dry
	p2_assert_allowed P2-RUN-015 "denied docker ps is skipped" "docker ps is not permitted"

	# P2-RUN-016: a TeraLab-labelled lab container blocks the deploy.
	p2_case_begin P2-RUN-016
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DOCKER="@file:$CI_FIXTURES/docker/lab.txt"
	p2_deploy_dry
	p2_assert_refused P2-RUN-016 "lab container blocks the deploy" \
		"TeraLab-labelled containers are running: abc123 lab-one"

	# P2-RUN-017: a TeraLab-labelled node container blocks the deploy.
	p2_case_begin P2-RUN-017
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DOCKER="@file:$CI_FIXTURES/docker/node.txt"
	p2_deploy_dry
	p2_assert_refused P2-RUN-017 "node container blocks the deploy" \
		"TeraLab-labelled containers are running: def456 lab-two"

	# P2-RUN-018: tab-separated fields keep `<no value>` out of the name
	# column, so an unlabelled container is ignored.
	p2_case_begin P2-RUN-018
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DOCKER="@file:$CI_FIXTURES/docker/no-label.txt"
	p2_deploy_dry
	p2_assert_allowed P2-RUN-018 "unlabelled docker container is ignored" "DRY RUN preflight OK"

	# P2-RUN-019: a malformed docker line with too few fields is ignored.
	p2_case_begin P2-RUN-019
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DOCKER="abc123 lab-one"
	p2_deploy_dry
	p2_assert_allowed P2-RUN-019 "malformed docker line is ignored" "DRY RUN preflight OK"

	# P2-RUN-020: multiple labelled containers are all reported.
	p2_case_begin P2-RUN-020
	p2_clean_repo
	export TERALAB_TEST_STDOUT_DOCKER="aaa111	lab-a	teralab-lab-1	<no value>
bbb222	lab-b	<no value>	lab-2-node-1"
	p2_deploy_dry
	if [ "$P2_RC" -ne 0 ] && grep -Fq 'aaa111 lab-a' "$P2_OUT" &&
		grep -Fq 'bbb222 lab-b' "$P2_OUT" && p2_no_side_effects; then
		ok "P2-RUN-020 multiple labelled containers are reported"
	else
		fail "P2-RUN-020 multiple labelled containers are reported"
	fi
}
