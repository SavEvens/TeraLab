<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Remote MCP server

TeraLab ships an optional remote Model Context Protocol (MCP) server inside the
existing API process at `/mcp`. It uses Streamable HTTP with single JSON
responses and speaks the stateless **`2026-07-28`** revision (one POST per
JSON-RPC message, no protocol session, no GET stream and no server-initiated
messages).

- The server is **disabled by default**. `POST /mcp` returns 404 until
  `TERALAB_MCP_ENABLED=1` (or `'mcp_enabled' => true` in
  `/etc/teralab/config.php`) is set and the services are reloaded.
- MCP clients authenticate with an existing TeraLab API bearer token
  (`Authorization: Bearer tl_…`). Browser cookies and CSRF headers are never
  accepted on `/mcp`, and tokens keep their existing `read` / `write` scopes,
  expiry, revocation and per-lab roles.
- Every tool effect is an allowlisted in-process request back through the real
  REST routes and middleware. MCP does not bypass authorization, template
  policy, stopped-lab checks, revisions or audit.
- There is no telemetry or phone-home. Local audit rows and aggregate counters
  are available to administrators.

## Enable and configure

Environment variables (all also work as keys in `/etc/teralab/config.php`):

| Environment variable | Config key | Default | Meaning |
|---|---|---|---|
| `TERALAB_MCP_ENABLED` | `mcp_enabled` | `0` / false | Enable `/mcp` |
| `TERALAB_MCP_ALLOWED_ORIGINS` | `mcp_allowed_origins` | empty | Comma-separated explicit browser Origin allowlist (for example `https://client.example`). Wildcards are ignored. Native clients usually send no `Origin`. |
| `TERALAB_MCP_ALLOWED_HOSTS` | `mcp_allowed_hosts` | loopback (`localhost`, `127.0.0.1`, `[::1]`) | Comma-separated Host allowlist for the public hostname; set this for any non-loopback deployment. |
| `TERALAB_MCP_DISABLED_TOOLS` | `mcp_disabled_tools` | empty | Comma-separated tool names to hide from the catalog |
| `TERALAB_MCP_DISABLED_GROUPS` | `mcp_disabled_groups` | empty | Comma-separated groups (`templates`, `labs`, `lifecycle`, `runtime`, `jobs`, `projects`) to hide |
| `TERALAB_MCP_MAX_BODY_BYTES` | `mcp_max_body_bytes` | `1048576` | Maximum POST body size |
| `TERALAB_MCP_MAX_FILE_BYTES` | `mcp_max_file_bytes` | `262144` | MCP per-file upload/draft cap (256 KiB) |
| `TERALAB_MCP_RATE_LIMIT_MAX` | `mcp_rate_limit_max` | `120` | MCP calls allowed per token/client-address window |
| `TERALAB_MCP_RATE_LIMIT_WINDOW` | `mcp_rate_limit_window` | `60` | Rate-limit window in seconds |

Example `/etc/teralab/config.php` additions:

```php
return [
    'mcp_enabled' => true,
    'mcp_allowed_hosts' => ['lab.example.test'],
    'mcp_allowed_origins' => ['https://lab.example.test'],
];
```

## TLS and reverse proxies

Remote MCP requires HTTPS. Plain HTTP is accepted only from loopback addresses
(`127.0.0.1` / `::1`) for local development. The existing Apache template
passes direct TLS state and forwards `Authorization` to PHP-FPM; behind a
TLS-terminating edge, forward `X-Forwarded-Proto: https` from an address listed
in `TERALAB_TRUSTED_PROXIES` (see [TLS and cookies](INSTALL.md#tls-and-cookies)).
The MCP endpoint validates `Origin` when present against
`TERALAB_MCP_ALLOWED_ORIGINS`; it never emits wildcard CORS.

The shipped Apache configuration maps the exact path `/mcp` to the existing
API front controller, so no new service or port is opened. Reload Apache and
PHP-FPM after changing configuration.

The browser assistant's built-in MCP calls do not cross a network socket: they
use an explicit server-only in-process invocation and therefore are not subject
to the public `Host`/`Origin`/HTTPS transport allowlists above. They still run
the same MCP protocol/auth/scope/tool-policy/rate-limit/inner-REST RBAC path and
record the resolved browser client address in audit/rate limits. External
`/mcp` clients and the public route retain all transport, token and role checks
described here; remote MCP servers keep their own configured transport policy.

## Tokens

Create a token in **System → API tokens** or with the REST API, for example:

```sh
curl -b jar -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' \
  -d '{"name":"mcp-readonly","scopes":["read"]}' \
  http://127.0.0.1/api/v2/system/tokens
```

A `read` token sees only read-only tools and resources (including
`project_validate`); a `write` token sees mutating tools, still bounded by the
user's global role and per-lab permissions. Revocation applies on the next
call. Tokens never appear in tool arguments, URLs, results, resources, audit
records or errors. Use short-lived, narrowly scoped tokens for remote clients.

## Client connection

MCP clients need support for Streamable HTTP, the `2026-07-28` revision and a
custom `Authorization` header. OAuth discovery is not implemented; OAuth-only
connectors need a future bridge. The endpoint accepts these headers on POST:

```text
Authorization: Bearer tl_...
Content-Type: application/json
Accept: application/json, text/event-stream
MCP-Protocol-Version: 2026-07-28
Mcp-Method: server/discover
```

`Mcp-Name` is also required on `tools/call`, `resources/read`, and other
methods whose body names a subject; the SDK refuses a missing or mismatched
`MCP-Protocol-Version`, `Mcp-Method`, `Mcp-Name` or mirrored `Mcp-Param-*`
header with JSON-RPC `-32020`. GET and DELETE return 405; notifications return
202 with no body; all normal tool/resource calls return
`Content-Type: application/json` (no SSE). `subscriptions/listen` is explicitly
rejected with HTTP 404 and JSON-RPC `-32601` by a narrow PSR-15 transport
policy using the SDK's documented middleware hook; the SDK protocol kernel
still owns all other parsing, header validation and method dispatch, and no
SSE subscription or server-initiated message can be opened. Legacy
`initialize` handshakes are refused with `-32022` because this endpoint is
modern-era only.

Manual discovery check:

```sh
curl -sS https://lab.example.test/mcp \
  -H "Authorization: Bearer $TL_TOKEN" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'MCP-Protocol-Version: 2026-07-28' \
  -H 'Mcp-Method: server/discover' \
  -d '{"jsonrpc":"2.0","id":1,"method":"server/discover","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

Tool call example:

```sh
curl -sS https://lab.example.test/mcp \
  -H "Authorization: Bearer $TL_TOKEN" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'MCP-Protocol-Version: 2026-07-28' \
  -H 'Mcp-Method: tools/call' \
  -H 'Mcp-Name: list_labs' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_labs","arguments":{},"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}'
```

## Tool catalog

Successful tool results carry `structuredContent` plus a JSON text copy with
`ok`, `summary`, `data`, `warnings`, `pagination`, `actions` and `operation`.
Domain and API failures are tool execution errors (`isError: true`) with a
structured `error` envelope (`code`, `message`, `http_status`, `retryable`,
`details`) and no stacks, host paths, tokens or request bodies. Destructive
tools require an exact confirmation argument derived from current server
state. Annotations mark read-only/destructive/idempotent hints, but
authorization never relies on annotations.

### Discovery and labs

| Tool | Mode | Purpose |
|---|---|---|
| `list_templates` | R | List compact template summaries, with optional `kind`, `query`, `limit` (1–100) and opaque `cursor` |
| `get_template` | R | Template defaults, options, capability limitations, image requirements, config delivery and readiness semantics; no host paths |
| `list_labs` | R | Access-filtered lab summaries with `query`, `tag`, pagination |
| `get_lab` | R | Lab metadata, revision, warnings, project state, counts and workflows |
| `get_lab_topology` | R | Flat nodes/interfaces/networks/links; configs excluded unless `include_config=true` and then bounded |
| `get_lab_runtime` | R | Node state, readiness, last activity and available usage (control-plane ids only) |
| `get_node_status` | R | One node's state, readiness, usage/error details |
| `get_job` | R | Recorded operation type/state/progress/result/error with existing ownership rules |

### Lifecycle and destructive controls

| Tool | Mode | Purpose |
|---|---|---|
| `start_lab`, `stop_lab` | W | Synchronous whole-lab start/stop; returns a recorded job id with `pollable: false` |
| `wipe_lab` | D | Stop and erase runtime state; requires `confirm_name` matching the lab name |
| `start_node`, `stop_node` | W | Synchronous single-node start/stop |
| `wipe_node` | D | Erase one node's runtime state; requires `confirm_node` matching node name or id |
| `delete_lab` | D | Move a lab to the trash (not permanent purge); requires `confirm_name`, optional matching `revision` |

### Labs-as-Code projects

One file per upload; no ZIP or archive input. Paths are logical relative
forward-slash paths; traversal, archives and invalid UTF-8 are rejected.

| Tool | Mode | Purpose |
|---|---|---|
| `project_upload_begin` | W | Start an owner-bound temporary upload session |
| `project_upload_file` | W | Upload one UTF-8 file (bounded by `TERALAB_MCP_MAX_FILE_BYTES`, optional SHA-256) |
| `project_upload_complete` | W | Freeze the upload and report manifest/root candidates |
| `project_upload_abort` | W | Delete the upload session |
| `project_validate` | R | Validate a completed upload or saved `lab_id`+`project_revision` without writing a lab |
| `project_import` | W | Create a lab from a completed upload and store its working copy |
| `project_get` | R | Stored project manifest, file tree, revisions and staleness |
| `project_read_file` | R | Read one stored file with explicit byte (`byte_offset`/`byte_limit`) or line (`line_start`/`line_end`/`line_byte_offset`) truncation metadata; line continuations return `nextLine`/`nextLineByteOffset` for lossless reconstruction |
| `project_save_file` | W | Add/replace a draft file with expected `project_revision` (409 when stale) |
| `project_delete_file` | D | Delete a draft file; requires exact `confirm_path` and `project_revision` |
| `project_replace` | D | Atomically replace working copy from a completed upload; requires `project_revision` and `confirm_replace` matching lab name or id |
| `project_apply` | D | Compile/apply a saved revision or upload to a stopped lab; requires lab `revision`, exactly one source, and `confirm_apply` matching lab name or id |

`project_validate` requires a `read` token and keeps the existing editor-role
precondition. Resolved output is summary-first: `include_resolved=true` is
bounded by a strict response cap; when it would exceed the cap the resolved
representation is replaced by explicit truncation metadata and a warning to
read saved files with `project_read_file`.

### Conditional topology and impairment tools

The v1.7 plan makes link-impairment tools conditional on a REST contract, and
granular topology editing conditional on atomic REST endpoints. This base tree
has no tracked link-impairment or granular topology REST endpoints, so the
server ships **without** `get_link`, `configure_link_impairment`, or granular
node/link CRUD tools. `teralab://server/info` reports
`linkImpairmentAvailable: false`. Those tools can be added later without
changing the transport or gateway boundary.

## Resources

| Resource | Purpose |
|---|---|
| `teralab://server/info` | Version, protocol revision, features, limits and link-impairment availability; no secrets or host paths |
| `teralab://guides/lifecycle` | Stopped-lab apply, stop vs wipe, readiness and synchronous timeout behavior |
| `teralab://guides/projects` | Project workflow, explicit IDs, allocations, per-file upload/no ZIP, validate/import/edit/apply |
| `teralab://guides/errors` | Error categories, confirmations and recovery |
| `teralab://templates` | Generated template catalog from the existing repository |
| `teralab://templates/{templateId}` | One template's structured properties and capabilities |
| `teralab://labs/{labId}/project` | Stored project manifest/tree/revisions for an authorized lab |

Resources are read-only and require a `read` scope token. There are no
resource subscriptions in v1.7.

## Security and operations

- HTTPS is required except on loopback development addresses; browser `Origin`
  values must exactly match `TERALAB_MCP_ALLOWED_ORIGINS` (no wildcard CORS).
  `Host` is validated against `TERALAB_MCP_ALLOWED_HOSTS` when present.
- Cookies and CSRF are never accepted on `/mcp`. The inner REST dispatch strips
  cookies and preserves only the in-memory bearer header; `/mcp` is excluded
  from the gateway allowlist to prevent recursion. The original client address
  is carried through a trusted in-process value for inner audits, not through
  client-supplied forwarding headers.
- Tool calls are rate-limited per token/client address using the existing
  rate-limit storage; decisions and reservations are atomic so parallel calls
  cannot exceed the cap, and rate-limit responses return 429 with `Retry-After`.
- Outer audit rows (`mcp.tool`, `mcp.rate_limit`) record actor, client address,
  tool name, outcome, duration, request id and lab/project ids/error code only.
  Tokens, raw configs, file contents, console output and arbitrary arguments
  are never logged. Inner REST calls keep their own audit rows.
- `GET /api/v2/system/mcp/metrics` (administrator-only) returns recent local
  counts, outcomes, latency, error/timeout and rate-limit aggregates under
  `data`. There is no remote reporting or telemetry.
- Console, token/user administration, settings, backup/restore, image
  deletion, template mutation and broad host logs are deliberately excluded
  from the initial MCP tools. Synchronous lifecycle calls are not a background
  queue: after a client/proxy timeout, inspect lab/node state before retrying a
  mutation.

## Troubleshooting

- **404 on `/mcp`**: MCP is disabled or Apache has not reloaded the `/mcp`
  mapping. Check `TERALAB_MCP_ENABLED=1` and the installed
  `/etc/apache2/conf-available/teralab.conf`.
- **401 on `/mcp`**: missing, expired or revoked bearer token. Cookies do not
  authenticate `/mcp`.
- **403 on `/mcp`**: plain HTTP from a non-loopback address, an unlisted
  `Origin` or `Host`, or insufficient editor/admin role on the inner REST
  route.
- **-32020**: `MCP-Protocol-Version`, `Mcp-Method` or `Mcp-Name` is missing or
  disagrees with the JSON-RPC body.
- **-32022**: the endpoint serves only `2026-07-28`; a legacy `initialize`
  client needs a modern client.
- **429**: MCP rate limit reached; wait for `Retry-After`.
- **Tool error `lab_must_be_stopped`**: stop the lab before `project_apply`.

## Deployment on an existing host

The canonical local deployment (`sudo scripts/deploy-local.sh`, with labs
stopped) builds and installs the Debian package with
`apt-get install --reinstall -o Dpkg::Options::=--force-confold`, backs up
`/etc/teralab` and runtime data, and starts `php8.4-fpm`, `apache2` and
`teralab-agent`; it does not run `live-check.sh` and does not configure TLS.
Two host-owned inputs need attention on an upgrade:

- `/etc/apache2/conf-available/teralab.conf` is a dpkg conffile. On an existing
  host `--force-confold` preserves the old file, and package `postinst` runs
  `apply-state.sh --package`, which deliberately leaves dpkg conffiles
  untouched. The packaged `/etc/apache2/conf-available/teralab.conf` conffile
  is the rendered file, while the copy installed at
  `/opt/teralab/packaging/teralab/teralab.apache.conf` is the unrendered
  template. To reconcile the installed conffile, substitute `@ROOT@` with
  `/opt/teralab` from that template (or apply the equivalent directives with
  owner approval) so `/mcp`, `CGIPassAuth`,
  `SetEnvIfNoCase ^Authorization$` and the `/mcp` TLS-state `LocationMatch`
  are present, then run `apache2ctl -t` and reload Apache
  (`systemctl reload apache2`, or restart if a reload is not sufficient). A
  fresh package install receives the rendered conffile; source-mode
  `apply-state.sh` renders it directly and reloads.
- `/etc/teralab/config.php` is not shipped or overwritten by the package or
  deploy helper. Add `mcp_enabled`, allowed hosts/origins and any tool/limit
  settings there (or in the PHP-FPM environment), then reload
  `php8.4-fpm` after FPM-environment changes (and reload/restart Apache for
  Apache configuration changes). The deploy helper's post-install health/UI
  checks do not probe `/mcp`; TLS termination or an edge proxy with trusted
  `X-Forwarded-Proto` and a certificate trusted by curl/Node/Chromium must be
  supplied by the operator before the TLS live check. `deploy-local.sh` uses
  `TERALAB_LIVE_URL` for its own health/UI checks and honours curl trust for
  HTTPS, but it never provisions a certificate or vhost.

## Live validation

The live smoke check can include an optional MCP scenario. With the feature
enabled on the target host and an HTTPS URL trusted by curl, Node and Chromium
(or a loopback development URL), run:

```sh
TERALAB_LIVE_MCP=1 TERALAB_LIVE_URL=https://lab.example.test \
TERALAB_ADMIN_PASSWORD_FILE=/path/to/admin.password \
./scripts/live-check.sh --smoke
```

The deterministic tool schema snapshot is stored at
`api/tests/fixtures/mcp-tool-schemas.json` and asserted against `tools/list` by
the API tests. TLS-enabled live validation uses the same `TERALAB_LIVE_URL`
with an `https://` base; curl trusts `CURL_CA_BUNDLE`, Node trusts
`NODE_EXTRA_CA_CERTS`, and Chromium must trust the test certificate (or use a
certificate already installed on the host). Plain loopback HTTP exercises the
protocol locally but does not satisfy the TLS acceptance check.

The optional scenario creates a read-only API token through the admin session,
calls `server/discover`, `tools/list`, `resources/list`,
`resources/read` (`teralab://server/info`) and `tools/call` (`list_labs`)
over the configured base URL, verifies a read-only token cannot call a write
tool, revokes the token, and confirms the next MCP call is rejected. It never
writes the token to evidence or logs. When `TERALAB_LIVE_MCP=1` is set, the
smoke details and live evidence must contain a passing `mcp` check:
`live-check.sh` fails hard if the check is missing or fails, and
`live-check.sh --verify` with `TERALAB_LIVE_MCP=1` rejects evidence without
that passing check. If the URL uses a private CA, point curl
and Node at it with `CURL_CA_BUNDLE` and `NODE_EXTRA_CA_CERTS` and ensure the
browser trusts the test certificate, or use a certificate the host already
trusts. Representative interactive clients (MCP Inspector, OpenCode, Claude
Code and others with custom Authorization headers) are validated separately
against the same HTTPS endpoint; OAuth-only connectors are documented
unsupported until a bridge exists.
