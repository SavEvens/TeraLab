<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Read-only AI assistant (editor)

TeraLab v1.7 adds a read-only AI assistant for the lab editor and per-user
AI/MCP connection settings. It is **disabled by default** and requires
administrator configuration. It uses no telemetry or phone-home.

The assistant explains the saved lab topology, suggests read-only network
improvements and helps troubleshoot topology from bounded MCP read-tool
evidence. It cannot start, stop, wipe, create or edit labs/nodes, and it never
loads node configurations or console output automatically.

## Administrator configuration

The default on/off value comes from `ai_enabled` in `/etc/teralab/config.php`
(or the matching `TERALAB_AI_ENABLED` environment variable; `false` when
unset). Administrators can also toggle the effective server-wide value directly
at the top of **System → AI & MCP**, or with
`PUT /api/v2/ai/enabled` (`{"enabled": true|false}`). The saved choice is
stored in the existing SQLite settings database, requires no `/etc` or
environment edit, no service reload and makes no outbound call. Precedence is:
a saved administrator override always wins (including a saved `false`
overriding a config/environment `true`, and a saved `true` overriding a
config/environment `false`); with no saved override the existing config/
environment default applies. The effective value is read per request and used
by assistant/context, model discovery, connection tests, generation, fault
workflows and the UI. Disabling fails every AI route closed with `409` and zero
model/MCP transport while keeping settings/provider management available; the
switch never changes `TERALAB_MCP_ENABLED`/MCP policy, provider approvals,
saved per-user preferences or session credentials. Audit rows record
`ai.runtime.update` with only the resulting safe boolean.

There is one shared model-provider registry used by per-user settings, model
discovery, connection tests and every AI inference workflow. Providers come
from two read-only/owned sources:

- **Config/environment entries** stay read-only legacy entries, keep their
  existing IDs, URLs, labels, selections and compatibility, and are clearly
  marked read-only in provider lists. Use this path for trusted local,
  private-hostname or self-hosted endpoints, including keyless loopback HTTP.
  Model-provider entries may use HTTP or HTTPS.
- **Administrator-created records** are added from the UI (**System → AI & MCP
  → Manage providers** modal) or the admin-only `POST /api/v2/ai/providers`
  API. They may use HTTP or HTTPS for public destinations; private RFC1918 and
  IPv6 ULA IP literals are authorized directly by the administrator after
  confirming the exact scheme + canonical IP literal + port (no config-file
  change). Only nonsecret fields (stable non-reused ID, label, canonical URL,
  creator/timestamp and the target-specific LAN approval) are stored in
  SQLite. Adding a provider performs no outbound HTTP or DNS request.
  Config/environment entries cannot be removed here. URL and case-insensitive
  label collisions are rejected deterministically.

```php
return [
    'ai_enabled' => true,
    'ai_providers' => [
        [
            'id' => 'openai-compatible',
            'label' => 'Approved model endpoint',
            'url' => 'https://model.example.test/v1',
            'models' => ['example-model'],
        ],
        // Trusted keyless/self-hosted endpoint (config/env), HTTP or HTTPS:
        // 'local' => 'http://127.0.0.1:11434/v1',
        // 'lan-model' => 'http://192.168.10.5:8000/v1',
    ],
    // Optional operator-only legacy/loopback extent: canonical exact origins
    // (scheme://IP-literal:port; default ports normalized). RFC1918/ULA
    // providers added in the GUI do NOT need this allowlist; they are approved
    // per provider by explicit administrator confirmation. Pre-migration GUI
    // rows keep compatibility through this list, and exact loopback literals
    // remain operator-allowlist-only (never self-approved in the GUI).
    // No wildcards, CIDRs or hostnames; link-local, metadata, multicast,
    // reserved and exotic forms are denied even if listed.
    'ai_provider_lan_origins' => [
        // 'http://192.168.10.5:8000',     // only for legacy rows
        // 'https://[fd12:3456::10]:8443', // only for legacy rows
        // 'http://127.0.0.1:11434',       // operator-approved loopback
    ],
    // Optional administrator-approved remote TeraLab MCP servers. The
    // built-in `builtin` target is always this installation's /mcp endpoint.
    // Remote MCP servers still require HTTPS (except loopback HTTP).
    'ai_mcp_servers' => [
        // 'peer' => 'https://peer.example.test/mcp',
    ],
];
```

A complete copyable example is in
[`examples/teralab-ai-config.php`](examples/teralab-ai-config.php).

| Environment variable | Config key | Default | Meaning |
|---|---|---|---|
| `TERALAB_AI_ENABLED` | `ai_enabled` | `false` | Default assistant state when no server-wide runtime override is saved; a saved admin choice always wins |
| `TERALAB_AI_PROVIDERS` | `ai_providers` | empty | Comma-separated approved OpenAI-compatible base URLs, HTTP or HTTPS (config file supports entry maps with `id`, `label`, `url`, optional `models`) |
| `TERALAB_AI_PROVIDER_LAN_ORIGINS` | `ai_provider_lan_origins` | empty | Optional operator-only comma-separated/list of exact private origins for pre-migration GUI rows and explicitly operator-approved loopback literals; not required for new admin-confirmed RFC1918/ULA GUI providers |
| `TERALAB_AI_MCP_SERVERS` | `ai_mcp_servers` | empty | Comma-separated approved remote MCP endpoint URLs (config file supports maps; the `builtin` id is reserved for this installation; unchanged HTTPS policy except loopback HTTP) |
| `TERALAB_AI_REQUEST_TIMEOUT` | `ai_request_timeout_seconds` | `30` | Bounded outbound model/MCP timeout |
| `TERALAB_AI_MAX_CONTEXT_BYTES` | `ai_max_context_bytes` | `65536` | Maximum bounded lab context sent to the model |
| `TERALAB_AI_MAX_MESSAGE_BYTES` | `ai_max_message_bytes` | `4096` | Maximum free-form follow-up length |
| `TERALAB_AI_MAX_OUTPUT_TOKENS` | `ai_max_output_tokens` | `4096` | Maximum interactive assistant answer completion tokens (explicit values are honored; model connection probes stay capped at 16 tokens; generation/fault use their separate limits below) |

Model-provider URLs in config/env accept HTTP and HTTPS, including private
hostnames and loopback. Remote MCP URLs keep the existing policy: HTTPS except
loopback HTTP (`localhost`, `127.0.0.1`, `::1`). URLs with embedded
credentials, queries or fragments are ignored. The existing MCP enablement
settings (`TERALAB_MCP_ENABLED`, allowed hosts/origins, disabled tools)
continue to apply.

### Model-provider API keys (optional for keyless self-hosted endpoints)

A model-provider API key is optional: leave the key field blank or explicitly
clear it to use a keyless self-hosted OpenAI-compatible endpoint. Keyless
requests omit the `Authorization` header entirely (the server never sends an
empty `Bearer` header) for discovery, connection tests and assistant/generation
inference. Saving a blank key field keeps an existing target-bound session key
(existing semantics); choose **Clear on save** or switch providers/endpoints to
remove it. Stored keys stay bound to the exact approved provider identity, URL
and scheme and are never reused for another provider or recreated endpoint.
The UI shows a non-blocking warning only when the selected provider will
actually send no API key: this is fine for keyless self-hosted endpoints, while
authenticated providers will require a key. Remote MCP tokens remain separate
and are still manually supplied; the empty-key allowance applies only to
model-provider API keys.

### Browser-created provider URL and egress policy

Browser-created providers accept **HTTP or HTTPS** for public destinations,
plus exact operator-approved private LAN literal origins:

- Host-only URLs canonicalize to the common OpenAI-compatible `/v1` base
  (`https://api.example.test` → `https://api.example.test/v1`,
  `http://192.168.10.5:8000` → `http://192.168.10.5:8000/v1`); explicit path
  prefixes such as `/openai/v1` are preserved; a pasted legacy
  `/chat/completions` suffix is normalized to its base path. Config/env URLs
  are never rewritten, so legacy `/chat/completions` configurations continue
  to use their exact original chat path and saved credentials are not silently
  retargeted. Discovery derives `<base>/models` from the canonical base (or
  strips a legacy `/chat/completions` suffix for config/env records).
- Embedded credentials, queries, fragments, other schemes, ambiguous numeric
  hosts and local-only hostnames such as `localhost`/`.local`/`.internal`/
  `.lan` are rejected. Private hostnames belong in trusted config/environment
  provider entries, not the GUI.
- **Private LAN literals (RFC1918 and IPv6 ULA)** can be added directly by an
  administrator from the **Manage providers** modal: the dialog displays and
  requires explicit confirmation of the exact canonical origin
  `scheme://canonical-IP-literal:port` (default ports normalized to 80/443;
  IPv6 compressed), and the request includes `confirm_lan_origin` matching that
  exact string. The target-specific approval is persisted atomically with the
  managed provider record in `ai_provider_lan_approvals` (migration 016), tied
  to that provider ID/URL and origin. No config file change is needed, and
  there is no global/CIDR/wildcard/hostname approval. Loopback literals
  (`127.0.0.0/8`, `::1`) are **not** self-approved in the GUI; they remain
  available only through the operator allowlist or trusted config/environment
  entries. Link-local, metadata (`169.254.169.254` and AWS IPv6 ULA block `fd00:ec2::/32`), multicast, reserved,
  CGNAT, IPv4-mapped and other exotic/ambiguous forms are denied even with
  confirmation. Private hostnames remain config/environment entries.
- **Operator allowlist compatibility:** `ai_provider_lan_origins` /
  `TERALAB_AI_PROVIDER_LAN_ORIGINS` remains optional for pre-migration GUI
  rows (which are not backfilled/grandfathered as DB approvals) and for
  explicitly operator-approved exact loopback literals. It is never accepted
  from a user HTTP request.
- Public hostnames still require **every** resolved address to be public; a
  public domain is never followed into a LAN, even if a private literal origin
  is allowlisted. DNS answers are pinned at the actual cURL transport for both
  HTTP and HTTPS (preventing DNS rebinding). Environment proxies and redirects
  are disabled; HTTPS keeps TLS peer/hostname verification; the request fails
  closed when only the streams fallback is available (it cannot pin DNS or
  enforce proxy bypass).
- The destination permission is rechecked at the actual transport on **every**
  managed discovery, chat/probe/inference call, including saved providers and
  tied to the currently resolved exact managed provider ID/URL/scheme/origin;
  another row on the same origin does not inherit the approval. Removing a
  managed provider deletes its approval atomically and immediately blocks
  subsequent discovery/chat/probe. Removing an operator-allowlisted legacy
  origin also disables saved legacy rows using it; there is no fallback
  transport bypass.
- **HTTP is unencrypted.** If an HTTP provider is selected, the settings UI
  shows an explicit warning in the provider list, in the add form and next to
  the selected provider stating that model provider API keys and lab context
  can be read or modified in transit. HTTP remains explicitly selectable for
  both keyless and keyed providers (for example an approved local/LAN model
  server); TeraLab never silently downgrades an HTTPS setting or reuses a
  stored key across scheme changes.
- Removing an administrator-created provider immediately revokes new calls.
  Existing per-user selections become unapproved rather than switching to
  another endpoint, and stored session keys are bound to the immutable
  non-reused provider ID so they cannot cross to a recreated endpoint.

### Built-in MCP automatic read-only credential

Basic read-only assistant chat, context preview and **Test MCP connection**
work for a signed-in non-guest browser session without manually creating or
copying an API token. This applies only to the built-in server (`builtin`,
`/mcp`) and is lazy: it is issued on the first authorized MCP read use, never
by `GET /api/v2/ai/settings`, login, disabled features or stale/unneeded
requests. Settings advertise the known mode (`mcp_auth`) without returning or
creating credential material.

The automatic credential has `read` scope only and is bound to one browser
session and user. It is used through the real in-process `McpEndpoint` and
inner REST kernel, so MCP protocol/auth, inner REST RBAC, lab permissions,
allowed actions, disabled tools, revision checks and MCP rate/audit behavior
still apply. It is stored only as a hash in `ai_builtin_mcp_tokens` (migration
017) with the bearer derived server-side from the credential key; the raw
value is never returned in settings, audit, API responses or logs, never placed
in browser storage, never sent to remote servers or model providers, is not
listed as an ordinary API token, and is rejected by the public network `/mcp`
route and arbitrary bearer REST paths. At most one row is kept per user/browser
session; logout, session revocation, password change/reset, user deletion,
inactivity/expiry or expiry delete/rotate it immediately.

Settings report a stable `mcp_auth.builtin_read_only_eligible` flag for the
built-in/non-guest selection identity, while effective
`mcp_auth.builtin_read_only_automatic` and
`mcp_auth.automatic_read_only_active` are true only while **both** runtime AI
and MCP are enabled. When either feature is off, the API reports the
automatic credential as unavailable/not active (never ready) and still issues
nothing; the UI shows explicit non-guest unavailable copy rather than guest
wording or a no-token-use claim. Using the inline runtime AI toggle refreshes
these indicators immediately in both directions without reloading or
discarding unsaved settings/keys drafts. Remote/manual credential states remain
unchanged.

An explicitly stored valid manual built-in token remains honored as before and
takes precedence; blank input keeps it. A deliberate clear falls back to the
automatic read-only credential. Explicitly stored invalid/revoked/wrong-scope
tokens still fail clearly and are never bypassed by automatic fallback.
Generate a Lab and Inject a Fault (and any write-capable MCP action) keep the
existing requirement for a manual user-owned read+write token. Approved remote
MCP servers always require their own manually supplied token and never receive
the automatic credential. Guest sessions do not get an automatic credential.
The UI shows the automatic read-only status, keeps the manual read+write path
for advanced workflows, and explains that basic assistant/MCP test needs no
token.

**Built-in in-process dispatch vs external `/mcp`:** the built-in server is
reached through an explicit server-only in-process invocation, not a socket.
Public transport gates (HTTPS, Host and Origin allowlists) therefore do not
apply to that internal call, so a browser using plain HTTP on a non-loopback
address or a TLS-terminating proxy that is not trusted does not break built-in
assistant or generation/fault tool dispatch. Real
token authentication, ownership/scope checks, enabled/disabled tool policy,
MCP protocol validation, rate limits, audit attribution (using the resolved
browser client address) and inner REST RBAC all still run. External `/mcp`
keeps its HTTPS/Host/Origin policy, bearer-token checks and loopback-only HTTP
development exemption unchanged, and remote MCP servers use their own
configured endpoint/TLS policy and manually supplied token.

When the effective runtime `ai_enabled` is `false` (no saved override and a
false config/environment default, or a saved `false` override), every AI route
fails closed with `409` and zero outbound transport or DNS. This covers the
assistant/context endpoints, model discovery, both independent connection
tests, generation and fault workflows. In particular `POST /api/v2/ai/test`
answers `409 The AI assistant is disabled by an administrator.` for both
`mcp` and `model` targets without making any model or MCP transport call; the
failure audit row records `http_409`. Settings, provider management and the
runtime switch itself remain accessible. Toggling the switch never changes
MCP enablement or any outbound target/egress policy.

## Per-user settings and credentials

Open **System → AI & MCP** (its own tab; canonical deep link
`/ui/system?tab=AI%20%26%20MCP`), or open the editor assistant drawer's
settings shortcut (which still opens the shared AI & MCP settings form without
duplicating endpoint management). Legacy `/ai-settings` links and
`/ui/system?tab=Settings#ai-mcp` hash bookmarks redirect to the dedicated tab;
unrelated query parameters are preserved.

### Two-minute setup

1. As an administrator, open **System → AI & MCP** and turn on the **AI
   Assistant** switch at the top (or set the trusted default with
   `TERALAB_AI_ENABLED`/`ai_enabled`; an explicit switch choice always wins
   over that default and needs no config edit or reload). For the built-in lab
   tools, `TERALAB_MCP_ENABLED` must still be enabled separately and is never
   changed by the AI switch. When the effective value is disabled, every
   model/discovery flow fails closed with 409 and zero outbound calls.
2. As an administrator, open **System → AI & MCP** and press **Manage
   providers**. The modal is list-first, including its empty state; its
   config/env entries are read-only legacy entries alongside removable managed
   providers, and **Add a Provider** below the list expands the add fields on
   demand (Cancel collapses it and clears the draft/confirmation). Enter an
   HTTP or HTTPS base URL
   (host-only `https://api.example.test` or a `/v1`/custom-prefix URL, or e.g.
   `http://192.168.1.29:14444/v1`) and optional label. For an RFC1918 or IPv6
   ULA literal, the modal shows the exact canonical origin and requires ticking
   the explicit confirmation (`http://192.168.1.29:14444` in this example)
   before **Add provider** is enabled; no config file edit or reload is
   needed. After a successful add the add fields collapse again and the
   provider is stored with that target-specific approval, added to the shared
   list and selected immediately in the AI & MCP form. Private
   hostnames and keyless local daemons can instead be configured directly in
   `ai_providers` (trusted config/env, read-only in the UI). Loopback literals
   are not self-approved; keep those on the operator allowlist or config/env.
   The UI warns clearly whenever an HTTP endpoint is being added or selected
   because keys and lab context are then unencrypted in transit.
3. Optionally enter the provider API key in the write-only field (it may stay
   blank for a keyless/self-hosted config endpoint or approved LAN model
   server). If the selected provider uses HTTP, that key is sent unencrypted
   to the chosen endpoint as warned in the form.
4. Choose **Load models** before saving if you want suggestions. This is an
   explicit on-demand `GET <canonical base>/models` using the transient key
   field when filled, otherwise an exactly target-bound stored session key,
   or keyless. It never saves settings/model or the key, sends no lab context,
   and never persists discovered models. The editable model dropdown combines
   static config suggestions with discovered IDs; manual typing always works,
   including when discovery returns an empty list or fails.
5. Save settings, then use **Test model connection** and **Test MCP
   connection** independently. For the built-in MCP server (the default), basic
   read-only assistant chat and Test MCP connection automatically use the lazy
   built-in read-only session credential: no token needs to be created or
   copied for that. A manually entered built-in token is still honored and
   takes precedence; a deliberate clear falls back to automatic read-only. For
   Generate a Lab or Inject a Fault, use **Create or manage an API token** to
   create a manual user-owned read+write token and paste it into the write-only
   field. Removal is confirmed inline in the **Manage providers** modal and
   immediately revokes the provider and its LAN approval.

- Nonsecret choices persist per user: selected MCP server/connection info,
  approved provider endpoint and model name.
- The built-in MCP server remains the default. The token shortcut opens the
  existing user-owned token flow; tokens are still created and revoked there.
- Switching the selected provider clears any unsaved key typed in the panel
  and ignores stale discovery responses; a stored session key stays bound to
  its original target and is never shown or sent to a different provider.
- Model-provider API keys and manual MCP bearer tokens are **write-only and
  session-scoped**. They are stored encrypted server-side keyed to the current
  login session, never returned by the API, never placed in browser storage,
  chat, MCP/tool arguments or logs, and are deleted when that session logs out
  or is revoked. Logging in again requires re-entering them. A blank provider
  key keeps an existing target-bound key; explicit clear removes it and
  keyless requests omit `Authorization` entirely.
- For the built-in `/mcp` target, basic read-only assistant chat, context
  preview and Test MCP connection use the automatic built-in read-only session
  credential when no manual token is stored (non-guest signed-in session). An
  explicitly saved manual MCP token must belong to the signed-in user, be
  active and include `read` scope; invalid/revoked/wrong-scope manual tokens
  are rejected with 422 and are never bypassed by automatic fallback. Generate
  a Lab and Inject a Fault require a manual write-capable token with `read` and
  `write` scopes. Create local tokens in **System → API tokens** and paste them
  into the settings form for those advanced workflows.
- For an administrator-approved remote MCP server, the saved secret is that
  remote server's bearer token (validated only for bounded token shape, not
  local ownership/scopes) and is sent only to that remote endpoint. Changing
  the selected MCP server or provider endpoint clears the previously stored
  credential unless a new token/key is supplied in the same request; stored
  credentials are bound to their target identity and are never decrypted or
  sent to a different target. Re-enter credentials after a target switch.
- The built-in MCP target is dispatched in-process through the real MCP
  protocol/transport boundary and inner REST authorization, RBAC and audit
  pipeline; it does not call loopback HTTP. No alternate tool backend exists.

**Test MCP connection** performs a read-scoped `list_labs` call without
contacting the model. **Test model connection** sends a tiny bounded probe to
the approved provider without using MCP. Save settings before testing. Both
tests answer `409` without any outbound model or MCP call when the AI feature is
disabled by the administrator.

## Editor workflow and exact revision

The editor's **AI Assistant** drawer pins the conversation to the current lab
and saved revision. Starter actions are:

- **Explain the lab topology** (`get_lab`, `get_lab_topology`)
- **Suggest improvements to the network** (adds `get_lab_runtime`)
- **Troubleshoot the topology** (adds `get_node_status` for running nodes)

A free-form follow-up uses the same bounded read-only evidence. Context preview
shows the exact bounded context and exclusions before sending. The assistant
system prompt asks for clear Markdown (short headings, paragraphs, ordered or
unordered lists, emphasis, inline/fenced code and safe http(s) links). Assistant
answers render through a dependency-free, escaped Vue node renderer: raw HTML,
images, scripts and unsafe link schemes (such as `javascript:`/`data:`) stay
literal text, while user messages remain plain text. Parsing is memoized per
answer and bounded deterministically: checked scan work is capped at
`max(8192, 12 × answer characters)` and render nodes at
`min(10000, max(512, 2 × answer characters))`, with inline nesting capped at 6
and list nesting at 12. Pathological or ambiguous delimiter markup that exceeds
a bound falls back to the **complete** original answer as escaped plain text
(no formatted links/HTML, long words wrapped) rather than being shortened or
partially rendered. The drawer is at least one third of the viewport width on
desktop/wide screens and expands to nearly full width on narrow/mobile screens
without horizontal overflow.

If there are unsaved canvas edits, the drawer disables sends and offers **Save
and refresh context**. Saving updates the pinned revision and reports the
revision used. A stale revision sent directly to the API answers 409 before any
model call. Node configurations are excluded (`include_config=false`); console
output and other labs are never requested.

The server separates system instructions from the serialized untrusted lab
evidence, applies the configured byte limit with explicit truncation markers,
and treats model text as non-authoritative. Bounded context fields, audit/
diagnostic text and assistant answers are truncated on UTF-8 character
boundaries; the `…` suffix counts toward the byte budget, so context preview
stays valid JSON and answers remain within their byte cap. The interactive
answer token budget defaults to `4096`; an explicit `ai_max_output_tokens` /
`TERALAB_AI_MAX_OUTPUT_TOKENS` value is still honored, tiny model connection
probes stay capped at 16 tokens, and generation/fault retain their independent
`ai_generate_max_output_tokens` budgets. A provider `finish_reason` of `length`
(also `max_tokens`/`max_output_tokens`) or the 64 KiB server answer cap sets the
additive response fields `truncated: true` and `truncation_reason`
(`provider_length` or `server_byte_limit`), and the UI shows a truthful
incomplete-answer note; complete responses leave `truncated: false` and
`truncation_reason: null`. No extra provider calls are made to extend an
already-truncated answer. Only read-only MCP tools are available; write/
lifecycle tools are never invoked or offered to the model.

## Inject a Fault (editor practice challenges)

The editor's **AI Assistant** drawer offers **Inject a Fault**. It requires the
editor role, a fresh stored composed `teralab.io/v2` project working copy whose
compiled topology is current, the AI/MCP feature, and the same user-owned
write-capable MCP token as Generate a Lab (read+write scopes for built-in
`/mcp`; approved remote targets must expose the project read/upload/import
tools). Canvas-only, schema-1, legacy, missing and stale source projects are
rejected with clear 409 diagnostics; the source project is never repaired
automatically and read-only assistant chat remains unaffected.

The form selects a **category** (`config` or `wiring`), **difficulty**
(`beginner`, `intermediate`, `advanced`), optional **target**, optional
**learning goal** and **mode**:

- **Show changes** (`review`) shows the model-selected scenario and the exact
  generated diff before confirmation.
- **Surprise me** (`surprise`) shows only the scope and expected symptom; the
  recipe ID, target, narrative, objective, changed files and diff stay hidden
  until the explicit **Reveal fault** action. The model receives only the
  allowlisted recipe/target catalogue and request fields, never source file
  contents, line diffs or generated changes. Reveal is a bounded POST action.

The model can only choose one allowlisted recipe ID and one compatible target
ID from server-discovered targets and write bounded narrative/objective text.
The server ignores extra model fields and rejects unknown recipes/targets or
unsafe text. The fixed recipe engine supports:

- Configuration recipes on device startup config fragments (inline or sourced):
  `wrong_gateway` (default gateway/default-route next hop),
  `wrong_static_route` (one static IPv4 route next hop) and `wrong_vlan` (one
  explicit access/dot1Q/native VLAN value).
- Wiring recipes: `disconnect_link` (remove one explicit `links` entry from a
  topology file) and `swap_interfaces` (swap the interface names of two linked
  endpoints on one device).

Transformations are deterministic, bounded, line-oriented edits that preserve
unrelated files, comments, variables and allocation data where practical.
Configuration edits are scoped to the resolved owner's source range (a
standalone config source or the selected device's inline block scalar). If the
selected line matches more than once inside that range, or if identical inline
startup blocks in one YAML file make the owner ambiguous, preview refuses with
`409` instead of editing another device. Wiring link discovery accepts a
`links:` header carrying a trailing YAML comment. No model-written code or
arbitrary paths/commands run, and no live netem/link impairment or packet
delay/loss/jitter is implemented or advertised.

A preview stages and validates the transformed project through the existing
MCP project upload/complete/validate workflow; invalid transformations are
rejected and their temporary upload is aborted rather than stored as an
invalid practice lab. Confirmation is bound to the exact proposal hash,
manifest hash, source lab id, source project revision and source project hash
(plus recipe/target metadata). **Create practice lab** imports through MCP
`project_import` into a separate stopped lab with its own editable working copy;
the source lab, its compiled topology and its project files remain unchanged.
If the source project revision/hash or staleness changes after preview,
confirmation returns 409 instead of using a stale base. Import is serialized
and idempotent, duplicate confirmation returns the stored result, and a timeout
follows the same uncertain-result/retry reconciliation as Generate a Lab.
Cancel/discard cleans up the staged upload best-effort and closes only after a
successful discard or 404/already-gone response; non-404 errors (including 409
pending/uncertain imports) keep the dialog open with the server error,
preserved/refreshed proposal status and retry/reconcile actions. Backend upload
abort failure still returns a successful discard with `upload_cleaned: false`
(TTL expiry remains the fallback). Fault metadata is never placed in the new
lab name, description or metadata.

Active proposals expire with the normal proposal TTL. Imported rows (and
unresolved `importing` rows) are retained for bounded idempotency/reconciliation
for seven days, then purged by maintenance and by fault options/preview cleanup;
no `reveal_json`, transformed files or upload metadata persists past that bound.

Confirmation is refused while an import is pending/uncertain until it is
reconciled; discard is serialized with import/revise under the per-proposal
lock, re-checks the row after locking, never deletes imported rows, and cannot
delete an `importing` row whose outcome is unresolved. The UI disables
cancel/discard while a generation/preview or import request is in flight.

The preview response includes bounded state and hashes for review mode; review
and revealed responses include recipe/target labels, narrative, objective and
exact changed-file diffs/hashes. Surprise responses omit those fields until
reveal and the file endpoint refuses surprise source reads before reveal.
Generation routes reject fault proposal IDs so they cannot bypass reveal. Audit
rows record safe action/proposal/lab ids, category/difficulty/mode, provider/
model id, outcome and duration only; learning goals, prompts, narrative, file
paths/contents, diffs, tokens and keys are never logged. MCP project tool audit
likewise records tool/lab/revision/outcome only.

## Failures

Clear errors are returned without secrets, tool payloads or model bodies:

- AI disabled or MCP disabled → 409 with an administrator setup message.
  `/api/v2/ai/test` returns 409 for both targets with zero model/MCP calls.
- Missing session MCP token → 409.
- Invalid, expired or revoked MCP token → 422/409 depending on the stage.
- Disabled/unavailable MCP tool → 409 naming the tool.
- Stale lab revision → 409 with the current revision in `details`.
- Ambiguous fault config edit/owner or model suggestion mismatch → 409 with no
  proposal created and no source mutation.
- Structured model answer over the size cap (Generate a Lab chat or Inject a
  Fault preview) → 502 `The model provider answer exceeded the maximum size
  limit.`, with a failure audit row (`http_502`); structured JSON is never
  truncated or reported as a generic invalid-JSON error. Assistant prose
  answers over their 64 KiB cap are truncated at a UTF-8 boundary instead (200,
  `truncated: true`, `truncation_reason: server_byte_limit`); a provider length
  finish_reason similarly returns the partial answer with `truncated: true`,
  `truncation_reason: provider_length`.
- Model/MCP connection rejection or timeout → 502/504 without credentials.

Local audit rows record action, lab id, revision, tool names, model/provider id,
outcome, safe error code, duration and safe answer/context truncation booleans
only; prompts, answers, lab evidence, tokens and keys are never logged.

## API summary

- `GET /api/v2/ai/settings` — nonsecret settings, shared provider/MCP lists (including read-only config entries), effective/default/override runtime flags (`ai_enabled`, `ai_enabled_default`, `ai_enabled_override`), `mcp_auth` metadata with stable `builtin_read_only_eligible` identity eligibility and effective `builtin_read_only_automatic`/`automatic_read_only_active` gated true only when both runtime AI and MCP are enabled (no token material, no issuance), MCP flag, setup flags, no secrets.
- `PUT /api/v2/ai/settings` — save per-user preferences and/or write-only session credentials (CSRF); cannot change the server-wide runtime switch.
- `PUT /api/v2/ai/enabled` — administrator session+CSRF strict boolean `{ "enabled": true|false }` runtime switch; persists in SQLite with precedence over config/env default, applies across requests/sessions/workers and restarts without config edits or reload, makes no outbound call, leaves MCP/provider approvals/settings/credentials unchanged, and audits `ai.runtime.update` with only the safe boolean.
- `POST /api/v2/ai/providers` — administrator session+CSRF create a shared HTTP/HTTPS public provider record, or an admin-confirmed exact RFC1918/IPv6 ULA literal origin via `confirm_lan_origin` persisted atomically as a target-specific DB approval (nonsecret; no outbound on add; no config edit; operator allowlist remains legacy/loopback-compatible; HTTP warnings in UI).
- `DELETE /api/v2/ai/providers/{id}` — administrator session+CSRF remove a created provider and its LAN approval atomically (config/env entries are read-only `409`); revokes new calls and never retargets keys or selections.
- `POST /api/v2/ai/models` — session+CSRF explicit on-demand discovery by approved provider ID with optional transient write-only key; no persistence, no lab context, keyless requests omit `Authorization`, strict per-request egress for created providers (HTTP/HTTPS public DNS pinned, exact allowlisted LAN literals, proxies/redirects off, TLS verified for HTTPS, fail-closed transport), `409` with zero outbound when AI is disabled.
- `POST /api/v2/ai/test` — independent `{target: "mcp"|"model"}` connection test (CSRF); built-in MCP uses a manual token if stored (even invalid is rejected) else lazy automatic read-only session credential for non-guests; remote MCP requires manual token; keyless model sends no Authorization; `409` when AI is disabled with no outbound call.
- `POST /api/v2/labs/{id}/ai/assistant` — pinned-revision read-only Markdown answer with evidence, context and additive `truncated`/`truncation_reason` metadata (CSRF).
- `POST /api/v2/labs/{id}/ai/context` — bounded context preview without model call (CSRF).
- `POST /api/v2/ai/generate/chat` — generate conversation/clarification/proposal (editor + write token).
- `GET /api/v2/ai/generate/proposals/{id}` — owned active/imported proposal preview.
- `GET /api/v2/ai/generate/proposals/{id}/files?path=...` — explicit bounded source file.
- `POST /api/v2/ai/generate/proposals/{id}/revise` — bounded correction revision.
- `POST /api/v2/ai/generate/proposals/{id}/import` — hash-bound idempotent MCP import.
- `DELETE /api/v2/ai/generate/proposals/{id}` — discard and clean up temporary upload.
- `GET /api/v2/labs/{id}/ai/faults/options` — allowlisted recipes/targets for a fresh composed source lab.
- `POST /api/v2/labs/{id}/ai/faults/preview` — structured fault scenario preview (review or surprise mode).
- `GET /api/v2/ai/faults/proposals/{id}` — owned fault proposal preview; surprise details stay hidden until reveal.
- `POST /api/v2/ai/faults/proposals/{id}/reveal` — explicit bounded reveal of the exact recipe/target/changes (CSRF).
- `GET /api/v2/ai/faults/proposals/{id}/files?path=...` — bounded transformed source file (review or after reveal).
- `POST /api/v2/ai/faults/proposals/{id}/import` — hash/source-bound idempotent creation of a stopped practice copy.
- `DELETE /api/v2/ai/faults/proposals/{id}` — discard and clean up the temporary fault upload.

The full schema is in [openapi.yaml](openapi.yaml).

## Generate a Lab (Labs list)

The Labs list has a **Generate a Lab** entry beside **Create project** and
**Import lab**. It opens a chat surface that asks for topic, type, difficulty
and scale and optionally answers follow-up questions. Discussing or generating
a proposal creates no lab, and a clarification question creates no proposal or
upload.

Generation uses the same model adapter and session-scoped MCP token as the
assistant, but requires:

- the `editor` / lab-create role (non-editors receive 403);
- a user-owned MCP token with **read and write** scopes for the built-in
  `/mcp` target (read-only tokens still work for read-only assistant chat);
  approved remote targets are checked for the required tools via `tools/list`;
- the required MCP tools (`list_templates`, `get_template`, project upload,
  completion, abort, validation, import, plus read tools for reconciliation)
  enabled; disabled tools fail clearly before generation.

The model is asked for a bounded flat `teralab.io/v2` project with exactly one
root `Lab` document, no `spec:` wrapper, no null/required/TODO placeholders, no
archives/ZIP, no secrets/host paths/agent internals and no reference-deployment
content. Template references and required image references are checked against
the live MCP template catalogue and the existing image catalogue (public
metadata only; no host paths). Limits are configurable (defaults in brackets):

| Environment variable | Config key | Default | Meaning |
|---|---|---|---|
| `TERALAB_AI_GENERATE_MAX_FILES` | `ai_generate_max_files` | `16` | Maximum generated project files |
| `TERALAB_AI_GENERATE_MAX_FILE_BYTES` | `ai_generate_max_file_bytes` | `16384` | Per-file byte cap (also clamped by the MCP per-file cap) |
| `TERALAB_AI_GENERATE_MAX_TOTAL_BYTES` | `ai_generate_max_total_bytes` | `32768` | Total project byte cap (max 64 KiB) |
| `TERALAB_AI_GENERATE_MAX_PROMPT_BYTES` | `ai_generate_max_prompt_bytes` | `65536` | Bounded catalogue/conversation/repair prompt cap |
| `TERALAB_AI_GENERATE_MAX_OUTPUT_TOKENS` | `ai_generate_max_output_tokens` | `2048` | Model output token cap for generation |
| `TERALAB_AI_GENERATE_MAX_REVISIONS` | `ai_generate_max_revisions` | `3` | Maximum proposal revisions (initial + corrections) |

### Proposal preview, validation and correction

A generated proposal is staged using the existing MCP project workflow tools:
`project_upload_begin` → one `project_upload_file` per file →
`project_upload_complete` → `project_validate`. No lab is imported during
preview. The preview shows the proposed lab metadata/description/objectives,
topology counts, file manifest (no full contents), required images and
availability, validation diagnostics, root and name. Source files open only on
an explicit click through a bounded `no-store` endpoint; full files are never
dumped into model context or logs automatically.

Invalid proposals show diagnostics and cannot be confirmed. **Request
correction** sends the previous files/diagnostics as untrusted data plus the
user's correction to the model, stages/revalidates a new revision and aborts
the previous temporary upload best-effort. Every correction changes the
proposal revision and hashes; revision attempts are bounded (429 when
exhausted). Generated content guards reject archive files, `spec` wrappers,
null/placeholders, secrets/tokens, host paths, agent internals and
reference-deployment names without echoing the offending content.

### Confirmation, idempotency and timeout reconciliation

The preview returns a `proposal_hash` and the frozen upload `manifest_hash`.
**Create lab** sends both; the server recomputes the proposal identity from its
stored files/root/revision and verifies the staged upload manifest through MCP
`project_upload_complete`. Any change to the proposal, upload or manifest
rejects confirmation with 409 rather than trusting UI text.

Import is performed through MCP `project_import` and creates a **stopped** lab
with an editable YAML project working copy. The response returns the real lab
id/name/revision; the UI refreshes the Labs list and offers **Open lab**.
Existing labs are untouched.

Proposal state is stored server-side only while active (migration 012), with
generated files cleared after import or discard. Import is serialized per
proposal (file lock) and idempotent:

- Repeating confirmation after success returns the stored result
  (`reused: true`) without a second lab or import.
- A timeout during import returns 504 with `details.uncertain=true` and
  `retryable=true`; the UI clearly reports the uncertain outcome before
  offering **Retry import**.
- Retry reconciles by listing/getting accessible labs through MCP read tools
  and comparing the exact project content hash. If the lab exists it is
  returned (`reused: true`, `reconciled: true`); if no matching lab exists and
  the frozen upload still exists, import runs once. If the upload is gone and
  no lab matches, the server returns a clear uncertain conflict instead of
  silently creating another lab.

**Discard/Cancel** aborts the active temporary upload through MCP best-effort
and deletes the proposal row only for safe `valid`/`invalid` states; imported
or unresolved `importing` proposals are refused with 409 (and a matching
imported lab is finalized/reported instead of deleting). Backend upload-cleanup
failure still returns a successful discard with `upload_cleaned: false` so the
upload TTL is the fallback. The UI closes/resets the dialog only after a
successful discard or a 404/already-gone response; other discard failures
(including 409 pending/uncertain import) keep the dialog open, show the server
error/uncertain state, refresh/preserve the proposal status, and leave retry /
reconcile / open-lab actions available. Audit rows record action/proposal/lab
ids/outcome/duration only — never prompts, generated files, tokens or keys.

Out of scope in this release: live link impairment or packet delay/loss/jitter
emulation, local stdio MCP, OAuth and console tools. Fault challenges operate
only on a separate stopped practice copy through deterministic allowlisted
project-file recipes; future write actions remain bounded by MCP scopes, RBAC,
lab permissions and confirmations.
