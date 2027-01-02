<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab API quick reference

The API is JSON-only under `/api/v2`. The OpenAPI 3.1 draft is in
`docs/openapi.yaml`. State-changing requests require the
session cookie and `X-CSRF-Token` (returned by setup, login, guest entry, and
`/auth/me`). The legacy v1 adapter is **disabled by default**; see
[v1 compatibility](#v1-compatibility).

## Responses and errors

All API responses, including v2 JSON errors, keep the security headers
`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
`Referrer-Policy: no-referrer`,
`Permissions-Policy: geolocation=(), camera=(), microphone=()`,
`Content-Security-Policy: default-src 'none'; frame-ancestors 'none'` and
`Cache-Control: no-store`, plus a non-empty `X-Request-Id`. Normal responses
and error responses (`401`, `403`, `404`, `422`, `429`, `500`, …) preserve
those headers. V2 JSON errors use `Content-Type: application/json;
charset=utf-8` and the envelope
`{code, status: "error", message, details, request_id}`.

## AI assistant and AI & MCP settings

The optional read-only editor assistant is disabled by default. Its interactive
answers default to 4096 output tokens (explicit `ai_max_output_tokens` /
`TERALAB_AI_MAX_OUTPUT_TOKENS` overrides remain honored; model probes stay at 16
tokens and generation/fault keep separate budgets), are requested in Markdown
and rendered as escaped safe Vue nodes (no raw HTML, images or unsafe links).
Provider length finish_reason or the 64 KiB server cap is reported truthfully
through additive `truncated`/`truncation_reason` response metadata and a UI
incomplete-answer note; complete answers stay `truncated: false`. See
[AI-ASSISTANT.md](AI-ASSISTANT.md) for administrator-approved model/MCP
configuration, the shared admin provider registry
(`/api/v2/ai/providers`, `/api/v2/ai/models` on-demand model discovery and
strict per-request egress for HTTP/HTTPS public endpoints or admin-confirmed
target-specific RFC1918/IPv6 ULA literal origins persisted in SQLite), the
dedicated **System → AI & MCP** tab with the admin **Manage providers** modal,
write-only session-scoped credentials, exact
saved-revision pinning, read-only MCP tool boundaries, context exclusions and
the API routes `/api/v2/ai/settings`, `/api/v2/ai/enabled`, `/api/v2/ai/test`,
`/api/v2/labs/{id}/ai/assistant` and `/api/v2/labs/{id}/ai/context`.
The server-wide AI runtime switch is the admin session+CSRF route
`PUT /api/v2/ai/enabled` (strict boolean `{"enabled": true|false}`, stored in
SQLite, no config/environment edit or reload, no outbound call). A saved
override always wins over the `TERALAB_AI_ENABLED`/`ai_enabled` default,
including a saved `false` overriding a true default; with no override the
existing default applies. Disabling leaves settings/provider management
available but makes every AI operation fail closed with 409 and zero transport,
without changing MCP enablement, credentials or outbound target policy.
Model-provider API keys are optional for keyless self-hosted endpoints: absent
or explicitly cleared keys omit the `Authorization` header entirely, while
blank input keeps an existing target-bound key until clear or target switch.
The built-in MCP server grants signed-in non-guest browser sessions a lazy
automatic read-only session credential for basic assistant/Test MCP without a
manual token; it is used through the real in-process MCP and REST RBAC path,
never listed/returned, never accepted by public `/mcp` or ordinary bearer REST,
never used for remote MCP or Generate a Lab / Inject a Fault write workflows,
and stops on logout/session revocation/password change/inactivity. Manual
built-in tokens remain honored and invalid manual tokens are never bypassed.
`mcp_auth.builtin_read_only_eligible` records stable built-in/non-guest
identity eligibility, while `builtin_read_only_automatic` and
`automatic_read_only_active` are true only when both effective runtime AI and
MCP are enabled; disabled features report unavailability and issue no token.

The Labs list **Generate a Lab** workflow uses the same foundation with a
write-capable token and editor role: `/api/v2/ai/generate/chat`, proposal
preview/source/revise/import/discard endpoints under
`/api/v2/ai/generate/proposals/{id}`. Proposals stay inert until exact
proposal/manifest hashes are confirmed, imports are idempotent and reconciled
on timeout, and the resulting lab is stopped with its editable YAML project
working copy. See [AI-ASSISTANT.md](AI-ASSISTANT.md#generate-a-lab-labs-list).

The editor AI Assistant also offers **Inject a Fault** practice challenges for
labs with a fresh composed `teralab.io/v2` working copy:
`/api/v2/labs/{id}/ai/faults/options`, `/api/v2/labs/{id}/ai/faults/preview`
and `/api/v2/ai/faults/proposals/{id}` (preview/reveal/files/import/discard).
Faults are deterministic allowlisted recipe/line transformations applied to a
separate stopped practice copy; the source lab and its working copy are never
mutated. Review mode shows exact changes before confirmation; Surprise mode
hides recipe/target/change details until an explicit reveal and never sends or
logs them. See [AI-ASSISTANT.md](AI-ASSISTANT.md#inject-a-fault-editor-practice-challenges).

## Health

`GET /api/v2/health` is public. It answers 200 with `status`, `version`,
`time`, and three flag blocks that the sign-in page reads. The exact PHP and
OS versions are deliberately absent: they are served only by the administrator
endpoint `GET /api/v2/system/status` (see [Networks, engines,
images](#networks-engines-images)).

```json
{
  "status": "ok",
  "version": "1.7-dev",
  "time": 1795000000,
  "setup": { "required": false },
  "demo": { "enabled": true, "landing": "demo", "templates": ["vpcs"] },
  "turnstile": { "enabled": true, "site_key": "3x00000000000000000000FF", "test_keys": false }
}
```

- `setup.required` is `true` only while no users exist and the internal
  `setup_complete` marker is unset — the same conditions that admit
  `POST /api/v2/setup`. The sign-in page shows **Create the administrator**
  only when this flag is exactly `true`; a configured or unavailable API hides
  the link. The setup token, user list and password state are never exposed.
- `demo.enabled` mirrors `demo_enabled`; `demo.landing` mirrors `demo_landing`
  (`login` or `demo`) and only matters while the demo is enabled.
- `demo.templates` is the guest template allowlist, in the configured
  `demo_allowed_templates` order. An id that is configured but not installed
  may appear here; the guest guard and the Add-node picker only use ids that
  name a real template. The picker reads this list to group disallowed
  templates for guests. It is public and contains no secret.
- `turnstile.enabled` mirrors `turnstile_enabled`. `turnstile.site_key` is the
  public widget key; it is `""` when the stored key was cleared.
- `turnstile.test_keys` is `true` when the gate is enabled with one of
  Cloudflare's public testing keys. The sign-in and setup pages show a warning
  in that case; the flag never reveals the secret.
- The Turnstile **secret** is never part of any response. Everything in this
  payload is public and needs no session.
- When the database probe fails the endpoint answers 503 `Database
  unavailable.` The public product/version notice at `/api/v2/version` is
  unchanged.
- `GET /api/v2/system/status` is **administrator-only** (middleware and a
  controller role check): it keeps `php`, `os`, user and lab counts for
  administrators, and answers 403 for editors, users and guests. Unauthenticated
  requests answer 401.

## First-run setup

`POST /api/v2/setup` creates the first administrator. It needs no session or
CSRF header, but only while setup has not completed: the caller must present
the one-time operator token generated by the installer at
`/etc/teralab/setup.token` (`root:teralab 0640`, never overwritten). The group
read bit lets the `teralab-api` PHP-FPM identity read it. The API reads the
file; it never creates, stores, logs, or returns the token.

```sh
TOKEN=$(sudo cat /etc/teralab/setup.token)
curl -X POST -H 'Content-Type: application/json' \
  -H "X-TeraLab-Setup-Token: $TOKEN" \
  -d '{"username":"admin","password":"...","email":"admin@example.test"}' \
  http://127.0.0.1/api/v2/setup
```

The token may also be sent as the JSON field `setup_token` (the UI sends both);
the header wins when both are present. `email` is optional and follows exactly
the same rules as user creation: trimmed, at most 254 characters, no control
characters, and `filter_var(..., FILTER_VALIDATE_EMAIL)` must accept it.

- If any user row exists or the internal `setup_complete` marker is set, the
  request is refused with 409 `Setup has already been completed.` The user
  count and the marker are re-checked inside a `BEGIN IMMEDIATE` transaction,
  so two simultaneous requests cannot create two administrators: one answers
  201 and the other 409.
- With no users and no marker:
  - missing or unreadable token file: 403 `Setup is not available.`
  - readable token file but no token in the header or body: 401 `The setup
    token is required.`
  - readable token file and wrong token: 403 `Invalid setup token.`

  Comparison is constant-time. A retry after success, even with a leftover
  token, returns 409 because the completed marker remains.
- Setup is rate-limited by resolved client address (10 attempts per 15
  minutes) and globally (50 per 15 minutes). Every attempt is charged before
  the token is compared, and exhaustion answers 429 `Too many setup attempts.
  Try again later.` The initial user-count 409 check runs before the budgets
  and is not charged; the transactional re-check also covers the completed
  marker.
- Invalid username, password, or email: 422. The username is 3-32
  characters (`[A-Za-z0-9][A-Za-z0-9_.-]{2,31}`), the password is 12-256
  characters and must meet the password policy, and the optional email uses
  the shared validator (at most 254 bytes). Failed validation leaves the token
  in place so the operator can retry.
- On success the API returns the same session shape as login (201, cookie,
  `csrf_token`, `expires_in`) and writes the `auth.setup` audit entry. It makes
  a best-effort attempt to remove the token file; setup stays disabled by the
  user row and marker even if that removal fails.

## Session

```sh
B=http://127.0.0.1
curl -c jar -X POST -H 'Content-Type: application/json' \
  -d '{"username":"admin","password":"..."}' $B/api/v2/auth/login
CSRF=$(curl -b jar $B/api/v2/auth/me | jq -r .csrf_token)
```

Login, setup and guest entry set both session cookies to the same new session
id: `teralab_session` with `Path=/` and the legacy-compatible
`unetlab_session` with `Path=/api/` (`HttpOnly`, `SameSite=Lax`, `Max-Age`,
plus `Secure` when the request arrived over HTTPS). A request authenticates
from `teralab_session` first, then `unetlab_session`; a present-but-invalid
current cookie does **not** fall back to a legacy session, while a legacy-only
cookie still works. A successful login/setup/guest switch revokes any session
ids presented by the client before authentication, so superseded current and
legacy cookie sessions stop working. Logout clears both cookie names at their
original paths and revokes every presented session id (current and legacy),
recording one logout audit event. `expires_in` is the session lifetime in
seconds (`session_ttl`, default `3600`). The returned `user` object has `id`,
`username`, `email`, `name`, `role`, `expiration`, and `guest`; `guest` is
`false` for ordinary accounts.

Login names are bounded before persistence: an empty name, more than 128 bytes,
invalid UTF-8, or control characters answers `422 Invalid username.` before
login-attempt rows, credential verification or the failure audit; valid
legacy-style names outside the registration pattern still sign in. Failed
password sign-ins are limited to 5 per 15-minute window for one username and
resolved client address, and independently to 20 failures per 15 minutes from
one resolved client address across arbitrary usernames. Both budgets are
reserved atomically before lookup or password verification; exceeding either
answers `429 Too many login attempts. Try again later.` (even a correct password
is refused while throttled). A successful login clears prior failures for that
username/address and only its own IP reservation, leaving simultaneous other
failures intact. Authenticated requests update `sessions.last_seen_at` at most
once every 30 seconds per session, so polling clients do not turn every read
into a SQLite write; idle expiry uses the stored value and is therefore
accurate to that window.

`GET /api/v2/auth/me` normally rotates the CSRF token and returns a fresh
`csrf_token`. One browser exception exists: a request whose
`Sec-Fetch-Site` header is exactly `cross-site` (case-insensitive, trimmed)
returns 200 with the current `user` but **without** `csrf_token`, and leaves
the stored CSRF hash untouched. This prevents a cross-site top-level GET from
invalidating an open session's token. Requests without the header and
`same-origin`, `same-site` or `none` keep the ordinary rotation and response
shape, so the SPA's bootstrap and stale-token recovery are unchanged. All
state-changing CSRF checks remain in force; this is an availability measure,
not an exemption for mutations.

### Captcha on sign-in

When `turnstile_enabled` is `1`, `POST /api/v2/auth/login` and, while
`legacy_v1_enabled` is `1`, the legacy `POST /api/auth/login` both require a
Cloudflare Turnstile token. Send it as the JSON field
`cf-turnstile-response` (the widget's name) or, for clients that cannot shape
the body, as the `CF-Turnstile-Response` header. The token is sent to
Cloudflare for verification together with the resolved client address.

- Missing, expired, already-used, or rejected token: 422 `Captcha verification
  failed; try again.` The legacy route uses the v1 envelope with `status:
  "fail"` and the same message.
- The widget must set `action=login` for sign-in (including the v1 login) and
  `action=guest` for demo entry. Siteverify echoes the action, and the API
  requires an exact match: a token minted for one form is rejected with 422 on
  the other.
- When `turnstile_hostname` is configured, the hostname returned by siteverify
  must match it (case-insensitively). A token minted for another host is
  rejected with 422.
- Cloudflare unreachable, timing out (5 s), or answering with a body that is not
  a JSON object: 422 `Captcha verification is unavailable; try again.`
  Verification fails closed; sign-in is refused rather than allowed.
- An empty stored secret while `turnstile_enabled` is `1` rejects every token
  with the *failed* message; set a key or turn the setting off.
- Captcha verification has its own per-address budget: at most 20 attempts in
  15 minutes. Each attempt is charged *before* the outbound call, including one
  that arrives without a token; once the budget is exhausted the answer is 429
  `Too many captcha attempts. Try again later.` and Cloudflare is not contacted.
  The budget is shared by demo entry and by both login routes.
- The credential check is not attempted on a captcha failure, so a captcha
  rejection never increments the login rate-limit counter.
- Tokens are single use. The secret key and the tokens are never logged,
  audited, or echoed in an error.

With `turnstile_enabled` at `0` the fields are ignored and both routes behave as
before. Settings are described under [System settings](#system-settings).

### Client address and trusted proxies

Audit entries (including project file save/replace audits), `sessions.ip`, the
login, password-change, captcha, guest, setup, API-token, capture-exchange, MCP
and other request-budget buckets, and the `remoteip` sent to Turnstile all use
one resolved client address:

- Default: `REMOTE_ADDR` (the direct peer), whatever `X-Forwarded-For` says.
- With `TERALAB_TRUSTED_PROXIES` (environment) or `'trusted_proxies' => […]` /
  `'trusted_proxies' => '…'` in `/etc/teralab/config.php` set to a
  comma-separated list of IPv4/IPv6 addresses or CIDRs, the header is used only
  when the direct peer matches that list. The address is then the first
  untrusted hop walking `X-Forwarded-For` from the right — the hop closest to
  the server. Entries further left are client-supplied and are never trusted
  while a right-hand untrusted hop exists.
- If every hop in the chain is a trusted proxy, the leftmost entry is used (the
  client as seen by the outermost proxy). A malformed entry or a chain longer
  than 32 hops falls back to `REMOTE_ADDR`; a missing or invalid `REMOTE_ADDR`
  yields `0.0.0.0`.
- Addresses are canonicalised before use: an IPv4-mapped IPv6 peer
  (`::ffff:192.0.2.1`) is treated as its IPv4 form, so one client cannot hold
  two rate-limit budgets by changing spelling.

Keep the list as narrow as possible: any address you list can choose the client
address that rate limiting and audit records see. Never list a range that
contains untrusted clients (`0.0.0.0/0` trusts everything).

Count-based request budgets decide and reserve atomically in one SQLite write
transaction, so parallel workers cannot exceed a cap. Multi-bucket reservations
(for example setup per-address+global, login per-username+IP-wide, or capture
exchange address+launch) roll back every bucket when any limit is hit, so a
refused request consumes nothing.

The same trusted-peer rule governs cookie transport: a direct HTTPS request or
port 443 still marks the session cookie `Secure`, and `X-Forwarded-Proto:
https` is honoured only when `REMOTE_ADDR` matches the trusted proxy list.
A spoofed forwarding header from any other peer cannot turn a plain-HTTP
login into a `Secure` cookie. The desktop capture exchange uses the same
canonical matcher. Explicit `TERALAB_COOKIE_SECURE=1` /
`'cookie_secure' => true` still overrides auto-detection.

## Demo guest entry

`POST /api/v2/auth/guest` is public: no session cookie and no `X-CSRF-Token`
header, exactly like login. It mints a temporary guest account and opens its
session.

```sh
curl -c jar -X POST -H 'Content-Type: application/json' \
  -d '{"cf-turnstile-response":"<token if Turnstile is enabled>"}' \
  $B/api/v2/auth/guest
```

The body is optional and only carries the captcha token, in the same two forms
login accepts (JSON field `cf-turnstile-response`, or the `CF-Turnstile-Response`
header).

A successful call answers 200 with the same session shape as login:

```json
{
  "status": "success",
  "user": {
    "id": "…",
    "username": "g-0123456789abcdef",
    "email": null,
    "name": null,
    "role": "editor",
    "expiration": 1795172800,
    "guest": true
  },
  "csrf_token": "…",
  "expires_in": 3600
}
```

It sets both session cookies (`teralab_session` and `unetlab_session`) to the
new guest session and revokes any session ids presented by the client before
entry, so an API client uses the guest session and CSRF token exactly like a
logged-in account.

Guest identity properties:

- `username` is `g-` followed by 16 hex characters and `id` is random; neither
  is derived from the visitor. Accounts carry `guest: true`, role `editor`
  (build and run labs), no email and no display name.
- `expiration` is now plus `demo_guest_ttl_hours`. The session is clamped so it
  can never outlive the account: `expires_in` (and the cookie's `Max-Age`) is
  the smaller of `session_ttl` and the time left until `expiration`. Sessions
  have an absolute expiry and are not renewed, and a guest has no password to
  sign back in with, so the practical demo duration is that smaller value
  (default: 1 hour); the account row keeps its longer `demo_guest_ttl_hours`
  expiration and the slot frees once the session lapses. The guest is otherwise
  an ordinary `editor` account, but the per-lab demo limits are enforced on
  create, save, import, apply, and start; see
  [Per-lab demo limits](#per-lab-demo-limits). The idle and sweep settings
  (`demo_guest_idle_hours`, `demo_idle_wipe_minutes`, `demo_sweep_interval`)
  are enforced by the guest sweeper described in
  [Demo sweeper and capacity](#demo-sweeper-and-capacity): an idle guest is
  purged, and an idle guest lab is stopped and wiped, even while the account
  is still valid. The caps bound a lab's size, not its behaviour: a guest can
  still use the host's CPU and disk within those bounds, so only expose the
  demo to visitors you would trust with a constrained `editor` account.
- The password hash is random, generated from a value that is never disclosed,
  so a guest identity cannot be signed in to with credentials. The session
  returned here is the only way in.
- Guest creation is audited as `demo.guest` with the resolved client address.
  No identity, email, or name is requested or stored; like any session, the
  client address and User-Agent are recorded in `sessions` and `audit_log`.

Refusals, with the exact messages clients can rely on:

| Status | Message | When |
|---|---|---|
| 404 | `Not found.` | `demo_enabled` is `0` |
| 403 | `The demo is full.` | `demo_max_guests` guests already hold an unexpired session |
| 429 | `Too many captcha attempts. Try again later.` | the captcha budget for this address is exhausted (Turnstile only) |
| 422 | `Captcha verification failed; try again.` | `turnstile_enabled` is `1` and the token is missing or rejected |
| 422 | `Captcha verification is unavailable; try again.` | siteverify could not be reached; entry fails closed |
| 429 | `Too many demo entries from this network. Try again later.` | more than 20 guest entries from one address in an hour |

Guest entry has its own per-address budget: at most 20 entries per hour (bucket
`guest:<address>`). The slot is charged before the guest is created, so a
provisioning failure does not refund it; the rows are recorded as successful, so
they never consume the password-login failure budget, and one address cannot
mint guests in a loop.

The concurrency cap counts distinct guests with an unexpired session, so
several tabs of one guest consume one slot and a lapsed guest frees it. The
count and the account creation are separate steps and are **not atomic**, so a
burst of simultaneous entries can briefly exceed `demo_max_guests` by a few; the
cap protects the steady state, not a millisecond race.

`demo_enabled` must be `1` for the endpoint to exist. `turnstile_enabled`
decides whether entry needs a captcha; both are set in **System → Demo**
(`PUT /api/v2/system/settings`). The UI shows **Enter demo** only when
`GET /api/v2/health` reports `demo.enabled`, and shows the Turnstile widget only
when `turnstile.enabled` is set. A `demo_landing` of `demo` makes the sign-in
page open on the demo panel.

### Per-lab demo limits

Guests (`guest: true` and not expired) are capped per lab. The caps are checked
on the create, save, import, apply, duplicate, snapshot-restore, and start calls
below; a violation is a `422` with the usual `status: "error"` envelope:

| Limit | Setting | Enforced on | Message |
|---|---|---|---|
| Labs per guest | `demo_max_labs_per_guest` | create, import, apply, duplicate | `The demo allows at most 3 labs per guest; delete a lab before creating another.` |
| Total lab bytes | `demo_max_lab_bytes_per_guest` | create, save, import, apply, duplicate, snapshot restore; checked on the compiled `.unl` before writing | `The demo allows at most 20971520 bytes of lab data per guest; this lab would exceed it.` |
| Snapshots per lab | `demo_max_snapshots_per_lab` | snapshot create | `At most 3 snapshots are kept per lab; delete one before creating another.` |
| Snapshot bytes per lab | `demo_max_lab_bytes_per_guest` | snapshot create | `Snapshot storage for this lab would exceed the 20971520-byte demo limit; delete a snapshot first.` |
| API tokens per user | `demo_max_tokens_per_user` (guests: fixed 1) | token create | `At most 5 API tokens are kept per user; revoke one first.` / `The demo allows one API token per guest; revoke it before creating another.` |
| Nodes per lab | `demo_max_nodes_per_lab` | create, save, apply, import, duplicate, snapshot restore, lab start, node start | `The demo allows at most 5 nodes per lab; this lab has 6.` |
| Templates | `demo_allowed_templates` ∩ installed templates; kind must equal node type | create, save, apply, import, duplicate, snapshot restore, lab start, node start | `Template "x" is not available on the demo.` |
| RAM per node | `demo_max_ram_per_node` | create, save, apply, duplicate, snapshot restore, lab start, node start; `.unl` import clamps | `The demo allows at most 1024 MB of RAM per node; "R1" requests 2048 MB.` |

The numbers in the node-count and RAM messages are the configured cap and the
value seen in the request or the stored lab; the template message names the
offending template. Every engine node must use a template id from the
allowlist, and the template's `kind` must equal the node `type`: a mismatch
answers `422 Template "vpcs" does not match the node type "docker".` Text and
picture annotations are exempt from the template and RAM checks but still
count toward the node cap. On a guest docker node, `image` must be empty or
exactly the template's docker image; anything else answers
`422 The demo does not allow custom container images; use template "frr-bgp".`
Non-guests keep their override. The allowlist is resolved against the installed
templates at check time, so an id that names no template can never be used.

Where the guard runs:

- `POST /api/v2/labs` and `PUT /api/v2/labs/{id}` reject a topology that breaks a
  cap. On save the check runs only when `nodes` is part of the body.
- `POST /api/v2/labs/import` rejects a `.unl` lab over the node-count or
  template cap. RAM is the exception: a value above the cap is clamped to the
  cap so a foreign file still imports, and the response carries a warning for
  each clamped node (below). YAML import compiles through the create pipeline,
  so a YAML topology over any cap is rejected rather than clamped, and YAML
  apply is also rejected when its compiled topology breaks a cap.
- `POST /api/v2/labs/{id}/duplicate` checks the source lab's stored nodes
  before creating the copy. An over-cap source answers `422` and no copy is
  written.
- `POST /api/v2/labs/{id}/snapshots/{snapshot}/restore` checks the snapshot's
  topology before writing it back. An over-cap snapshot answers `422` and the
  lab is left unchanged.
- `POST /api/v2/labs/{id}/start` and
  `POST /api/v2/labs/{id}/nodes/{node}/start` re-check the lab's **current**
  topology, not only the request. A lab authored while a cap was higher
  therefore refuses to start after the cap is lowered, with the same messages.
  A guest start also refuses with `409` when the host is below the memory
  floor; see [Demo sweeper and capacity](#demo-sweeper-and-capacity).
- Node start/stop/wipe and console require the effective `edit` role on the
  canonical lab. The agent node id is always derived server-side from that
  lab+node pair; the client never supplies it.

The `.unl` import response reports each clamp in `data.warnings` and
`meta.warnings` (both carry the same list) as a `demo_limited` entry:

```json
{
  "type": "demo_limited",
  "node": "R1",
  "message": "RAM clamped from 2048 MB to 1024 MB for the demo."
}
```

It sits alongside the ordinary import warnings. A RAM value alone never fails
an import; node-count and template violations still answer `422`. The warning
is not a stored property of the lab, so it appears in the import response only.

Administrators and non-guest `editor` accounts are exempt from the guest
caps (labs, lab bytes, nodes, templates, and RAM). The snapshot count and
snapshot byte caps apply to every account, and a guest may hold at most one
API token regardless of `demo_max_tokens_per_user`. A guest whose
`expiration` has passed is treated as a non-guest by the guard; its session
is already refused, so the guard is not a second authentication check.

For a guest, the Add-node picker shows allowed templates normally and renders
the rest of the catalogue in a disabled **Available on the full platform**
group with an upsell hint, rather than hiding them silently. An empty
`demo_allowed_templates` therefore disables the whole catalogue, matching the
API, which rejects every templated node with
`Template "x" is not available on the demo.` Non-guests, and a guest whose
allowlist could not be read, see the unfiltered picker; the API still enforces
the caps either way.

## Demo sweeper and capacity

The demo tier reclaims guests and their resources on its own: there is no cron
job and no systemd timer. A sweep runs **lazily**, at most once every
`demo_sweep_interval` seconds (default 300), from these request paths:

- `GET /api/v2/labs` runs a due sweep before it lists labs;
- `POST /api/v2/labs/{id}/start` runs a due sweep before the start;
- `POST /api/v2/labs/{id}/nodes/{node}/start` runs a due sweep after the lab
  authorization check and before the node start.

Between sweeps nothing is reclaimed, so the interval bounds how long an expired
guest keeps its resources. Sweeps only act on **guest** resources: labs owned by
an admin or a non-guest `editor` are never reaped, wiped, or deleted, and the
sweeper never deletes images or image-store files. Runtime reclamation is a stop
or a wipe through the existing agent and lab calls, so run directories and lab
bridges are removed exactly as a user-initiated stop or wipe removes them. A
purged guest's own `.unl` files, snapshots, and trash entries are then deleted
without entering the trash; see step 2.

A sweep performs these steps in order:

1. **Activity.** For each guest, the effective activity time is the latest of the
   guest's newest session (`MAX(sessions.last_seen_at)`), the newest
   `last_activity` the agent reports for the guest's running nodes, and the
   guest's creation time. Creation comes from the `demo.guest` audit row for
   that guest (`target` = guest id; the earliest `ts`), so a guest whose session
   row is gone (logout deletes it) is not purged as idle straight away: it is
   idle only after `demo_guest_idle_hours` since creation. A guest created
   before the audit row carried a target falls back to `expiration -
   demo_guest_ttl_hours`, which is only an estimate — it uses the *current*
   setting, so if `demo_guest_ttl_hours` changed after creation the fallback
   shifts: a lower setting makes the guest look younger and delays an idle
   purge, a higher one makes it look older and can bring the purge forward. The
   hard TTL still purges at `expiration` regardless. Console input and output
   count as node activity, so a visitor typing in a console is not idle; see
   [Agent activity](#agent-activity). A running node that reports no
   `last_activity` makes its owner's node activity **unknown**, not idle.
2. **Guest purge.** A guest is purged when `expiration` has passed (the hard
   TTL, `demo_guest_ttl_hours`) **or** when its activity is known to be idle —
   no activity and no creation time at all, or the newest one older than
   `demo_guest_idle_hours` — whichever comes first. Its running nodes are
   stopped and wiped, then **only that guest's** lab files are deleted: each
   owned `.unl`, its snapshots, its trash entries, and now-empty folders. Labs
   owned by an admin or a non-guest editor, and permissions granted on other
   labs, are never touched. Guest identities are ephemeral, so the purge does
   not move lab files to the trash. Its sessions and the user row are deleted
   and the concurrency slot is free afterwards. The purge is audited as
   `demo.sweep` with reason `ttl` or `idle`, the removed `lab_ids`, and the
   `guest_files_removed` / `snapshots_removed` counts.
   If a lab wipe or a file deletion fails, that guest is **kept** (user and
   sessions) so the next sweep can retry — deleting it would orphan the
   remaining files. The failure is audited as `demo.sweep` with
   `result: failed`, the reason, the guest id, and the failing `lab_ids`, and
   the other guests are still processed. The failed labs are counted in
   `labs_failed`.
3. **Guest-lab idle wipe.** A running guest lab whose nodes and owner sessions
   have been inactive for `demo_idle_wipe_minutes` is stopped and wiped. The
   guest identity survives this step; only its lab is reclaimed, and the wipe is
   audited as `demo.sweep` with reason `lab_idle`. A lab whose activity cannot be
   determined, or whose wipe fails, is left for the next sweep.
4. **Memory reaper.** While `MemAvailable` from `/proc/meminfo` is below
   `demo_memory_floor_mb`, the most recently started guest node is stopped
   through the agent, memory is read again, and the next newest node is stopped
   if the floor is still not met. Only nodes in guest-owned labs are candidates.
   The reaper **stops** a node, it never wipes it, so the node's disk state
   survives and the guest can start it again. Each stop is audited as
   `demo.reap`. If the kernel has not yet returned the freed memory, the reaper
   can stop one more node than strictly necessary; it never stops a node it did
   not audit.
5. The sweep records its finish time, which the status endpoint reports as
   `last_sweep_at`.

The sweeper acts only on readings it actually has:

- If `/proc/meminfo` cannot be read, there is no capacity refusal and no
  reaping.
- If the agent status cannot be read, no guest is idle-purged and no lab is
  idle-wiped or reaped: only the hard TTL is enforced, because it needs no
  activity reading. Session activity alone is **not** enough to declare a guest
  idle when its nodes are unknown.
- A running node whose agent status carries no `last_activity` is unknown
  activity for its owner: that guest is not idle-purged, and a lab containing
  such a node is not idle-wiped.

A **lazy** sweep never fails the request that triggered it: an exception is
logged (as `teralab demo sweep failed: …`) and the lab list or start proceeds.
The admin `POST /api/v2/system/demo/sweep` calls the sweeper directly instead,
so a manual sweep still returns the error.

### `GET /api/v2/system/demo/status`

Administrator only; no CSRF header (read-only). It reports the last sweep, the
memory the reaper measures, and the demo's current size:

```json
{
  "data": {
    "last_sweep_at": 1795172800,
    "mem_available_mb": 6312,
    "guests_active": 3,
    "demo_nodes_running": 11,
    "guest_labs": 4,
    "guest_lab_bytes": 48213,
    "guest_snapshots": 2
  }
}
```

| Field | Meaning |
|---|---|
| `last_sweep_at` | Unix time of the last completed sweep; `null` before the first sweep |
| `mem_available_mb` | `MemAvailable` from `/proc/meminfo`, in MB; `null` when it cannot be read |
| `guests_active` | Guest account rows (`guest = 1`), including any that expired but no sweep has removed yet |
| `demo_nodes_running` | Nodes currently running in guest-owned labs |
| `guest_labs` | `.unl` files owned by guest accounts (trash excluded) |
| `guest_lab_bytes` | Total on-disk size of those guest lab files |
| `guest_snapshots` | Snapshot rows belonging to guest-owned labs |

### `POST /api/v2/system/demo/sweep`

Administrator only, with `X-CSRF-Token`. Runs a sweep immediately, regardless of
`demo_sweep_interval`, and returns its summary:

```json
{
  "status": "success",
  "data": {
    "guests_purged": 1,
    "labs_wiped": 2,
    "labs_failed": 1,
    "nodes_reaped": 2,
    "guest_files_removed": 3,
    "snapshots_removed": 2,
    "mem_available_mb": 4096
  }
}
```

`labs_wiped` counts the guest labs removed by both the purge and the idle-wipe
step; `labs_failed` counts guest labs whose wipe or file deletion failed during a
purge (their guests were kept for the next sweep); `nodes_reaped` counts the
nodes the reaper stopped; `guest_files_removed` counts deleted guest `.unl` files
plus trash entries; `snapshots_removed` counts deleted snapshot rows. When there
is nothing to reclaim the counts are `0`;
`mem_available_mb` reports the host value, or `null` when it cannot be read. A
manual sweep is also audited as `demo.sweep` with `manual: true` and the
summary. This is the action behind **Sweep now** in **System → Demo**.

### Capacity refusal

When a guest starts a lab or a node and `MemAvailable` is below
`demo_memory_floor_mb`, the start is refused with:

```
409 The demo is at capacity right now; try again shortly.
```

The check is host-wide and guest-only: admin and non-guest `editor` starts are
never refused by it, and a guest start is refused whenever the host is below the
floor, even when the guest's own labs are stopped. The lab-start and lab-scoped
node-start routes sweep first, so reaching the limit also reclaims the newest
guest nodes on the way to the refusal; retrying shortly afterwards succeeds once
the memory is released. An unreadable `/proc/meminfo` fails open, so a probe
problem cannot block the demo. The message is stable and may be matched by
clients.

### Agent activity

Node activity comes from the agent's per-node `last_activity` field. It is
exposed as **Unix seconds**, nullable, in `GET /api/v2/labs/{id}/nodes` (and in
the agent status payload, hence `GET /api/v2/system/host`). The agent updates it
on every successful console read and write — the serial PTY path and the
`docker exec` path alike — so activity is console-driven, not just API-driven. A
freshly started node reports `last_activity` at or just after `started`.

The value lives **in memory** and is not written to the node state file, so an
agent restart resets it:

- a **running** node that is re-registered after the restart reports the
  re-registration time (`now`), because its console may be in use;
- a **stopped** node that is restored keeps its recorded `started`;
- with no value at all the activity is **unknown**, never idle.

A restart therefore makes a running node look newer, never older, so a live
guest is not idle-wiped on stale evidence; a guest that is really active is also
protected by its session activity and by new console I/O. `last_activity` is not
a long-term record; it only decides idle cleanup.

## Retention and maintenance

Two interval-gated maintenance paths keep the SQLite database and storage
bounded; a normal request pays only a cheap interval check:

- **Job reconciliation** (`JobService::reconcile`) marks `queued`/`running`
  jobs older than one hour as failed. Job terminal transitions are guarded: a
  late `succeed`/`fail`/`cancel` cannot overwrite an already terminal state
  (`succeeded`, `failed`, `cancelled`). It runs at most once every 300 seconds,
  with its last run stored in the internal `maintenance_last_reconcile_at`
  settings row.
- **Retention cleanup** deletes expired/idle sessions, login attempts older than
  `retention_login_attempts_days`, audit rows older than
  `retention_audit_log_days`, terminal jobs older than `retention_jobs_days`,
  terminal jobs beyond `retention_jobs_max_rows` (newest kept), snapshots beyond
  `demo_max_snapshots_per_lab` per lab, trash entries past the 30-day window,
  expired staged project upload sessions, and stale orphaned working-copy
  staging/old directories (preserving unknown/ambiguous trees and recovering a
  unique valid old copy when the live project tree is missing). It runs lazily
  on the demo sweep at most once every `maintenance_interval_seconds` (default
  3600). Active `queued`/`running` jobs are never deleted.

The demo sweep response does not include the retention counters; call the
maintenance endpoint explicitly to see them.

### `POST /api/v2/system/maintenance`

Administrator only, with `X-CSRF-Token`. Runs the **retention cleanup**
immediately and answers with the number of rows removed. Job reconciliation is
a separate bootstrap step (`JobService::reconcileIfDue`) and is not triggered
by this route:

```json
{
  "status": "success",
  "data": {
    "sessions_deleted": 4,
    "login_attempts_deleted": 12,
    "audit_log_deleted": 0,
    "jobs_deleted": 3,
    "snapshots_deleted": 1,
    "trash_deleted": 0,
    "project_uploads_deleted": 2,
    "project_orphans_deleted": 1,
    "ai_proposals_deleted": 0
  }
}
```

The response is `Cache-Control: no-store` and the action is audited as
`system.maintenance`. Migrations are not part of retention: `App::create()` only
reads a `.bootstrap.json` marker in the data directory and runs the migrator when
the product version or migration list changes.

## Account

| Method | Path | Purpose |
|---|---|---|
| POST | `/api/v2/auth/password` | Change password; revokes other sessions and every API token (the calling session is kept) |
| POST | `/api/v2/auth/sessions/revoke` | Revoke all other sessions |

`POST /api/v2/auth/password` accepts `{current_password, new_password}`. A
wrong current password returns 403; a missing field or a password outside the
policy returns 422. Current-password verification reserves failure budget per
account and resolved client address before checking: at most 5 failures per 15
minutes, then the next attempt returns `429 Too many password change attempts.
Try again later.` (even with the correct current password); other accounts and
sources are independent. A correct current password clears that account+source
verification budget before policy validation. The change also clears the
account's imported legacy hash.

## Users (admin)

All eight routes require the `admin` role; other authenticated users get 403.
Mutations also require the `X-CSRF-Token` header.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v2/users` | List users with session and lab counts |
| POST | `/api/v2/users` | Create a user |
| PATCH | `/api/v2/users/{id}` | Update email, name, expiration, or role |
| POST | `/api/v2/users/{id}/password` | Set or generate a password; revokes sessions |
| POST | `/api/v2/users/{id}/sessions/revoke` | Force logout |
| GET | `/api/v2/users/legacy-hashes` | Count accounts that still carry an imported legacy hash |
| POST | `/api/v2/users/legacy-hashes/clear` | Clear every legacy hash and revoke those accounts' sessions and API tokens |
| DELETE | `/api/v2/users/{id}` | Delete a user |

`GET /api/v2/users` returns `{"data":[…]}` with `id`, `username`, `email`,
`name`, `role`, `expiration`, `created_at`, `updated_at`, `session_count`,
`last_seen_at`, and `lab_count`. Password hashes are never returned.
`expiration` is `-1` for never, otherwise a unix timestamp. Roles are `admin`,
`editor`, and `user`. Demo guests appear in this list too: no email, no name,
role `editor`, a future `expiration`, and a `g-` username prefix. This response
has no `guest` flag, so the prefix is the only discriminator.

Create with `{username, role, email?, name?, password?, expiration?}`. The
response is 201 with `{"data":{"user":{…}}}`. When `password` is omitted or
empty, a policy-compliant password is generated and returned once as
`data.password`; a typed password is validated and never echoed. Usernames are
3–32 characters (`A–Z a–z 0–9 _ . -`) and must be unique, otherwise 422.
`role` is required by this endpoint; omitting it returns 422. The underlying
`users` table defaults to role `user` for rows inserted without one, and setup
explicitly creates the first `admin`.

`PATCH /api/v2/users/{id}` accepts any subset of `{email, name, expiration,
role}` and returns the updated user. You cannot change your own role, and the
last administrator cannot be demoted; both return 409. Unknown ids return 404.

`POST /api/v2/users/{id}/password` accepts an optional `{"password":"…"}`; omit
it to generate one. A generated password is returned once in `data.password`;
an admin-typed password is validated and never echoed. All sessions **and
every API token** of that user are revoked.
`POST /api/v2/users/{id}/sessions/revoke` returns
`{"data":{"revoked":N}}` and removes sessions only.

`DELETE /api/v2/users/{id}` returns
`{"data":{"deleted":true,"labs_trashed":N}}`. By default the user's labs are
kept (they become ownerless and accessible to admins only); send
`delete_labs: true` in the JSON body or query string to move them to the
30-day lab trash instead. With `delete_labs`, a running node in any owned lab
returns 409 before anything changes. Deleting your own account, or the last
administrator, also returns 409. The user's sessions, lab permissions, lab
locks, and API tokens are removed.

Audit entries `user.create`, `user.update`, `user.password.reset`,
`user.sessions.revoke`, `user.legacy_hashes.clear`, and `user.delete` record
the actor, target, and IP address; passwords are never logged.

Imported v1 accounts keep a one-time unsalted SHA-256 hash. A successful login
rehashes it with Argon2id before `AuthService::LEGACY_HASH_CUTOFF`
(2027-01-01T00:00:00Z). After that date a matching legacy password is refused
with 403 `Password reset required: this account uses a retired password hash.
Ask an administrator to reset it.`; an administrator must reset the password.
`GET /api/v2/users/legacy-hashes` returns only
`{"data":{"count":N}}`, never usernames. `POST
/api/v2/users/legacy-hashes/clear` (admin, CSRF) clears every legacy hash,
removes those sessions and API tokens, and returns
`{"data":{"cleared":N,"sessions_revoked":N,"api_tokens_revoked":N}}`. Passing
the current password or resetting the password also clears that account's
legacy hash.

## Labs

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v2/labs` | List labs |
| POST | `/api/v2/labs` | Create a lab from a JSON topology |
| GET | `/api/v2/labs/{id}` | Metadata and revision |
| PUT | `/api/v2/labs/{id}` | Save; optional integer `revision` for conflict detection |
| DELETE | `/api/v2/labs/{id}` | Wipe a stopped lab's runtime, then trash it |
| POST | `/api/v2/labs/import` | Import a `.unl`, YAML or staged project (`{uploadId, root?}`) lab |
| POST | `/api/v2/labs/validate` | Dry-run compile YAML; writes nothing (read tokens allowed) |
| POST | `/api/v2/projects/plan` | Plan/validate a flat `teralab.io/v2` project (no writes; read tokens allowed) |
| POST | `/api/v2/project-uploads` | Create an owner-bound staged project upload session |
| PUT | `/api/v2/project-uploads/{id}/files` | Upload one project file into a staged session |
| GET | `/api/v2/project-uploads/{id}` | Inspect staged file list/limits/root candidates (no validation) |
| POST | `/api/v2/project-uploads/{id}/complete` | Freeze a staged project upload into an immutable snapshot |
| DELETE | `/api/v2/project-uploads/{id}` | Abort/remove a staged project upload session |
| GET | `/api/v2/labs/{id}/project` | Read stored project manifest, file tree and staleness (viewer read; no compile) |
| GET | `/api/v2/labs/{id}/project/files` | Read one stored project source file (viewer read) |
| PUT | `/api/v2/labs/{id}/project/files` | Add/replace a project source file draft with `projectRevision` |
| DELETE | `/api/v2/labs/{id}/project/files` | Delete a project source file draft with `projectRevision` |
| POST | `/api/v2/labs/{id}/project/replace` | Replace the stored working copy from a completed upload (no compile) |
| GET | `/api/v2/labs/{id}/composition` | Applied composition metadata, instance tree, allocations and staleness |
| GET | `/api/v2/labs/{id}/export` | Export a `.unl` |
| POST | `/api/v2/labs/{id}/duplicate` | Copy topology into a new lab |
| POST | `/api/v2/labs/{id}/move` | Move a lab to another folder (`{folder}`) |
| POST | `/api/v2/labs/{id}/apply` | Replace a stopped lab's topology from YAML, upload, JSON files, or saved revision |
| POST | `/api/v2/labs/{id}/start` | Create networks and start all nodes |
| POST | `/api/v2/labs/{id}/stop` | Stop all nodes and remove lab bridges |
| POST | `/api/v2/labs/{id}/wipe` | Stop, wipe node state, and remove bridges |
| GET | `/api/v2/labs/{id}/nodes` | Per-node agent state |
| POST | `/api/v2/labs/{id}/nodes/{node}/start` | Start one node |
| POST | `/api/v2/labs/{id}/nodes/{node}/stop` | Stop one node |
| POST | `/api/v2/labs/{id}/nodes/{node}/wipe` | Wipe one node |
| POST | `/api/v2/labs/{id}/nodes/{node}/console` | Issue a console token |
| POST | `/api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures` | Open a live capture (raw or desktop) |
| DELETE | `/api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures/{capture}` | Stop one capture |
| POST | `/api/v2/capture/desktop/exchange` | Public code+PKCE exchange for the desktop helper |
| GET | `/api/v2/labs/{id}/nodes/{node}/status` | Agent state and usage for one node |
| GET | `/api/v2/labs/trash` | Trashed labs (30-day restore window) |
| POST | `/api/v2/labs/{id}/restore` | Restore a trashed lab |
| DELETE | `/api/v2/labs/trash/{id}` | Permanently delete a trashed lab |
| GET | `/api/v2/labs/{id}/permissions` | Admin: list per-lab permissions |
| POST | `/api/v2/labs/{id}/permissions` | Admin: grant `{username, role}` |
| DELETE | `/api/v2/labs/{id}/permissions/{username}` | Admin: revoke |

`GET /api/v2/labs/{id}/snapshots` lists checkpoints;
`POST /api/v2/labs/{id}/snapshots` creates one;
`POST /api/v2/labs/{id}/snapshots/{snapshot}/restore` restores topology/config;
`DELETE /api/v2/labs/{id}/snapshots/{snapshot}` removes it. Deleting a lab
also deletes its snapshots; a restore from trash brings the lab file back but not
its snapshots. The per-lab count and total XML byte caps are enforced when a
snapshot is created (see [Per-lab demo limits](#per-lab-demo-limits)).

Snapshot restore requires every engine node to be confirmed stopped before it
writes anything. The check performs read-only agent node-status lookups (no
stop, wipe, start, runtime-cleanup or file write); an agent `404` (no runtime
record) counts as stopped, while a running state, an unknown state, or an agent
status error (treated as unknown) returns `409 Stop and wipe the lab before
restoring a snapshot.` and leaves the lab file, revision, snapshot selection
and runtime untouched (no snapshot replacement occurs). A stored lab with
ambiguous node identity returns `409` before those node-status lookups.
Restore is serialized with save/apply/snapshot operations under the per-lab
mutation lock. After the new revision is written it stops and wipes removed/changed
stopped node runtime (keeping surviving node run directories; a reorder/rename
that breaks the id-to-name mapping wipes all old run directories and reports a
`run_state_reset` warning). If post-write cleanup fails the lab file is **not**
rolled back: the response is `500` saying the new revision was saved, with
`details.saved: true`, `details.revision`, `details.node`, `details.node_name`
and `details.runtime_cleanup_failed: true`; stop/wipe the node or reconcile run
state before retrying.

Saves (`PUT /api/v2/labs/{id}`) keep `revision` optional for compatibility:
omitting the key skips only the revision conflict check. Lab authorization
(editor role, CSRF and lab access), the running/runtime lease lock, mutation
serialization and guest quota/policy checks still apply. If the key is present
it must be a JSON integer — explicit `null`, strings, floats, booleans and
arrays answer `422 revision must be an integer.` A supplied stale integer
answers `409` with the current revision in `details.revision`. Apply keeps its
own optional semantics: omitted or explicit `null` `revision` skips only the
revision conflict check (authorization, stopped-lab, policy and lock checks
still apply), while any other supplied non-integer value answers `422`.
Concurrent save/apply calls with the same revision serialize and yield one
success and one `409` with the current revision; snapshot restore waits on the
same lock but takes no revision parameter (it rejects running/unknown state with
`409` before writing). A failed precondition never wipes disks or runtime
state.

`POST /api/v2/labs/{id}/move` (effective editor role, CSRF) takes
`{folder}` — empty or omitted for the labs root — and moves the lab file
into that folder, answering with the refreshed lab metadata in `data`. The
folder is trimmed of slashes and must be a valid lab folder (no `..`);
a non-string or invalid folder returns 422. The move is audited as
`lab.move`.

Deleting a stopped lab now reclaims its per-lab runtime slots before anything
durable changes: every engine node is stopped and wiped using the same sequence
as `POST /api/v2/labs/{id}/wipe`. Only definitive agent 404s count as already
clean; any other agent error aborts the delete **before** the file is moved to
Trash, snapshots are deleted or trash metadata is written. If some nodes were
already wiped, the `500` (or the agent's status) says how many of how many were
cleaned and states that no rollback was attempted — topology/config remain
live. A running lab is still refused with `409`; delete never kills a node and
never invokes the global maintenance reconcile. `delete_labs=true` on user
deletion inherits these semantics.

Restoring from Trash returns the saved topology and startup configs with a
fresh runtime: wiped nodes have no runtime record and must be started again;
snapshots deleted at trash time are not restored. Stopping alone still
preserves runtime state and its slot. Slots leaked by older builds or by labs
already in Trash need one administrator reconcile after upgrade; the delete
path does not migrate them automatically.

Trash restore and permanent delete resolve `{id}` by canonical lab id first,
then by a unique display name. An ambiguous id or name (for example same-name
labs from different owners) returns `409` (`Ambiguous lab name in trash;
restore or purge by canonical lab id.`) and changes no entry. Authorization is
checked on the resolved entry, and restore/purge always operate on and audit
that entry's canonical lab id under the same per-lab mutation lock as save and
delete.

Deletion publishes the trash metadata atomically before moving the `.unl`:
a metadata write failure leaves the original lab live, and a failed lab rename
removes the metadata. If snapshot cleanup fails after the lab was moved, deletion
attempts to roll the lab back to its original path and remove the metadata; if
rollback cannot complete, the published metadata and trash entry remain
discoverable and restorable rather than leaving an invisible orphan.

### Editor navigation and async saves

The editor binds the displayed graph, revision, dirty baseline, undo/redo
history, autosave timer and queued saves to the loaded lab id and a load
generation. A dirty switch to another lab prompts; cancelling keeps the draft
and current lab, while accepting loads the target and never sends the previous
lab's graph or revision. Writes stay disabled until the active load succeeds.
Late load, save, conflict, snapshot or node-status responses and timers from a
previous lab are discarded, and undo/redo history is cleared whenever conflict
reload, snapshot restore, YAML apply or project apply replaces the graph.

### Docker image and template policy

A node's `type` must match the `kind` of its selected `template`. A mismatch is
`422` (`Template "…" does not match the node type "…".`) for every role,
including administrators, at authoring and again at start. This applies to
JSON create/save, `.unl` and YAML import, YAML apply, duplicate, snapshot
restore, full-lab start and single-node start.

For a `docker` node the container reference is validated when authored.
Malformed references return `422`. Administrators may author any syntactically
valid reference, including an alternate registry or tag. Every other caller —
editor, user, guest, and anyone whose *lab-local* role is editor or admin —
may use only an empty reference (which inherits the selected template's
`options.docker.image`) or an **exact string match** of that image. There is no
equivalent-tag normalisation and no alternate registry. A valid but
unauthorised reference returns `403` with an instruction to select the
template default or ask an administrator; the request is refused before any
file write, network creation, UID allocation, image pull or agent start, and no
agent call follows the rejection. The administrator status is taken from the
authenticated global user through `AccessService`; no lab, XML or request field
can confer it. Demo guests keep their stricter allowlist and RAM checks, whose
messages still take precedence.

The policy is re-resolved from the template catalogue at full-lab and
single-node start: a template edited after save, or a lab authored before this
policy, cannot bypass it. Existing labs are **not silently rewritten**. A
legacy lab with a custom image or a stale kind remains readable and exportable;
a non-admin save, import-style copy, or start of it fails with an actionable
message requiring an administrator to select the template default or perform
the operation. A kind mismatch refuses start for every role. The agent also
receives `template_image` (the resolved template image) and
`allow_image_override` (the authenticated global role) as defence-in-depth
metadata; neither can be supplied by a lab or client field. A Docker node whose
template resolves to no `options.docker.image` is refused with `422` at start
instead of reaching the agent without the required metadata.

Administrator-authored template registries and tags remain trusted. Where a
stronger supply chain is required, pin a digest
(`registry.example/team/image@sha256:…`) in the template rather than a mutable
tag; no new registry allowlist is introduced by this change. FRR's shipped
capabilities are unchanged: only an administrator may combine a custom image
with the template's Docker block (for example `SYS_ADMIN`).

**Existing Docker container reuse.** On start, an existing container is reused
only when its inspected configuration matches the requested node spec:
normalized capabilities (case/`CAP_` prefix/order/deduplication, including the
expected capability set), `CapDrop: ALL`, memory limit and CPU limit
(`NanoCpus`/`NanoCPUs` or an equivalent quota/period pair) must match. Missing
`HostConfig` (legacy/unknown inspect data) or any mismatch refuses reuse with an
error naming the reasons (`docker container <name> cannot be reused: …; wipe the
node to recreate it with the current template settings (stopped data is
preserved until wipe)`). Stopped container data and run state are preserved
until the node is explicitly wiped and recreated; equivalent normalized
capability sets/defaults are accepted.

`GET /api/v2/labs` rows carry both `owner` (the user id used for authorization)
and the additive nullable `owner_username`, resolved in one batch from the
current user record. An unknown or deleted user yields `null`; an imported
`author` string never affects either field. List rows also expose the
additive `yaml_kind` field: `simple` for schema-1 TeraLab YAML provenance
(`extensions.source`), `composed` for composed v2 project/working-copy
provenance (`extensions.compose`), or `null` for canvas, EVE-NG, legacy and
other non-YAML labs. The existing `composed` boolean is retained.

`GET /api/v2/labs/{id}` includes `lock` when a runtime lease is active. Pending
lab mutations are serialized per canonical lab id with a stable cross-process
lock under `<labsDir>/.locks/` (independent of the replaceable `.unl` inode);
guest quota-check-and-publish mutations also take a per-guest lock first, and
project-store locks follow the lab lock. Runtime leases are atomic with a
12-hour expiry: renewal by the same user refreshes expiry without changing
`created_at`, another non-admin sees `409 The lab is running under another user.`
with `owner`/`expires_at`, and an administrator may take over. Expiry deletion
and release apply only to the exact observed lease (a stale release cannot
delete a newer lease). A failed lab/node start releases only a newly created
lease from that failed attempt (and only when no sibling is running/unknown);
stopping or wiping one node keeps the lease until no running or unknown sibling
remains, then releases the observed lease. Guest quota operations are likewise
serialized per guest so concurrent cap-one creates or byte-limited replacements
produce deterministic results without consuming quota on failure.

Declared networks are standalone objects. A network is kept with zero, one or
many attached interfaces until it is explicitly deleted; deleting a node
detaches only that node's own interfaces and leaves the network in
`network_list`. Only `network_id` references to networks the lab does not
declare are cleared. The `.unl` format is unchanged.

### Host networks (uplinks)

A lab network may have `type: "host"` and a top-level `uplink` field. The uplink
binds that L2 segment to an operator-owned **Linux bridge** on the agent host;
TeraLab only adds and removes its own `tl*` veth port. It is not NAT, routing,
DHCP or a firewall change, and the host network object has no IP address.
`uplink` is required when `type` is `host` and forbidden for every other type.
It must be 1–15 bytes matching `^[A-Za-z0-9][A-Za-z0-9_.-]*$`, and may not be
`lo` or start with `tl`. Imported `cloud`/`nat`/`pnet*`/`internal` types keep
their stored type and run as isolated bridges.

The same `NetworkUplinkPolicy` checks every authoring path using the
**authenticated global role**; a request, lab file or XML `is_admin` field has
no effect:

| Operation | Admin | Editor / lab owner |
|---|---|---|
| Create, add, re-bind, re-type or delete a host network | allow | `403` |
| Keep an existing binding; rename/move/icon/visibility; attach/detach interfaces | allow | allow |
| Start, stop, console, capture on a lab with a host network | allow | allow |
| `POST /api/v2/labs/{id}/networks` | allow (stored binding) | allow (stored binding; no client `type`/`uplink`) |
| YAML import/apply, `.unl` import, duplicate, snapshot restore with a host network | allow | `403` |
| Trash restore and export | allow | allow |
| Demo guest lab | `422` | `422` |

Exact error messages:

- `403 Only an administrator may add or change a host network.`
- `422 Network "X" of type "host" requires an uplink.`
- `422 Network "X" has an invalid host uplink.`
- `422 Network "X" may not set an uplink unless its type is "host".`
- `422 Host uplink "br0" is not configured on the agent.`

`GET /api/v2/system/host` (admin-only) reports `host_uplinks`, the agent's
`TERALAB_HOST_UPLINKS` allowlist, and `bridge`/`uplink` flags on interface rows.
When an admin adds or changes a binding, the API reads that allowlist and
returns `422` for an unknown name or `503` when the agent cannot be reached;
unchanged bindings skip the call so offline saves still work. Start and ensure
re-validate: a binding removed from the allowlist fails start with `422`
naming the network and asking an administrator to re-bind or remove it.

`POST /api/v2/labs/{id}/networks` continues to require the effective editor
role. Client-supplied `bridge` names were already rejected; `type` and `uplink`
are now rejected too. The payload sent to the agent is built only from the
stored `network_list`, as `{id, name, type, uplink}` (with `uplink` only for
`host`). Legacy imported types are sent to the agent as `bridge` because they
run as isolated bridges; the network controller and start path use the same
payload builder so they cannot disagree. `LabService::start()` uses the same
stored values.

A demo guest is refused at start with `422` when the lab contains a host
network, even if that guest has an explicit edit grant on a non-guest lab.
Administrators and non-guest editors are unaffected.

Audit entries keep their existing `lab.save`, `lab.import`, `lab.apply`,
`lab.duplicate`, `lab.restore` and `lab.snapshot.restore` actions and gain a
`uplink_changes` detail (`network`, `uplink`, `change: added|changed|deleted`)
only when a binding actually changes.

Export maps host networks to `pnet0..pnet9`, keeps the `uplink` XML attribute
and prepends a warning comment that EVE-NG does not activate the binding;
more than ten host networks returns `422`. Re-importing without an admin re-bind
keeps the binding but start fails until it is allowlisted again. EVE-NG re-saves
drop the attribute, so the round-trip then becomes an isolated `pnetN`.

An ordinary save also reconciles runtime state for engine nodes that disappeared
from the submitted topology: after the new revision is written and XML-validated,
only those removed nodes are stopped and wiped (agent 404s are tolerated).
Changing a node from an engine type to `text`/`picture` counts as a removal;
metadata-only saves and renames of surviving nodes cause no lifecycle calls.
If cleanup fails after the durable write, the response is `500` and says that
the new revision was saved, naming the node; `details` includes `saved: true`,
`revision`, `node`, `node_name` and `runtime_cleanup_failed`. Nothing is rolled
back: stop/wipe the node or reconcile run state during maintenance. This is
separate from YAML apply, which requires a stopped lab and uses its more
conservative id/name remapping rule.

Re-importing the same file deduplicates the `.unl` filename with `-2`, `-3`, …
and, for `.unl` imports, applies the selected numeric suffix to the display name
as best-effort collision clarity. It is not a global name-uniqueness rule:
lab ids remain the identity, the first import keeps its original name, and
Create may still reuse display names intentionally.

A demo guest additionally passes the per-lab caps described in
[Per-lab demo limits](#per-lab-demo-limits); a violation answers `422`.

### Input bounds

Authored topology and metadata are bounded before any file is written or any
input is echoed. The same caps apply to JSON create/save, YAML import/apply and
`.unl` import; `.unl` files already on disk remain readable.

| Field | Cap |
|---|---|
| Nodes per lab | No fixed cap |
| Networks per lab | No fixed cap |
| Interfaces per node | No fixed cap (integer-generated counts from YAML `ports`/linked indexes or a `.unl` `ethernet` attribute are bounded lab-wide by the input-size-derived generation limit) |
| Node RAM | 64–131072 MiB (Dynamips 64–8192 MiB); omitted/null defaults to 512 MiB |
| Lab, node and network label | 128 bytes |
| Description / body | 64 KiB each |
| Node startup `config` | 64 KiB |
| Tags | 20 tags × 32 bytes (longer tags are truncated, extra tags dropped) |
| Host uplink binding | 1–15 bytes, `^[A-Za-z0-9][A-Za-z0-9_.-]*$`, not `lo`/`tl*`; only with `type: host` |
| Lab, node, template and image ids | `^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$` |
| Node route reference | 128 bytes, no control characters |
| Snapshot and API-token ids | 32 lowercase hex characters |

RAM is a MiB integer in JSON create/save, `.unl` import and YAML compilation.
Integers and integer-form strings (HTML number inputs) are accepted. Omitting
the field or sending `null` means **512 MiB**; an explicit `0`, a negative
value, a fraction, non-numeric text or a value above the applicable maximum is
rejected with `422` instead of being clamped. The error is field/node-specific:
`details.field = "ram"`, `details.node` holds the node id, and `details.min`,
`details.max` and `details.default` carry the applicable bounds. Text and
picture annotations have no engine RAM and are outside this check. The Go agent
keeps the same 64–131072 / 64–8192 bounds as defense in depth; the demo cap in
[Per-lab demo limits](#per-lab-demo-limits) is a separate quota and still
clamps guest imports before authoring validation.

Labels, names, descriptions, bodies and configs reject C0 control characters
(descriptions/bodies/configs allow tab, newline and carriage return) and DEL.
A request that exceeds a byte cap answers `422`; a JSON/upload body above the
transport limit answers `413`. A malformed route id (`{id}`, `{node}`,
`{snapshot}`, template/image/token id) answers `422` before any lookup.

`.unl` remains the only stored format. YAML is an authoring layer compiled into
the same lab model on import and apply; see [`LAB-YAML.md`](LAB-YAML.md).

### YAML labs

`POST /api/v2/labs/import` detects YAML by a `.yaml`/`.yml` extension; `.unl`
selects the XML parser; any other extension is sniffed (content whose first
non-whitespace byte is `<` is XML, otherwise YAML). A failing XML parse of a
non-XML-looking file is retried as YAML. If both fail, the `422` message
contains both errors, prefixed `XML:` and `YAML:`. YAML/v2 interface spellings
accept non-canonical slotted aliases (for example `e0/4`) within the 0–255
physical port range and normalize them to canonical stored names with an
`interface_normalized` warning; indexes above 255 are errors, and alias plus
canonical spelling of the same physical port is refused as a duplicate
attachment. Schema-1 and v2 plan address-overlap comparisons are capped at
1,048,576 checks per plan (`budget_exceeded` on exhaustion). Invalid `apiVersion:
teralab.io/v2` documents (including archive filenames, invalid UTF-8 and
schema/path validation failures) return a structured `422` error whose
`details.diagnostics` carries the plan diagnostic objects; they never surface
as a `500` and create or change no lab. YAML imports are created
through the normal create pipeline: new lab id, revision 1, uploader as owner,
and the YAML `author` when present. The audit entry is `lab.import` with
`{"source":"yaml"}`.

The YAML input cap and the compiled `.unl` cap are separate. The input cap is
10 MB of YAML; the compiled lab is XML with base64 configs and the embedded
source. A YAML under 10 MB that would serialize to a `.unl` over 10 MB is
rejected with `422` before a lab is created. YAML nesting is capped at 32
levels and collection aliases at 128, so anchors cannot expand without bound.

The `apiVersion: teralab.io/v2` envelope is dispatched through the composition
plan layer: a Lab envelope references one Topology source, Topologies may
instantiate child `topologies` recursively with repeated sources, devices may be
inline or `source` references to reusable Device files, and startup config
fragments may be inline or relative source files. Scoped variables,
exact/wildcard authority selectors (including child-instance variable
shorthand), typed substitution (including CIDR operations), variable-rendered
startup configs, cross-topology links, depth/budget limits, full-tree
provenance, and scoped IPv4/IPv6 address pools/allocations are resolved during
planning. Resolved variable values (including read-only allocation CIDRs) appear
in `variables`, the topology tree in `instance_tree`, the topology allocation
section in `allocations` (identity/pool/CIDR/flags), and the generated lock
document in `lock`; resolved links include declaring-scope/original-endpoint
provenance. Existing schema 1 documents keep their exact compiler output, and
`POST /api/v2/labs/validate` remains schema 1-compatible.
`POST /api/v2/projects/plan` accepts `{files, root?}`, `{yaml, filename?}`,
`{uploadId, root?}`, or `{labId, projectRevision}` and returns structured
diagnostics (stable keys `severity`, `code`, `message`, `sourceFile`,
`fieldPath`, `resourceId`, `line`), counts, composition metadata and optional
resolved output without writing anything. At JSON request boundaries
(`/projects/plan` and `/labs/{id}/apply` with `files`), `files` must be a JSON
**object** mapping relative paths to text; a JSON array/list answers `422`
(`files must be a mapping of relative paths to file contents.`). Numeric-only
logical paths such as `"0"`, `"123"` and sequential `"0"`..`"n"` remain string
paths and round-trip unchanged through uploads, snapshots, manifests/hashes,
plan, import/apply, stored project files and backup restore. With `includeResolved: true`, the
`resolved` object includes a canonical single-file resolved YAML marked
`kind: ResolvedPlan`, `resolved: true`, `format: teralab-resolved-v1`; it is an
inspection/download artifact and is rejected as authored Lab/Topology/Device
source input. The UI shows a read-only resolved preview and download alongside
the ordinary `.unl` export link. Project uploads use temporary
owner-bound staged sessions (`POST /api/v2/project-uploads` and related
endpoints), are frozen only after every file uploads, contain no archive/ZIP
input support, and are consumed by successful import/apply/replace. Uploads
require a valid `Content-Length` header and are read in bounded chunks up to
the 10 MB per-file cap (`413` on missing/mismatched/oversized bodies).
Per-owner aggregate quotas (default 16 active sessions, 1024 files, 64 MiB;
configurable via `TERALAB_PROJECT_UPLOAD_MAX_SESSIONS_PER_OWNER`,
`TERALAB_PROJECT_UPLOAD_MAX_FILES_PER_OWNER`,
`TERALAB_PROJECT_UPLOAD_MAX_BYTES_PER_OWNER`) return `429` with
`details.code = "project_upload_quota_exceeded"` and `quota`/`limit`/`current`.
Files that are also directory prefixes (`a` and `a/b`) are rejected in both
orders with stable `path_conflict` (`422` on upload/file writes). Import and
successful apply retain the source tree in a private per-lab working-copy store
and record applied project revision/hash, stable node-ID mapping, instance
tree/counts and the CIDR allocation ledger in `extensions.compose`.
`POST /api/v2/projects/plan` includes allocation state and the generated
`teralab.lock.yaml` content; plan never writes it into the working copy. Apply
uses the existing ledger authoritatively and validates any supplied lock
against retained records. EVE-NG round-trips drop `extensions.compose`, so
without a committed lock the next composed apply allocates afresh; a lock
restores reproducible addresses. See
[`LAB-YAML.md`](LAB-YAML.md#composed-v2-yaml-flat-envelope).

Stored-project endpoints use the same lab access rules. `GET
/api/v2/labs/{id}/project` and `GET /api/v2/labs/{id}/project/files?path=`
are read-only and available to viewers; they never compile and return the file
tree/content, `projectRevision`, hash and staleness. Mutations (`PUT`/`DELETE`
`/api/v2/labs/{id}/project/files?path=` and `POST
/api/v2/labs/{id}/project/replace`) require the editor role, CSRF and the
expected `projectRevision` (JSON body, query, or `X-Project-Revision`). They
atomically advance `projectRevision` once and never validate or compile the
lab; stale revisions return `409` with `details.projectRevision`. Saved files
apply the same path, UTF-8, archive-rejection, path-prefix-collision and
256-file/10 MB limits as uploads. Persisted manifests are validated on load and
backup restore (normalized paths, no non-adjacent prefix conflicts, recomputed
content hash match, confined under `<labDir>/files/`, symlink escapes rejected).
Working-copy readers hold a shared per-lab lock and replacements hold it
exclusively, so a reader waits through the swap gap and observes a complete old
or new revision rather than a partial tree. Bootstrap/maintenance orphan
cleanup recognizes only `.staging-<labId>-<12hex>` and
`.old-<labId>-<12hex>` trees plus the per-lab lock files; it skips active or
locked trees, removes stale orphans only after a 300-second grace period, and
preserves unknown/suffixless names and ambiguous leftovers. If the live tree is
absent and exactly one valid `.old-<labId>-<12hex>` copy (valid manifest and
file hashes) exists, cleanup restores it to the live path without deleting it;
a corrupt/present-but-invalid live tree or multiple valid old copies are left
untouched for manual review. There is no source history and no project-archive
download endpoint.
Logical project paths are text strings, including numeric-only names such as
`0` and sequential `0..n`; they stay strings through upload, snapshot, manifest,
working-copy and backup round-trips, and `?path=0` addresses the `0` file.
`GET /api/v2/labs/{id}/composition` returns schema version, applied manifest,
instance tree, node-ID mapping (string-keyed JSON object even for numeric
device IDs), allocations, project revision/hash, nested `project` with
`canEdit`/`permissions`, and staleness. Staleness distinguishes `source_newer`
(draft differs from applied project), `canvas_newer` (canvas/snapshot changed
the lab revision) and `both`, plus `current`; snapshot restore leaves source
stale without changing it. Editing drafts is allowed while nodes run; applying
a saved revision still requires stopped nodes and the expected lab/project
revisions. Applying `{files, root?, revision?}` and saved-revision/upload
applies update the `.unl` and working copy transactionally, restoring the
prior lab on working-copy commit failure and consuming the upload only after
success; import and duplicate roll back all created state on failure. The
store is unencrypted and included in backups; project file APIs expose raw
source/config text to authorized lab users, so do not store secrets there.
Secret-manager substitution remains deferred.

Apply also accepts the plan-style JSON project input
`{files, root?, revision?}` in addition to `yaml`, `uploadId` and saved
`projectRevision`; it compiles the immutable snapshot through the same stopped,
revision, policy and allocation-ledger guards, then updates the lab and working
copy transactionally and advances `projectRevision` once. Applying schema 1
over a composed lab still warns and removes composition/working-copy state.

`POST /api/v2/labs/validate` (editor role, CSRF) is a dry run. It compiles and
resolves templates but writes nothing:

```json
{"yaml": "schema: 1\nname: Dry run\n…", "filename": "dry-run.yaml"}
```

It returns HTTP 200 even when the document is invalid; `yaml` is required
(`422` otherwise):

```json
{
  "status": "success",
  "data": {
    "valid": false,
    "errors": ["Node \"R1\": template \"nope\" was not found."],
    "warnings": [],
    "counts": {"nodes": 0, "networks": 0, "links": 0}
  }
}
```

`counts.links` counts cabled interface ends (a point-to-point entry contributes
2), and `counts.networks` counts every declared/generated network; standalone
networks are retained when the lab is stored.

`POST /api/v2/labs/{id}/apply` (editor role, CSRF, lab access) replaces a
stopped lab's name, description, body, tags, nodes and networks from YAML:

```json
{"yaml": "schema: 1\nname: Rebuilt\n…", "filename": "rebuilt.yaml", "revision": 7}
```

Only `yaml` is required. `filename` supplies the provenance file name
(otherwise the existing name is kept, or `lab.yaml` for a lab without a
marker); `revision` makes the call conditional on the current lab revision
(omitted or explicit `null` skips only that revision check; authorization,
stopped-lab, policy and lock checks still apply; any other supplied
non-integer value answers `422`). Invalid `apiVersion: teralab.io/v2` apply input returns
the same structured `422` with `details.diagnostics`. On
success it preserves the lab id, path/folder, owner and `created_at`,
increments `revision` by one, restamps the YAML provenance, and handles node
run directories by identity: surviving ids keep their run dirs only when every
surviving old id still names the same node; removed ids are wiped; a reorder or
rename that changes what a surviving id refers to wipes **all** old node run
directories to prevent cross-inheritance. Response:

```json
{"status": "success", "data": {"id": "…", "revision": 8, "…": "…"}, "meta": {"warnings": []}}
```

Errors: `409` if any node is not confirmed stopped (read-only status check;
running, unknown or agent-status error answers `Stop and wipe the lab before
applying YAML.`) or if the supplied `revision` is stale (`details.revision` is
the current revision); `422` on a compile/structured v2 validation error, a
non-integer supplied `revision`, or when the compiled `.unl` would exceed 10 MB
(nothing is written in either case); `404` for an unknown lab and `403` without
access to it. Post-write runtime-cleanup failures on apply use the same honest
`500`/`saved: true` shape as save and snapshot restore.

Both import and apply report the same warning objects as `.unl` import in
`meta.warnings`: `{"type","message","node"?,"network"?,"value"?}`. For YAML
labs the practical warnings are `image_unmapped` (image not in the store),
`network_unsupported` (non-bridge network type) and `interface_normalized`
(accepted non-canonical slotted alias such as `e0/4` normalized to `e1/0`,
within the 0–255 physical port range); `image_missing` (docker node without a
container reference) and `node_unsupported` (no engine for the type) are shared
defensive/forward-compatible cases. Schema-1 validate/import/apply, v2 plan
diagnostics and legacy `.unl` imports report normalized aliases; out-of-range
indexes above 255 are errors, and alias plus canonical spelling of the same
physical port is refused as a duplicate attachment. Apply also reports
`run_state_reset` when changed node order/names forced all old run directories
to be wiped.

YAML provenance is stored in the lab's `<extensions>` block and exposed by
`GET /api/v2/labs/{id}` as `data.extensions.source`:
`{kind: "yaml", name, sha256, revision, text}`. The editor's YAML source panel
appears only when this marker exists. EVE-NG re-saves drop `<extensions>`, so
the marker disappears after an EVE-NG round-trip; the lab itself remains a
normal TeraLab v2 lab.

Create example:

```sh
curl -b jar -X POST -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d '{
    "name":"Demo",
    "networks":[{"id":"0","name":"Net-1"}],
    "nodes":[
      {"id":"1","name":"R1","type":"qemu","image":"/var/lib/teralab/images/qemu/base.qcow2",
       "cpu":1,"ram":512,"interfaces":[{"id":0,"network_id":"0"}]},
      {"id":"2","name":"PC1","type":"vpcs",
       "interfaces":[{"id":0,"network_id":"0"}]}
    ]}' $B/api/v2/labs
```

Start and check:

```sh
curl -b jar -X POST -H "X-CSRF-Token: $CSRF" $B/api/v2/labs/<id>/start
curl -b jar $B/api/v2/labs/<id>/nodes
```

## Nodes and consoles

The public node contract is lab-scoped:

- `POST /api/v2/labs/{id}/nodes/{node}/start|stop|wipe`
- `POST /api/v2/labs/{id}/nodes/{node}/console`
- `GET /api/v2/labs/{id}/nodes/{node}/status`
- `GET /api/v2/labs/{id}/nodes` for the whole lab

Every route resolves the canonical lab, requires the effective `edit` role
(`read` for status and the lab node list), and derives the agent node id from
the authorized lab+node pair. The client never sends an agent node id.

**Canonical node resolution.** Engine node ids are persisted verbatim and must
be non-empty, unique within the lab, and map to distinct derived agent ids after
unsafe-character replacement and 64-character truncation. JSON create/save keep
the existing node-id grammar; `.unl` import and snapshot restore validate engine
node ids, including derived agent-id collisions, before writing and answer
`422` without creating or changing a file or snapshot. Display-only text/picture
elements stay in their own namespace and are exempt from engine identity checks.
A node route `{node}` matches an exact engine node id first, then a unique node
name (engine nodes are preferred over display-only elements); a reference that
matches more than one node answers `409` before any agent call. Node ids and
names are never silently renamed or remapped.

**Already-stored ambiguous labs.** Stored-lab loading remains tolerant, so an
existing lab with blank, duplicate or colliding engine node ids remains readable
and exportable, but runtime and mutation actions — lab/node start, stop, wipe,
status/list, console, capture open/stop, delete, save, apply, snapshot create
and snapshot restore — refuse it with `409` (`This lab has ambiguous node
identity and cannot run until it is repaired: … No agent action was taken.`) or
`422` for strict import/snapshot writes; no agent action runs and stored runtime
state is not wiped. TeraLab performs no automatic node-id, agent-id, run
directory, console or capture remapping. For safe recovery, keep a copy of the
lab (for example the exported `.unl`), resolve the duplicate/blank/colliding
engine node ids to distinct values in that copy, and re-import the corrected
file as a new lab; runtime directories are keyed by the original derived agent
ids, so review or remove leftover old runtime state separately rather than
assuming it belongs to the recovered lab.

**Engine identifier allocation.** IOL reserves each node's application and
peer socket IDs as a disjoint pair in the actual per-uid `netio<uid>` /
`netl1<uid>` namespace (per-lab UID, or the shared UID namespace across labs in
shared/rollback mode), preferring the stable hash and probing deterministically
for a free pair; collisions are remapped without disturbing running nodes. VPCS
reserves its `-m` MAC offset per L2 bridge scope (first network, or lab/node
fallback) across 0–255 with deterministic probing. Reservations are released on
stop, wipe, process exit or failed start; exhaustion fails start closed with an
engine-unavailable error naming the IOL UID namespace or VPCS L2 scope.

Console responses return:

```json
{
  "kind": "telnet",
  "token": "<capability>",
  "expires_in": 60,
  "ws_path": "/ws/console",
  "subprotocol": "teralab.console.<capability>"
}
```

`ws_path` is never given a query string: the token must not land in access
logs, browser history or proxy logs. Open the socket with
`new WebSocket(ws_path, [subprotocol])`; the agent reads the token from
`Sec-WebSocket-Protocol`. VNC responses also carry `password`; a TCP console
response carries `port` and uses `/ws/tcp`. The token is a short-lived
capability and is never logged by the API.

The console capability expires after **60 seconds** and is deliberately
replayable within that TTL: a client may reconnect with the same token, for
example after a dropped WebSocket, without issuing another console request.
It remains bound to its user and node.

Query-token transport is **not supported**: the API never emits `?token=…` in
`ws_path` and the gateway rejects query tokens. Do not construct one. The
gateway also rejects foreign or missing/null `Origin` headers on browser
console sockets, so a token cannot be replayed from another origin. Node
start re-checks the demo caps, the memory floor and the template policy; stop and
wipe require the same lab role but are never blocked by an authoring cap, so a
guest can always tear down its own lab.

The console WebSocket gateway admits at most 32 concurrent connections globally,
8 per authenticated user and 4 per node; an excess handshake answers `429`
(`too many console WebSocket connections`). Inbound messages are capped at
1 MiB, the gateway sends pings every 30 seconds, requires a pong within 90
seconds, and enforces a 10-second write deadline. Capacity is released on
failed handshakes, close, liveness expiry and shutdown. Shutdown stops new
admissions and closes upgraded connections.

The former raw `/api/v2/nodes/start|stop|wipe|status|console` routes were
removed. Clients that built `<lab-id>-<node-id>` themselves must switch to the
lab-scoped routes above; the server derives that id.

## Live packet capture

A capture covers one connected interface on one running node. The `index`
path parameter is the zero-based position in the lab's **stored** interface
array; it is not an IOL-encoded id, a host ifname, a tap name, a bridge or an
agent node id. The API authorizes the canonical lab and derives the stored
node id and agent id itself. Host ifnames, tap/bridge names, executable paths
and extra argument fields are rejected, and the agent re-derives the capture
point before issuing any capability.

Creation requires the effective `editor` role on that lab. Cookie clients send
`X-CSRF-Token`; bearer clients need the `write` scope. Read-only users and
read-only tokens cannot create or stop captures. Another user's lab is refused
before the agent is contacted.

### Create and stream

```sh
curl -fNsS -b jar -H "X-CSRF-Token: $CSRF" -H 'Content-Type: application/json' \
  -d '{"capture_filter":"icmp","snaplen":0,"max_seconds":60}' \
  "$TERALAB_URL/api/v2/labs/$LAB/nodes/$NODE/interfaces/0/captures"
# or: -H "Authorization: Bearer $WRITE_TOKEN" without a cookie
```

All request fields are optional:

| Field | Default | Accepted range | Notes |
|---|---:|---:|---|
| `capture_filter` | empty | ≤ 1024 bytes | One BPF expression, no C0/DEL controls; numeric addresses recommended |
| `snaplen` | `0` | `0` or 64–262144 | `0` captures full packets |
| `max_packets` | `100000` | 1–100000 | `0` selects the default |
| `max_bytes` | `16777216` | 1–67108864 | `0` selects the default |
| `max_seconds` | `300` | 1–3600 | `0` selects the default |
| `labels` | empty | three strings ≤ 128 bytes | `lab`, `node`, `interface` display labels only |

The `201` response carries `status: "success"` and `data` with the capture
`id`, single-use `token`, `expires_in` (60 seconds), `format: "pcapng"`,
`interface_index`, effective `limits`, and the stream contract:

```json
{
  "status": "success",
  "data": {
    "id": "<32 lowercase hex>",
    "token": "<43-char base64url capability>",
    "expires_in": 60,
    "format": "pcapng",
    "interface_index": 0,
    "stream_method": "POST",
    "stream_path": "/capture/stream",
    "stream_header": "X-TeraLab-Capture-Token",
    "ws_path": "/ws/capture",
    "subprotocol": "teralab.capture.<capability>",
    "limits": {"max_packets": 100000, "max_bytes": 16777216, "max_seconds": 300, "snaplen": 0}
  }
}
```

The token is a capability and is **never** placed in a URL or query string.
For raw API consumption put it in the single stream header:

```sh
curl -fNsS -X POST \
  -H "X-TeraLab-Capture-Token: $CAPTURE_TOKEN" \
  "$TERALAB_URL/capture/stream" | wireshark -k -i -
```

The endpoint replies `application/x-pcapng` with `Cache-Control: no-store` and
`X-Content-Type-Options: nosniff`, and has no `Content-Length`. Exactly one
header value is accepted; cookie-only authorization and query tokens are
rejected, and no cross-origin CORS is enabled. Ctrl-C closes the stream and
stops the remote capture. A token is single-use and can be redeemed by either
the raw stream or the browser WebSocket.

Browser clients open `ws_path` with `Sec-WebSocket-Protocol:
teralab.capture.<capability>`. Binary frames are consecutive unmodified pcapng
bytes; text frames are bounded JSON events (`ready`, `packet`, `status`,
`end`, `error`). Concatenating the binary frames produces a valid pcapng export.
An interrupted socket is partial: replaying its capability is refused, and a
new capture must be created. If the browser cannot construct the WebSocket
after a successful creation, it removes the failed tab, restores the previous
active selection and best-effort deletes the server capture once.

Capture WebSocket inbound control frames are capped at 64 KiB; capture and
console gateways send pings every 30 seconds, require a pong within 90 seconds,
and enforce a 10-second write deadline. Each capture gateway admits at most 32
concurrent connections globally, 8 per authenticated user and 4 per node; an
excess upgrade answers `429` (`too many capture WebSocket connections`) after
finishing the session. Raw and browser streams are cancelled when the client
disconnects idle; closing a stream stops the capture, escalates to kill
surviving capture children if needed and waits for reaping before cleaning its
workspace. Agent shutdown stops capture admissions, cancels active captures
before HTTP shutdown and closes upgraded connections, preserving final capture
events when draining in time.

### Desktop Wireshark launch

The browser performs a fresh handshake with an optional per-user TeraLab
Capture Helper on `http://127.0.0.1:17654`, which returns a `launch_id` and an
S256 `code_challenge` while keeping the verifier in helper memory. The browser
then calls the same authenticated creation route with:

```json
{
  "delivery": "desktop",
  "launch_id": "<helper-generated, 8-128 printable chars>",
  "code_challenge": "<43-char base64url of 32 bytes>",
  "code_challenge_method": "S256",
  "capture_filter": "icmp"
}
```

The response contains the `id`, `launch_id`, single-use `launch_code`,
`expires_in`, `format`, `interface_index`, effective `limits` and
`exchange_path: "/api/v2/capture/desktop/exchange"`. It deliberately contains
**no** raw token, stream path, WebSocket path or subprotocol. The browser sends
the response to the loopback helper, which proves possession of the verifier:

```sh
curl -fNsS -X POST -H 'Content-Type: application/json' \
  -d '{"launch_id":"...","launch_code":"...","code_verifier":"..."}' \
  "$TERALAB_URL/api/v2/capture/desktop/exchange"
```

`POST /api/v2/capture/desktop/exchange` has no cookie, session, CSRF or bearer
requirement — the earlier authenticated launch is its narrowly scoped
authorization. It requires HTTPS, except on a loopback development server, and
is rate-limited by client address and launch id. Failures are generic
(`400` with the same message for a bad verifier, wrong launch id, expiry or
replay). The response returns the one-shot raw capability and stream
parameters to the helper only. The helper never receives session cookies,
CSRF tokens, long-lived API tokens or browser capabilities, and starts
`wireshark -k -i TCP@127.0.0.1:<port>` with a single authenticated loopback
relay. Wireshark itself is user-installed and is not bundled or launched by
the server. The helper bounds the exchange request to a short timeout while the
capture stream keeps bounded connection/TLS and response-header waits with no
whole-body timeout, follows cancellation, reports post-header body/framing
errors as `relay_failed`, and bounds local API failure history per key and
globally.

### Stop and errors

`DELETE .../interfaces/{index}/captures/{capture}` uses the same role, CSRF and
bearer-write rule as creation. The id must be 32 lowercase hex characters. The
agent checks the id, node, interface and owning user, so another user in the
same lab cannot stop a guessed capture. An already ended or foreign capture
answers `404`, which clients treat as already stopped. Closing the raw or
WebSocket stream is the normal stop path; DELETE is for automation and for
stopping a stream owned by another client connection.

Errors follow `401` unauthenticated, `403` role/CSRF/scope, `404` unknown
lab/node/capture, `409` stopped node, disconnected interface, active capture or
ambiguous stored node/lab identity, `422` invalid route/options, `429`
user/global capacity or WebSocket connection admission, and `502/503` agent or
capture-program failure. No host path, program stderr, BPF string, packet
field, capability, launch code or PKCE material appears in an API response or
an audit record. Creation, successful and failed desktop exchanges, and
explicit stops are audited with only server- or agent-validated metadata.

## Networks, engines, images

- `POST /api/v2/labs/{id}/networks` with `{"networks":[{"id":"0","name":"Net-1"}]}`.
  Requires the effective `edit` role on the canonical lab. Every id must be
  declared in the lab's `network_list`; unknown ids and any client-supplied
  `bridge`, `type` or `uplink` field answer 422. The agent allocates the bridge
  from the stored definition, including a host network's binding.
- `POST /api/v2/labs/{id}/networks/cleanup` requires the same lab role and
  removes only that lab's bridges.
- `GET /api/v2/engines` reports `name`, `available` and, when the agent
  supplies one, `version` for qemu/vpcs/dynamips/iol/docker. Engine `binary`
  paths and other absolute host paths are **never** returned, to any role;
  TemplatePicker availability is unchanged.
- `GET /api/v2/system/status` is administrator-only (403 for editor/user/guest)
  and reports `status`, product version, `php`, `os`, `database`, user and lab
  counts. Unauthenticated requests answer 401. Public health and version
  endpoints do not expose the PHP version.
- `GET /api/v2/docker/images` is **admin-only** and lists already-pulled
  container image references for the node Inspector. The response is
  `[{"reference":"…"}]`; Docker-internal ids, sizes, timestamps, and host paths
  are not exposed. It never pulls or deletes an image. Docker or the agent
  being unavailable returns 502.
- `GET /api/v2/system/host` is **admin-only** and reports load, CPU usage
  (`cpu_usage_percent`), disk, nodes, engines, host interfaces, the configured
  `host_uplinks` allowlist and per-interface `bridge`/`uplink` flags. Editors,
  users and guests get 403 and never make this call for the uplink picker.
- `GET /api/v2/labs/{id}/nodes` reports per-node `state` and `ready`; `ready`
  turns true after a node boots, not when the process starts, and turns false
  again when the node stops. `state` (`running`/`stopped`) is only the engine
  process state and is unchanged by these semantics. `ready` is best-effort and
  means different things per engine:
  - **QEMU:** QEMU has produced console output (firmware, bootloader or kernel
    messages). It does **not** mean a usable login prompt or a configured guest;
    a booting guest can be ready while its console cannot yet be driven.
  - **IOL and VPCS:** the console prompt probe succeeded (the agent observed a
    device prompt on the node console).
  - **Docker:** the template-declared `options.docker.ready_command` probe
    passed (and its interfaces attached), or — when no probe is declared — the
    container is running. A probe that times out fails the start with the last
    probe output.

  No separate console-ready field or UI badge is added; clients that need a
  usable prompt for QEMU must check the console themselves. Lab node status
  responses (list and single-node status) omit internal agent image-inventory
  fields (`image`, `images`, `iso`, `kernel`, `initrd`, `disks`,
  `backing_file`, `image_inventory_version`), so absolute host image paths are
  not exposed there.
- `GET /api/v2/system/logs?source=api|agent` tails logs (admin).
- `GET|PUT /api/v2/system/settings` reads/updates runtime settings; see
  [System settings](#system-settings).
- `GET /api/v2/system/backup` downloads a zip; `POST /api/v2/system/restore`
  restores labs/templates/settings/metadata and stages the database.
- `GET|POST /api/v2/system/tokens` and `DELETE /system/tokens/{id}` manage
  scoped bearer tokens.
- `GET /api/v2/system/mcp/metrics` is administrator-only and returns recent
  local MCP tool/rate-limit counts, outcomes and latency aggregates under
  `data` (optional `window` seconds, default 86400). The remote MCP server
  itself is documented in [MCP](MCP.md) and is disabled by default.
- `GET|POST /api/v2/images`, `GET|DELETE /api/v2/images/{id}`, `PATCH` to rename.
  Reads (`GET`) stay available to every authenticated user; upload, rename,
  delete, template mapping, and legacy import require the `admin` role.
  Non-admin list/show rows omit the absolute `path` and `backing_file` fields
  (and never contain store-root paths); administrators retain both for
  diagnostics. Portable `reference`, `sha256`, `format`, `size`, `template`,
  `external` and catalogue reads are unchanged, and internal `ImageStore`
  resolution and admin mutation responses keep their existing shape.
- `DELETE /api/v2/images/{id}` refuses a referenced image with `409`: the check
  resolves lab node `image`, `iso`, `kernel` and `initrd` references, template
  `options.qemu_disks` image references (including templates not attached to a
  lab), and active images reported by running nodes (primary, ISO, kernel,
  initrd and extra-disk images; stopped nodes do not pin an image). Lab and
  template refusals name the referencing object (`The image is referenced by
  lab "…".` / `template "…".`); a running node answers `The image is in use by a
  running node.`; no response includes an internal image host path. Deletion
  answers `503` and changes nothing when the agent status is unavailable, the
  agent image inventory is missing/mixed-version/incomplete/malformed or has an
  unknown runtime state (the versioned inventory contract requires
  `image_inventory_version: 1` with complete per-node `images` lists), or the
  lab/template inventory is unreadable, incomplete or unavailable. A stopped
  node whose recorded paths are unavailable reports no active paths and does not
  block deletion; an unresolved path on a running node omits the inventory
  version marker and blocks deletion fail-closed with `503`. A lock timeout
  waiting for concurrent image use answers `409 The image store is busy; retry
  the image deletion.` Deletion holds the exclusive image-usage lock
  across the final reference check and store removal; lab/template persistence,
  lab/node start and apply, snapshot/trash restore, backup restore and
  pending-restore apply hold the shared lock so a new reference cannot slip in.
  Store cleanup is canonical-path limited: a validated managed per-image
  directory may be removed recursively without following symlinks, a flat-layout
  row removes only its own store file, and an adopted external row removes only
  its store-side link/file (never the external target); sibling files/images and
  unmanaged directories are preserved (an unmanaged directory answers `409`).
- QCOW2 image upload and legacy adoption inspect the file through the agent
  with the unprivileged engine credential and the configured image group
  (`TERALAB_IMAGE_GID`, deduplicated, omitting unset ids and the primary gid).
  A group-readable image (for example `0640` owned by the image group) is
  inspected in place without a temporary copy. If the inspecting identity
  cannot read the file, the agent copies it into a private `0700` temporary
  directory containing a `0600` copy owned by the inspecting identity; the
  fallback copy is bounded to 4 GiB, honors cancellation and is removed on
  success and every failure. A file larger than 4 GiB that needs fallback
  fails inspection instead of being copied, and the live image-store file and
  mode are never changed.
- Template and image catalogue mutations require the `admin` role; editors,
  users, and demo guests are read-only. This prevents an editor from shadowing
  an allowlisted built-in template or replacing a shared image.
- Uploads larger than the PHP `post_max_size` return 413 with an actionable
  message; the installer raises the PHP limits to 4G.
- `GET /api/v2/templates` lists built-in and custom YAML templates. Template
ids, like lab and image ids, must match
`^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$`; other shapes answer `422`.
- `GET /api/v2/templates/{id}` returns a template and its YAML.
- `GET /api/v2/templates/{id}/export` downloads a template YAML.
- `POST /api/v2/templates/import` imports YAML (multipart `file`).
- `POST /api/v2/templates/{id}/duplicate` creates a custom copy.
- `PUT /api/v2/templates/{id}` creates/updates a custom YAML template.
- Built-in template ids are reserved. `PUT`, `DELETE`, and `import` answer
  `409 Built-in template IDs are reserved.` when the id exists under
  `api/templates/builtin/`. Duplicating a built-in produces a non-reserved
  `<id>-copy` custom template and never overwrites the built-in.
- Template, node and network `icon` values are allowlisted: `""` or exactly one
  existing basename from `html/images/icons/` (names may contain spaces, e.g.
  `Cisco ACS.png`; the shipped network icons include `lan.png`,
  `lan-segment.png` and `cloud.png`). Paths, `..`, `/`, `\`, control
  characters, URLs, and unknown names answer `422`.
- Picture annotations (`type: picture`) accept only `""`, a
  `data:image/(png|jpeg|gif|webp|svg+xml);base64,...` URI whose base64 payload
  is at most 512 KiB (`PicturePolicy::MAX_ENCODED_BYTES`), or a same-origin
  `/images/...` path that resolves to an existing non-PHP regular file under
  `html/images/`. `javascript:`, `file:`, protocol-relative values,
  `http(s)://`, `/api/...`, traversal, query/fragment strings, and over-cap
  data URIs answer `422`. A legacy lab whose picture uses a disallowed value
  stays readable: the value is preserved and reported as a `picture_blocked`
  warning, and a save that still contains it is rejected until it is replaced.
- The `PUT`/`POST` template endpoints validate a bounded `options.docker`
  block (`image`, `console_command`, `cap_add`, `pull`, `daemons`,
  `config_path`, `ready_command`, `ready_timeout_seconds`); unknown keys are
  rejected, and `kind: docker` requires `options.docker.image`. `daemons` is a
  list of at most 12 unique names from a fixed FRR allowlist; `config_path` is
  an absolute container path (`^/[A-Za-z0-9_./-]{1,200}$`) with no `..` segment,
  and it may not target `/proc`, `/sys` or `/dev`. `ready_command` is an
  optional argv of 1–8 strings: element 0 must be an absolute path
  (`^/[A-Za-z0-9_./+-]{1,255}$`) and trailing arguments are bounded plain
  strings (`^[A-Za-z0-9_./:=+ -]{1,128}$`) passed as separate `docker exec`
  arguments, never through a shell. `ready_timeout_seconds` is 1–30 (0 selects
  the 10 s default). With no `ready_command`, a Docker node is ready as soon
  as its container runs. Template YAML is capped at 256 KiB, with at most
  64 `options` keys and 16 `defaults` keys, 16 nesting levels and 8 collection
  aliases.
- The same endpoints validate `options.qemu_disks` for every template kind: a
  list of at most three `{slot, …}` entries with unique slots `virtiob`,
  `virtioc`, `virtiod` (the primary disk stays the node image, `virtioa`), each
  setting exactly one of `image` (an image-store reference) or `size_gb`
  (integer 1–100). The block is *used* only by `kind: qemu` nodes: those agent
  specs carry it, other engines ignore it, and a template without the block is
  unchanged. Image references resolve at node start; a reference that is not
  in the store, or whose stored file is missing, fails the node start with
  422.
- `DELETE /api/v2/templates/{id}` removes a custom template.
- `PUT /api/v2/images/{id}/template` maps an image to a template.
- `GET /api/v2/jobs`, `GET /api/v2/jobs/{id}` report job records; lab
  start/stop/wipe return `job_id`. Admins see every job; every other user sees
  only jobs they created. `POST /api/v2/jobs/{id}/cancel` applies the same
  creator-or-admin check and cancels **queued** jobs only; a running job (or
  any non-queued job) answers `409 Only queued jobs can be cancelled; running
  synchronous operations cannot be aborted.` Current lab start/stop/wipe
  producers create synchronous `running` jobs, so queued-only cancellation is
  reserved for queued rows and cannot abort those synchronous operations.
  Terminal job states (`succeeded`, `failed`, `cancelled`) are never overwritten
  by a late completion, failure or cancel transition; transitions are
  conditional on a non-terminal state.
- `POST /api/v2/maintenance/reconcile` reclaims orphaned resources; it also
  removes the run directories of labs that no longer exist, using the live
  lab list (trash excluded) as the keep-set. The lab scan is fail-closed: an
  unreadable lab directory, unreadable/unparseable `.unl`, missing lab id or
  symlinked lab file refuses reconciliation with `500` and sends no agent
  cleanup call instead of treating a partial inventory as an empty keep-set.
  Only a genuinely readable store with no lab files sends an empty keep-set.

Demo guests, editors, and ordinary users are read-only for the shared
catalogues. Template reads (`GET /api/v2/templates`, `/templates/{id}`,
`/templates/{id}/export`) and image reads (`GET /api/v2/images`, `/images/{id}`)
stay available. Every catalogue mutation, including template
import/duplicate/save/delete and image upload/delete/rename/map/import,
requires the `admin` role and answers `403 Insufficient permissions.` for
every non-admin, guests included. The admin requirement is enforced in route
middleware and again in the controllers. This prevents a guest from shadowing
an allowlisted builtin with a custom template.

Template authorship is not a general authoring privilege: only global
administrators create or edit templates and Docker image references. Editors
select an installed template and (for Docker) must use its exact default image;
the template's `cap_add` block, including FRR's `SYS_ADMIN`, applies only with
an administrator-authored template or an administrator's explicit override.
Read-only catalogue access for other roles does not confer image-override or
capability authority.

The web root policy is separate: exact `/` and `/index.html` issue temporary
(302) redirects to `/ui/`; `/ui/`, `/themes/default/`, API and image paths are
not rewritten. Plain-HTTP installs cannot provide `Secure` cookies or HSTS;
production deployments terminate TLS at the edge, list only that proxy in
`TERALAB_TRUSTED_PROXIES` where forwarded protocol/address headers are used,
and set HSTS at the TLS terminator. IOL ELF binaries remain an explicit
administrator trust boundary: only admins may upload them and they execute
under an unprivileged per-lab UID, not root.

## System settings

`GET /api/v2/system/settings` (any authenticated user) returns
`{"data":{…}}` with the built-in defaults overlaid by the stored values.
Administrators receive the full map. Every other role receives the same map
minus the administrator-only operational limits: `turnstile_secret_key`,
`session_ttl`, `max_upload_bytes`, `retention_login_attempts_days`,
`retention_audit_log_days`, `retention_jobs_days`, `retention_jobs_max_rows`,
`maintenance_interval_seconds`, `backup_max_archive_bytes`, `backup_max_entries`,
`backup_max_uncompressed_bytes` and `backup_max_database_bytes`. `timezone`,
`console_default`, the `demo_*` keys, `turnstile_site_key` and
`legacy_v1_enabled` remain readable by every authenticated user.
`PUT /api/v2/system/settings` (admin, `X-CSRF-Token`) accepts any subset of the
keys below, ignores keys it does not know, and returns 422 when no supported key
is present. A successful write answers `{"status":"success","data":{…}}` with
the full map. Integer settings accept JSON numbers or numeric strings and are
returned as JSON numbers; out-of-range values return 422 naming the key and its
accepted range.

| Key | Type | Default | Bounds / values |
|---|---|---|---|
| `timezone` | string | `UTC` | an IANA id from PHP's `timezone_identifiers_list()` |
| `console_default` | string | `telnet` | `telnet` or `vnc` |
| `session_ttl` | integer | `3600` | 300–86400 s |
| `max_upload_bytes` | integer | `2147483648` | 1 MiB–10 GiB (1048576–10737418240) |
| `demo_enabled` | integer `0`/`1` | `0` | Demo tier on or off |
| `demo_landing` | string | `login` | Signed-out landing: `login` or `demo` |
| `demo_max_guests` | integer | `50` | 1–1000 concurrent guest sessions |
| `demo_guest_ttl_hours` | integer | `48` | 1–720; total guest lifetime |
| `demo_guest_idle_hours` | integer | `6` | 1–72; guest idle timeout |
| `demo_max_nodes_per_lab` | integer | `5` | 1–16 nodes per guest lab |
| `demo_max_labs_per_guest` | integer | `3` | 1–20 lab files per guest |
| `demo_max_lab_bytes_per_guest` | integer | `20971520` | 1 MiB–256 MiB total `.unl` bytes per guest; also the per-lab snapshot byte budget |
| `demo_max_snapshots_per_lab` | integer | `3` | 1–20 snapshots kept per lab |
| `demo_max_tokens_per_user` | integer | `5` | 1–50 API tokens per non-guest account; guests are fixed at 1 |
| `demo_allowed_templates` | string, CSV of template ids | `vpcs` | at most 32 ids, each `^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$`; entries are trimmed, empties dropped, duplicates removed, order preserved; ids that do not resolve to a template are ignored by the guest guard |
| `demo_max_ram_per_node` | integer | `1024` | 64–4096 MB per node |
| `demo_memory_floor_mb` | integer | `2048` | 256–65536 MB host-memory floor reserved for the demo tier |
| `demo_idle_wipe_minutes` | integer | `120` | 15–1440; idle time before a guest lab is wiped |
| `demo_sweep_interval` | integer | `300` | 60–3600 s between guest sweeps |
| `retention_login_attempts_days` | integer | `30` | 1–3650 days of login-attempt rows |
| `retention_audit_log_days` | integer | `90` | 1–3650 days of audit rows |
| `retention_jobs_days` | integer | `30` | 1–3650 days of terminal job rows |
| `retention_jobs_max_rows` | integer | `1000` | 100–1000000 terminal jobs kept, newest first |
| `maintenance_interval_seconds` | integer | `3600` | 60–86400 s between lazy retention runs |
| `backup_max_archive_bytes` | integer | `2147483648` | 1 MiB–10 GiB uploaded backup archive |
| `backup_max_entries` | integer | `10000` | 1–1000000 entries in a backup archive |
| `backup_max_uncompressed_bytes` | integer | `4294967296` | 1 MiB–40 GiB total uncompressed size |
| `backup_max_database_bytes` | integer | `1073741824` | 1 MiB–10 GiB `database.sdb` entry |
| `turnstile_enabled` | integer `0`/`1` | `0` | Require a Turnstile token |
| `turnstile_site_key` | string | `3x00000000000000000000FF` | 0–128 printable ASCII characters; `""` stores “not configured” and overrides the default |
| `turnstile_secret_key` | string | `1x0000000000000000000000000000000AA` | 0–128 printable ASCII characters; `""` stores “not configured” and overrides the default; omitted from `GET` responses for non-admin users |
| `turnstile_hostname` | string | `""` | optional siteverify hostname, lower-cased; empty disables the check |
| `legacy_v1_enabled` | integer `0`/`1` | `0` | Register the read-only v1 adapter under `/api/auth`, `/api/status`, `/api/folders`, and `/api/labs` |

The first four keys pre-date the demo tier and keep their earlier
defaults, types, and bounds. `demo_allowed_templates` is a single
comma-separated string, not a JSON array. The demo and Turnstile keys are
stored and validated even when `demo_enabled` is `0`.

Omit a key from the `PUT` body to leave its stored value unchanged; send `""`
for a Turnstile key to clear it. `demo_enabled`, `turnstile_enabled`, and
`legacy_v1_enabled` also accept JSON booleans and the strings `"0"`/`"1"`.

The demo sweeper keeps its own bookkeeping row (`demo_last_sweep_at`) outside
the defaults, so it never appears in `GET /api/v2/system/settings` and cannot be
written through `PUT`; read it from
[`GET /api/v2/system/demo/status`](#get-apiv2systemdemostatus) instead.

**Turnstile keys:** the shipped `turnstile_site_key` and `turnstile_secret_key`
are Cloudflare's public Turnstile *testing* credentials. They always validate
and give no bot protection. In the `production` environment, enabling
`turnstile_enabled` with an empty or shipped-test secret, or an empty or
shipped-test site key, is rejected with 422; set both real keys first.
Non-production environments and `TERALAB_ALLOW_TURNSTILE_TEST_KEYS=1` may use
the test keys for local testing. `GET /api/v2/health` reports
`turnstile.test_keys` so the UI can warn. Never commit real keys to the
repository.

### Backup and restore limits

`GET /api/v2/system/backup` and `POST /api/v2/system/restore` are
administrator-only; both responses are `Cache-Control: no-store`.

Backup archives are streamed (with `Content-Length` when the size is known) and
are owner-only (`0600` archive in a `0700` backup directory). They contain:
`database.sdb` when a consistent SQLite snapshot can be created, `labs/*.unl`,
`templates/*.yaml`, `projects/<labId>/manifest.json` plus
`projects/<labId>/files/...`, `settings.json`, and `images.json`.
Project-store lock, staging and old directories are excluded. `images.json`
carries each row's portable `reference` and `notes` as well as the other image
metadata, so references and notes round-trip. A failed entry write or archive
close removes the partial archive. The database snapshot is best-effort: if it
cannot be created, labs, templates, projects, settings and image metadata are
still archived.

Before extracting anything, a restore validates the uploaded zip against these
limits and rules and rejects an archive that breaks any of them:

| Limit / rule | Setting | Rejection |
|---|---|---|
| Uploaded archive bytes | `backup_max_archive_bytes` | `413 The backup archive exceeds the configured size limit.` |
| Entry count | `backup_max_entries` | `413 The backup archive contains too many entries.` |
| Total uncompressed bytes | `backup_max_uncompressed_bytes` | `413 The backup archive expands beyond the configured size limit.` |
| `database.sdb` size | `backup_max_database_bytes` | `413 The backup database exceeds the configured size limit.` |
| `settings.json` / `images.json` size | fixed 4 MiB per metadata entry | `413 The backup metadata exceeds the configured size limit.` |
| Unsafe entry path | — | `422 The backup archive contains an unsafe path.` |
| Duplicate entry name | — | `422 The backup archive contains duplicate entries.` |
| Nested archive | — | `422 Nested archives are not supported in a backup restore.` |
| Unsupported or non-matching entry | — | `422` (`unsupported entry`, `truncated entry`, or `unreadable entry`) |
| Invalid project tree/manifest | — | `422 The backup project tree is invalid.` / `The backup project manifest is invalid.` / `The backup project manifest does not match its files.` |

Unsafe paths include absolute paths, `..`, backslashes, NUL bytes, and empty
names. Nested `.zip`, `.tar`, `.gz`, `.7z`, `.rar`, `.iso`, and similar entries
are refused even when their path is otherwise safe. Only the documented archive
entries are accepted; project-store lock, staging and old entries are rejected.
Project trees are validated against their manifest before extraction: every
manifest path must be normalized and non-conflicting, every recorded file must
match its byte count and SHA-256, and no unlisted or escaping file is allowed.
Validation is a separate pass, so a rejected archive writes no labs, templates,
settings, project files or staged database.

#### Restore safety, compatibility and recovery

Restores are staged in an owner-only per-operation directory under
`<data_dir>/restore` (`0700` directories, `0600` files). Uploads are read in
bounded chunks; JSON metadata is bounded before decoding; every entry, project
tree, settings value and image row is validated before any live write. Normal
restores are serialized by a restore lock, and a second restore while a pending
descriptor exists answers `409 Another restore is already pending.` without
changing the pending work or live files. Archive files for an existing lab or
template are published under a unique `-restored-<UTC>` name instead of
overwriting it. Filesystem publication is journaled with reversible backups and
atomic temp-file renames; a rejection or partial write restores previous files
and settings and counts only successful writes, leaving any earlier valid
pending operation intact. Project-store locks are honored across restore and
restart recovery.

A `database.sdb` entry is validated and migrated on a private copy before it can
replace anything live. The restore checks SQLite integrity and the TeraLab base
tables, rejects corrupt, unrelated or newer/unsupported migration histories with
`422` before any live change, and migrates a supported older TeraLab database
forward on the copy. `settings.json` and `images.json` are validated and
reconciled in that staged database transaction (or, for a metadata-only archive
without `database.sdb`, in the live database transaction). Older image metadata
with missing optional fields is accepted (`reference` and `notes` remain null);
`external` must be `0`/`1` (or boolean) and is preserved; external rows whose
stored path is missing are skipped and counted in `images_skipped` (stale rows
with those ids are removed), while valid external references keep resolving.

When a restore includes `database.sdb`, the prepared file and a pending
descriptor (operation id, SHA-256, byte size) are staged for the next API
request; the handoff runs before the application boots. Application is
serialized across workers by the database guard and a restore lock, waits up to
30 seconds for other request handles to drain, and a process already holding a
shared guard hands the pending restore to a later request instead of upgrading
it. The live database is replaced by a same-filesystem rename after taking a
WAL-consistent pre-restore snapshot (`VACUUM INTO`, with raw-file/sidecar
fallback) named `<db>.pre-restore-<UTC>-<random>` (mode `0600`; distinct even
for same-second restores). Old `-wal`/`-shm` sidecars are cleared under
exclusive access, the installed schema is verified, and the bootstrap marker is
refreshed only after successful migration/verification. If application fails,
the previous database is restored and the pre-restore snapshot is retained next
to the database for manual recovery; invalid pending work is quarantined under
`<data_dir>/restore/quarantine/` so later requests do not fail repeatedly.
Existing legacy pending marker pairs are still accepted for compatibility.

Interrupted filesystem publications are rolled back from their journal on the
next request (waits for the same project locks), and a valid pending database
operation is left for its apply step. Fresh-start bootstrap and migrations are
serialized under a per-database migration lock, so concurrent first-boot or
migrator workers complete cleanly and migrate once. Keep the generated
`<db>.pre-restore-*` snapshot until the restored state is verified, and inspect
`<data_dir>/restore/quarantine/` for rejected pending work rather than deleting
live lab or project files by hand.

## API tokens

Create a token with `POST /api/v2/system/tokens`. Use it as
`Authorization: Bearer <token>`; CSRF headers are not required for bearer
requests. Read-only tokens reject non-GET methods except the explicit
semantically read-only POST allowlist: `POST /api/v2/labs/validate` and
`POST /api/v2/projects/plan` (both keep their existing editor-role
precondition). Bearer authentication writes
`api_tokens.last_used_at` at most once every 60 seconds, so a read-heavy client
does not turn every request into a SQLite write.

Token creation is capped and rate-limited. A non-guest account may hold at most
`demo_max_tokens_per_user` tokens (default 5); a guest may hold exactly one, even
when the setting is higher. Exceeding the cap answers `422` with a message that
names the cap (or the guest rule). Minting is also limited to
`RateLimiter::TOKEN_MAX_PER_WINDOW` (10) attempts per user and client address in
15 minutes; the next attempt answers
`429 Too many API token requests. Try again later.`

`scopes` is optional. When omitted, the token is created with `["read",
"write"]` for compatibility. When present it must be a non-empty JSON list of
supported scopes (`read` and/or `write`); an explicit `[]`, a non-list object,
or a list with no supported values returns `422 At least one scope is
required.` and creates no token row. Validation happens before the cap and
minting rate budget are consumed. Unsupported entries are filtered, and the
resulting order is preserved; read-only tokens still reject every
non-GET method.

## v1 compatibility

The legacy adapter is **disabled by default**: with
`legacy_v1_enabled = 0`, every `/api/auth`, `/api/status`, `/api/folders`, and
`/api/labs` path returns 404. Enable it only for a legacy client during a
migration window.

When enabled it is **read-only and access-filtered**:

- `POST /api/auth/login`, `GET /api/auth`, `GET /api/auth/logout`,
  `GET /api/status`, `GET /api/folders`, `GET /api/labs`, and
  `GET /api/labs/{path}` are available with `unetlab_session` (or
  `teralab_session`) cookies. `teralab_session` takes precedence; a
  present-but-invalid current cookie does not fall back to a legacy session,
  while a legacy-only cookie still works. V1 and v2 login set both cookies to
  the same session id at their original paths, login switch revokes presented
  superseded sessions, and v1/v2 logout clears both paths and revokes every
  presented current/legacy session.
- `GET /api/labs` and `GET /api/folders` return only labs the caller can read;
  full node configuration is never returned for an unauthorized lab.
- `GET /api/labs/{path}` requires the effective `read` role on the canonical
  lab and answers 403 for another user's lab.
- Node `start|stop|wipe` paths and every lab mutation answer **405**. Use the
  CSRF-protected v2 lab-scoped routes instead.
- `GET /api/auth/logout` is a documented CSRF exception: it removes the
  caller's presented sessions (current and legacy cookies), clears both cookie
  paths and changes no lab state.

The v1 adapter does not bypass v2 authentication or the per-lab role matrix.
The v1 login shares the Turnstile action (`login`) and the legacy-hash cutoff;
it cannot be used to replay a guest token or to bypass a forced reset.
