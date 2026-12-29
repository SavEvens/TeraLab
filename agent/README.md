<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# teralab-agent

The privileged TeraLab agent owns QEMU processes, tap devices, run
directories, and the WebSocket console gateway. The web tier talks to it over
a Unix socket; it never runs shell command strings.

## Build

```sh
go build ./cmd/teralab-agent
go vet ./...
go test ./...
```

## Configuration

| Variable | Default | Purpose |
|---|---|---|
| `TERALAB_AGENT_SOCKET` | `/run/teralab/agent.sock` | Unix socket |
| `TERALAB_AGENT_CONSOLE` | `127.0.0.1:8091` | Console WebSocket listener |
| `TERALAB_CONSOLE_ALLOWED_ORIGINS` | — (same-origin) | Browser origins allowed on the console handshake, comma-separated `scheme://host[:port]` |
| `TERALAB_AGENT_SECRET_FILE` | `/etc/teralab/agent.secret` | Bearer secret file |
| `TERALAB_AGENT_SECRET` | — | Secret override (tests) |
| `TERALAB_AGENT_ALLOWED_UIDS` | `33` (only when unset) | Allowed peer UIDs, comma-separated; present-but-empty is a configuration error |
| `TERALAB_AGENT_SOCKET_GROUP` | `www-data` | Socket group |
| `TERALAB_RUN_DIR` | `/var/lib/teralab/run` | Per-node run directories (engine-writable) |
| `TERALAB_STATE_DIR` | `/var/lib/teralab/state` | Root-owned node records for reconcile (0700/0600) |
| `TERALAB_IMAGES_DIR` | `/var/lib/teralab/images` | Primary image/ISO/kernel root |
| `TERALAB_IMAGE_EXTRA_ROOTS` | — | Additional allowed image roots, colon-separated absolute paths (e.g. `/opt/unetlab/addons`) |
| `TERALAB_CGROUP_ROOT` | `/sys/fs/cgroup/teralab.slice` | Per-node cgroup parent |
| `TERALAB_DISABLE_CGROUPS` | `0` | Disable cgroup limits (dev only) |
| `TERALAB_QEMU` | `/usr/bin/qemu-system-x86_64` | QEMU binary |
| `TERALAB_QEMU_IMG` | `/usr/bin/qemu-img` | qemu-img binary |
| `TERALAB_VPCS` | `/usr/bin/vpcs` | VPCS binary |
| `TERALAB_DYNAMIPS` | `/usr/bin/dynamips` | Dynamips binary (separate package) |
| `TERALAB_DUMPCAP` | `/usr/bin/dumpcap` | Privileged capture program (Wireshark package) |
| `TERALAB_TSHARK` | `/usr/bin/tshark` | Unprivileged dissector used by the browser analyzer |
| `TERALAB_DISABLE_KVM` | `0` | Force TCG (nested-VM debugging only) |
| `TERALAB_NETWORK_BACKEND` | `auto` | `linux`, `ovs`, or `auto` |
| `TERALAB_BRIDGE_GROUP_FWD_MASK` | `0x5` | Per-port `group_fwd_mask` (STP + LACP); `0` disables |
| `TERALAB_HOST_UPLINKS` | — (feature disabled) | Comma-separated operator-owned host bridges allowed for `host` networks; names follow link-name rules, `lo`/`tl*` rejected, duplicates removed, restart required after changes |
| `TERALAB_IOL_IOURC` | `/etc/teralab/iourc` | Default IOL licence file |
| `TERALAB_VM_USER` | `teralab-vm` | Shared engine/qemu-img user for rollback mode (`TERALAB_PER_LAB_UID=0`) |
| `TERALAB_PER_LAB_UID` | `1` | Run each lab under its own numeric uid/gid |
| `TERALAB_LAB_UID_FIRST` | `200000` | First uid/gid of the per-lab slot pool (must be >= 200000) |
| `TERALAB_LAB_UID_SLOTS` | `64` | Number of per-lab slots; exhaustion fails closed |
| `TERALAB_IMAGE_GID` | `0` | Supplementary gid for image-store reads (`0` = none; `/dev/kvm` group is added automatically) |
| `TERALAB_ALLOW_ROOT_VM` | `0` | Explicitly allow root QEMU (dev only) |
| `TERALAB_QEMU_SANDBOX` | `1` | Add QEMU's seccomp sandbox; only an explicit operator decision disables it |
| `TERALAB_DISABLE_DOCKER_PULL` | `0` | Refuse `docker pull`; the demo profile sets `1` |

## Per-lab UIDs

With `TERALAB_PER_LAB_UID=1` (default) every lab runs under its own numeric
uid/gid. No named accounts or passwd entries are required: the agent allocates
`uid = gid = TERALAB_LAB_UID_FIRST + slot` (default `200000..200063`) and keeps
the mapping in `TERALAB_STATE_DIR/uidmap.json` (root 0600, `flock`, version 1,
atomic rename). The registry is validated at startup; a corrupt file or a full
pool fails closed with `engine_unavailable` and never falls back to the shared
`TERALAB_VM_USER`.

- Every engine child (QEMU, VPCS, Dynamips, IOL) and `qemu-img` is spawned with
  a `syscall.Credential` for the lab. Supplementary groups are
  `TERALAB_IMAGE_GID` (when non-zero) and the `/dev/kvm` inode group (when the
  device exists), deduplicated.
- The lab's own run subtree (`RUN_DIR/<lab>/`), its `tmp/` (0700), files (0640)
  and sockets (0660) are lab-owned. `StateDir`, the image store and other labs
  are never chowned. Engine `HOME`/`TMPDIR` point at the per-lab private tmp.
- Taps are created by root with `user <numeric lab uid>`; Docker container
  processes stay daemon-owned, so the Docker CLI and `docker exec` console
  remain root (documented exception).
- Trusted state records carry `uid`/`gid`; the orphan sweep also verifies
  `/proc/<pid>/status` `Uid:` and never signals a process on a mismatch. Node
  cgroups live at `CGROUP_ROOT/lab-<short>/node-<id>`.
- IOL's hard-coded `/tmp/netio<uid>` and `/tmp/netl1<uid>` directories stay
  outside the run tree, but the per-lab uid makes them private to one lab.
- `TERALAB_PER_LAB_UID=0` restores the stage-1 shared-user path (engines and
  qemu-img as `TERALAB_VM_USER`); per-lab state records are quarantined so no
  stale uid can drive a kill. Leave `uidmap.json` in place for a later retry.

### Slot reclamation on failed starts

Stopping a lab intentionally keeps its runtime state and its slot. A start
that fails after allocation is different: it must not leak a slot.

- `node.start` holds the reconciliation barrier and a per-lab ownership lock
  from allocation through engine creation, registration and cleanup, and
  reserves the node ID before allocating or spawning. A concurrent start with
  the same ID is rejected as already running (even across labs), a sibling
  start in the same lab is serialized, and other labs are not blocked while a
  start waits. Stop, wipe, lab cleanup and lab ensure use the same lock order
  (reconciliation barrier, lab/node lock, brief state lock) and revalidate the
  node after acquiring ownership; a stale wipe cannot remove newly started
  state. Global reconciliation waits for active lifecycle operations before
  pruning, while ensured lab networks keep their bridges and both ends of each
  host-uplink veth pair in the cleanup keep-set until their owning lab is
  cleaned or no longer running.
- A failure in `prepareRunDir` removes only the failing node's own real run
  directory and then releases the identity. A failure after engine launch runs
  the engine-appropriate cleanup first (a preserved Docker container/state file
  is never deleted), then releases the identity only when the node directory,
  every sibling directory and any preserved state record are gone.
- Missing directories are normal; a symlink, non-directory, containment failure,
  permission/IO error, preserved state file, sibling directory or live process
  makes rollback fail closed and keeps the slot. The run tree is examined with
  `Lstat` and resolved-path checks, so cleanup never follows a planted link.
  `processHoldsUID` remains the final guard inside slot release, not a
  replacement for these run-state checks.
- Exhaustion reports used/total capacity and names both remedies: wipe a
  stopped lab you own, or ask an administrator to reconcile deleted labs.
  Stopping alone never frees a slot.

### Lab lifecycle and runtime slots

A stopped lab deliberately keeps both its runtime state and its per-lab uid
slot: stopping never releases a slot. The slot is reclaimed only by wiping the
lab's runtime, by moving a stopped lab to Trash (the API wipes its stopped
runtime before the topology/config move), or by an administrator reconcile.
Restoring from Trash returns saved topology and configuration only; runtime is
not resurrected, so the restored lab starts with fresh runtime. A failed start
must not leak a slot either; the agent's error-aware cleanup is described in
[Slot reclamation on failed starts](#slot-reclamation-on-failed-starts).
Slots leaked by older builds or by labs already trashed before this change are
not migrated automatically: run one administrator reconcile after the upgrade
to reclaim them.

### Residual risks

- Engine run-file writers (logs, IOL licence/netmap/startup configuration and
  Docker daemons/configuration) and the recursive run-tree mode/ownership walk
  use directory-relative descriptors opened with `O_NOFOLLOW`, verify regular
  single-link inodes before truncation, and apply mode/ownership through the
  open inode rather than reopening paths. The IOL `/tmp/netio<uid>` and
  `/tmp/netl1<uid>` directories and socket files use the same pinned-descriptor
  approach, and the configured IOL `iourc` source is read through one opened
  descriptor. Docker injects daemons/configuration through `docker cp -` from
  an in-memory tar stream, so the privileged CLI never receives a lab-writable
  host path. `qemu-img` still receives validated image and run-directory paths
  and runs with the engine credential, not the agent's root identity. The
  remaining exposure is an engine uid racing an entry that an external tool
  resolves inside its own lab-owned path, which cannot redirect a privileged
  host-side ownership, mode, truncation or Docker copy operation.
- A slot whose uid is still used by a live process is deliberately leaked
  rather than reused by another lab. Recovery: stop every engine of that lab,
  confirm no process holds the uid (`Uid:` in `/proc/<pid>/status`), delete that
  key from `StateDir/uidmap.json`, and let the agent re-allocate the slot.

## API

All endpoints require the bearer secret and an allowed peer UID.

- `GET /v1/health`
- `GET /v1/system/status`
- `GET /v1/engines`
- `POST /v1/node.start`
- `POST /v1/node.stop`
- `POST /v1/node.wipe`
- `GET /v1/node.status?id=...`
- `POST /v1/console.open` → WebSocket token/URL
- `POST /v1/lab.ensure` → create lab bridges and host uplink pairs
- `POST /v1/lab.cleanup` → remove lab bridges and uplink veths
- `POST /v1/cleanup.stale` → reconcile orphaned processes, links, cgroups,
  run directories (optional body `{"lab_ids": ["<uuid>", ...]}`)
- `POST /v1/image.inspect` → checksum, format, virtual size, backing file
- `GET /v1/docker/images` → locally pulled container images (reference, id, size, created)

`lab.ensure` accepts `{"lab_id":"...","networks":[{"id":"3","name":"Uplink",
"type":"host","uplink":"br0"}]}`. `type` is `bridge` when absent and `name` is
informational (older callers that send only `id` keep working), `ovs` for an
OVS lab segment, and `host` for a direct L2 uplink. An unknown type, a `host`
network with no `uplink` field at all, an `uplink` on a non-host network and
malformed ids/names are rejected with HTTP 400. An invalid, missing,
not-allowlisted or non-Linux-bridge uplink (including `lo`, `tl*` and an OVS
host bridge) fails with HTTP 422 `invalid_host_uplink`, naming the network id
and uplink. Genuine runtime failures (for example an `ip` command error or
sysfs IO error) remain HTTP 500 `network_failed`.

`GET /v1/system/status` reports `host_uplinks` (the configured allowlist, empty
when the feature is disabled) and, per interface, `bridge` (Linux bridge
detection) and `uplink` (name is in the allowlist). The web tier forwards that
payload to administrators for the uplink picker. It also publishes the
versioned runtime image inventory (`image_inventory_version: 1`) and, per
node, its `state` (`running` or `stopped`) and `images` list of canonical
absolute host paths for the primary image, ISO, kernel, initrd and template
extra-disk image paths (blank `size_gb` disks excluded; empty `[]` for Docker,
VPCS and nodes without host images). A stopped node whose recorded paths are
unavailable reports `[]` instead of stale paths, so it does not block unrelated
image deletion. The version marker is omitted whenever a node state is unknown
or a running node's attached path cannot be resolved, so image deletion fails
closed. The ordinary `/v1/node.status` response intentionally omits host image
paths.

The console gateway listens on loopback and bridges WebSocket binary frames to
the QEMU serial pty (`/ws`), the loopback VNC server (`/vnc`), or an engine's
loopback TCP console (`/tcp`). Tokens are short-lived (60 s), bound to a node
and, when the API supplies one, a user, and capped at 1000 pending entries
(5 per node). Stop and wipe revoke the node's tokens.

The capability travels in the WebSocket subprotocol header:

```
Sec-WebSocket-Protocol: teralab.console.<token>
```

The gateway validates the token, echoes the selected subprotocol, and rejects
any query string on the console endpoint with 401 (including `?token=`).
Query strings end up in proxy access logs and browser history, so they are no
longer accepted.

`Origin` is checked against `TERALAB_CONSOLE_ALLOWED_ORIGINS`. When the variable
is unset only same-origin handshakes (Origin host equals the request `Host`)
are accepted; a missing or unknown Origin is rejected with 403. Behind a
reverse proxy, configure the public origin(s) explicitly, for example
`TERALAB_CONSOLE_ALLOWED_ORIGINS=https://lab.example`. The list replaces the
same-origin default and never accepts `*`.

Node status carries `ready` next to `state`: it is true once the engine console
can be driven (a prompt was seen on the IOL or VPCS pty, or a QEMU guest wrote
to its serial console) and false again when the node stops. The IOL/VPCS probe
recognizes a prompt-shaped line as it arrives, so later syslog or L1 chatter
does not erase an observed prompt, and retries with a bounded 60-second budget
and a 5–30-second backoff while the node remains running and not ready. At most
one probe console session is attached at a time; probing stops once the node is
ready or its lifecycle (stop, wipe, process exit, console close) ends, and the
post-boot IOL replay runs only once. The probe is best-effort and never delays a
start; a guest that never shows a prompt is left `ready: false`.

## Engines

`node.start` takes `engine`: `qemu` (default), `vpcs`, `dynamips`, or `iol`.

- **QEMU:** qcow2/ISO/kernel boot, VNC or serial console. The node spec selects
  `arch`, `machine`, `nic`, `cpu_model`, `accel` and `disk_interface`; the agent
  falls back to `x86_64`/`pc`/`e1000`/`virtio`, and to the detected KVM
  accelerator, only when a field is empty. `disks` optionally adds extra disks
  as `[{slot, image | size_gb}]`: slots `virtiob`–`virtiod`, `image` an absolute
  agent-resolved qcow2 path, or `size_gb` 1–100 for a per-node blank disk.
  Extras attach as virtio-blk after the primary in slot order; absent means no
  extra disks. `nic` accepts `virtio`, `vmxnet3`, `e1000` and `rtl8139`; the
  legacy lab values `virtio-net-pci` and `i82559er` normalise to `virtio` and
  `e1000` so stored labs keep starting. A legacy
  `qemu_options` string is
  parsed before validation: known flags fill empty fields, engine-owned flags
  (console, boot order, memory, image and kernel paths) are dropped, and only a
  small allow-listed set of extras (`-no-acpi`, `-no-hpet`, `-no-shutdown`,
  `-smbios`, `-global`, `-icount`, `-realtime mlock=off`, `-usbdevice tablet`,
  and `-boot` when the engine does not choose an order) reaches QEMU. The
  effective command line is logged once per start.
- **VPCS:** one tap bridged to the lab network; the agent relays raw Ethernet
  frames between the tap and VPCS's loopback UDP sockets, and exposes the VPCS
  CLI on a pty. Works without `/dev/tapX` or root VPCS. MAC offsets (`-m`) are
  reserved per L2 bridge scope so colliding node hashes are deterministically
  remapped; exhaustion fails closed. Startup verifies the spawned process owns
  its loopback UDP port before registration.
- **Dynamips:** direct-mode argv with tap slots and a loopback TCP console.
  Requires the separate `teralab-dynamips` package and a user-supplied IOS
  image; TeraLab never bundles one. Startup verifies the spawned process owns
  the loopback console listener before registration.
- **IOL:** user-supplied x86-64 `.bin` plus `iourc`, run as the lab uid with
  deterministic application and peer ids, `LD_LIBRARY_PATH`, and per-node
  `iourc` / `NETMAP` files. Both ids are reserved as a disjoint pair in the
  actual per-uid `netio<uid>` and `netl1<uid>` socket namespace (including
  shared-uid mode); colliding hashes are deterministically remapped and
  exhaustion fails closed. Every IOL Ethernet interface gets a tap on the lab
  bridge and a Unix-datagram netio relay; `NETMAP` pairs each IOL port with the
  relay, and frames are translated between the 8-byte IOU header and the tap.
  For the layer-2 image the agent inserts `vtp mode transparent` before the
  first `vlan` definition of the startup configuration, because IOS otherwise
  keeps VLANs in `vlan.dat` and ignores them. After boot the agent also replays
  `no shutdown` on interfaces that carry an IPv6 address and no IPv4 address,
  which IOS would otherwise leave administratively down; an interface with an
  explicit `shutdown` is left alone, and a configuration with `enable secret`
  or `enable password` skips the replay (it cannot reach configuration mode
  without credentials) with a warning. Both fixups are idempotent, bounded, and
  logged; they never fail a node start.

## Live capture

The agent brokers one connected interface on one running node at a time. The
API resolves the canonical interface index and calls the small authenticated
Unix-socket RPCs `POST /v1/capture.open`, `/v1/capture.exchange` and
`POST /v1/capture.stop`. A successful open returns a 256-bit, base64url,
single-use capability with a 60-second TTL (or, for desktop delivery, a
PKCE-bound launch code). No process is started until the capability is
redeemed on the loopback stream listener.

- `POST /capture/stream` takes exactly one `X-TeraLab-Capture-Token` header and
  streams unmodified pcapng with `Content-Type: application/x-pcapng`,
  `no-store`, `nosniff` and an id-derived attachment name. No query token is
  accepted. Startup failures return JSON before the 200 header.
- `GET /capture` takes `Sec-WebSocket-Protocol: teralab.capture.<capability>`.
  Binary frames are consecutive pcapng bytes; text frames are versioned JSON
  events (`ready`, `packet`, `status`, `end`, `error`). It requires the same
  `Origin` policy as consoles and rejects query strings and ambiguous
  subprotocols.

Raw streams start only `/usr/bin/dumpcap` (pcapng to stdout, derived tap, one
BPF argv value, autostop limits, process group, parent-death signal and hard
rlimits). Analyzer streams also start `/usr/bin/tshark` as the lab's numeric
uid/gid with no supplementary groups, `no_new_privileges`, an empty fresh user
configuration in a private temp directory, a new empty network namespace and
`-n` (no name resolution). TShark receives pcapng on stdin and emits bounded
EK JSON, which the agent normalizes into text events. No capture file is
written on the server; queues are bounded and a slow consumer terminates the
capture with a `backpressure` end reason.

Limits: 16 active captures globally, 2 per user and 1 per node interface.
Capabilities and launch codes are single-use, never logged, and revoked on
stop, wipe, node exit, reconciliation, disconnect or agent shutdown. The
systemd unit includes `AF_PACKET` in `RestrictAddressFamilies` and retains all
existing hardening. Missing dumpcap/TShark executables make capture
unavailable; other engines are unaffected.

## Networking

- Bridges are named `tl<labtag>b<net>` and taps `tl<labtag>t<nodetag><if>`,
  deterministic and at most 15 characters.
- A `host` network keeps that ordinary lab bridge and adds one deterministic
  veth pair: lab end `tl<labtag>u<6hex>` (13 characters) in the lab bridge and
  host end `tl<labtag>v<6hex>` (13 characters) in the operator-owned host
  bridge. Neither name can collide with lab bridges or taps.
- The host end gets a stable locally administered unicast MAC: the first six
  bytes of `SHA-256("uplink-mac:<labID>:<networkID>")`, with bit `0x02` set and
  the multicast bit cleared. DHCP leases therefore survive agent restarts.
- Only names in `TERALAB_HOST_UPLINKS` are eligible. On every `lab.ensure` the
  uplink must exist, be a Linux bridge, and be neither `lo` nor a `tl*` link;
  an OVS host bridge is rejected in v1. The lab end follows the configured
  backend (Linux master or OVS port); the host end is attached solely by
  `AttachHostUplink` (`ip link set master` plus `up`). No sysfs forwarding or
  multicast-snooping attribute is written on the host bridge, and no existing
  host port, address, route or firewall rule is modified. There is no NAT, no
  DHCP server and no firewall change: guests need their own addressing.
- An existing pair is refreshed (MAC, enslavement, up). If one end is missing
  or either end is attached to the wrong bridge, the TeraLab-owned end is
  deleted (the kernel removes its peer) and recreated. `lab.cleanup` and
  `cleanup.stale` sweep `tl*` links, including uplink veths, but never remove
  the host bridge or its other ports.
- Residual risk: lab guests are L2-adjacent to the host LAN and can send
  arbitrary Ethernet frames. Lab STP/LLDP/LACP frames pass through the uplink,
  and labs sharing a bridge share a broadcast domain. Use a dedicated uplink
  bridge or VLAN and treat lab guests as untrusted on that segment.
- Backend `auto` prefers OVS when `ovs-vsctl` is installed, otherwise the
  Linux bridge.
- The Linux bridge sets the highest accepted `group_fwd_mask` (LLDP and most
  groups) and disables multicast snooping. Every bridge port also gets a
  per-port `group_fwd_mask` of `0x5` (STP + LACP); per-port masks only reject
  MAC pause frames, so LACP EtherChannels form without a patched kernel.
  `TERALAB_BRIDGE_GROUP_FWD_MASK` overrides the value and `0` disables it (use
  static EtherChannel); a kernel without the attribute logs one warning per
  bridge and the lab still starts. OVS is configured with
  `other_config:forward-bpdu=true` and forwards LLDP/LACP.
- OVS taps are attached with `ovs-vsctl add-port`; the Linux backend uses the
  bridge master.
- `cleanup.stale` reconciles after a crash from the root-owned `STATE_DIR`,
  never from the engine-writable run directory. Records must match their path,
  carry a known engine, a positive PID, an allowlisted executable and a kernel
  start time; taps must be `tl*` links of the same lab and the cgroup must be
  the node's child of `TERALAB_CGROUP_ROOT`. Reconcile kills only a verified
  PID (its process group only when it is TeraLab-owned), removes its
  taps/bridges and cgroups, and deletes stale `tl*` links. A legacy
  `run/**/node.json` is discarded unread; labs running across the upgrade must
  be stopped and restarted. The agent runs the same reconciliation at startup.
- The optional `lab_ids` body is the keep-set of labs that still exist: every
  directory directly under `TERALAB_RUN_DIR` that is not in the keep-set and
  holds no live node is removed, which reclaims run directories left behind by
  deleted labs. A missing body means the keep-set is unknown, so lab
  directories are left alone; an explicit empty list prunes every lab
  directory that has no live node. The startup pass never prunes lab
  directories because the agent does not know the labs yet.

`node.start` accepts a qcow2 `image`, an `iso`, or direct kernel boot via
`kernel` / `initrd` / `append`. `console` is `telnet` (default) or `vnc`.
Host memory and CPU are enforced through a per-node cgroup under
`TERALAB_CGROUP_ROOT`.

For VNC nodes the agent:

- reserves a free display in the QEMU range and binds only to
  `127.0.0.1:5900+display`;
- enables the QEMU VNC password and sets a random per-node password through
  the private monitor socket;
- returns the port and password only from the authenticated, token-gated
  `console.open` call.

VNC access is therefore loopback-only and gated behind the agent token; the
web tier exposes `/ws/vnc` as a same-origin WebSocket proxy.

## Host-uplink integration test (opt-in)

Unit tests use a fake command runner and a temporary sysfs tree and never touch
host networking. One guarded integration test can exercise real `ip` commands
in a disposable VM with `CAP_NET_ADMIN`:

```sh
TERALAB_TEST_HOST_UPLINK_BRIDGE=hostbr0 go test ./internal/network \
    -run TestHostUplinkIntegration -v
```

It skips unless the variable is set, refuses `lo`, `tl*`, the default-route
(management) interface and a bridge name that already exists, creates only its
own temporary bridge and dummy port, verifies both veth ends and the stable
MAC, and removes only its `tl*` veths. Never run it against the production
management NIC or a bridge carrying real traffic.

## Safety

- Image paths must resolve under `TERALAB_IMAGES_DIR` or one of
  `TERALAB_IMAGE_EXTRA_ROOTS`. Extra roots only widen acceptance to the
  directories an administrator configured; nothing is scanned or served from
  them automatically. Paths are canonicalized with `EvalSymlinks` (all symlinks
  resolved), and the resolved target must land under the primary store or an
  allowed extra root. A symlink inside the store that aims anywhere else is
  rejected; uploads continue to target the primary store only.
- QEMU, qemu-img, IOL and Dynamips run as the per-lab uid (or `teralab-vm` in
  rollback mode), not root. qemu-img receives a minimal environment and a
  timeout; an image not readable by the inspecting credential (for example a
  `0600` upload) is staged in a private `0700` directory as a `0600` temporary
  copy owned by the inspecting identity, capped at 4 GiB and removed on every
  exit; the live image store is never made writable. Image and overlay files
  must stay readable by the engine identity (the installer grants that read
  access, or `TERALAB_IMAGE_GID` supplies a shared group).
- QEMU runs with `-sandbox on,obsolete=deny,elevateprivileges=deny,spawn=deny,resourcecontrol=deny`.
  VNC console startup verifies the spawned QEMU process owns the loopback VNC
  listener before registration.
  If an operator disables it, the agent logs the compensating controls: the VM
  credential, the minimal environment and the engine allowlist.
- Dynamips uses `-T` and `--console-binding-addr 127.0.0.1`; its console is
  loopback-only.
- Console/UDP readiness probes verify the expected engine PID owns the socket
  inode via `/proc/<pid>/fd`. Under the systemd capability bounding set (which
  intentionally omits `CAP_SYS_PTRACE`), the agent retries that exact-child
  check by temporarily assuming the child's filesystem uid/gid with its
  existing `CAP_SETUID`/`CAP_SETGID` on a locked thread; if fd visibility or
  uniform engine credentials cannot be verified it fails closed rather than
  accepting a same-UID sibling listener.
- Docker nodes may join only lab-owned `tl*` bridges; the container template
  `config_path` is allowlisted to `/etc/frr/frr.conf` and `/etc/frr/daemons`.
  Existing containers are reused only when inspected normalized capabilities
  (including `CAP_` prefix/case/order), dropped capabilities, memory and CPU
  limits match the spec; missing `HostConfig` or any mismatch refuses reuse with
  a wipe-to-recreate recovery path and preserves stopped container/run state.
  `SYS_ADMIN` remains opt-in for the admin-authored FRR templates (owner-signed
  residual). Read-only catalogue access alone is **not** the trust boundary:
  the API must derive image selection from the administrator-authored template
  and the override permission from the authenticated global role. The agent
  re-checks both through internal spec metadata (`template_image` and
  `allow_image_override`): no lab, XML or client node field maps to them, a
  Docker spec without template metadata is rejected, and an image that differs
  from the template image is rejected unless an administrator explicitly
  authorized the override. Capabilities are never silently stripped; when the
  override is authorized, the template's declared capability block still
  applies.
- Tap names are generated from the node ID and are always `tl`-prefixed.
- SEC-09/SEC-10 stay intact: node specs only accept lab-owned `tl<labtag>`
  bridges (a host bridge cannot be attached to a node), `DeleteLink` refuses
  host links, Docker containers keep `--network=none` with agent-owned veths,
  and QEMU taps remain agent-owned. The only host-boundary exception is the
  `host` network veth pair above, whose `tl*` ends are always deletable.
- QEMU is launched with an argv array; there is no shell.
