<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Upgrading TeraLab

## v1.6.0 release-candidate line: security and runtime reclamation

This section applies to the whole v1.6.0 release-candidate line. Two forward-only
database migrations were new in v1.6.0-rc1 since v1.5.8 (see *Database migrations
in the v1.6.0 release-candidate line* below); v1.6.0-rc3 adds no new migration.
The `.unl` format is unchanged and existing labs remain readable and exportable.
v1.6.0-rc3 is still a release candidate; the v1.6.0 final release will follow
on the release-candidate line.
Review the behaviour changes before upgrading a shared or demo installation.

- **Docker image policy (P0).** A node's `type` must match its selected
  template's `kind` (422 when it does not) and the Docker image reference is
  validated at authoring (422 when malformed). Only global administrators may
  author a custom image; every other caller must use an empty reference or an
  exact string match of the selected template's `options.docker.image` (403
  otherwise, with no tag/registry normalisation). Lab-local editor or admin
  permission does **not** grant image override. This is enforced on create,
  save, `.unl`/YAML import, YAML apply, duplicate, snapshot restore and again
  at full-lab/single-node start. Templates may have changed since a lab was
  saved, so start re-resolves them.
- **Legacy labs are not rewritten.** A lab authored before this policy with a
  custom image or mismatched kind stays readable and exportable. Non-admin
  authoring or start fails with an actionable message: select the template
  default or ask an administrator to perform the operation. A kind mismatch
  refuses start for every role, administrators included. The agent also
  receives `template_image` and `allow_image_override` from the resolved
  template and authenticated global role as defence in depth.
- **Trash and runtime slots.** Deleting a stopped lab now stops and wipes every
  engine node before the file is moved to Trash, snapshots deleted or metadata
  written. A non-404 agent error aborts with an honest partial-cleanup report;
  topology/config stay live. Running labs are still refused (409) and are never
  killed. Restoring brings back topology/config with fresh runtime; snapshots
  are not restored. `delete_labs=true` on user deletion inherits these rules.
- **One-time administrator reconcile.** Runtime slots leaked by older builds or
  by labs trashed before this release are not automatically migrated. After
  upgrading, run `POST /api/v2/maintenance/reconcile` once as administrator to
  reclaim them. `DELETE /api/v2/labs/{id}` does not call global reconcile.
- **Metadata and token contracts.** `GET /api/v2/health` no longer returns the
  exact PHP version; `GET /api/v2/system/status` is administrator-only (403 for
  editor/user/guest). `/api/v2/engines` drops `binary` for every role, and
  non-admin image list/show responses omit `path` and `backing_file`.
  `scopes: []` on token creation is now rejected (422, no token row); omitting
  `scopes` still defaults to `read,write`.
- **Web, CSRF and transport.** Exact `/` and `/index.html` issue 302 redirects
  to `/ui/`; `/themes/default/` and `/ui/` are unchanged. A declared cross-site
  `GET /api/v2/auth/me` returns the user without rotating or returning a CSRF
  token; same-origin/reload behaviour is unchanged. `X-Forwarded-Proto` for
  cookie `Secure` detection is honoured only from a configured trusted proxy.
  Plain HTTP still cannot provide Secure cookies or HSTS; terminate TLS at the
  edge and set HSTS there. IOL ELF uploads remain an administrator trust
  boundary executed under an unprivileged per-lab UID.
- **FRR and ASAv documentation.** The stock FRR image can print a missing
  `vtysh.conf` and `processing failure 11` line even when the submitted config
  applied; only those exact lines are benign. QEMU keeps `-no-reboot`, so an
  ASAv clone/licence reboot leaves the node stopped rather than rebooting it.
  See `INSTALL.md` for details.

### Database migrations in the v1.6.0 release-candidate line

Two migrations are new since v1.5.8 (introduced in v1.6.0-rc1; v1.6.0-rc2 and
v1.6.0-rc3 add none) and run forward-only on the first API
request after the upgrade; there is no manual migration step:

- `009_guest_users.sql` adds `users.guest` (`INTEGER NOT NULL DEFAULT 0`) and
  the `users_guest` index used to find demo guests and sweep expired ones.
- `010_user_role_default.php` changes the default role for new accounts from
  `admin` to `user`; fresh installs get the same default from the updated
  `001_initial.sql`. Existing users keep their stored role. SQLite cannot
  alter a column default in place, so 010 rebuilds the `users` table. Before
  rebuilding it writes a `VACUUM INTO` backup to
  `<data_dir>/backups/users-role-default-<UTC>-<rand>.sdb` (mode `0600`);
  keep that backup until the upgrade is confirmed. The migration runs outside
  the framework's wrapping transaction so foreign keys can be suspended,
  verifies `PRAGMA foreign_key_check` before recording the version, and is a
  no-op when the default is already `user` with no violations.

Stop the services and take the operator backup below before upgrading. Do not
run older code against the migrated database: for a rollback, restore
`/etc/teralab` and `/var/lib/teralab` from the backup instead.

## v1.6.0 release-candidate line: network objects and network icons

No `.unl` format migration is needed and the two database migrations described
above run automatically at API startup. Existing labs render their declared
networks and start after the updated icon assets are installed; the shipped LAN
and cloud icons now live in `html/images/icons/` (`lan.png`, `lan-segment.png`,
`cloud.png`), so a source install or package upgrade provides them. Declared
networks are retained with zero, one or many attachments. Imported `pnet*`,
`nat0`, `internal` and `cloud` types are preserved and run as isolated bridges,
and `visibility` remains metadata only. Existing `bridge`/`ovs` networks with
exactly two attached interfaces on different devices now render as direct
device-to-device links; attach a third interface to show the network node
again. Saved network metadata and the `.unl` format are unchanged.

## v1.6.0 release-candidate line: service identities and file modes

This release changes who runs the API and how the runtime state is owned. Plan
a maintenance window: **stop the agent and the web tier before upgrading**.
There is no live migration path in this document; the installer or the package
applies the new ownership while the services are stopped.

What changes:

- The API no longer runs as `www-data`. A dedicated system group `teralab` and
  system user `teralab-api` are created, and the new PHP-FPM pool
  `/etc/php/8.4/fpm/pool.d/teralab.conf` runs as `teralab-api:teralab`. Apache
  keeps its `www-data` workers but routes only the TeraLab vhost's PHP to
  `/run/php/php8.4-fpm-teralab.sock`. The package now depends on `acl`; a
  source install needs `setfacl`. A generated `php8.4-fpm.service` drop-in runs
  `/usr/local/libexec/teralab/fpm-socket-acl`, which grants `www-data` a named
  ACL on that socket without changing its `teralab-api:teralab` ownership or
  adding `www-data` to the group. The same drop-in sets `UMask=0077`; php-fpm
  has no per-pool umask, so this applies to every pool on that service.
- The agent secret becomes `root:teralab 0640`, `/etc/teralab` becomes
  `root:teralab 0750`, and the agent socket group becomes `teralab`.
  `www-data` is removed from that group if an older install added it, and it
  cannot read the secret or reach the agent socket.
- First-run setup is operator-gated. The installer and the package `postinst`
  generate `/etc/teralab/setup.token` once (`root:teralab 0640`, 32 random
  bytes; never overwritten) and print it once together with the
  `X-TeraLab-Setup-Token` header. The token may also be sent as the JSON field
  `setup_token`; the header wins. The group read bit lets the `teralab-api`
  PHP-FPM pool identity verify the token; `www-data` is not in `teralab`.
  Setup attempts are limited to 10 per 15 minutes per address and 50 per 15
  minutes globally. An existing install that upgrades gets a token on that
  run; if an administrator account already exists, setup remains disabled and
  the token is not needed.
- The data matrix becomes: `/var/lib/teralab` `teralab-api:teralab 0750`;
  the database and its WAL/SHM `0600`; `labs`/`logs` `0750`;
  `backups`/`restore` `0700`; `images` directories `0755` with files in the new
  `teralab-images` group (`0640`, `.bin` `0750`); `images/tmp` `2770`;
  `run` `root:root 0711`; `state` `root:root 0700`.
- The installed tree is forced to `root:root` with `chmod -R go-w`.
- The root-executed firewall helper moves to
  `/usr/local/libexec/teralab/teralab-firewall` (`root:root 0755`); the
  `/opt/teralab/packaging/...` copy is source only.
- A generated drop-in,
  `/etc/systemd/system/teralab-agent.service.d/10-teralab-identity.conf`,
  supplies the real `teralab-api` UID, `teralab-images` GID and `teralab`
  socket group to the agent.
- The packaged Apache configuration now sends browser-facing security headers
  (`X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`,
  `Referrer-Policy: no-referrer`, a `Permissions-Policy` that denies camera,
  microphone, geolocation, USB and payment, and a Content-Security-Policy) for
  `/ui/`, `/themes`, `/images` and `/about.php`, and sets `ServerTokens Prod`,
  `ServerSignature Off` and `TraceEnable Off` for the Apache instance.
  `mod_headers` is now enabled by `apply-state.sh`. API responses keep their
  own, stricter headers. See
  [INSTALL.md § Response headers and CSP](INSTALL.md#response-headers-and-csp).
  HSTS is not sent by Apache (it is set at the TLS edge); this release adds no
  on-disk format change.
- Console capabilities no longer travel in a URL. The API returns the console
  path plus a 60-second token and the UI sends it as the WebSocket subprotocol
  `teralab.console.<token>`; the gateway rejects a query token, a missing
  `Origin`, and an origin outside the allowlist. Same-origin is the default,
  `TERALAB_CONSOLE_ALLOWED_ORIGINS` (comma-separated `scheme://host[:port]`)
  overrides it, and the packaged Apache configuration now sets
  `ProxyPreserveHost On` so the browser's `Host` reaches the agent. See
  [INSTALL.md § Console tokens and WebSocket origin](INSTALL.md#console-tokens-and-websocket-origin).

The full matrix is in
[INSTALL.md § Service identities and file permissions](INSTALL.md#service-identities-and-file-permissions).

`apply-state.sh` adds `teralab-api` to `teralab-images` as a supplementary
group so the API can read and rewrite group-owned image files. Running FPM
workers do not gain a new supplementary group until they are replaced: reload
or restart `php8.4-fpm` after the membership is applied. The package `postinst`
restarts it and a source `install.sh` reloads it; if you add the membership by
hand, run `sudo systemctl reload php8.4-fpm`.

The permission checker is not shipped in the `.deb` (the package contains no
`scripts/` tree). Run `scripts/check-install-perms.sh` from a matching source
checkout.

### Upgrade a .deb install

```sh
# 1. Stop the services that write runtime state.
sudo systemctl stop teralab-agent apache2 php8.4-fpm

# 2. Back up configuration and data.
sudo tar czf /var/backups/teralab-$(date +%F).tgz /etc/teralab /var/lib/teralab

# 3. Install the new artifact. postinst applies the identity matrix and
#    restarts the agent; it never deletes /var/lib/teralab.
sudo apt-get install ./teralab_<new-version>_amd64.deb

# 4. Verify.
sudo scripts/check-install-perms.sh   # from a matching source checkout
systemctl status teralab-agent php8.4-fpm
curl -fsS http://127.0.0.1/api/v2/health
curl -sI http://127.0.0.1/ui/ | grep -i content-security-policy
```

The last line must print the CSP; if it is empty, Apache reloaded an old copy of
`/etc/apache2/conf-available/teralab.conf` (see *Conffile prompts*) or
`mod_headers` is not enabled. Then open `/ui/` and confirm the browser console
has no CSP violations, log in, and open a console.

If `apt-get` reports that `php8.4-fpm` could not reload, inspect the pool with
`php-fpm8.4 -t` and `journalctl -u php8.4-fpm`; do not leave Apache enabled
against a missing socket.

### Upgrade a source install

```sh
git fetch --tags
git checkout <the release tag or branch>
sudo systemctl stop teralab-agent apache2 php8.4-fpm
sudo tar czf /var/backups/teralab-$(date +%F).tgz /etc/teralab /var/lib/teralab
sudo packaging/teralab/install.sh
sudo scripts/check-install-perms.sh   # from this source checkout
```

The source installer re-copies the tree, forces it to `root:root`, rewrites the
pool and the generated agent drop-in, re-applies the data matrix, and then
starts the services. Existing labs, images, the database, the agent secret and
the setup token are preserved; if the token is missing, the installer creates
it once and prints it (setup is already disabled when an administrator
exists).

### Rollback

The mode/ownership changes are in place on disk. To roll back, stop the
services, restore the `/etc/teralab` and `/var/lib/teralab` backup, check out
the previous release and re-run its installer. An older tree expects
`www-data`-owned state; re-run its installer (or `chown -R www-data:www-data`
on the data root) after restoring. Forward-only database migrations still make
the backup the reliable rollback path.

## v1.5.8

v1.5.8 is a patch release that changes the user interface only. It keeps `.unl`
labs, the v1 and v2 API surface, and the `/var/lib/teralab` layout unchanged.
There is no database migration, no lab-format change and no server-side change
beyond the version string. The installer is idempotent and is the supported
upgrade path; the steps below are the same as for v1.5.7.

Changes you will notice in the editor and the Images page:

- A node added from a template with mapped images now gets an image prefilled:
  the only mapping, or the first by display name when several are mapped.
  Text and picture nodes still get no image, and templates without a mapping
  still start empty.
- The Inspector image selector offers only the node template's mapped images
  when the template has at least one. A current value that is no longer mapped
  stays visible as `⚠ <reference> (not mapped to this template)`. The ISO
  selector is unchanged.
- Images → **Rename** is one dialog for both the display name and the reference,
  with inline validation and the duplicate-reference 409 shown as a toast. The
  two prompt-based flows are gone. Existing node image values are not rewritten
  by the upgrade.

## Upgrading a .deb install

### Migrating a source install to the package

A host previously installed with `packaging/teralab/install.sh` has an
unowned `/opt/teralab` and unowned Apache/unit files, so dpkg treats those
files as locally created. For that one migration:

- stop the agent and the web tier, back up as above;
- install with `sudo apt-get install -o Dpkg::Options::=--force-confnew ./teralab_<version>_amd64.deb`
  (or merge the packaged conffiles by hand) so the FPM handler, CSP headers
  and new unit environments are applied;
- run the installer's state step once (`sudo /opt/teralab/packaging/teralab/apply-state.sh --package`)
  and `sudo scripts/check-install-perms.sh` from a matching checkout.

`apply-state.sh` re-owns the installed tree root:root, removes group/world
write bits and deletes files under `/opt/teralab` that dpkg does not own, so
the package becomes the single owner of the tree (dev vendor, caches, old UI
bundles and a leftover source tree are removed). Later package
upgrades are ordinary conffile-prompt upgrades.

If TeraLab was installed from the Debian package, upgrade with the new
artifact:

```sh
sudo apt-get install ./teralab_<new-version>_amd64.deb
# or, after installing any new dependencies:
sudo dpkg -i teralab_<new-version>_amd64.deb
```

The package upgrades in place:

- `/etc/teralab/agent.secret`, `/etc/teralab/config.php` and
  `/var/lib/teralab` (database, labs, images, run directories and logs) are
  not replaced or deleted.
- If `/etc/teralab/setup.token` does not exist, `postinst` creates it
  (`root:teralab 0640`) and prints it once with the setup URL and the
  `X-TeraLab-Setup-Token` header. It is never overwritten. Send the token in
  that header or in the JSON field `setup_token` (the header wins); setup is
  limited to 10 attempts per 15 minutes per address and 50 per 15 minutes
  globally. `/api/v2/setup` stays disabled once an administrator exists, so a
  configured install does not need the token; read it later with
  `sudo cat /etc/teralab/setup.token` if setup is still pending.
- The agent is restarted so it runs the new binary; the agent is version-locked
  to the API, so the restart is required. On startup the agent reconciles its
  state: **running labs are stopped** (non-docker engines are killed and their
  run directories removed), open consoles end, and node control resumes when
  the agent is back. Stop your labs before upgrading.
- The lab bridge firewall unit is started only when it is inactive; it is not
  restarted. PHP-FPM is restarted and Apache reloaded only when they are
  active.
- Database migrations are forward-only and run on the first API request after
  the upgrade. No manual step is needed and `/api/v2/setup` does not run
  again.

### Conffile prompts

The Apache configuration, the three PHP upload-limit drop-ins, the
`/etc/php/8.4/fpm/pool.d/teralab.conf` pool, both systemd units, the logrotate
configuration and `/usr/share/doc/teralab/copyright` are dpkg conffiles. dpkg
asks only when you edited one of them:

- **Keep the local version** if the edit is intentional (custom Apache
  aliases, unit hardening). Re-check it afterwards against the packaged
  template under `/opt/teralab/packaging/teralab/`; the upgrade does not apply
  the package version over your file.
- **Take the package version** if you did not edit the file, so fixes are
  delivered.

The Apache configuration and both unit files must keep pointing at the install
root (`/opt/teralab`) and, for the firewall unit, at
`/usr/local/libexec/teralab/teralab-firewall`. Do not accept a packaged
conffile that changes those paths unless you deliberately moved the install
tree or the helper. The TeraLab Apache configuration must also keep its
directory-scoped `SetHandler` for
`/run/php/php8.4-fpm-teralab.sock`; without it the API would use the shared
pool. The generated identity drop-in is not a conffile and is rewritten by
`apply-state.sh` on every run.

This release's `teralab.conf` also adds the response headers and CSP described
in [INSTALL.md § Response headers and CSP](INSTALL.md#response-headers-and-csp),
the `ServerTokens`/`ServerSignature`/`TraceEnable` lines, and
`ProxyPreserveHost On` before the `/ws/` proxies. If you keep a locally edited
version, merge the `Header always set` block, `<LocationMatch>` section and
`ProxyPreserveHost On` by hand; otherwise the UI keeps serving without the
headers and the consoles fail the origin check. `apply-state.sh` enables
`mod_headers` on both install paths, so no manual `a2enmod` is needed.

For source installs, continue with the steps below.

## Before upgrading

1. Stop the agent: `sudo systemctl stop teralab-agent`.
2. Back up:
   ```sh
   sudo tar czf /var/backups/teralab-$(date +%F).tgz \
       /etc/teralab /var/lib/teralab
   ```
3. Note the installed version: `cat /opt/teralab/TERALAB_VERSION`.

## Upgrade

```sh
git fetch --tags
git checkout v1.6.0-rc3
sudo packaging/teralab/install.sh
```

What is preserved:

- `/etc/teralab/agent.secret`, `/etc/teralab/setup.token` and any
  `config.php`;
- `/var/lib/teralab/database.sdb` and its WAL files;
- labs under `/var/lib/teralab/labs` and images under `images`;
- run directories are recreated and reconciled by the agent.

Database migrations are forward-only and run at API startup. The images table
is added by migration `002_images.sql`; `008_external_images.sql` adds the
`external` column used by linked images. Existing tables and rows are
otherwise untouched.

### Lab format migration

v1.5.1 adds portable image references (migration `007_image_references.php`),
which backfills a reference for every stored image. Labs keep importing in
their old format, but the **first save** of a lab — including the editor's
autosave — rewrites it in the new EVE-NG-compatible format (`format="2"`).
Older TeraLab releases cannot read that format, so keep the backup above
until you are sure you will not roll back. See `docs/LAB-FORMAT.md`.

### Lab bridge firewall

The installer now also enables `teralab-firewall.service`, which allows
forwarded IP traffic between TeraLab lab bridges (IPv4, plus IPv6 when
`ip6tables` is available). On a Docker host, `br_netfilter` plus a `FORWARD`
policy of `DROP` otherwise drops IP traffic between lab nodes while
ARP and CDP still pass, so labs look connected but cannot ping. Hosts installed
with `--no-systemd`, or hosts whose firewall manager reloads the `FORWARD`
chain, can apply the same rule manually:

```sh
sudo /usr/local/libexec/teralab/teralab-firewall
```

Until the rule is present, IP traffic between lab nodes is dropped (IPv4
always; IPv6 where the host's `FORWARD` policy is `DROP`). See
`docs/INSTALL.md` for details.

## IOL embedded configuration in v1.5.6

- **L2 VLANs are applied on boot.** IOS stores VLANs in the VLAN database
  (`vlan.dat`) and, in the default VTP server mode, ignores `vlan` lines in a
  startup configuration. For the L2 image the agent inserts
  `vtp mode transparent` before the VLAN definitions, so they become part of
  the startup config and are created.
- **IPv6-only interfaces are brought up.** IOS does not restore `no shutdown`
  for an interface with an IPv6 address and no IPv4 address. The agent replays
  `no shutdown` on those interfaces after boot, over the console. An explicit
  `shutdown` is never overridden, and a configuration with an `enable` password
  skips the replay with a log line; a timeout is a warning, not a start
  failure.
- **Editing a saved config still needs a wipe.** IOL applies the embedded
  configuration on first boot; NVRAM wins afterwards.

## QEMU parameters in v1.5.6

QEMU parameters now come from the node override, then the template `options`,
then the agent's fallback. Templates may set `qemu_nic`, `qemu_machine`,
`qemu_arch`, `qemu_cpu`, `qemu_accel` and `qemu_disk_interface`; a node can
override each one. The legacy `qemu_options` string is still parsed, with known
flags filling only empty structured fields and the remaining arguments
validated against an allow-list.

- The Catalyst 8000V template uses `vmxnet3`; `e1000` is not a supported C8000V
  vNIC. `virtio` maps to `virtio-net-pci`, and PAN-OS keeps `e1000`.
- With nothing configured, `e1000` remains the fallback, so existing guests keep
  their model.
- Parameters live on the template and the node spec, not in the `.unl` file.
  No lab re-save is needed for this change.

## EtherChannel and LACP on the Linux bridge

The Linux bridge now forwards LACP per port: the agent writes
`/sys/class/net/<bridge>/brif/<tap>/group_fwd_mask` with `0x5` (STP + LACP) by
default. The bridge-level mask cannot allow LACP. This requires Linux ≥ 4.15.

Set `TERALAB_BRIDGE_GROUP_FWD_MASK` to another 16-bit value, or to `0` to
disable the per-port write and use static `channel-group … mode on` instead
(OVS remains supported). A malformed value is rejected when the agent loads its
configuration; a kernel without the attribute logs a warning and the lab still
starts.

## Topology pruning in v1.5.6

A network is a cable/segment and must have at least two attached interfaces.
Deleting a node now detaches the peer, removes the network and clears dangling
`network_id` values; the editor shows this immediately, and `create`, `save`
and `import` enforce the same rule as the authority. A segment shared by three
or more nodes keeps its remaining members. The `.unl` format is unchanged
(detaching is written as `network_id="0"`).

Existing labs are cleaned on their next save or import — there is no bulk sweep
to run. `GET /api/v2/labs/{id}/nodes` also gains the additive `ready` field,
true once the console can be driven.

A v1.5.6 defect in run-directory reclaim is fixed in v1.5.7: a lab whose nodes
had all stopped still pinned its run directory, so reconcile did not reclaim it
after the lab was deleted — see the v1.5.7 release notes.

## Editor and console changes in v1.5.5

The editor loses the Align, Validate and Save buttons. Saving is automatic:
autosave runs 1 s after the last change, Ctrl+S still saves, the save-state
indicator and the conflict dialog still work, and start/stop/wipe still save
first. The removed validation checked node names, images and port counts on
demand; import warnings and node-start errors still report problems, and
passive validation on save is a follow-up.

Other changes you will notice:

- **+ Add link** is in the top bar next to **+ Add node** and is always
  enabled; the link dialog validates the selection.
- The template picker adds 1–20 copies of a template in one action; one undo
  step removes the whole batch.
- The console dock can be dragged by its top edge, keeps its height per browser
  and user, and resets with a double-click (Up/Down also adjust it). Nothing is
  stored server-side.
- The telnet console sends no resize frames any more. A custom client that
  sends `{"type":"resize","cols":…,"rows":…}` is still honoured: the agent
  applies the frame to the node's PTY instead of printing it into the device
  console, and every other frame passes through byte-for-byte. The VNC and TCP
  consoles are unchanged.
- The System page is operational only: no version badge and no raw host JSON;
  grey means absent/idle, red means a real error, and a CPU usage card shows a
  measured percentage. The version stays on **About** and in the header badge;
  the System page no longer duplicates it. About now lists components as
  name + licence with no status colours; the AGPL notices there are unchanged.

No account, permission or lab setting is affected by any of these changes.

## Adopting existing `/opt/unetlab/addons` images

On a host migrating from UNetLab, EVE-NG or PNetLab, the images usually
already exist under `/opt/unetlab/addons` and can be tens or hundreds of GiB.
TeraLab can adopt them **in place**: no file is copied or re-uploaded.

### What linked adoption does

For every selected image, TeraLab creates a symlink inside the official store,
`/var/lib/teralab/images/<kind>/<id>/<basename>`, pointing at the existing
addon file. The database row points at that store path and is marked
`external = 1`. The legacy tree is never modified. Linked images consume no
store space, so they are excluded from the store quota sum.

The agent accepts the resolved link target only because
`/opt/unetlab/addons` is on the approved extra-root list (see
`TERALAB_IMAGE_EXTRA_ROOTS` below). A link aiming outside the store and the
approved roots is still rejected.

### UI: Images → Adopt images…

An administrator opens **Images → Adopt images…**, reviews the dry-run table
(file, kind, size, proposed reference and template), adjusts template choices
if needed, and confirms. The dry run reports each file as new, existing,
duplicate, unreadable or skipped; import results are shown per file and the
list refreshes with a "linked" badge. The endpoint is admin-only.

### CLI: `import-legacy.php --legacy-addons`

```sh
sudo php /opt/teralab/packaging/teralab/import-legacy.php \
    --legacy-addons=/opt/unetlab/addons
```

The option defaults to `/opt/unetlab/addons`. When `--legacy-addons` is given,
`--legacy-db` is optional. The CLI runs as root, so files that the API
identity (`teralab-api`) cannot read still import; it prints a per-file
summary and has no runtime limit.

### Permissions

The API and UI path runs as `teralab-api`, which must be able to read the
addons tree. The dry run flags unreadable files and does not import them. If
the tree is not world-readable, either grant read access to `teralab-api` or
use the CLI path above, which runs as root.

### Licence files are never registered

`iourc` and any file whose name looks like a licence (`licence`/`license`) are
always skipped. Only image files are recorded; no vendor licence material is
copied into the store or the database.

### Removing a linked image

Deleting a linked image (the "Unlink" action, or
`DELETE /api/v2/images/{id}`) removes the database row and the store-side
symlink. The legacy file under `/opt/unetlab/addons` is never deleted.

### `TERALAB_IMAGE_EXTRA_ROOTS`

The agent reads the colon-separated `TERALAB_IMAGE_EXTRA_ROOTS` environment
variable (systemd default: `/opt/unetlab/addons`). Each entry must be an
absolute path; relative paths are rejected at startup. Extra roots only widen
which resolved targets are accepted — they are never scanned automatically,
and a root that does not exist is inert. If the addons tree lives somewhere
other than `/opt/unetlab/addons`, add its path to this variable and restart
the agent.

### Warning: `/opt/unetlab` may be TeraLab's own symlink

Check the path before creating or relying on a tree there:

```sh
readlink -f /opt/unetlab
```

On a TeraLab host, `/opt/unetlab` is normally a symlink to `/opt/teralab`
(created by the installer and `scripts/setup-runtime-paths.sh`). In that case
`/opt/unetlab/addons` lives **inside the install tree**, and the installer's
`rsync --delete` will replace it on the next upgrade. The intended migration
case is a host with a real `/opt/unetlab` directory, where the addons tree is
outside the install tree. If the addons tree is elsewhere and that is not the
configured default, add its path to `TERALAB_IMAGE_EXTRA_ROOTS`.

### Dangling links

If the addons tree is moved or removed, affected nodes fail to start with a
clear "file does not exist" error rather than booting the wrong disk. Unlink
the affected image and adopt it again from the new location. Note that
re-adoption of a dangling row currently reports `duplicate` until the stale row
is unlinked, so unlink first.

## Recovering a lab affected by v1.5.1

v1.5.1 could destroy a running lab's connectivity when a single node start
failed (including the harmless "node is already running"): the API cleared the
lab's networking while the engines kept running, so interfaces stayed `up/up`
and answered L1 keepalives while ARP, CDP and ping stopped working. v1.5.2
stops that from happening, but it does not rebuild links that were already
deleted.

To recover a lab opened under v1.5.1:

1. Stop the lab (Stop, or stop each node).
2. Start the lab again.

The start rebuilds the bridge and taps. No data is lost: engine nvram, including
configured IP addresses, lives in the run directory and survives the restart, so
node configuration does not need to be re-entered. No database migration and no
lab-format change is involved; there is nothing else to run.

## Importing a v1.1 database and labs

v1.1 stored users in `/opt/unetlab/data/database.sdb` with unsalted SHA-256
passwords. Import them once:

```sh
php /opt/teralab/packaging/teralab/import-legacy.php \
    --legacy-db /opt/unetlab/data/database.sdb \
    --legacy-labs /opt/unetlab/labs \
    --data-dir /var/lib/teralab --root /opt/teralab
```

Every imported user keeps a one-time legacy hash. On the first successful
login the password is rehashed with Argon2id and the legacy hash is cleared.
Existing users are skipped, and lab files are copied without overwriting
newer labs.

## Verify

```sh
systemctl status teralab-agent
curl -fsS http://127.0.0.1/api/v2/health
curl -fsS http://127.0.0.1/api/v2/version
```

Open an existing lab and start one node. If a legacy lab references a missing
image name, the API reports the missing file; upload the image or adopt it from
an addons tree (see above) and retry.

## Rollback

1. Stop the agent.
2. Restore the backup over `/etc/teralab` and `/var/lib/teralab`.
3. Check out the previous tag and re-run the installer.
4. Start the agent.

Forward-only migrations mean a database written by v1.2 may contain newer
tables; restoring the backup is required for a clean rollback.

## v1 compatibility

`html/api.php` loads the Slim 4 application and serves `/api/v2/*` plus the v1
routes used by legacy clients: auth, status, folders, labs, and node
start/stop/wipe. The v1 paths are deprecated and mapped onto v2 services; they
do not bypass authentication.
