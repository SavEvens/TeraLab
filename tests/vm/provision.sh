#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Disposable Debian 13 VM for the Phase 8 integration scenarios.
#
# Every artifact this script creates lives outside the repository (default
# $HOME/teralab-work/vm-stability): a qcow2 overlay backed by a Debian 13
# genericcloud image, a cloud-init seed, the SSH key and known-hosts file, the
# serial log and the copied candidate artifacts. TCG is used because the test
# account has no /dev/kvm access. Networking is QEMU user-mode with hostfwd
# only: no host bridge, route, or firewall change.
#
# Commands:
#   create               Build the overlay, key and seed (idempotent)
#   start                Start the VM and wait for SSH (creates first)
#   stop                 Stop the VM
#   status               Print state, endpoints and paths
#   wait-ssh             Wait for SSH on an already running VM
#   ssh [args...]        Run a remote command through the shared SSH master
#   scp SRC DEST         Copy a file into the guest
#   reset                Purge TeraLab and remove /opt, /etc and /var state
#   copy-artifact [DEB]  Copy the candidate .deb (default dist/teralab_*.deb)
#   copy-scripts         Copy check-install-perms.sh into the guest
#   wipe-guest           Remove copied artifacts and install logs from guest
#   close                Close the shared SSH master connection
#   destroy --force      Remove this VM's state (base image is kept)
#   print-env            Print shell assignments for the scenario runner
#
# Environment:
#   TERALAB_VM_DIR           vm-stability directory (default below)
#   TERALAB_VM_BASE_IMAGE    Debian 13 genericcloud qcow2 to overlay
#   TERALAB_VM_SSH_KEY       private key (created when absent)
#   TERALAB_VM_SSH_PORT      hostfwd SSH port (default 2224)
#   TERALAB_VM_WEB_PORT      hostfwd HTTP port (default 8082)
#   TERALAB_VM_VCPUS         vCPUs (default 4)
#   TERALAB_VM_MEMORY        memory MiB (default 8192)
#   TERALAB_VM_SSH_USER      guest user (default: the invoking account)
#   TERALAB_VM_SSH_TIMEOUT   per-command timeout seconds (default 900)
#   TERALAB_VM_BOOT_TIMEOUT  SSH wait seconds after boot (default 600)
set -Eeuo pipefail

: "${HOME:?HOME is not set}"

VM_DIR="${TERALAB_VM_DIR:-$HOME/teralab-work/vm-stability}"
BASE_IMAGE="${TERALAB_VM_BASE_IMAGE:-$HOME/teralab-work/vm-deb/base.qcow2}"
SSH_KEY="${TERALAB_VM_SSH_KEY:-$HOME/.ssh/teralab_stability}"
SSH_PORT="${TERALAB_VM_SSH_PORT:-2224}"
WEB_PORT="${TERALAB_VM_WEB_PORT:-8082}"
VCPUS="${TERALAB_VM_VCPUS:-4}"
MEMORY="${TERALAB_VM_MEMORY:-8192}"
SSH_USER="${TERALAB_VM_SSH_USER:-$(id -un 2>/dev/null || printf 'teralab')}"
SSH_TIMEOUT="${TERALAB_VM_SSH_TIMEOUT:-900}"
BOOT_TIMEOUT="${TERALAB_VM_BOOT_TIMEOUT:-600}"
GUEST_DIR="${TERALAB_VM_GUEST_DIR:-/tmp/p8}"
CANDIDATE_NAME="teralab-candidate.deb"

DISK="$VM_DIR/disk.qcow2"
SEED="$VM_DIR/seed.iso"
PIDFILE="$VM_DIR/qemu.pid"
SERIAL="$VM_DIR/serial.log"
KNOWN_HOSTS="$VM_DIR/known_hosts"
CONTROL="$VM_DIR/ssh-control"
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

usage() {
	cat <<EOF
Usage: tests/vm/provision.sh <command> [options]

Commands:
  create               Build the overlay, SSH key and cloud-init seed
  start                Start the VM and wait for SSH (creates when needed)
  stop                 Stop the VM
  status               Show the PID, endpoints and artifact paths
  wait-ssh             Wait for SSH on a running VM
  ssh [args...]        Run a remote command through the shared SSH master
  scp SRC DEST         Copy a file into the guest
  reset                Purge TeraLab and remove /opt, /etc and /var state
  copy-artifact [DEB]  Copy the candidate .deb (default dist/teralab_*.deb)
  copy-scripts         Copy check-install-perms.sh into the guest
  wipe-guest           Remove copied artifacts and install logs from the guest
  close                Close the shared SSH master connection
  destroy --force      Remove the overlay, seed, key and logs (base kept)
  print-env            Print TERALAB_VM_* assignments for the scenario runner

VM directory: $VM_DIR
Base image:   $BASE_IMAGE
SSH:          $SSH_USER@127.0.0.1:$SSH_PORT (key $SSH_KEY)
HTTP:         http://127.0.0.1:$WEB_PORT
EOF
}

fail() {
	printf 'provision: %s\n' "$*" >&2
	exit 1
}

require() {
	command -v "$1" >/dev/null 2>&1 || fail "missing required command: $1"
}

vm_pid() {
	[ -f "$PIDFILE" ] || return 1
	local pid
	pid="$(cat "$PIDFILE" 2>/dev/null || true)"
	[ -n "$pid" ] || return 1
	kill -0 "$pid" 2>/dev/null || return 1
	printf '%s' "$pid"
}

ssh_opts() {
	printf '%s\n' \
		-o "UserKnownHostsFile=$KNOWN_HOSTS" \
		-o StrictHostKeyChecking=accept-new \
		-o BatchMode=yes \
		-o ConnectTimeout=10 \
		-o ServerAliveInterval=15 \
		-o ServerAliveCountMax=4 \
		-o "ControlMaster=auto" \
		-o "ControlPath=$CONTROL" \
		-o ControlPersist=120
}

remote_ssh() {
	# shellcheck disable=SC2046
	ssh -i "$SSH_KEY" -p "$SSH_PORT" $(ssh_opts) "$SSH_USER@127.0.0.1" "$@"
}

wait_ssh() {
	local deadline pid
	deadline=$(( $(date +%s) + BOOT_TIMEOUT ))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		pid="$(vm_pid || true)"
		if [ -z "$pid" ]; then
			printf 'provision: the VM process is gone; see %s\n' "$SERIAL" >&2
			return 1
		fi
		if timeout 15 ssh -i "$SSH_KEY" -p "$SSH_PORT" \
			-o "UserKnownHostsFile=$KNOWN_HOSTS" \
			-o StrictHostKeyChecking=accept-new \
			-o BatchMode=yes \
			-o ConnectTimeout=5 \
			-o ControlMaster=no \
			-o ControlPath=none \
			"$SSH_USER@127.0.0.1" true >/dev/null 2>&1; then
			return 0
		fi
		sleep 5
	done
	printf 'provision: SSH did not become ready within %ss\n' "$BOOT_TIMEOUT" >&2
	tail -n 20 "$SERIAL" >&2 2>/dev/null || true
	return 1
}

write_seed() {
	local pubkey
	pubkey="$(cat "$SSH_KEY.pub")"
	cat >"$VM_DIR/user-data" <<EOF
#cloud-config
hostname: teralab-stability
manage_etc_hosts: true
users:
  - name: $SSH_USER
    sudo: ALL=(ALL) NOPASSWD:ALL
    shell: /bin/bash
    groups: sudo
    ssh_authorized_keys:
      - $pubkey
ssh_pwauth: false
package_update: false
runcmd:
  - systemctl enable --now qemu-guest-agent || true
EOF
	cat >"$VM_DIR/meta-data" <<'EOF'
instance-id: teralab-stability-01
local-hostname: teralab-stability
EOF
	cloud-localds "$SEED" "$VM_DIR/user-data" "$VM_DIR/meta-data"
}

create_vm() {
	require qemu-img
	require qemu-system-x86_64
	install -d -m 0755 "$VM_DIR"
	[ -s "$BASE_IMAGE" ] \
		|| fail "base image not found: $BASE_IMAGE (set TERALAB_VM_BASE_IMAGE)"
	if [ ! -s "$DISK" ]; then
		qemu-img create -f qcow2 -F qcow2 -b "$BASE_IMAGE" "$DISK" 40G >/dev/null
	fi
	if [ ! -s "$SSH_KEY" ]; then
		require ssh-keygen
		install -d -m 0700 "$(dirname "$SSH_KEY")"
		ssh-keygen -q -t ed25519 -f "$SSH_KEY" -N '' -C 'teralab-stability'
	fi
	chmod 600 "$SSH_KEY"
	if [ ! -s "$SEED" ]; then
		require cloud-localds
		write_seed
	fi
	: >>"$KNOWN_HOSTS"
	printf 'provision: ready in %s\n' "$VM_DIR"
}

start_vm() {
	local pid
	if pid="$(vm_pid)"; then
		printf 'provision: already running (pid %s)\n' "$pid"
		wait_ssh
		return 0
	fi
	create_vm
	rm -f "$SERIAL" "$PIDFILE"
	qemu-system-x86_64 \
		-accel tcg,thread=multi -machine q35 -cpu max \
		-smp "$VCPUS" -m "$MEMORY" \
		-drive "file=$DISK,if=virtio,cache=none" \
		-drive "file=$SEED,media=cdrom,readonly=on" \
		-netdev "user,id=n0,hostfwd=tcp:127.0.0.1:$SSH_PORT-:22,hostfwd=tcp:127.0.0.1:$WEB_PORT-:80" \
		-device virtio-net-pci,netdev=n0 \
		-device virtio-rng-pci \
		-display none -serial "file:$SERIAL" \
		-daemonize -pidfile "$PIDFILE" 9>&-
	printf 'provision: started (pid %s), waiting for SSH\n' "$(cat "$PIDFILE")"
	wait_ssh
}

stop_vm() {
	local pid _
	if ! pid="$(vm_pid)"; then
		printf 'provision: not running\n'
		rm -f "$PIDFILE"
		return 0
	fi
	kill -TERM "$pid" 2>/dev/null || true
	for _ in $(seq 1 60); do
		kill -0 "$pid" 2>/dev/null || break
		sleep 1
	done
	kill -KILL "$pid" 2>/dev/null || true
	rm -f "$PIDFILE"
	printf 'provision: stopped\n'
}

status_vm() {
	local pid
	if pid="$(vm_pid)"; then
		printf 'state: running (pid %s)\n' "$pid"
	else
		printf 'state: stopped\n'
	fi
	printf 'ssh:   ssh -i %s -p %s %s@127.0.0.1\n' "$SSH_KEY" "$SSH_PORT" "$SSH_USER"
	printf 'http:  http://127.0.0.1:%s\n' "$WEB_PORT"
	printf 'dir:   %s\n' "$VM_DIR"
	printf 'base:  %s\n' "$BASE_IMAGE"
}

close_master() {
	timeout 10 ssh -i "$SSH_KEY" -p "$SSH_PORT" \
		-o "UserKnownHostsFile=$KNOWN_HOSTS" \
		-o StrictHostKeyChecking=accept-new \
		-o BatchMode=yes \
		-o "ControlPath=$CONTROL" \
		-O exit "$SSH_USER@127.0.0.1" >/dev/null 2>&1 || true
}

reset_guest() {
	remote_ssh bash -s <<'EOS'
set -e
export DEBIAN_FRONTEND=noninteractive
if dpkg-query -W -f='${Status}' teralab 2>/dev/null | grep -q 'install ok installed'; then
	sudo -n apt-get purge -y teralab >/dev/null 2>&1 || true
fi
sudo -n rm -rf /opt/teralab /var/lib/teralab /etc/teralab /run/teralab
if [ -L /opt/unetlab ]; then
	sudo -n rm -f /opt/unetlab
fi
sudo -n rm -f /etc/apache2/conf-available/teralab.conf \
	/etc/apache2/conf-enabled/teralab.conf \
	/etc/php/8.4/fpm/pool.d/teralab.conf \
	/etc/php/8.4/apache2/conf.d/99-teralab-uploads.ini \
	/etc/php/8.4/fpm/conf.d/99-teralab-uploads.ini \
	/etc/php/8.4/cli/conf.d/99-teralab-uploads.ini \
	/etc/systemd/system/teralab-agent.service \
	/etc/systemd/system/teralab-firewall.service \
	/etc/systemd/system/teralab-ksm.service \
	/usr/local/libexec/teralab/teralab-firewall \
	/usr/local/libexec/teralab/fpm-socket-acl
sudo -n rm -rf /etc/systemd/system/teralab-agent.service.d \
	/etc/systemd/system/php8.4-fpm.service.d \
	/etc/systemd/system/docker.service.d \
	/etc/logrotate.d/teralab
sudo -n systemctl daemon-reload >/dev/null 2>&1 || true
printf 'reset: guest state cleared\n'
EOS
}

copy_artifact() {
	local src="${1:-}"
	if [ -z "$src" ]; then
		src="$(find "$REPO/dist" -maxdepth 1 -name 'teralab_*_amd64.deb' -print 2>/dev/null | sort | tail -n 1)"
	fi
	if [ -z "$src" ] || [ ! -f "$src" ]; then
		fail "candidate .deb not found: ${src:-dist/teralab_*_amd64.deb}"
	fi
	remote_ssh "mkdir -p '$GUEST_DIR' && chmod 700 '$GUEST_DIR'"
	# shellcheck disable=SC2046
	timeout "$SSH_TIMEOUT" scp -q -i "$SSH_KEY" -P "$SSH_PORT" $(ssh_opts) \
		"$src" "$SSH_USER@127.0.0.1:$GUEST_DIR/$CANDIDATE_NAME" </dev/null
	local sha
	sha="$(sha256sum "$src" | awk '{print $1}')"
	remote_ssh "test -s '$GUEST_DIR/$CANDIDATE_NAME'"
	printf 'artifact: %s\n' "$src"
	printf 'sha256: %s\n' "$sha"
	printf 'guest: %s\n' "$GUEST_DIR/$CANDIDATE_NAME"
}

copy_scripts() {
	remote_ssh "mkdir -p '$GUEST_DIR' && chmod 700 '$GUEST_DIR'"
	# shellcheck disable=SC2046
	timeout "$SSH_TIMEOUT" scp -q -i "$SSH_KEY" -P "$SSH_PORT" $(ssh_opts) \
		"$REPO/scripts/check-install-perms.sh" \
		"$SSH_USER@127.0.0.1:$GUEST_DIR/check-install-perms.sh" </dev/null
	printf 'copied: check-install-perms.sh\n'
}

wipe_guest() {
	remote_ssh "rm -rf '$GUEST_DIR'" || true
	printf 'guest artifacts removed\n'
}

destroy_vm() {
	if [ "${1:-}" != "--force" ]; then
		printf 'refusing to remove VM state without --force\n' >&2
		exit 2
	fi
	stop_vm
	close_master
	rm -f "$DISK" "$SEED" "$VM_DIR/user-data" "$VM_DIR/meta-data" \
		"$SERIAL" "$KNOWN_HOSTS" "$CONTROL"
	printf 'provision: removed VM state (base image kept)\n'
}

print_env() {
	printf 'TERALAB_VM_DIR=%q\n' "$VM_DIR"
	printf 'TERALAB_VM_SSH_KEY=%q\n' "$SSH_KEY"
	printf 'TERALAB_VM_SSH_PORT=%q\n' "$SSH_PORT"
	printf 'TERALAB_VM_WEB_PORT=%q\n' "$WEB_PORT"
	printf 'TERALAB_VM_SSH_USER=%q\n' "$SSH_USER"
	printf 'TERALAB_VM_SSH_TIMEOUT=%q\n' "$SSH_TIMEOUT"
	printf 'TERALAB_VM_BOOT_TIMEOUT=%q\n' "$BOOT_TIMEOUT"
	printf 'TERALAB_VM_GUEST_DIR=%q\n' "$GUEST_DIR"
}

command="${1:-}"
if [ "$#" -gt 0 ]; then
	shift
fi
case "$command" in
	create) create_vm ;;
	start) start_vm ;;
	stop) stop_vm ;;
	status) status_vm ;;
	wait-ssh) wait_ssh ;;
	ssh)
		# shellcheck disable=SC2046
		exec ssh -i "$SSH_KEY" -p "$SSH_PORT" $(ssh_opts) "$SSH_USER@127.0.0.1" "$@"
		;;
	scp)
		[ "$#" -eq 2 ] || { printf 'usage: provision.sh scp SRC DEST\n' >&2; exit 2; }
		# shellcheck disable=SC2046
		exec scp -q -i "$SSH_KEY" -P "$SSH_PORT" $(ssh_opts) \
			"$1" "$SSH_USER@127.0.0.1:$2"
		;;
	reset) reset_guest ;;
	copy-artifact) copy_artifact "${1:-}" ;;
	copy-scripts) copy_scripts ;;
	wipe-guest) wipe_guest ;;
	close) close_master ;;
	destroy) destroy_vm "${1:-}" ;;
	print-env) print_env ;;
	-h|--help|help|"") usage ;;
	*)
		printf 'provision: unknown command: %s\n' "$command" >&2
		usage >&2
		exit 2
		;;
esac
