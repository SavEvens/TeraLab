<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab API

This is the PHP 8.4 control-plane API. It is an API v2 service built on Slim 4
and is developed alongside the legacy UNetLab application.

## Configuration

The API reads `/etc/teralab/config.php` when present. The file must return an
array:

```php
<?php
return [
    'root' => '/opt/teralab',
    'data_dir' => '/var/lib/teralab',
    'labs_dir' => '/var/lib/teralab/labs',
    'db_path' => '/var/lib/teralab/database.sdb',
    'cookie_secure' => true,
    'session_ttl' => 3600,
    'environment' => 'production',
];
```

Set `TERALAB_CONFIG` to load a different file. Environment variables override
the file:

| Variable | Default | Purpose |
|---|---|---|
| `TERALAB_CONFIG` | `/etc/teralab/config.php` | Optional config file |
| `TERALAB_ROOT` | `/opt/teralab` if present, else repository root | Product root |
| `TERALAB_DATA_DIR` | `/var/lib/teralab` | Runtime state directory |
| `TERALAB_DB` | `$TERALAB_DATA_DIR/database.sdb` | SQLite database |
| `TERALAB_LABS` | `$TERALAB_DATA_DIR/labs` | Lab search root |
| `TERALAB_COOKIE_SECURE` | `1` | Secure session cookie |
| `TERALAB_SESSION_TTL` | `3600` | Session lifetime in seconds |
| `TERALAB_ENV` | `production` | Environment label |
| `TERALAB_AGENT_SOCKET` | `/run/teralab/agent.sock` | Privileged agent socket |
| `TERALAB_AGENT_SECRET_FILE` | `/etc/teralab/agent.secret` | Agent bearer secret |
| `TERALAB_CONSOLE_PATH` | `/ws/console` | Same-origin serial console path |
| `TERALAB_CONSOLE_VNC_PATH` | `/ws/vnc` | Same-origin VNC console path |
| `TERALAB_CONSOLE_TCP_PATH` | `/ws/tcp` | Engine TCP console path |
| `TERALAB_CAPTURE_PATH` | `/ws/capture` | Same-origin browser capture WebSocket proxy |
| `TERALAB_CAPTURE_STREAM_PATH` | `/capture/stream` | Same-origin raw pcapng stream proxy |

The desktop exchange path is fixed at
`/api/v2/capture/desktop/exchange`; it is not client-configurable.

## Development

```sh
composer install
composer lint
composer stan
composer test

TERALAB_DATA_DIR=/tmp/teralab-api \
TERALAB_LABS=/tmp/teralab-api/labs \
TERALAB_COOKIE_SECURE=0 \
php -S 127.0.0.1:8090 -t public public/index.php
```

The first request path to use is `GET /api/v2/health`, then `POST /api/v2/setup`
to create the administrator.

## Node lifecycle

Node start, stop, wipe, status, and console access are delegated to the
privileged Go agent. The web tier never launches QEMU itself.

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/api/v2/labs/{id}/nodes/{node}/start` | Start one lab node |
| `POST` | `/api/v2/labs/{id}/nodes/{node}/stop` | Stop one lab node |
| `POST` | `/api/v2/labs/{id}/nodes/{node}/wipe` | Stop and delete one lab node's state |
| `GET` | `/api/v2/labs/{id}/nodes/{node}/status` | Read one node's agent state |
| `POST` | `/api/v2/labs/{id}/nodes/{node}/console` | Issue a console token and path |
| `POST` | `/api/v2/labs/{id}/networks` | Create lab bridges |
| `POST` | `/api/v2/labs/{id}/networks/cleanup` | Remove lab bridges |
| `POST` | `/api/v2/maintenance/reconcile` | Reconcile orphaned resources |
| `GET` | `/api/v2/engines` | Engine availability |
| `GET` | `/api/v2/docker/images` | Locally pulled container images (Inspector suggestions) |
| `GET` | `/api/v2/images` | List images |
| `POST` | `/api/v2/images` | Upload an image (multipart `file`) |
| `POST` | `/api/v2/images/import` | Admin: scan/adopt a legacy addons tree (`/opt/unetlab/addons`) |
| `GET` | `/api/v2/images/{id}` | Image metadata |
| `DELETE` | `/api/v2/images/{id}` | Delete an unused image |

`POST`, `PUT`, and `DELETE` requests require the session cookie and the
`X-CSRF-Token` header. Console tokens are short-lived and bound to one node.

## Images

Uploads are streamed to a temporary file, checked for size and magic
(qcow2 `QFI\xfb`, ISO 9660 `CD001`, ELF for IOL/Dynamips), inspected by the
agent's `qemu-img`, hashed with SHA-256, and moved into
`/var/lib/teralab/images/<kind>/<id>/` with a `meta.json`. Identical content is
idempotent. Invalid uploads never create a database row, and deleting an image
that a running node uses is refused.

`POST /api/v2/images/import` (administrator only) adopts images that already
exist on the host. With `dry_run: true` it scans `root` (default
`/opt/unetlab/addons`, layout `qemu/<folder>/`, `iol/bin/*.bin`,
`dynamips/*.image|*.bin`) and reports references, template suggestions, and
unreadable or duplicate files. A real import creates a symlink inside
`/var/lib/teralab/images/<kind>/<id>/` that points at the existing file,
registers the row with `external = 1`, and never copies or moves the addon.
`iourc` and licence files are never registered. The same workflow is
available offline as root with
`packaging/teralab/import-legacy.php --legacy-addons[=/opt/unetlab/addons]`
(`--legacy-db` becomes optional when `--legacy-addons` is used).

`nodes/console` returns `kind` (`telnet` or `vnc`) and `ws_path`. For VNC it
also returns the generated VNC `password` for the browser client.

Browsers cannot reach the agent's loopback WebSocket or VNC ports directly.
Proxy both paths with the Apache snippet in `etc/teralab-console.conf`:
`/ws/console` maps to `ws://127.0.0.1:8091/ws`, `/ws/vnc` to
`ws://127.0.0.1:8091/vnc`, and `/ws/tcp` to `ws://127.0.0.1:8091/tcp` for
engines such as Dynamips that expose a TCP console. Tokens travel in
`Sec-WebSocket-Protocol`, never in a URL or query string.

## Live captures

`POST /api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures` opens a live
pcapng capture on one stored, connected interface. It uses the same lab-editor,
CSRF and bearer-write rules as consoles; the `index` is a zero-based stored
interface position and the agent node id is always derived server-side. With
`delivery: "desktop"` and a helper-provided launch id/challenge the response
contains only a single-use launch code and the fixed exchange path. Otherwise
it contains a one-shot stream capability, the public `/capture/stream` header
transport and the `/ws/capture` WebSocket path with its
`teralab.capture.<capability>` subprotocol.

`DELETE /api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures/{capture}`
stops a capture; the agent also verifies the owning user. The narrow public
`POST /api/v2/capture/desktop/exchange` accepts only a launch code and PKCE
proof from the loopback helper (HTTPS required except on loopback development
servers), and returns no browser capability.

PHP never handles capture bytes and never holds a worker for a stream: the raw
pcapng and browser WebSocket are served by the agent's loopback gateway
through the same-origin proxies `/capture/stream` and `/ws/capture`. See
`docs/API.md` for the request options, limits, event envelope and error table.

The legacy `html/api.php` entry point loads this application and serves both
`/api/v2/*` and the v1 compatibility routes (`/api/auth`, `/api/status`,
`/api/folders`, `/api/labs`). The production layout expects `/opt/teralab`
and a `/opt/unetlab` compatibility symlink; runtime state defaults to
`/var/lib/teralab`. Create the layout as root with
`scripts/setup-runtime-paths.sh --root /opt/teralab`.

## Boundaries

- This service does not run engines or shell commands.
- Privileged engine and networking operations belong to the Go agent.
- Research notes and test records are not part of this repository.
