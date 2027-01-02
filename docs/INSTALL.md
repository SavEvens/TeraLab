<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Installing TeraLab v1.7-dev

TeraLab targets Debian 13 with PHP 8.4 and QEMU 10. QEMU, Dynamips, IOL, and
the kernel remain separate components with their own licences.

## Requirements

- Debian 13 (amd64)
- PHP 8.4+ with `pdo_sqlite`, `mbstring`, `dom`, `json`
- `qemu-system-x86_64`, `qemu-img`
- `composer` (only when `api/vendor` is absent)
- Go 1.27+ (only when no prebuilt agent is supplied)
- Node 22.12+ or 24+ and npm (to build the Vue UI; a valid prebuilt `ui/dist`
  in the source tree is published without npm. The installer fails clearly when
  neither a prebuilt bundle nor npm is available)
- Apache 2.4 with `mod_proxy`, `mod_proxy_fcgi`, `mod_proxy_wstunnel`,
  `mod_setenvif`, `mod_rewrite`, and `mod_headers` (the browser security
  headers and CSP come from `mod_headers`)
- `tshark` and `wireshark-common` for live capture (they provide
  `/usr/bin/tshark` and `/usr/bin/dumpcap`, and pull in `libpcap`). Both are
  package dependencies. They are separate Wireshark programs, executed as
  independent processes; no Wireshark GUI, source, artwork or logo is bundled
  with TeraLab.
- Optional: `openvswitch-switch` for LACP forwarding
- Optional: Docker Engine (`docker` CLI and daemon) for `kind: docker` nodes
- Optional: KSM for memory deduplication (`--ksm`); needs kernel 6.4+ and
  systemd 254+ — see
  [Kernel same-page merging](#kernel-same-page-merging-ksm-optional)
- Optional, for Turnstile: outbound HTTPS (443) from the web tier and from the
  visitor's browser to `challenges.cloudflare.com`, plus `allow_url_fopen=On`
  and the `openssl` extension in the PHP used by Apache. The packaged CSP
  allows that origin for the Turnstile script, widget iframe and XHR; see
  [Turnstile and the CSP](#turnstile-and-the-csp)
- `acl` (`setfacl`): used for the `teralab-vm` traverse/read ACLs and for the
  Apache client ACL on the TeraLab FastCGI socket. The package depends on it;
  a source install must provide it. If a filesystem does not support ACLs the
  installer falls back to the documented `0711` data-root mode and keeps the
  database `0600`

PHP upload limits must exceed your largest image. The installer writes
`/etc/php/8.4/{apache2,fpm,cli}/conf.d/99-teralab-uploads.ini` with
`upload_max_filesize = 4G` and `post_max_size = 4G`. Without this, PHP silently
drops the multipart body and the API reports that no file was received.
- Optional: `teralab-dynamips` for the Dynamips engine

## Install from the .deb

Release builds ship one Debian package for Debian 13 amd64. It contains the
API, the built UI, the agent, the built-in templates and the user
documentation. PHP-FPM is the packaged SAPI; the package disables mod_php if
the host had it enabled and reports it. Composer, Go and Node are not
needed on the target host.

> CI builds this package on every push and pull request and publishes
> `teralab_<version>_amd64.deb` plus its `.sha256` file as the
> `teralab-deb-<commit>` workflow artifact under Actions → CI (retained for 14
> days). An annotated `v<version>` tag that matches `TERALAB_VERSION` attaches
> the same files to a draft GitHub Release for the owner to review and publish.
> A prerelease tag such as `v1.7.0-rc1` is accepted by the same flow and is
> attached to a **draft prerelease** (not the Latest release). After review,
> the owner publishes the release by running the **Publish release**
> workflow (Actions → Publish release → Run workflow, with the `tag`
> input); it un-drafts the release and triggers the APT repository publish
> in `SavEvens/teralab-apt`. The workflow is idempotent, and the manual
> fallback (un-draft in the web UI, then publish in `SavEvens/teralab-apt`)
> remains valid. See [Publishing a release](#publishing-a-release).

### Install from the APT repository

The official APT repository at
<https://savevens.github.io/teralab-apt/> serves the same `teralab`
package for Debian 13 amd64, signed with the TeraLab APT signing key. The
keyring is installed to `/etc/apt/keyrings/teralab-archive-keyring.gpg`
(mode `0644`) and its fingerprint
`FBB86301EAC64BA4F362EE89260AB317ED144E2B` can be verified as shown. The
command block below is the canonical installation sequence from the
`SavEvens/teralab-apt` README:

```bash
# 1. Install the signing keyring
sudo install -D -m 0644 <(curl -fsSL https://savevens.github.io/teralab-apt/teralab-archive-keyring.gpg) \
  /etc/apt/keyrings/teralab-archive-keyring.gpg

# Optionally verify the key fingerprint:
gpg --show-keys /etc/apt/keyrings/teralab-archive-keyring.gpg
# Expected: FBB86301EAC64BA4F362EE89260AB317ED144E2B

# 2. Stable suite
echo "deb [arch=amd64 signed-by=/etc/apt/keyrings/teralab-archive-keyring.gpg] https://savevens.github.io/teralab-apt/ trixie main" \
  | sudo tee /etc/apt/sources.list.d/teralab.list

# 3. Install
sudo apt-get update
sudo apt-get install teralab
```

The stable suite (`trixie`) currently offers `teralab 1.6.0-1`. Final
releases are published to `trixie`; future release candidates use the
prerelease suite (`trixie-prerelease`). To follow a prerelease, replace
`trixie` with `trixie-prerelease` in `/etc/apt/sources.list.d/teralab.list`,
then run `apt-get update` and install `teralab` again.

> **Before upgrading to v1.6.0:** stop running labs and back up
> `/etc/teralab` and `/var/lib/teralab`. See the “Before upgrading”
> section of [`docs/UPGRADE.md`](UPGRADE.md).

To switch from the prerelease suite to the stable suite, replace
`trixie-prerelease` with `trixie` in
`/etc/apt/sources.list.d/teralab.list`, then run `apt-get update` and
install `teralab` again. Enabling both suites at once is also safe:
a prerelease (`~rcN`) sorts before the final version, so APT prefers the
final release.

To remove the repository, delete the sources line and the keyring
(`/etc/apt/sources.list.d/teralab.list` and
`/etc/apt/keyrings/teralab-archive-keyring.gpg`), then run
`apt-get update`. That removes only the repository configuration; see
[Uninstall](#uninstall) to purge the `teralab` package itself.

Repository home: <https://savevens.github.io/teralab-apt/>. The canonical
instructions live in the
[`SavEvens/teralab-apt`](https://github.com/SavEvens/teralab-apt) README.
Everything after this subsection — package layout, dependencies,
postinst, first run — applies unchanged to APT installs. Installing from
a local `.deb` file, as described next, remains the offline/manual
alternative.

The package owns `/opt/teralab`; do not place files there. Every update,
including a reinstall, is the same command with the new artifact:

```sh
sudo apt-get install ./teralab_<version>_amd64.deb
```

`apply-state.sh` removes anything dpkg does not own from the install tree, so
a tree that once came from a source checkout converges to the packaged
inventory. Configuration and data live in `/etc/teralab` and
`/var/lib/teralab` and are never pruned.

Final builds use the Debian version `1.6.0-1`, so the artifact is
`teralab_1.6.0-1_amd64.deb`. Prerelease builds use Debian prerelease syntax
with a `~` (for example `1.6.0~rcN-1`); quote the filename in shell examples
so the `~` is passed through literally. Reinstall a new build of the same
version with `sudo apt-get install --reinstall './teralab_1.6.0-1_amd64.deb'`.

`apt-get install ./file.deb` resolves the dependencies: `acl`, `apache2`,
`php8.4-fpm`, `php8.4-cli`, `php8.4-sqlite3`, `php8.4-mbstring`,
`php8.4-xml`, `qemu-system-x86`, `qemu-utils`, `logrotate`, `tshark` and
`wireshark-common`; `vpcs` is recommended and `teralab-dynamips` is suggested.
`php8.4-cli` provides the `php` binary used by the postinst checks and by
`import-legacy.php`. With `dpkg -i` instead, install those packages first:

```sh
sudo apt-get install acl apache2 php8.4-fpm php8.4-cli php8.4-sqlite3 \
    php8.4-mbstring php8.4-xml qemu-system-x86 qemu-utils logrotate \
    tshark wireshark-common
sudo dpkg -i teralab_<version>_amd64.deb
sudo apt-get -f install
```

The package's `postinst` then:

1. checks PHP, QEMU, PHP-FPM and both capture executables (`dumpcap`,
   `tshark`);
2. creates the `teralab` group, the system user `teralab-api` (primary group
   `teralab`), the `teralab-vm` fallback engine user and the `teralab-images`
   group, and never adds `www-data` to any of them;
3. creates the `/etc/teralab` layout and the `/var/lib/teralab` data matrix
   from the table below, including the owner-only database and the image-store
   group modes, and generates `/etc/teralab/agent.secret` once (`root:teralab
   0640`; it is never overwritten). It also generates the first-run setup token
   once at `/etc/teralab/setup.token` (`root:teralab 0640`, 32 random bytes;
   never overwritten) and prints its value and the setup header to the
   terminal on that run only;
4. installs the root-owned firewall helper at
   `/usr/local/libexec/teralab/teralab-firewall` and the generated agent
   identity drop-in with the real `teralab-api` UID and `teralab-images` GID;
5. enables the Apache modules (`proxy`, `proxy_wstunnel`, `rewrite`, `headers`,
   `proxy_fcgi`, `setenvif`) and the TeraLab configuration, enables
   `php8.4-fpm` so the `teralab` pool is loaded, and starts the agent and the
   lab bridge firewall units;
6. disables mod_php (`php8.4`) if the host had it enabled and reports it;
7. restarts `php8.4-fpm` and reloads Apache when they are active.

The Apache configuration, the three PHP upload-limit drop-ins, the
`/etc/php/8.4/fpm/pool.d/teralab.conf` pool, both systemd units, the logrotate
configuration and `/usr/share/doc/teralab/copyright` are dpkg conffiles, so
local edits survive upgrades. The package does **not** ship
`/etc/teralab/config.php`; create that file yourself only when you need
overrides. `/etc/teralab/agent.secret`, `/etc/teralab/setup.token` and
`/var/lib/teralab` are operator state and are never shipped, replaced or
deleted.

Complete the first-run setup once at `/api/v2/setup`. Open `/ui/`; while no
administrator exists, unauthenticated visitors see the login page, which links
to the setup form. The form asks for the setup token; send it in the
`X-TeraLab-Setup-Token` request header, or in the JSON field `setup_token`
when a client cannot set headers (the header wins). The installer and the
package `postinst` print the token once, on the run that creates it. If you no
longer have that output, read it as root:

```sh
sudo cat /etc/teralab/setup.token
```

The token is generated once and never overwritten; it stays in
`/etc/teralab/setup.token` (`root:teralab 0640`) across reinstalls and
upgrades. The group read bit is for the API process: the PHP-FPM pool runs as
`teralab-api:teralab`, so it can verify the token. The file is not
world-readable, and `www-data` is not in `teralab`. Setup is refused with 409
once any user or the completed marker exists, so the token is harmless but no
longer useful. Setup attempts are limited to 10 per 15 minutes per client
address and 50 per 15 minutes globally; exceeding either answers 429. A wrong
token answers 403; a request with no token answers 401 when the token file is
readable, and 403 when it is missing. Log in afterwards.

Log rotation is installed at `/etc/logrotate.d/teralab`: weekly, eight
rotations, compressed, with `copytruncate` because the agent and the API keep
their log files open.

KSM is opt-in for package installs as well:

```sh
sudo /opt/teralab/packaging/teralab/apply-state.sh --ksm --package
```

`--package` keeps the dpkg-owned conffiles untouched; every other state step
still runs.

## Install

The source installer is still supported and is the upgrade path from v1.1:

```sh
sudo apt-get install acl apache2 php8.4-fpm php8.4-cli php8.4-sqlite3 \
    php8.4-mbstring php8.4-xml qemu-system-x86 qemu-utils composer rsync
sudo packaging/teralab/install.sh
```

The installer:

1. verifies PHP/QEMU and installs Composer dependencies once;
2. creates the service identities (`teralab`, `teralab-api`, `teralab-vm`,
   `teralab-images`) and adds `teralab-vm` to `kvm` and `teralab-images`;
3. copies the tree to `/opt/teralab`, builds
   `/opt/teralab/bin/teralab-agent`, then makes the whole install tree
   `root:root` with `chmod -R go-w` (no build-user-owned code);
4. creates `/etc/teralab/agent.secret` if missing (never overwrites it) and
   tightens it to `root:teralab 0640`, then creates
   `/etc/teralab/setup.token` if missing (`root:teralab 0640`, 32 random
   bytes; never overwritten) and prints the token once;
5. creates the `/var/lib/teralab` matrix, the `/etc/teralab/templates`
   directory and `/run/teralab`;
6. validates and publishes the Vue UI atomically at `html/ui`: a valid
   prebuilt `ui/dist` from the source tree is copied without npm, otherwise a
   fresh npm build is made; a stale destination `ui/dist` is never reused and
   the install fails clearly when neither bundle nor build tool exists;
7. installs the root-owned firewall helper under
   `/usr/local/libexec/teralab/`, the Apache configuration and the
   `/etc/php/8.4/fpm/pool.d/teralab.conf` pool;
8. links `/opt/unetlab -> /opt/teralab` for legacy paths;
9. writes the generated agent identity drop-in and enables the agent unit and,
   when systemd is available, the lab bridge firewall unit;
10. enables and reloads `php8.4-fpm` and reloads Apache;
11. with `--ksm`, also installs and starts the KSM unit and the two
    memory-merge drop-ins (see below). A default install does not.

Options: `--root`, `--data`, `--source`, `--agent-binary`, `--no-systemd`,
`--ksm`.

Path options are validated before any mutation. `--root`, `--data` and
`--source` must be absolute normalized paths without symlink components, and
the install root, runtime data and source trees must not equal or nest in
either direction. Broad destinations such as `/`, `/opt` and `/var` are
refused. Existing dedicated custom layouts (for example
`--root /srv/teralab --data /srv/teralab-data`) remain supported, and
`apply-state.sh --package` uses the same validation for the package postinst.

### Service identities and file permissions

TeraLab never serves the API as `www-data`. Apache (worker user `www-data`)
proxies only the TeraLab vhost to a dedicated PHP-FPM pool, and that pool runs
as `teralab-api:teralab`. The agent stays root because it is the privileged
broker, but its Unix socket and secret are in the `teralab` group, which
`www-data` is never a member of.

| Identity | Kind | Purpose |
|---|---|---|
| `teralab` | system group | API/FPM group, agent socket group, secret group |
| `teralab-api` | system user, home `/nonexistent`, shell `nologin`, supplementary member of `teralab-images` | PHP-FPM pool identity, image-file owner and the agent's only allowed peer UID |
| `teralab-images` | system group | read/execute on the image store for engine identities |
| `teralab-vm` | system user | fallback engine identity (`TERALAB_PER_LAB_UID=0`) |
| `www-data` | Apache worker user | HTTP only; not in `teralab`, cannot read the secret or the agent socket |

The installer and the package apply the same matrix:

| Path | Owner | Mode | Notes |
|---|---|---|---|
| `/opt/teralab` | `root:root` | dirs `0755`, files `0644`, executables `0755` | no group/world write |
| `/usr/local/libexec/teralab/teralab-firewall` | `root:root` | `0755` | root-executed helper |
| `/usr/local/libexec/teralab/fpm-socket-acl` | `root:root` | `0755` | narrows Apache's FastCGI socket access to a named ACL |
| `/etc/teralab` | `root:teralab` | `0750` | configuration root |
| `/etc/teralab/agent.secret` | `root:teralab` | `0640` | never world-readable |
| `/etc/teralab/setup.token` | `root:teralab` | `0640` | first-run setup token; generated once, never overwritten; group read for the `teralab-api` API process |
| `/etc/teralab/templates` | `teralab-api:teralab` | `0750` | admin-written custom templates |
| `/etc/php/8.4/fpm/pool.d/teralab.conf` | `root:root` | `0644` | dpkg conffile |
| `/var/lib/teralab` | `teralab-api:teralab` | `0750` | ACL fallback `0711` |
| `/var/lib/teralab/database.sdb`, `-wal`, `-shm` | `teralab-api:teralab` | `0600` | explicit, not umask-dependent |
| `/var/lib/teralab/labs` | `teralab-api:teralab` | `0750` | API only |
| `/var/lib/teralab/templates` | `teralab-api:teralab` | `0750` | reserved; custom templates live in `/etc/teralab/templates` |
| `/var/lib/teralab/backups` | `teralab-api:teralab` | `0700` | admin backups |
| `/var/lib/teralab/restore` | `teralab-api:teralab` | `0700` | staged restore |
| `/var/lib/teralab/logs` | `teralab-api:teralab` | `0750` | API/agent logs |
| `/var/lib/teralab/images` | `teralab-api:teralab` | dirs `0755`; files `teralab-api:teralab-images` `0640`, `.bin` `0750` | engines read through `teralab-images` |
| `/var/lib/teralab/images/tmp` | `teralab-api:teralab` | `2770` | upload staging |
| `/var/lib/teralab/run` | `root:root` | `0711` | engines traverse only |
| `/var/lib/teralab/state` | `root:root` | `0700` | trusted agent state |
| `/run/teralab` | `root:teralab` | `0750` | agent socket directory |

If you create `/etc/teralab/config.php`, make it readable by the API identity,
for example `root:teralab 0640`; `/etc/teralab` itself is not world-readable.

Fresh image uploads are written by the API as `0640` with group
`teralab-images` (`.bin` IOL/Dynamips images as `0750`), inside `0755`
directories; the `images/tmp` upload-staging directory is `2770`. The
installer's `apply-state.sh` applies the same modes and group to existing
image-store files on every install and upgrade.

The `www-data` FastCGI socket ACL is a deliberate residual of the shared
Apache model: a compromised Apache worker can connect to the pool socket and
execute PHP as `teralab-api`. That is not a regression — before this change
the API ran directly as `www-data` — but it is the shared-Apache trust
boundary, not a per-vhost sandbox. The agent secret and `/run/teralab` socket
remain outside it.

`teralab-vm` gets an execute-only POSIX ACL on `/var/lib/teralab`, read/execute
on `images`, and execute on `run`. The `teralab-images` group gets an
execute-only entry on the data root as well, so per-lab numeric UIDs (which
carry that supplementary GID) can reach the image and run paths without being
able to list the data root. Neither gets read access to the labs or the
database. If the filesystem rejects ACLs (or `setfacl` cannot apply them), the
installer falls back to mode `0711` on the data root and keeps the database
`0600`; the database is never left group- or world-readable. `setfacl` itself
is a required host tool because the FastCGI socket hook also uses it.

Agent engine identities also receive `TERALAB_IMAGE_GID=<teralab-images gid>`
through
`/etc/systemd/system/teralab-agent.service.d/10-teralab-identity.conf`, so the
per-lab numeric UIDs can read image files without world-readable images. The
same drop-in supplies
`TERALAB_AGENT_ALLOWED_UIDS=<teralab-api uid>` and the socket group; it is
rewritten on every install and upgrade.

Verify the matrix after an install or upgrade:

```sh
sudo scripts/check-install-perms.sh   # from a source checkout
```

The check is read-only and exits non-zero when the database is group/world
readable, code or a root helper (or its directory) is group/world writable, the
tree is not root-owned, `/etc/teralab` is not `root:teralab 0750` or
`/etc/teralab/templates` is missing or not `teralab-api:teralab 0750`, the API
identity cannot effectively traverse or read those directories (including
through ACL precedence), `www-data` is in `teralab` or can read the secret, the
first-run setup token is not `root:teralab 0640`, or the state directory is
writable by an engine or the API identity. An absent setup token is skipped,
so a host that has never run setup still passes.

## Apache

```sh
sudo a2enmod proxy proxy_fcgi setenvif proxy_wstunnel rewrite headers
sudo a2enconf teralab            # the TeraLab configuration is required
sudo a2enconf php8.4-fpm         # optional: default handler for other vhosts
sudo systemctl enable --now php8.4-fpm
sudo systemctl reload php8.4-fpm
sudo systemctl reload apache2
```

The web root policy is explicit: exact `/` and `/index.html` answer a temporary
**302** redirect to `/ui/`, so visitors reach the SPA instead of the Debian
Apache default page. The redirect does not rewrite `/ui/index.html`, API,
image or `/themes/default/` paths, change the host `DocumentRoot`, or disable
unrelated sites. The legacy UI at `/themes/default/` remains installed for
compatibility and v1 stays disabled by default.

The TeraLab configuration routes only its own directories to the dedicated
pool socket with a directory-scoped handler:

```apache
<FilesMatch "\.php$">
    SetHandler "proxy:unix:/run/php/php8.4-fpm-teralab.sock|fcgi://localhost"
</FilesMatch>
```

The pool is `/etc/php/8.4/fpm/pool.d/teralab.conf` (`[teralab]`, `user =
teralab-api`, `group = teralab`, socket owner/group `teralab-api:teralab`,
mode `0660`, `pm = ondemand`, small worker bounds). php-fpm 8.4 has no
per-pool umask, so `UMask=0077` is set on the `php8.4-fpm.service` drop-in
generated by `apply-state.sh`; the API also pins database, backup and restore
modes explicitly rather than relying on it. That service-wide setting affects
every pool on the host, so run a dedicated `php8.4-fpm` for TeraLab (or accept
owner-only files in other pools). A reload applies the pool but not the new
umask; the package postinst restarts `php8.4-fpm`, while a source install
applies the umask on the next full restart (the API's explicit modes do not
depend on it). The
distro-wide `php8.4-fpm` configuration is optional: it only supplies a default
handler for other vhosts, and the TeraLab handler wins inside this vhost.
Do not add other vhosts to the `teralab` pool.

Apache's workers still run as `www-data` and need connect permission on the
FastCGI socket. The pool deliberately does **not** use php-fpm's
`listen.acl_users`: when that directive is set, php-fpm ignores
`listen.owner` and `listen.group`, so the socket would no longer be
`teralab-api:teralab`. Instead, a `php8.4-fpm.service` drop-in runs
`/usr/local/libexec/teralab/fpm-socket-acl` from `ExecStartPost`; it adds a
named user ACL (`u:www-data:rw-`) to
`/run/php/php8.4-fpm-teralab.sock` and leaves the owner/group/mode intact. A
graceful php-fpm reload inherits the socket, so the ACL survives reloads; a
full restart reapplies it. This is a socket ACL only: `www-data` stays out of
the `teralab` group and cannot read `/etc/teralab/agent.secret` or connect to
`/run/teralab/agent.sock`. Verify with
`getfacl /run/php/php8.4-fpm-teralab.sock`.

`apply-state.sh` (called by the installer and by the package's `postinst`)
enables these, writes the source-install pool, enables `php8.4-fpm`, and
reloads or starts it and Apache. Without a PHP handler Apache would serve
`api/public/index.php` as a file, so the script refuses to enable the site
when PHP-FPM is unavailable. `curl -i http://127.0.0.1/api/v2/health` must
return JSON, not PHP source.

`/ws/console`, `/ws/vnc`, and `/ws/tcp` proxy to the loopback agent gateway.
`/ws/capture` proxies the browser capture analyzer to the same gateway, and
`/capture/stream` proxies the raw pcapng byte stream to
`http://127.0.0.1:8091/capture/stream`. The agent is the only privileged
process; the web tier never starts QEMU and PHP never carries capture bytes.
Both capture proxies are covered by `ProxyPreserveHost` so the agent can
validate the browser's `Origin`; the raw stream adds `disablereuse=on`,
`retry=0` and a 3900-second inactivity timeout (above the 3600-second hard
capture lifetime) with `Cache-Control: no-store`, no compression and
`nosniff`. `flushpackets` is deliberately not used: it is an AJP/FastCGI
option, not a `mod_proxy_http` option. Incremental delivery is proved by the
Apache live test instead.

### Console tokens and WebSocket origin

`POST /api/v2/labs/{lab}/nodes/{node}/console` returns the console path and a
short-lived capability. The UI offers the capability as a WebSocket
subprotocol and never in the URL:

```
Sec-WebSocket-Protocol: teralab.console.<token>
```

The token is 256 bits of randomness, valid for 60 seconds
(`agent/internal/token/store.go`, `DefaultTTL`), and is not consumed by a
handshake, so a reconnect inside the window works. It is not written to Apache
or agent access logs, is never persisted, and is revoked when the node stops or
is wiped. The gateway rejects a capability supplied as a query parameter, a
handshake without an `Origin` header, and an origin that is not allowed.

With no allowlist the handshake is same-origin only: the browser's `Origin`
host (`scheme://host[:port]`) must match the request `Host`. The packaged
Apache configuration therefore sets

```apache
ProxyPreserveHost On
```

next to the `/ws/` `ProxyPass` lines, because otherwise mod_proxy rewrites
`Host` to `127.0.0.1:8091` and every console connection would be rejected. If
your edge rewrites `Host` (a load balancer that does not preserve it), keep the
header, or list the public origin explicitly. The packaged agent unit ships the
variable empty, which keeps the same-origin default:

```sh
sudo systemctl edit teralab-agent.service
# [Service]
# Environment=TERALAB_CONSOLE_ALLOWED_ORIGINS=https://lab.example
sudo systemctl restart teralab-agent    # open consoles reconnect
```

The value is a comma-separated list of `scheme://host[:port]` entries (no
paths, queries or wildcards); a non-empty list replaces the same-origin
default, so include every hostname users may open. Cloudflare forwards the
original `Host`, so the default works there unchanged.

## Response headers and CSP

Apache adds a fixed set of browser-facing security headers to `/ui/`,
`/themes`, `/images` and `/about.php` from
`/etc/apache2/conf-available/teralab.conf`:

| Header | Value |
| --- | --- |
| `X-Frame-Options` | `DENY` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `no-referrer` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=(), usb=(), payment=(), loopback-network=(self), local-network-access=(self)` |
| `Content-Security-Policy` | `default-src 'self'; script-src 'self' https://challenges.cloudflare.com; frame-src https://challenges.cloudflare.com; connect-src 'self' wss: https://challenges.cloudflare.com http://127.0.0.1:17654; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; font-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'` |

The policy allows the built Vue bundle, xterm/Vue inline styles, same-origin
API calls, the `/ws/console`, `/ws/vnc`, `/ws/tcp` and `/ws/capture` sockets,
and Cloudflare Turnstile. `'self'` covers a same-origin `ws://` socket on a
plain-HTTP deployment and `wss://` on a TLS one, so the consoles work either
way. The only extra `connect-src` target is the optional local capture helper
at `http://127.0.0.1:17654`; the narrow `loopback-network=(self)` and
`local-network-access=(self)` permissions let a browser reach it while CSP
still blocks other loopback ports, LAN addresses and custom schemes. The helper
is optional and browser captures do not need it. `/api` responses are not
touched: the Slim middleware
(`api/src/Http/Middleware/SecurityHeadersMiddleware.php`) keeps its own,
stricter `default-src 'none'` policy and `Cache-Control: no-store`; loopback
is never added to the API policy.

`mod_headers` is required. The installer and the package enable it
(`a2enmod headers`); the configuration deliberately fails `apache2ctl -t`
without it instead of serving the UI unprotected. Confirm the headers after a
deploy:

```sh
curl -sI http://127.0.0.1/ui/ | grep -Ei 'frame-options|content-security|referrer|permissions|x-content'
curl -sI http://127.0.0.1/about.php | grep -Ei 'content-security'
curl -sI http://127.0.0.1/api/v2/health | grep -i content-security   # default-src 'none'
```

`ServerTokens Prod`, `ServerSignature Off` and `TraceEnable Off` are set by the
same file. They are server-config directives, so they apply to the whole Apache
instance (Debian's `conf-enabled/security.conf` is loaded first and these
values win). Remove those three lines on a shared Apache whose other vhosts
need a different banner or need the `TRACE` method.

### HSTS

HSTS is not sent by Apache in the default deployment: TLS terminates at the
edge (Cloudflare or a load balancer) and Apache sees plain HTTP, where
`Strict-Transport-Security` is ignored and can pin a broken HTTPS setup. Set it
at the TLS edge instead:

```
Strict-Transport-Security: max-age=31536000; includeSubDomains
```

Only when Apache terminates TLS itself, enable the guarded block that ships
commented out in `teralab.conf`:

```apache
<If "%{HTTPS} == 'on'">
    Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
</If>
```

### Turnstile and the CSP

Turnstile loads `https://challenges.cloudflare.com/turnstile/v0/api.js`, renders
its widget in an iframe from `https://challenges.cloudflare.com`, and posts to
that origin. The packaged policy names that origin in `script-src` (the
loader), `frame-src` (the widget) and `connect-src` (its XHR) — keep all three
when Turnstile is enabled, or login and setup break. The API host also needs
outbound HTTPS to `challenges.cloudflare.com` (see Requirements). If you use a
different Turnstile hostname, add it to all three directives.

After changing the policy, re-test login and setup with Turnstile enabled and
open a console (telnet/VNC) from `/ui/`; the browser console must stay free of
CSP violations. A capture started from the same menu must also work without
CSP errors; if the desktop Wireshark action is used, the helper's exact loopback
origin must remain in `connect-src`.

## Live packet capture (server)

Capture one connected interface on one running node at a time. The API issues a
60-second, single-use capability; the agent starts capture only when that
capability is used. Nothing is written to a server capture file, and no PHP-FPM
worker holds a stream open.

Privilege model:

- `/usr/bin/dumpcap` is the only privileged Wireshark component. The agent
  launches it directly with a derived tap interface and `-w -`; it captures raw
  frames but runs no dissectors. The packaged unit supplies `CAP_NET_RAW` and
  `AF_PACKET` in `RestrictAddressFamilies`.
- `/usr/bin/tshark` runs unprivileged as the lab's numeric uid/gid, with no
  supplementary image/KVM groups, no user Lua/plugins, a private temporary
  directory, `NoNewPrivileges`, `-n` and a new empty network namespace. It
  dissects pcapng from stdin for the browser analyzer only.
- There is **no setuid dumpcap**, no `setcap`, no Wireshark desktop group and no
  unprivileged packet capture: the agent brokers every capture. Do not enable
  any of those to "fix" a capture failure; check the unit's hardening and the
  installed binaries instead.

Proxy behaviour (all in the shipped `teralab.conf`):

- `/ws/capture` → `ws://127.0.0.1:8091/capture` for the browser analyzer. The
  capability is in `Sec-WebSocket-Protocol: teralab.capture.<token>`.
- `/capture/stream` → `http://127.0.0.1:8091/capture/stream` for raw pcapng.
  It sets `disablereuse=on`, `retry=0` and a 3900-second inactivity timeout;
  responses are `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`
  and uncompressed. There is no `Content-Length`.
- `ProxyPreserveHost On` is required for the agent's same-origin origin check.
  If an edge rewrites `Host`, set `TERALAB_CONSOLE_ALLOWED_ORIGINS` instead (see
  above). The API's stricter CSP is unchanged.

Upgrade/restart implications: the Apache configuration and the agent unit are
dpkg conffiles, so local edits survive upgrades. An upgrade that replaces them
must reload Apache and restart `teralab-agent` (the package `postinst` does
this on upgrade); source installs apply the new unit on the next restart and
print a warning while labs are running. Never restart the agent while labs are
running without the owner's approval. Source installs and upgrades check both
capture executables before applying host state, so install `tshark` and
`wireshark-common` first. Verify a deployment with:

```sh
grep -F 'AF_PACKET' /etc/systemd/system/teralab-agent.service
command -v dumpcap && command -v tshark
grep -F '/capture/stream' /etc/apache2/conf-available/teralab.conf
systemctl status teralab-agent
```

The raw stream accepts only `POST /capture/stream` with a fresh
`X-TeraLab-Capture-Token` header; a bare `GET`/`HEAD` probe is rejected with
405 and needs no probing here. An end-to-end check creates a capture through
the authenticated API first, then streams its short-lived capability; the
exact-commit live suite does this in a temporary directory and never prints the
capability. See `docs/API.md` for the curl client flow.

## Client capture helper (optional)

**Open in desktop Wireshark** is optional, is **not a browser extension** and
is not required for browser analysis or API streaming. It uses a separate,
unprivileged, per-user *TeraLab Capture Helper* on the user's own computer;
Wireshark itself is user-installed and is never bundled with TeraLab, the
server package, or the helper. No Wireshark logo or endorsement is implied.

Install and start (per OS):

- **Windows:** run the current-user installer
  (`packaging/helper/windows/install.ps1`) from the release artifacts. It
  installs under `%LOCALAPPDATA%` and optionally adds a current-user Startup
  entry. No service and no administrator rights are required.
- **macOS:** install the signed/notarised per-user `.app` produced by
  `packaging/helper/macos/build-app.sh` with `macos/install-user.sh`; an
  optional LaunchAgent is in `~/Library/LaunchAgents`.
- **Linux:** run `packaging/helper/linux/install-user.sh` to place the binary in
  `~/.local/bin`; the optional `systemd --user` unit is
  `packaging/helper/linux/teralab-capture-helper.service`. No root service,
  setuid, setcap or sudo is involved. A foreground command is documented in
  `helper/README.md`.

Create a per-user settings file (for example
`~/.config/teralab-capture-helper/settings.json`) with `origins` listing the
**exact** TeraLab browser origins you use (`scheme://host[:port]`), and an
optional `wireshark_path`. Wildcards, subdomains and paths are rejected; the
helper has no default enrolment. An unlisted origin gets no handshake. Start
the helper before using the desktop action; a button click performs a fresh
handshake — the page does not poll the helper.

Wireshark discovery checks the standard per-OS install locations and `PATH`,
plus the optional local override. Only installed/compatible status is reported
to the browser; no local path is exposed to the page or the server. The helper
launches `wireshark -k -i TCP@127.0.0.1:<ephemeral-port>` directly, with no
shell and no elevation. It listens on `127.0.0.1:17654` only, accepts one short
loopback connection, closes the listener, and copies only authenticated pcapng
bytes to that socket; no capture file, launch code, verifier, capability or
credential is written to disk or logged. Closing Wireshark stops the remote
stream.

The browser must be allowed to reach the helper: keep the narrow
`loopback-network`/`local-network-access` Permissions Policy and the single
`http://127.0.0.1:17654` `connect-src` entry above. Your browser may show its
own local-network permission prompt on first use; deny it and browser captures
still work. The helper validates the server with the system TLS trust store
and offers no insecure-skip-verify switch. Plain HTTP is accepted only when
the configured TeraLab server is itself loopback (development); use HTTPS for
a remote server. For edge-terminated TLS, follow
[Desktop capture exchange and TLS state](#desktop-capture-exchange-and-tls-state)
so the exchange sees a trusted forwarded protocol. The launch code travels
only in JSON bodies, never a URL or
custom scheme, and the browser never sends its session cookie, CSRF token, API
token or a raw stream capability to the helper.

Updates are manual or package-manager driven; there is no update beacon or
telemetry. To uninstall, use `windows/uninstall.ps1`, `macos/uninstall.sh` or
`linux/uninstall-user.sh` respectively, and delete the local settings file.
Reinstalling the helper does not change the server package. See
`helper/README.md` and `packaging/helper/README.md` for exact commands and
source/build notes.

## TLS and cookies

Session cookies use the `Secure` attribute automatically when the request
arrives over HTTPS (direct TLS, port 443, or a forwarded protocol from a
**trusted** proxy). On a plain-HTTP install the cookie is not marked Secure, so
first-run login works without extra configuration.

`X-Forwarded-Proto` is now gated on the trusted-peer list: PHP applies the same
rule to cookie auto-detection and to the capture exchange. A direct peer may
set `HTTPS` or port 443; a forwarded `https` counts only when `REMOTE_ADDR`
matches `TERALAB_TRUSTED_PROXIES` / `trusted_proxies`. A spoofed header from
any other peer cannot turn a plain-HTTP login into a Secure cookie. For a
TLS-terminating reverse proxy, forward `X-Forwarded-Proto: https` from a
listed address, or set `TERALAB_COOKIE_SECURE=1` (environment) /
`'cookie_secure' => true` in `/etc/teralab/config.php`. Do not expose the agent
or the API without TLS in production, and set HSTS only at the TLS terminator
(see [HSTS](#hsts)): plain HTTP cannot provide Secure-cookie transport or HSTS.

### Desktop capture exchange and TLS state

`POST /api/v2/capture/desktop/exchange` is deliberately public (a short-lived
code plus S256 proof) and accepts it only over HTTPS, except on a loopback
development server. The shipped Apache configuration passes TLS state to
PHP-FPM in both supported deployments:

- **Apache terminates TLS:** mod_ssl supplies `HTTPS`/`SERVER_PORT`, and the
  shipped `teralab.conf` also sets `X-Forwarded-Proto: https` for `/api`
  requests under `<If "%{HTTPS} == 'on'">`. No extra configuration is needed.
- **TLS terminates at an edge proxy:** the edge must **overwrite** (not append)
  `X-Forwarded-Proto: https` on the request to Apache, and the edge's address
  must be listed in `TERALAB_TRUSTED_PROXIES` or `trusted_proxies` (see below).
  PHP discards a forwarded protocol from any other peer, so a client cannot
  declare its own TLS. Without the narrow trusted-proxy entry the exchange
  answers `403 Desktop capture exchange requires HTTPS.` even when the public
  URL is `https://`.

This does not affect browser captures or the raw API stream; only the public
launch-code exchange checks transport.

### Remote MCP server (optional)

The remote MCP endpoint at `/mcp` is disabled by default and uses the same
Apache/PHP-FPM process, API tokens, roles and audit storage. Enable it with
`TERALAB_MCP_ENABLED=1` (or `'mcp_enabled' => true` in
`/etc/teralab/config.php`) after deciding the public hostname and, when a
browser client is used, explicit allowed origins. Set
`TERALAB_MCP_ALLOWED_HOSTS` for a non-loopback `Host` and
`TERALAB_MCP_ALLOWED_ORIGINS` for exact browser origins; wildcards are never
used. MCP requires HTTPS except on loopback development addresses; behind an
edge proxy follow the TLS guidance below and list the proxy in
`TERALAB_TRUSTED_PROXIES`. See [MCP](MCP.md) for the revision (`2026-07-28`),
token setup, client headers, tool/resource reference, limits, audit/metrics
and troubleshooting.

### Client address behind a proxy

TeraLab records the visitor's address in audit entries and uses it for the login
and demo rate limits and for Turnstile verification. By default it uses the
direct peer (`REMOTE_ADDR`) and ignores `X-Forwarded-For`.

If Apache or a load balancer sits in front of the web tier, list the proxies so
the real visitor is seen instead of the proxy:

```sh
# comma-separated IPv4/IPv6 addresses or CIDRs, default empty
TERALAB_TRUSTED_PROXIES=127.0.0.1/32,::1,10.20.0.0/16
```

or in `/etc/teralab/config.php`:

```php
'trusted_proxies' => ['127.0.0.1/32', '::1', '10.20.0.0/16'],
```

The header is only consulted when the direct peer matches the list, and the
address is then the first untrusted hop walking `X-Forwarded-For` from the
right. Malformed chains fall back to the direct peer. Keep the list narrow:
every listed range can choose the address that rate limiting and audit records
see, and `0.0.0.0/0` would trust client-supplied headers.

## First run

1. Open `http://<host>/ui/` or call `GET /api/v2/health`.
2. Read the setup token (the installer or `postinst` printed it once):
   `sudo cat /etc/teralab/setup.token`.
3. Create the administrator once with `POST /api/v2/setup`, sending the token
   in the `X-TeraLab-Setup-Token` header (or as the JSON field `setup_token`;
   the header wins):

   ```sh
   curl -fsS -X POST http://<host>/api/v2/setup \
       -H 'Content-Type: application/json' \
       -H "X-TeraLab-Setup-Token: $(sudo cat /etc/teralab/setup.token)" \
       -d '{"username":"admin","password":"<strong password>"}'
   ```

   The UI setup form asks for the same token. Setup is refused after the first
   administrator exists (or once the completed marker is set); the token file
   is kept but is no longer needed. Setup attempts are rate-limited to 10 per
   15 minutes per address and 50 per 15 minutes globally.
4. Log in with the session cookie and use `/api/v2/labs` to create/start labs.

5. Open the UI at `http://<host>/ui/`.
6. Upload qcow2/ISO/IOL/Dynamips files on **Appliances → Images**, then pick
   them in the node inspector. Custom YAML templates live in
   `/etc/teralab/templates`.

The navigation rail has three destinations: **Labs**, **Appliances**
(Templates and Images tabs) and **System** (including About). The running
version is shown in the rail footer.

Import a lab from **Labs → Import** (or drag-drop) as a `.unl`, `.yaml`, or
`.yml` file, or use **Create project → From YAML** to paste YAML, validate it,
and create the lab in an optional folder. Labs created from YAML show a
**YAML** source panel in the editor; applying an edited source requires every
node to be stopped. See [`LAB-YAML.md`](LAB-YAML.md) for the format.

### Users

The administrator manages accounts from **System → Users**: add a user, choose
a role (`admin`, `editor`, or `user`), and optionally set an email, display
name, and expiry. Leave the password empty to have TeraLab generate one; a
generated password is shown once, when the account is created or its password
is reset, and cannot be recovered later. An admin-typed password is never
displayed. `editor` accounts can build and run labs, `user` accounts have
read-only lab access, and `admin` accounts also manage users and system
settings.

Deleting a user keeps that user's labs by default; they become ownerless and
admin-only. Choose “also delete labs” to move them to the 30-day lab trash
instead; with that option, deletion is refused while any owned lab has running
nodes. Every signed-in user can change their own password from **System → Settings → Account**.

There are no default accounts, no telemetry, and no `setcap` usage.

### Demo entry

The demo tier is off by default. Turn it on in **System → Demo** (or with
`PUT /api/v2/system/settings` and `demo_enabled: 1`); while it is off,
`POST /api/v2/auth/guest` answers 404 and the sign-in page shows no **Enter demo**
button. There is no registration form: a visitor who enters the demo gets a
throwaway `editor` account with no email, name, or password and a slot against
`demo_max_guests`. The account expires after `demo_guest_ttl_hours`, and the
session is clamped so it never outlives the account: it lasts the smaller of
`session_ttl` and that TTL (default 1 hour). It cannot be renewed or re-opened
with credentials, so that is the practical demo length; the slot frees when the
session lapses. When the cap is reached the API answers 403 `The demo is full.`
The cap is advisory: the count and the account creation are not atomic, so a
burst of simultaneous entries can briefly exceed it by a few, but steady-state
usage stays within it.

Guest entries are limited to 20 per hour per address (429 `Too many demo
entries from this network. Try again later.`); each entry is charged before the
guest is created. Captcha attempts are limited separately, to 20 per 15 minutes
per address, and are charged before Cloudflare is contacted, including requests
that arrive without a token (429 `Too many captcha attempts. Try again
later.`).

`demo_landing` chooses what the signed-out page leads with: `login` keeps the
account form primary, `demo` highlights the demo panel. The account form is
always available in both modes.

The per-lab demo limits are enforced for guests. A guest lab is limited to
`demo_max_nodes_per_lab` nodes (default 5), every engine node must use a
template from `demo_allowed_templates` (default `vpcs`) that is installed on the
host, and the template's kind must match the node type (a `vpcs` template
cannot back a `docker` node). Each node may request at most
`demo_max_ram_per_node` MB of RAM (default 1024). On a guest docker node the
`image` must be empty or exactly the template's docker image; any other
reference returns 422
`The demo does not allow custom container images; use template "frr-bgp".`
Non-guests keep their override. Text and picture annotations are exempt from the
template and RAM checks but still count toward the node cap. Create, save, import, apply, duplicate, snapshot restore, and
start enforce the caps; starting a lab re-checks its current topology, so
lowering a cap also stops older over-cap labs from starting. Duplicating an
over-cap lab or restoring an over-cap snapshot answers 422 and leaves the new
copy unwritten or the lab unchanged. Importing a `.unl` file clamps an over-cap RAM value to the
cap and returns a `demo_limited` warning instead of failing the import;
node-count and template violations still reject the import. Administrators and
non-guest `editor` accounts are exempt.

Guests cannot change the shared catalogues. Template mutations return 403
`The demo does not allow template changes.` and image mutations return 403
`The demo does not allow image changes.`; template and image reads stay
available. This stops a guest shadowing an allowlisted builtin template or
deleting an image other labs use.

In the Add-node picker a guest sees allowed templates normally and the rest of
the catalogue in a disabled **Available on the full platform** group with an
upsell hint. An empty `demo_allowed_templates` therefore disables the whole
catalogue, matching the API, which rejects every templated node. See the API
reference's *Per-lab demo limits* for the exact messages.

The idle-wipe/sweep settings (`demo_guest_idle_hours`,
`demo_idle_wipe_minutes`, `demo_sweep_interval`) are enforced by the demo
sweeper: expired or idle guests and idle guest labs are reclaimed lazily when
the lab list or a lab or node start runs a due sweep, at most once per
`demo_sweep_interval` seconds. A guest with no session is measured from the time
its `demo.guest` audit row was written — falling back to an estimate from
`expiration - demo_guest_ttl_hours` for guests created before the row recorded
the guest id — so logging out does not make it idle immediately. Admin and
non-guest editor labs are never touched. See the API reference's *Demo sweeper
and capacity*. The caps bound lab size, not behaviour: a guest can still use the
host's CPU and disk within them, so only expose the demo to visitors you would
trust with a constrained `editor` account.

**Turnstile.** `turnstile_enabled` adds a Cloudflare Turnstile check to demo
entry *and* to password sign-in, on both the v2 and the legacy v1 login routes,
so it cannot be bypassed through the older endpoint. The legacy HTML pages have
no Turnstile widget, so while it is enabled their sign-in is refused with 422;
use the modern UI at `/ui/`. Enabling Turnstile requires:

- Outbound HTTPS from the web tier to `challenges.cloudflare.com` for the
  server-side `siteverify` call; this is the product's only outbound request,
  it has a 5 s timeout, and it fails closed.
- Outbound HTTPS from the visitor's browser to the same host for the widget
  script.
- `allow_url_fopen=On` and the `openssl` extension in the PHP that serves the
  API; `siteverify` uses PHP's HTTPS stream wrapper, so no `curl` extension is
  involved.

Check egress before enabling it:

```sh
curl -fsS https://challenges.cloudflare.com/turnstile/v0/api.js >/dev/null && echo ok
```

If the host cannot reach Cloudflare, every sign-in and demo entry is refused
with 422 `Captcha verification is unavailable; try again.`; the web UI cannot
be used to undo this, so disable Turnstile from the settings table with the
`sqlite3` CLI installed:

```sh
sudo sqlite3 /var/lib/teralab/database.sdb \
  "UPDATE settings SET value='0' WHERE key='turnstile_enabled';"
```

The shipped `turnstile_site_key` (`3x00000000000000000000FF`) and
`turnstile_secret_key` (`1x0000000000000000000000000000000AA`) are Cloudflare's
public *testing* credentials. They always validate and give no bot protection.
Create your own widget keys and replace both before the demo is reachable from
the internet. Never commit real keys; the secret is never returned by the API.
Clearing either key while `turnstile_enabled` is `1` blocks both demo entry and
sign-in: without a site key the widget cannot mount, and without a secret every
token is rejected. Turn the setting off instead of clearing only the keys.

Behind a reverse proxy, also set `TERALAB_TRUSTED_PROXIES` (see
[Client address behind a proxy](#client-address-behind-a-proxy)); otherwise the
rate limits, audit records, and Turnstile `remoteip` all see the proxy address
and every visitor shares one rate-limit bucket.

## Engines

- QEMU: distribution package, unprivileged `teralab-vm` (or a per-lab numeric
  UID), cgroup limits; images are read through the `teralab-images` group.
- VPCS: `apt-get install vpcs`.
- IOL: supply an x86-64 `.bin` and `iourc`; set `TERALAB_IOL_IOURC` if not
  `/etc/teralab/iourc`. The shipped agent unit grants `CAP_FOWNER` so the agent
  can set the mode on the per-lab `/tmp/netio<uid>` and `/tmp/netl1<uid>` socket
  directories after handing them to the lab uid. Only administrators may upload
  these ELF binaries: they are an explicit administrator trust boundary and run
  under an unprivileged per-lab UID, not root. TeraLab does not sandbox IOL
  beyond that UID separation; obtain binaries from a trusted source. SSH and
  host network hardening remain owner-approved operations tasks, not changes
  made by this release.
- Dynamips: build and install the separate package:
  `sudo apt-get install cmake libelf-dev libpcap-dev && packaging/dynamips/build.sh`
  then `sudo dpkg -i dist/teralab-dynamips_*.deb`. The build uses a private
  unique work directory (`--work PATH` is a validated parent; `--out` must
  remain separate). A licensed IOS image is required and is never bundled.
- Docker: `docker` CLI and daemon on the agent host (`TERALAB_DOCKER`, default
  `/usr/bin/docker`); containers are unprivileged and connect only through lab
  bridges. See [Docker nodes](#docker-nodes).

### Host network uplinks (operator-owned)

A lab network with `type: host` extends a lab L2 segment to a **pre-existing
Linux bridge** on the agent host. This is a deliberate, administrator-controlled
exception to TeraLab's isolated-bridge design. The operator owns the bridge:
TeraLab never creates, deletes, addresses, routes, NATs, DHCP-serves or
firewalls it, and never takes over a physical NIC. All it adds is a
deterministically named `tl*` veth pair, one end in the lab bridge and one end
in the allowlisted host bridge; cleanup removes only those `tl*` ends.

Configure the allowlist on the agent (empty/unset disables the feature):

```sh
sudo systemctl edit teralab-agent.service
# [Service]
# Environment=TERALAB_HOST_UPLINKS=br0,pnet0
sudo systemctl restart teralab-agent   # environment is read at startup only
```

Names are comma-separated, de-duplicated and validated with the link-name
rules; `lo`, `tl*` and malformed names fail agent startup with a configuration
error. `GET /api/v2/system/host` (admin-only) reports the resulting
`host_uplinks` list and `bridge`/`uplink` flags on host interfaces. An admin
adding or changing a binding gets `422` when the name is not in that list, and
`503` when the agent cannot be reached; removing a name from the allowlist
breaks starts of existing labs until an admin re-binds or removes the binding.
An agent restart is required after **every** allowlist change.

Example operator-owned bridge (run only with the host owner's approval; do not
attach the production management NIC):

```sh
sudo ip link add name br0 type bridge
sudo ip link set br0 up
# Add the intended trunk/access port with the site's approved configuration.
```

The host bridge must exist, be a Linux bridge, be allowlisted, and must not be
`lo` or a `tl*` link. OVS host bridges are not supported in this release; OVS
**lab** bridges still work with a Linux host uplink. No systemd capability
change is needed: the agent already has `CAP_NET_ADMIN` for its Docker veths.

Security and residual risks:

- There is **no NAT, no routing, no DHCP server and no firewall change**. The
  uplink is L2 only; the `host` network object has no IP. Guests need their own
  static address or must use the host LAN's existing DHCP server.
- Lab STP, LLDP and LACP frames pass through the uplink. Use a dedicated bridge
  or VLAN, treat lab guests as untrusted on that segment, and remember that
  several labs on one bridge share a broadcast domain.
- Guests can send arbitrary Ethernet frames and spoof MAC/IP/ARP/DHCP or cause
  broadcast storms. Host bridge misconfiguration (no physical uplink, wrong
  VLAN) remains an operator responsibility.
- Only authenticated global administrators may add, re-bind, re-type or delete
  a host network. Editors may keep an admin-provided binding, rename/move it
  and attach interfaces; import/apply/duplicate/snapshot restore are
  admin-only when a host network is present. Demo guest labs reject it for
  every role. Binding changes are recorded in the audit log.
- The legacy HTML UI can display and run an admin-authored host network but
  has no authoring option for it.

QEMU starts from a fresh qcow2 overlay on the registered image on every start;
TeraLab does not clone or license vendor images. A vendor image with clone
detection, such as ASAv, may reboot once on first boot; an image that keeps
rebooting needs vendor identity/licence re-provisioning outside TeraLab (or a
freshly licensed image). Record the image reference and hash in the operator's
work notes, not in the repository, and keep a known-good QEMU image such as
C8000V as the acceptance baseline — do not use a cloned ASAv as the only QEMU
validation target. This is an image-provisioning concern: TeraLab adds no
ASAv-specific code or template option.

### Startup configs in the Inspector

For every non-Docker node the Inspector's config field edits text stored in the
lab; its label tells you whether the engine applies it:

- IOL reads **Startup config (IOL, applied on first boot)**. The agent writes the
  config on the node's first boot; afterwards the configuration saved on the
  device wins. Wipe the node to re-apply an edit.
- QEMU, Dynamips and VPCS read **Stored config (not applied by this engine)**.
  The text stays in the lab, remains editable, and can be downloaded with the
  **Download config** action, but the engine does not inject it — configure the
  guest from its console. VPCS also hints that it does not consume a startup
  config.
- Docker nodes hide this field. Docker applies a startup config only when the
  template sets `config_path`, copying it into the container before each start
  (see [Docker nodes](#docker-nodes)).

Changing a node's type or template never deletes or rewrites stored config
text; a non-IOL config is not lost, it is simply not applied. See
[`LAB-YAML.md`](LAB-YAML.md#configs) for the full engine matrix.

### EtherChannel, VLANs and guest NICs

- **LACP works on the default Linux bridge backend.** TeraLab enables the
  reserved group per port (`/sys/class/net/<bridge>/brif/<tap>/group_fwd_mask`,
  default `0x5` = STP + LACP) because the bridge-level mask cannot allow it.
  This needs Linux ≥ 4.15. Set `TERALAB_BRIDGE_GROUP_FWD_MASK=0` to restore
  strict 802.1D filtering and use static `channel-group … mode on`, or install
  OVS.
- **QEMU parameters come from the template or the node.** Templates may set
  `qemu_nic`, `qemu_machine`, `qemu_arch`, `qemu_cpu`, `qemu_accel`,
  `qemu_disk_interface` and `qemu_options` (validated extras); a node overrides
  them. `vmxnet3` is what the Catalyst 8000V template uses (e1000 is not a
  supported C8000V vNIC). With nothing configured, `e1000` remains the fallback
  so existing guests keep their model; PAN-OS stays explicitly on `e1000`.
  Legacy machine aliases from older templates and `qemu_options`
  (`pc-1.0`, `q35-1.0`, and pre-2.0 `pc-i440fx-*`/`pc-q35-*`) are canonicalised
  to `pc`/`q35`, because current QEMU no longer ships those machine types.

### Multi-disk QEMU nodes

A QEMU template may declare up to three extra disks with `options.qemu_disks`.
The primary disk stays the node image (`virtioa`); the block only adds
`virtiob`, `virtioc` and `virtiod`:

```yaml
schema: 1
id: catmanager-2disk
name: Catalyst SD-WAN Manager (2 disks)
kind: qemu
license: AGPL-3.0-or-later
defaults: { cpu: 4, ram: 32768, ethernet: 2, console: telnet }
options:
  qemu_disks:
    - slot: virtiob
      image: catmanager-20.16.1-virtiob.qcow2   # image-store reference
    - slot: virtioc
      size_gb: 40                               # generated blank disk
```

- The list holds at most three entries. Slots must be unique and one of
  `virtiob`, `virtioc`, `virtiod`; `virtioa` cannot be declared here because it
  remains the node's image.
- Each entry sets exactly one of `image` or `size_gb`; unknown keys, duplicate
  slots, and malformed blocks are rejected with 422 when a custom template is
  saved or imported. Discovery skips a malformed template instead: it is not
  listed, and for a custom template `GET /api/v2/templates/{id}` returns 404.
  A malformed builtin still fails when loaded by id.
- `image` is an image-store reference (the file name shown on the Appliances → Images tab),
  not a path: a single portable name, and the stored file must be a qcow2. The
  reference is resolved when the node starts, so a template may be imported
  before its images. A reference that is not in the store, or whose stored file
  is missing, fails the node start with 422 naming the template, slot and
  reference (the lab start prefixes the node name). Each start gives the node
  its own overlay on top of the stored image, so the stored image is never
  modified. As with the primary disk, the overlay is recreated on every start,
  so guest writes to an image-backed extra disk do not survive stop → start.
  Use `size_gb` for data that must persist across stop → start.
- `size_gb` (an integer from 1 to 100) creates a sparse qcow2 in the node's run
  directory on first start. It is created once and reused, so its contents
  survive stop → start; `wipe` removes it with the rest of the node state. The
  file lives under `/var/lib/teralab/run`, not in the image store, so it does
  not count against the image quota.
- Disk files are create-only. Changing `size_gb`, or switching a slot between
  `image` and `size_gb`, does not migrate or resize the file already in the
  node's run directory. Wipe the node after changing a template's disk layout
  so the node starts from the new definition.
- Extra disks attach as virtio-blk after the primary disk, in slot order
  (`virtiob`, `virtioc`, `virtiod`) regardless of the order the template lists
  them. Boot order is unchanged: the primary disk remains the boot disk.
- A template without `qemu_disks` behaves exactly as before. This is a
  template-level option only: it is never stored in the lab (`.unl`) format, so
  the format, EVE-NG round-trip, and per-node image field are unchanged.

The Catalyst SD-WAN Manager image archive ships two disks
(`…-virtioa.qcow2` and `…-virtiob.qcow2`). Upload both to the image store, set
the node image to the virtioa file, and declare virtiob in the template's
`qemu_disks` as shown. TeraLab references the images you supply; it never
bundles or redistributes vendor images.

### Docker nodes

`kind: docker` nodes run containers through the agent. They start, stop, wipe
and open a console when the `docker` CLI and daemon are available on the agent
host. The `.unl` format is unchanged: an EVE-NG docker node imports with its
stored `image` (a container reference) and starts.

In the editor:

- The add-node picker lists every `kind: docker` template in **Ready to
  deploy**, because a container template needs no image-store mapping. Its tile
  reads `docker · <options.docker.image>`.
- Adding such a template sets the node image to the template's container
  reference.
- The Inspector shows Type `docker` and an **Image** field. Global
  administrators keep the free-text override and suggestions of images already
  pulled on the agent host (`GET /api/v2/docker/images`, admin-only). For every
  other role the field is a read-only view of the selected template's default:
  custom images require an administrator-created/configured template. An empty
  field inherits that default. Existing non-default values are never silently
  cleared; the API returns an actionable refusal when a non-admin tries to
  author or start one. If Docker is unavailable, admin suggestions simply stay
  empty.
- ISO, NIC driver, serial ports, startup config and the VNC console option are
  hidden for docker nodes; containers use none of them and the console is
  telnet only.
- Switching a node's type to or from docker clears the image field, and
  applying a docker template fills it from `options.docker.image`, so a
  container reference never ends up in a store-image field.

Template example (`/etc/teralab/templates/frr.yaml`):

```yaml
schema: 1
id: frr
name: FRR Router
kind: docker
license: AGPL-3.0-or-later
icon: Router.png
defaults: { cpu: 1, ram: 256, ethernet: 3, console: telnet }
options:
  description: Free Range Routing appliance container.
  docker:
    image: quay.io/frrouting/frr:10.7.1  # administrators may override per node
    console_command: /usr/bin/vtysh
    cap_add: [NET_ADMIN, SYS_ADMIN]
    daemons: [zebra, ospfd, bgpd]
    config_path: /etc/frr/frr.conf
    pull: true
    ready_command: [/usr/bin/vtysh, -c, "show daemons"]
    ready_timeout_seconds: 10
```

`daemons` and `config_path` tell the agent what to write into the container at
start. Both are optional and come from the node template (the Inspector has no
per-node field for them). A template that sets neither is untouched: the
generic `docker` template stays a plain shell image (it does now grant
`NET_ADMIN`, see below).

- **`daemons`** selects routing daemons from a fixed allowlist. At every start
  the agent renders a complete `/etc/frr/daemons` file — each allowlisted
  daemon set to `yes` when selected and `no` otherwise, plus
  `vtysh_enable=yes` and each allowlisted daemon's stock `<daemon>_options=`
  line — and copies it into the container before `docker start`. The rendering
  depends only on the template, not on the image's own file or the order of
  the list. Upstream FRR always starts `watchfrr`, `mgmtd`, `zebra` and
  `staticd`, and the stock image ships every other selectable daemon
  disabled: selecting `zebra` is allowed for readability but not required, and
  an empty list injects no file at all (image defaults apply). Every
  allowlisted daemon's `_options` line is emitted, plus the stock
  `mgmtd_options` and `staticd_options` of the always-started daemons.
- **`config_path`** is the absolute container path that receives the node's
  startup configuration. When the lab or node has a config, it is copied there
  before every start; after start the agent runs a best-effort
  `chown frr:frr <config_path>` so `write memory` in vtysh can rewrite the
  file. Because both steps run on every start, a config edit applies on
  stop → start; `wipe` removes the container and its run directory, so the
  next start begins from the template image again. A startup config larger
  than 64 KiB is rejected by the node-start endpoint and by the agent.
  Consequently, changes saved in the container with `write memory` are
  overwritten on the next stop → start (the lab/template config wins); persist
  changes in the lab's node config instead.

The `daemons` file is always written to `/etc/frr/daemons`; a template cannot
redirect it.

Three built-in templates use `quay.io/frrouting/frr:10.7.1`, differing in
daemon set and RAM: `frr` (zebra, ospfd, bgpd; 256 MB), `frr-ospf` (zebra,
ospfd; 128 MB) and `frr-bgp` (zebra, bgpd; 128 MB). All three set
`config_path: /etc/frr/frr.conf`, declare the `ready_command` probe below and
grant `NET_ADMIN` and `SYS_ADMIN` (zebra requires `SYS_ADMIN` in the published
image). FRRouting is GPLv2 upstream software: TeraLab references the published
container image and never bundles or links FRR.

The built-in generic `docker` template (`alpine:3.20`) grants `NET_ADMIN` only,
so a lab node can assign addresses to the interface the agent attaches
(`ip addr add 10.20.0.1/24 dev eth0`). It still does not grant `SYS_ADMIN`,
privileged mode, host mounts or a Docker-managed network; the container remains
namespaced and unprivileged.

`options.docker` is strict: unknown keys are rejected.

| Key | Type | Meaning |
|---|---|---|
| `image` | string, required | Container reference such as `quay.io/frrouting/frr:10.7.1`; digest references (`@sha256:…`) are accepted. A node's `image` attribute may override it only for a global administrator; non-admins must leave it empty or match this string exactly, without tag normalisation or a different registry. It is not an image-store file. |
| `console_command` | absolute path, optional | Command for the console tab; default `/bin/sh`. |
| `cap_add` | list, optional | Only `NET_ADMIN`, `NET_RAW` or `SYS_ADMIN`, at most 8 entries. `SYS_ADMIN` is opt-in and weakens isolation inside the container. |
| `daemons` | list, optional | FRR daemons to enable: `zebra`, `bgpd`, `ospfd`, `ospf6d`, `ripd`, `ripngd`, `isisd`, `pimd`, `pim6d`, `ldpd`, `nhrpd`, `eigrpd`, `babeld`, `sharpd`, `pbrd`, `bfdd`, `fabricd`, `vrrpd`, `pathd`. At most 12 entries, no duplicates; every start rewrites `/etc/frr/daemons` as described above. |
| `config_path` | absolute path, optional | Where the node startup config is copied before each start, e.g. `/etc/frr/frr.conf`. Must match `^/[A-Za-z0-9_./-]{1,200}$` with no `..` segment. |
| `pull` | bool, optional | Default `true`. When `false`, a missing local image fails with a message telling the operator to `docker pull` it. |
| `ready_command` | list of strings, optional | In-container argv for a readiness probe, at most 8 elements. Element 0 must be an absolute path matching `^/[A-Za-z0-9_./+-]{1,255}$`; the rest are bounded plain arguments (`^[A-Za-z0-9_./:=+ -]{1,128}$`), so spaces are allowed inside one argument but quotes, shell metacharacters, newlines and NUL are not. Run with `docker exec` as separate argv entries, never through a shell. It runs before lab interfaces are attached, so it must not depend on lab link state. |
| `ready_timeout_seconds` | int, optional | `0`–`30`, default `10` when a probe is declared. Bounds the whole probe; a timeout fails the node start with the last output and does not leave an orphan fresh container. |

For a Docker node **ready** means the declared application probe passed, not
just that the container reached the running state. With `daemons` selected,
every selected name must appear in the probe's stdout (the FRR templates use
`/usr/bin/vtysh -c "show daemons"`); otherwise exit code 0 is enough. A Docker
node with no `ready_command` keeps the historical behaviour: ready as soon as
the container runs. The probe is non-blocking for setup: it runs before the
console and before any lab interface is attached, so a `ready_command` must not
depend on lab interface state (do not wait for an address, neighbor or route
learned from a lab link). `Ready` is still set only after both the probe
succeeds and every interface attach succeeds; a probe timeout fails the start
instead of leaving a half-ready node.

FRR console note: the stock FRR image does not ship an optional
`/etc/frr/vtysh.conf`. A console session can therefore print a missing-file
message for `vtysh.conf` followed by `processing failure 11` naming
`frr.conf`. Those two exact lines are benign upstream noise for this image:
the submitted config is applied by the daemons. Other error codes, rejected
config lines, or a running config that does not match the saved config still
require investigation. TeraLab does not inject `vtysh.conf` or filter the PTY
stream, so do not treat every `processing failure` message as safe.

ASAv/QEMU note: TeraLab starts QEMU with `-no-reboot`. An ASAv clone-detection
or licence reboot therefore exits QEMU and leaves the node `stopped` instead of
rebooting it. Address the vendor provisioning issue and start the node again;
use the C8000V template as the acceptance baseline. A `stopped` state alone
does not prove whether the guest reset, powered off, or QEMU failed — check the
console and agent logs before assigning a cause. The `-no-reboot` flag remains
in place.

FRR BGP note: FRR 10 with `frr defaults traditional` enables
`bgp ebgp-requires-policy` (RFC 8212) by default. A BGP session can be
Established while `show bgp summary` shows `(Policy)` and no prefixes are
exchanged until an inbound/outbound policy is configured or the config has
`no bgp ebgp-requires-policy`. In `address-family ipv4 unicast`, activate each
neighbor explicitly and declare the networks. See the
[FRR BGP policy example](examples/frr-bgp.yaml) and the
[FRR documentation](https://docs.frrouting.org/en/latest/bgp.html).

Templates saved by earlier TeraLab versions with `kind: docker` and no
`options.docker.image` are ignored by the current validator; add an `image` to
such a template to keep using it. The old builtin placeholder was the only
shipped case and has been updated.

Containers are created with `--network=none`, `--cap-drop=ALL` followed by a
fixed baseline of Docker's default capabilities, plus only the extras a
template lists in `cap_add`; `SYS_ADMIN` is not in the baseline and is granted
only when a template asks for it (FRR's zebra requires it). They also run with
`--security-opt=no-new-privileges`, Docker's default seccomp and AppArmor
profiles, `--pids-limit=1024`, and `--memory`/`--cpus` from the node. They are
never privileged, have no host mounts and use no Docker-managed network. Each
connected interface is a veth pair created by the agent and attached to the
node's lab bridge with a deterministic MAC; only lab bridges provide
connectivity. The container is created with an interactive TTY (`-i -t`), so an
image whose default command is a shell stays running; an image whose default
command exits immediately fails the start with its exit code and last log
lines.

An image that expects a capability outside this baseline must have it added to
the template's `cap_add` (the allowlist is bounded); `SYS_ADMIN` weakens
isolation inside the container even though the container remains namespaced.

Capability grants come from the administrator-authored template, never from a
node's image or a request field. Only global administrators can author
templates, select a custom container image and thereby combine that image with
the template's `cap_add` block (`NET_ADMIN`, `NET_RAW`, `SYS_ADMIN`). Editors and
other non-admins can only select an installed template and use its exact
default image. Use `SYS_ADMIN` only for images that genuinely need it, such as
FRR zebra.

The selected template `kind` must match the node `type` for every role. The API
enforces this on create, ordinary save, `.unl`/YAML import, YAML apply,
duplicate, snapshot restore, full-lab start and single-node start, and
re-resolves the template at start so later edits cannot bypass it. Malformed
image references and kind mismatches return 422; a valid but unauthorised
custom image returns 403 before any file write, network creation, UID
allocation, image pull or agent start. An empty node image inherits the
template default. Labs authored before this policy remain readable and
exportable, but a non-admin cannot author or start a legacy override: select
the template default or ask an administrator to perform the operation. The
agent additionally receives `template_image` (from the resolved template) and
`allow_image_override` (from the authenticated global role) as defence in
depth; no lab or client field can set them. A Docker node whose template has no
`options.docker.image` cannot start (422), because the agent requires that
metadata. Administrator-authored registries and tags remain trusted; pin a
digest (`@sha256:…`) in the template when immutable supply-chain references
are required.

A missing image is pulled during start, bounded to 45 s (the API call times
out at 60 s). The readiness probe is part of the same first-start budget: it
runs after the pull and `docker start` and may use up to
`ready_timeout_seconds` (10 s by default, 30 s at maximum). A slow pull plus a
full probe can therefore approach the 60 s API timeout. Pre-pull large images
to keep headroom. Set `ready_timeout_seconds` in a custom template to decrease
the budget (1–30 s; `0` selects the 10 s default) when the application starts
quickly, or raise it when slow daemons need more time, accepting the larger
share of the API timeout. The agent runs `docker` as root, but its service has
no access to a user Docker config (`ProtectHome=yes` masks `/root`), so pulls
are unauthenticated. Pre-pull private images on the host with
`sudo docker pull <reference>` before starting the node; the same command is
the reliable option for large images on slow registries or offline hosts. The
built-in `docker` template defaults to `alpine:3.20`; a global administrator
may override the image per node, or copy the template and pin your own
reference. For other roles, an administrator must add a template for a custom
image.

`Stop` preserves the container, so filesystem state survives stop → start
(unless the template image or owning lab changed, in which case the container
is replaced). `Wipe` removes the container, its veths and its run directory.
Containers are labelled `teralab.node` and `teralab.lab`; after an agent
restart, reconcile re-registers preserved containers and removes only labelled
orphans — unlabelled containers on the host are never touched.

The systemd unit adds `CAP_SYS_ADMIN` to the agent's existing `CAP_NET_ADMIN`
so the agent can enter the container network namespace and configure the veth
peer there (`nsenter`/`setns`); moving and attaching the link itself needs
`CAP_NET_ADMIN`. The containers themselves stay unprivileged.

TeraLab prefers Docker's sandbox key for both entering the container namespace
and moving the veth peer, so hosts with `kernel.yama.ptrace_scope=1` work
normally. If Docker does not expose a sandbox key, or exposes one outside
`/var/run/docker/netns/` or `/run/docker/netns/`, the engine falls back to the
container init PID; that path needs ptrace access to `/proc/<pid>/ns/net`, so
`kernel.yama.ptrace_scope=1` blocks interface attachment unless the operator
sets it to 0 (runtime `sysctl -w kernel.yama.ptrace_scope=0`, or a persistent
sysctl drop-in) or grants the agent `CAP_SYS_PTRACE` as a local exception.
Lowering yama weakens a host hardening setting. System → Engines reports Docker
availability and version.

### Lab deletion, restore and runtime slots

Moving a **stopped** lab to Trash now stops and wipes each engine node's
runtime before the file is renamed, snapshots are removed or trash metadata is
written. Only definitive agent 404s are treated as already clean; another agent
error aborts the delete with an explicit partial-cleanup message and leaves
topology/config live. Running labs are never deleted or killed; stopping alone
still preserves runtime state and its slot. Restoring from Trash brings back
the saved topology and startup configs with a fresh runtime — nodes must be
started again — and does not restore snapshots deleted at trash time. User
deletion with `delete_labs=true` follows the same path.

The default pool has 64 per-lab runtime slots. Slots leaked by older builds,
or by labs already in Trash before this release, are **not** auto-migrated:
after upgrading, an administrator should run maintenance reconcile once
(`POST /api/v2/maintenance/reconcile`) to reclaim them. The delete endpoint
never invokes that global reconcile.

## Host firewall (Docker hosts)

On hosts that run Docker, the `br_netfilter` module is loaded and
`net.bridge.bridge-nf-call-iptables=1` is set, so bridged IPv4 frames are
filtered by iptables. Docker's default `FORWARD` policy is `DROP` with accept
rules only for `docker0`. As a result, traffic between TeraLab lab bridges is
dropped even though ARP (0x0806) and CDP (LLC/SNAP) pass because they are not
IPv4. The symptom is confusing: interfaces stay `up/up`, LIN switches and CDP
neighbours appear, but ping and other IPv4 traffic between lab nodes fail.
This applies to every lab bridge, including bridges that carry docker-node
interfaces.

The installer enables `teralab-firewall.service`, which inserts one rule once:

```sh
iptables -I FORWARD 1 -i tl+ -o tl+ -j ACCEPT
ip6tables -I FORWARD 1 -i tl+ -o tl+ -j ACCEPT   # when ip6tables is available
```

The script applies the IPv4 rule always and the IPv6 one when `ip6tables`
exists, best effort. `tl+` matches only TeraLab lab bridges (their names all
start with `tl`), so Docker's `docker0` rules are untouched. The rule is
idempotent and survives service restarts via the systemd unit.

The unit executes the root-owned helper
`/usr/local/libexec/teralab/teralab-firewall`; `/opt/teralab/packaging/teralab/`
keeps the source copy only and is never the execution path. On a host installed
with `--no-systemd`, or to re-apply the rule after a firewall manager reloads
the `FORWARD` chain, run:

```sh
sudo /usr/local/libexec/teralab/teralab-firewall
sudo systemctl enable --now teralab-firewall.service   # systemd hosts
```

If you use a firewall manager (for example `ufw`, `firewalld`, or a custom
iptables restore script) that flushes or overwrites the `FORWARD` chain, make
sure it preserves this rule, or re-run the script or unit afterwards.

## Kernel same-page merging (KSM, optional)

KSM asks the kernel to merge identical anonymous memory pages across processes.
TeraLab runs many nodes from a handful of images, and QEMU nodes are the main
beneficiary: their guest RAM is anonymous and QEMU registers it as mergeable by
default (`-machine mem-merge=on`), so several nodes booted from the same image
share most of their memory once the KSM scanner runs. Only anonymous memory is
merged; file-backed image and container layers are page cache and are already
shared by the kernel.

KSM is **opt-in**: a default `install.sh` run does not touch it, and the demo
tier does not need it. Enable it when you run many similar nodes on a host that
is short on memory; QEMU nodes benefit most.

### Requirements

- kernel 6.4 or newer with `CONFIG_KSM` (`prctl(2)` `PR_SET_MEMORY_MERGE`,
  which systemd uses to mark a service's processes, arrived in 6.4)
- systemd 254 or newer (`MemoryKSM=`, documented in `systemd.exec(5)`)
- no cgroup setup is involved: systemd applies the setting per process, not
  through a cgroup file
- Docker Engine only if you run `kind: docker` nodes

Debian 13 ships kernel 6.12 and systemd 257, so it meets both.

The setting name is `MemoryKSM=` (capital `KSM`), not `MemoryKsm=`. systemd
rejects an unknown key with `Unknown key 'MemoryKsm' in section [Service],
ignoring.` and the drop-in silently does nothing, so check the key if you write
the drop-in by hand.

### Install

```sh
sudo packaging/teralab/install.sh --ksm                     # from a checkout
sudo /opt/teralab/packaging/teralab/apply-state.sh --ksm --package   # .deb install
```

For a source install, `/opt/teralab/packaging/teralab/install.sh --ksm` also
works from the installed tree.

`--ksm` is additive and idempotent: it changes nothing for the other options,
re-running it rewrites the same content, and a re-run without `--ksm` does not
remove an existing KSM setup. It writes:

| Path | Content |
|---|---|
| `/etc/systemd/system/teralab-ksm.service` | oneshot, `RemainAfterExit=yes`; sets `/sys/kernel/mm/ksm/run=1`, `pages_to_scan=4000`, `sleep_millisecs=50`; enabled and started |
| `/etc/systemd/system/docker.service.d/ksm.conf` | `[Service]` with `MemoryKSM=yes` |
| `/etc/systemd/system/teralab-agent.service.d/ksm.conf` | `[Service]` with `MemoryKSM=yes` |

The two drop-ins add only `ksm.conf` to their directories (created mode 0755);
other drop-ins there are left alone. `MemoryKSM=yes` marks the processes systemd
starts for that unit as mergeable; containers whose processes are started
through Docker/containerd are not automatically covered, so judge the result by
the counters below rather than by the configuration alone.

The installer runs `systemctl daemon-reload`, enables and starts
`teralab-ksm.service`, and prints the two notes below. It deliberately does
**not** restart Docker or the agent:

- The Docker drop-in is read the next time `docker.service` starts. **Restart
  Docker while no labs are running**:

  ```sh
  sudo systemctl restart docker
  ```

  The restart stops every running container. Start the lab again afterwards:
  container filesystems survive (a stop is not a wipe), but in-memory
  configuration and process state do not.
- The agent drop-in is applied the next time `teralab-agent.service` starts.
  Restarting the agent ends open consoles and interrupts node control, so do it
  when the lab is idle.

`--ksm` with `--no-systemd` (or on a host without `systemctl`) installs nothing
and warns, because the feature is entirely systemd-driven.

### Verify

```sh
cat /sys/kernel/mm/ksm/run                     # 1 while teralab-ksm.service is active
systemctl status teralab-ksm.service
systemctl cat docker.service | grep MemoryKSM          # drop-in is loaded
systemctl cat teralab-agent.service | grep MemoryKSM
cat /sys/kernel/mm/ksm/pages_shared /sys/kernel/mm/ksm/pages_sharing
```

`pages_shared` counts the distinct pages KSM keeps as one copy; `pages_sharing`
counts the additional mappings that point at them, i.e. the number of pages
saved (the kernel documents it as “how much saved”). Merge activity is visible
as `pages_sharing` growing while `pages_shared` grows more slowly, and the
memory saved is `pages_sharing × 4096` bytes. Both numbers stay at `0` until
several similar nodes have run for a while: the unit's `sleep_millisecs=50` and
`pages_to_scan=4000` are a deliberately gentle scan rate, and KSM only merges
pages it has scanned. A high `pages_unshared` means KSM is checking pages that
never merge, which wastes some effort; `pages_volatile` counts pages that change
too fast to merge, which is normal for a busy node.

If `systemctl cat` shows no `MemoryKSM=`, or the journal reports that
`MemoryKSM` is an unknown key for `teralab-agent.service`, the systemd on the
host is older than 254 and the drop-in has no effect.

### Caveats

- **Restarting Docker is disruptive.** It stops the containers of every running
  lab, so do it during a maintenance window with no labs up. KSM itself is
  already scanning after the unit starts; only the drop-in waits for the
  restart.
- **CPU cost.** KSM scans pages continuously and merges copy-on-write. It costs
  CPU on memory-heavy hosts; the unit's settings are a conservative compromise,
  and `pages_to_scan`/`sleep_millisecs` can be tuned in the unit's `ExecStart`.
- **Page-sharing side channel.** Deduplicated pages are shared, and a process
  can observe whether a page it owns is shared. That is a known timing side
  channel between processes, so deduplication is only appropriate inside one
  operator's trust domain. Do not enable KSM on a host that serves mutually
  untrusted paying tenants: any future multi-tenant paid tier must run without
  KSM or on separate hosts.
- **Opt-in and reversible.** Nothing else in TeraLab depends on KSM; disabling
  it only changes memory use.

### Disable

```sh
sudo systemctl disable --now teralab-ksm.service
sudo rm -f /etc/systemd/system/teralab-ksm.service \
    /etc/systemd/system/docker.service.d/ksm.conf \
    /etc/systemd/system/teralab-agent.service.d/ksm.conf
sudo systemctl daemon-reload
echo 2 | sudo tee /sys/kernel/mm/ksm/run           # stop scanning and unmerge shared pages
sudo systemctl restart docker                      # when no labs are running
```

`echo 2` stops the scanner and unmerges every shared page, which needs enough
free memory to make the copies; `echo 0` would only stop the scanner and leave
the merged pages in place.

The drop-in removal only takes effect for Docker and the agent after their next
restart, as above.

## Image upload troubleshooting

IOL/Dynamips images are commonly 100–300 MB. If an upload immediately fails with
“A multipart file field is required”, check the effective PHP limits:

```sh
php -i | grep -E 'upload_max_filesize|post_max_size'          # CLI
curl -s http://127.0.0.1/api/v2/system/settings | jq .data    # app limit
```

The installer sets 4G for Apache mod_php, PHP-FPM, and CLI. Re-run
`packaging/teralab/install.sh` after upgrading, or edit the
`99-teralab-uploads.ini` files and restart Apache/PHP-FPM. The app-level limit
is configurable in System → Settings (`max_upload_bytes`, default 2 GiB).

## Smoke test

```sh
curl -fsS http://127.0.0.1/api/v2/health
curl -fsS http://127.0.0.1/api/v2/version
systemctl status teralab-agent
```

The exact-commit live suite additionally creates a disposable two-VPCS lab and
validates a pcapng stream with `capinfos` and `tshark -n -r`, a browser capture
with live events and an automatic limit, and a desktop code+PKCE exchange. It
writes all pcapng files and evidence to a temporary directory outside the
repository and removes them on exit. `TERALAB_DUMPCAP`, `TERALAB_TSHARK`,
`TERALAB_CAPINFOS` and `TERALAB_CHROME` can point the harness at the installed
binaries when they are not on `PATH`.

See `docs/API.md` for the lab lifecycle and capture endpoints.

## Local deploy and live validation (maintainers)

The pre-merge live gate is a local process for maintainers. The tooling is
ordinary repository code: nothing is installed under
`/usr/local/libexec/teralab`, no sudoers rule is added, and the scripts are
not part of the `.deb`. Run the step that needs root with `sudo`:

```sh
sudo scripts/deploy-local.sh           # test, build, back up, reinstall, verify, stamp
sudo scripts/live-diagnostics.sh       # read-only host report
./scripts/live-check.sh --smoke        # live suite; writes evidence
./scripts/live-check.sh --verify "$(git rev-parse HEAD)"
```

For an HTTPS deployment with MCP enabled, add the optional MCP scenario with
`TERALAB_LIVE_MCP=1 TERALAB_LIVE_URL=https://<host> ./scripts/live-check.sh
--smoke`; the opt-in requires a passing `mcp` check in the recorded evidence
and fails hard when missing or failing. See [MCP](MCP.md#live-validation) for
certificate trust guidance and [Deployment on an existing host](MCP.md#deployment-on-an-existing-host)
for the Apache conffile/config reload implications.

`deploy-local.sh` refuses path overrides outside `--dry-run`, stops the
services to take one consistent backup under `/var/backups` (including the
persistent per-lab project working-copy store `$DATA/projects`; transient
`$DATA/project-uploads` sessions are TTL-scoped transfer state and deliberately
excluded), reinstalls the artifact with `--force-confold`, and runs the post-install checks (services,
health/version, UI, closed setup, security headers, install permissions,
`/opt/teralab` ownership, dpkg version). On success it writes
`live-deploy.json` and `deploy-<commit>.json` in the evidence directory
(outside the repository; `live-check` accepts `TERALAB_EVIDENCE_DIR`). A
failure prints the exact `--rollback <code-backup>` command and never restores
the database.

The stamp and evidence are user-owned and self-attested: `live-check --verify`
proves that a deploy and a suite run were recorded for the checked-out commit;
it is a process gate that catches stale or mismatched validation, not a
security boundary against the local developer. Record the candidate commit,
the evidence paths and this residual in the deployment record, and keep the
evidence out of the repository.

## Dependency audits

Maintainers run three dependency audits before a release:

```sh
(cd api && composer audit --locked --no-interaction)
(cd agent && go install golang.org/x/vuln/cmd/govulncheck@v1.10.0 &&
  "$(go env GOPATH)/bin/govulncheck" ./...)
(cd ui && npm ci --no-fund && npm audit --omit=dev && npm audit)
(cd helper && go list -m all)   # standard-library-only module; pinned toolchain
```

The first `npm audit` covers the production graph and must be clean. The second
covers the dev/test toolchain (`vite`, `vitest`, Playwright) and is enforced
too, so a new advisory fails CI rather than only appearing in a report.
`govulncheck` is pinned to v1.10.0; v1.1.4 panics on the Go 1.27 toolchain used
by CI. The `dependency-audit` CI job runs the same commands on every push and
pull request, and a weekly scheduled workflow repeats them so advisories
published between releases are noticed.

## Publishing a release

Maintainers publish a release and its APT repository update as follows:

1. Push an annotated tag matching `TERALAB_VERSION`:
   `vMAJOR.MINOR.PATCH` for a final release, or
   `vMAJOR.MINOR.PATCH-rcN` for a prerelease. CI attaches
   `teralab_<version>_amd64.deb` and its `.sha256` to a draft GitHub
   Release (a draft prerelease for `-rcN` tags).
2. Review the draft release and its assets.
3. Run the **Publish release** workflow (Actions → Publish release → Run
   workflow) with the tag as the `tag` input. The workflow validates the
   tag grammar, checks the release carries exactly one `.deb` and one
   `.sha256`, un-drafts the release, and dispatches
   `teralab-release-published` to `SavEvens/teralab-apt`. The APT
   publisher re-derives the suite from the release's prerelease flag
   (`-rcN` tags go to `trixie-prerelease`, final tags to `trixie`) and
   fails closed on drafts or tag/flag mismatches.
4. Verify the release is public and the APT publish run succeeded in
   `SavEvens/teralab-apt` Actions (usually about a minute).

Re-running the workflow is safe and idempotent: an already-published
release skips the undraft step and only the dispatch is retried. If the
undraft succeeded but the dispatch failed (for example an expired or
mis-scoped token), the release is public and the APT repository is stale:
re-run this workflow, or dispatch the tag manually in
`SavEvens/teralab-apt` (run its **Publish TeraLab APT Repository**
workflow with the tag, or send the `repository_dispatch` by hand). The
workflow never tries to un-publish a release automatically.

Token runbook: the dispatch uses the `APT_REPO_DISPATCH_TOKEN` secret in
`SavEvens/TeraLab`. It holds a fine-grained personal access token scoped
to `SavEvens/teralab-apt` only, with the **Actions: write** permission
and an expiry of at most 366 days. To rotate it, create a replacement
PAT with the same scope and replace the secret value under the same
name; no workflow change is needed. The manual fallback remains valid:
un-draft the release in the web UI and publish the tag in
`SavEvens/teralab-apt` as above.

## Uninstall

For a `.deb` install, purge the package:

```sh
sudo apt-get purge teralab
```

Purge removes the package files, conffiles, units, the Apache configuration,
the runtime directory and the generated KSM unit and drop-ins. It keeps
`/var/lib/teralab` (labs, images, database) and `/etc/teralab` (including
`agent.secret` and `setup.token`) so a reinstall continues where you left off.
Delete those two directories by hand only if you intend to lose the labs and
the database.

For a source install, stop the units and remove the TeraLab-owned paths. This
deletes `/var/lib/teralab` (labs, images, database) and `/etc/teralab`
(config, agent secret and setup token); back them up first if you may want
them later:

```sh
sudo systemctl disable --now teralab-agent teralab-firewall
sudo systemctl disable --now teralab-ksm 2>/dev/null || true   # only with --ksm
sudo rm -rf /opt/teralab /etc/teralab /var/lib/teralab
sudo rm -f /etc/apache2/conf-available/teralab.conf \
    /etc/apache2/conf-enabled/teralab.conf \
    /etc/php/8.4/fpm/pool.d/teralab.conf \
    /usr/local/libexec/teralab/teralab-firewall \
    /usr/local/libexec/teralab/fpm-socket-acl \
    /etc/systemd/system/php8.4-fpm.service.d/10-teralab-socket-acl.conf \
    /etc/systemd/system/teralab-agent.service \
    /etc/systemd/system/teralab-firewall.service \
    /etc/systemd/system/teralab-ksm.service \
    /etc/systemd/system/docker.service.d/ksm.conf \
    /etc/systemd/system/teralab-agent.service.d/ksm.conf \
    /etc/systemd/system/teralab-agent.service.d/10-teralab-identity.conf
sudo systemctl daemon-reload
sudo systemctl reload php8.4-fpm 2>/dev/null || true
sudo iptables -D FORWARD -i tl+ -o tl+ -j ACCEPT 2>/dev/null || true
sudo ip6tables -D FORWARD -i tl+ -o tl+ -j ACCEPT 2>/dev/null || true
```

If you enabled KSM with `--ksm`, the scanner stays on until you disable it; see
[Disable](#disable) to stop it and unmerge shared pages.

Never delete `/var/lib/teralab` unless you intend to remove labs and images.
