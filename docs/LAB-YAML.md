<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Authoring labs in YAML

TeraLab can compile a one-file YAML lab description into a normal lab. YAML is
an authoring layer only: **`.unl` remains the only stored format**. The compiled
lab is written through the ordinary create/save pipeline, so the editor,
snapshots, export, trash and EVE-NG interoperability behave exactly as they do
for a canvas-built lab.

YAML can reach a lab in four ways:

- **Labs → Import lab** — one dialog accepts a project folder through the
  staged upload flow, a single `.unl` lab file, a Simple Teralab YAML file, or
  a Composed Teralab YAML file. The folder picker and dropped folders stay
  staged; the single-file picker and dropped single lab file keep the existing
  server-side import dispatch.
- **Create project → From YAML** — paste YAML, validate it, optionally choose a
  folder, and create the lab.
- **`POST /api/v2/labs/import`** — multipart upload with a `.yaml`/`.yml` file.
- **`POST /api/v2/labs/{id}/apply`** — replace an existing stopped lab's
  topology from YAML (see [Apply and staleness](#apply-and-staleness)).

Three complete schema 1 examples are published in
[`docs/examples/`](examples/): an IOL OSPF triangle, a mixed IOL/VPCS lab and
a two-node FRR eBGP lab. The first two are generic labs with no vendor images
and no lab-specific content; the FRR example references the published FRR
container image and includes RFC 8212 BGP policy guidance. A complete
multi-file `teralab.io/v2` example lives in
[`docs/examples/composed-v2/`](examples/composed-v2/) and plans without
validation errors: it demonstrates reusable Device definitions, variable
authority precedence, an address pool/allocation request, rendered inline and
external startup configs, and a committed `teralab.lock.yaml`. They document
the file format; adapt interface names, image references, and addresses to
your own images and topology before starting them.

## Composed v2 YAML (flat envelope)

A second, distinct authoring envelope uses `apiVersion: teralab.io/v2` with a
resource `kind` (`Lab`, `Topology`, or `Device`). It is not implicit migration:
schema 1 files keep their existing compiler, `extensions.source` provenance and
byte-identical payloads. The v2 envelope is flat: there is no `spec` wrapper,
and inline device entries carry their properties directly beside `id`. Unknown
fields are always errors.

M2 supports multi-file project snapshots: a Lab envelope contributes metadata,
layout and one `topology.source`; the root Topology contains inline devices or
`source` references to reusable Device files, local networks and structured
links; Device/instance configs can come from inline or relative source files.

M3 adds scoped variables, authority selectors, typed substitution, CIDR
operations and config rendering as described below. M4 adds recursive child
`topologies` instances, instance-scoped variable shorthand, cross-topology
links, budget/depth limits and full-tree provenance. M5 adds scoped IPv4/IPv6
address pools, allocation requests, explicit pins and instance
`address_assignments`, deterministic first-fit allocation, the stable
`extensions.compose.allocations` ledger and the optional project-root
`teralab.lock.yaml` file.

```yaml
# lab.yaml
apiVersion: teralab.io/v2
kind: Lab
metadata:
  id: enterprise-network
  name: Enterprise Network
layout:
  mode: grid
  spacing: 200
topology:
  source: ./topologies/root.yaml
```

```yaml
# topologies/root.yaml
apiVersion: teralab.io/v2
kind: Topology
metadata:
  id: root-topology
devices:
  - id: R1
    source: ../devices/core-r1.yaml
    overrides:
      ram: 2048
      config:
        startup:
          - source: ./configs/r1-site.cfg
  - id: SW1
    name: Access Switch
    template: vpcs
networks:
  lan-a:
    name: Branch LAN
links:
  - endpoints:
      - {device: R1, interface: Ethernet0/1}
      - {device: SW1, interface: eth0}
```

```yaml
# devices/core-r1.yaml
apiVersion: teralab.io/v2
kind: Device
metadata:
  id: core-r1
  name: CORE-R1
template: iol
ram: 1024
ports: 4
```

A root Topology document may also be planned directly (`kind: Topology` with
`devices`, `networks`, `links`). A Lab must not duplicate topology content with
top-level `devices`/`networks`/`links`: it carries metadata, `layout` and
`topology.source` only.

### Devices, sources and instance overrides

Device files use flat top-level properties (`template`, `image`, `cpu`, `ram`,
`ports`, `console`, `serial`, `nvram`, `delay`, `icon`, `iso`, `kernel`,
`initrd`, `append`, `platform`, `nic`, `machine`, `uuid`, `sat`, `config`) and
metadata (`id`, `name`, `description`, `annotations`, `provenance`). `template`
is required and must name an existing appliance template. Device metadata ID is
the definition identity; filename and display name are not identity. Any two
files defining the same kind + metadata ID in one project (`Device`, `Topology`
or `Lab`) are a duplicate-definition error, while normal root-ambiguity rules
still apply when no explicit root is supplied; one Device definition can be
reused by several topology entries.

A sourced topology entry has `id`, `source` and optional `overrides`; `source`
cannot be combined with direct properties. `overrides` accepts device value
properties plus `position` and `config`; `template` is not overridable. Inline
entries use the same direct device properties with `id`/`name` and may not set
`source` or `overrides`. Unknown fields are errors.

Source references resolve relative to the declaring YAML file; `..` is allowed
only while it remains inside the project snapshot. Absolute paths, URL schemes,
backslashes, NULs and escaping the project root are errors.

### Config fragments

`config.startup` accepts one fragment or an ordered list. Each fragment is
either `{source: ./file.cfg}` or `{inline: "..."}` (not both). Paths resolve
relative to the declaring file: a Device definition's config relative to the
Device file, an inline entry relative to its topology file, and
`overrides.config` relative to the overriding topology file. Fragment contents
must be UTF-8 text; fragments are concatenated in order with one newline
separator and the final startup string must fit the existing 64 KiB per-node
cap. An override `config` replaces the definition's startup source.

`postStart` is rejected as unsupported. Config text is opaque; TeraLab does not
parse or execute platform syntax, and engine behavior for the single stored
startup string is unchanged. The resolved plan records each fragment's path,
SHA-256 and result reference, never its raw contents.

### Variables, selectors and substitution

`variables` is an optional top-level block on Lab, Topology and Device
documents (and on inline device entries). Simple keys declare a local variable;
keys containing a dot or `*` in a Lab/Topology block are selectors, never
declarations. Every declaration needs a usable scalar value: string, integer,
boolean or aligned CIDR (`10.0.0.0/24`, `2001:db8::/32`). `null`, empty strings,
lists/maps and floats are rejected; unused declarations are allowed and there
is no required-variable marker.

Variables are addressed by scope: `domain` at Lab or root Topology level, and
`R1.hostname` for device `R1` (nested scopes extend the dotted path). Device
expressions resolve lexically: own variables, then enclosing topology, then
Lab; siblings and descendants are never visible. Variable names may not
collide with local device/network IDs, and a variable may not shadow an
ancestor variable of the same name. Sibling devices may independently declare
the same local name.

A selector in Lab/Topology variables assigns an existing declared variable.
Exact selectors (`SP1.hostname`) must target a declared variable or planning
fails with the resulting fully qualified address. Leading wildcards
(`*.domain`) apply only to declared device variables under that authority;
they never create variables and matching no devices is allowed. An outer
authority beats an inner authority regardless of specificity (Lab beats root
Topology / parent, parent beats child). Within one authority, exact beats
wildcard and a narrower wildcard beats a broader one; conflicting values at
the same specificity are an error naming both source locations. Topology
variables are assigned only by explicit selectors, not wildcards.

Precedence is level-first, and only then by specificity within one authority.
An outer authority beats an inner authority regardless of specificity, so a
Lab wildcard beats an exact override in the root Topology, which beats a child
Topology. Within one authority (for example two Lab selectors) exact beats
wildcard and a narrower wildcard beats a broader one:

```yaml
# lab.yaml (Lab authority)
apiVersion: teralab.io/v2
kind: Lab
metadata: {id: precedence-example, name: Precedence Example}
variables:
  "*.ntp_server": 10.0.0.1     # outer Lab wildcard

# topologies/root.yaml (root Topology authority)
apiVersion: teralab.io/v2
kind: Topology
metadata: {id: root}
variables:
  R1.ntp_server: 10.9.9.9      # exact in Root, but inner authority loses
devices:
  - id: R1
    source: ../devices/r1.yaml

# devices/r1.yaml (declaration)
apiVersion: teralab.io/v2
kind: Device
metadata: {id: edge-r1}
variables:
  ntp_server: 192.0.2.10
template: iol
```

`R1.ntp_server` resolves to `10.0.0.1` from the Lab wildcard. If the Lab block
were removed, the root exact value `10.9.9.9` would beat a root wildcard; the
published [`composed-v2` example](examples/composed-v2/) includes this case
together with an external config asset and a lock file.

Template references use a restricted, non-Turing-complete grammar:

```text
{{ variable_name }}
{{ variable_name.host(1) }}
{{ variable_name.networkAddress() }}
{{ variable_name.broadcastAddress() }}
{{ variable_name.prefixLength() }}
{{ variable_name.subnet(24, 3) }}
```

Whole-field single references preserve their type (integer stays an integer,
boolean stays boolean, CIDR stays CIDR); mixed text interpolation stringifies
values. `host(n)` selects usable host `n` (`1 <= n < 2^(bits-prefix)`), excluding
the network address and, for IPv4, the broadcast address. IPv6 has no broadcast
address (`broadcastAddress()` is an error). `subnet(newPrefix, index)` requires
an aligned output network, a prefix that does not shorten, and an in-range
index. CIDR arguments are integer literals only. There is no arithmetic,
conditionals, loops, environment access, function definition or recursive
evaluation. Values are substituted once, so braces inserted from a variable
are not rescanned. A literal `{{` is written `{{{{`; multiline values are
inserted verbatim. Undefined variables, cycles (reported as a full chain such
as `a → b → c → a`) and invalid expressions are hard errors whose diagnostics
name the file, field or config line, resource and variable without echoing
values. Structured list/map values are not interpolated.

Templating is opt-in by field: variable definitions, descriptive metadata
values (name/description/author/tags/annotations/provenance), Device value
properties except `template`, topology/network/link display names, typed
`ports` and startup config fragments. Structural fields are never templated:
envelope fields, IDs, source paths, template IDs, network type/uplink, pool and
allocation fields, and link endpoints.

Config fragments are loaded and concatenated in order with one newline
separator, rendered through the owning device scope, then checked against the
existing 64 KiB startup cap. Each fragment records its original path/hash/bytes
and rendered result hash/bytes. Diagnostics for a rendered config identify the
source file (or declaring YAML for inline text), config line and device. The
resolved plan exposes effective variable values by fully qualified address in
`variables` and `resolved.variables`; allocation-bound variables are read-only
selector targets supplied by IPAM reconciliation (see below).

### Nested topologies and cross-topology links

A Topology document may declare child topology instances in a top-level
`topologies` list:

```yaml
apiVersion: teralab.io/v2
kind: Topology
metadata:
  id: root-topology
variables:
  "*.site": root-site
topologies:
  - id: T1
    source: ./topologies/spine.yaml
    variables:
      domain: a.example          # targets T1's topology-scope variable
      SP1.hostname: SPINE-1A     # targets device T1.SP1.hostname
      "*.ntp_server": 10.0.0.1   # wildcard only below T1
  - id: T2
    source: ./topologies/spine.yaml
devices:
  - id: R1
    template: iol
links:
  - endpoints:
      - {device: R1, interface: Ethernet0/0}
      - "T1.SP1:Ethernet0/1"
```

Each child instance entry has `id`, `source` and optional `variables` and
`address_assignments`. The child `variables` block is an assignment shorthand
in the parent authority under that instance's path: simple keys target the
child topology scope, dotted keys target declared devices below the instance,
and leading wildcards target only declared device variables in that instance's
subtree. It never creates declarations and follows the same exact/undeclared,
shadowing, namespace and outer-authority precedence rules as other selectors.
`address_assignments` pins allocation requests declared in the child topology
scope (or dotted descendant scopes) without wildcard targets; see Address
pools and allocations below.

The root topology has an empty path, so root devices are `R1`; a child topology
instance `T1` with device `SP1` has the fully qualified device ID `T1.SP1`, and
nested instances extend the dotted path. Each topology instance has its own
scope, variables, devices, networks and links; the same `source` file may be
instantiated repeatedly without mutating the definition. Local namespaces
contain variable names, child topology IDs, device IDs and network IDs, and
collisions are errors. A variable may not shadow an ancestor variable.

Expansion is recursive and cached per resolved file path. Cycles are detected
by file path on the current expansion stack and reported with the path chain;
sibling reuse of one source is legal. Maximum topology nesting depth is 16.
Plan-level budgets derived from the existing input limits bound object counts,
topology and device instances, generated interfaces, rendered config bytes,
variable operations, allocation requests and address-overlap comparisons.
Every pairwise CIDR overlap check — pool overlap, ledger/lock validation,
explicit pins and first-fit free-subnet search — is charged against a budget of
**1,048,576 checks per plan** (`256 files × 4096`); exceeding it fails before
materialization with diagnostic code `budget_exceeded` and message
`Plan budget exceeded: maximum address overlap checks (1048576) reached.`.
Duplicate definition IDs across files, missing files, wrong kinds, numeric
annotation keys (structured `invalid_type`) and path escapes are errors.

Links are owned by the declaring topology instance. Device endpoints are
relative to that instance and may descend through child instances using dotted
paths (`T1.SP1`, `mid.sub.D1`); shorthand `"T1.SP1:Ethernet0/0"` is accepted
because IDs contain no dots or colons. Links may never walk upward or through
siblings, and a parent cannot attach a child-declared network directly.
Device + device links create an isolated segment owned by the declaring
instance; device + network attaches to a network declared in that same
instance. Interface conflicts are checked globally after flattening, including
spelling variants such as `e0/0`, `Ethernet0/0`, `eth0` and `0`. Device + device
segments are named `link-N` unless `name` is given.

Networks receive deterministic flat numeric IDs in depth-first instance order:
declared networks first, then generated link segments in declaration order.
Interface arrays are materialized with the existing count rule
`max(ports, highest attached index + 1)` under the existing generation bounds.
The resolved plan exposes `instance_tree` (definition IDs, source paths,
rendered topology metadata, devices, networks and children), device `instances`
with full paths and resolved properties, `links` with declaring scope/original
endpoints/resolved endpoints and flat network IDs, and `variables` by fully
qualified address. Stable `node_ids` map the full dotted device path to the
stored runtime node ID, so reordering or inserting topology instances preserves
surviving devices and removed devices remain wipe targets. `node_ids` is always
serialized as a string-keyed JSON/YAML object (including numeric device IDs
such as `"0"`/`"1"`) and decoded keys are cast back to strings on read.

### Address pools, allocations and lock files

Lab and Topology documents may declare scoped IPv4/IPv6 pools under
`address_pools`:

```yaml
address_pools:
  lan_subnets:
    cidr: 10.255.0.0/16
    default_prefix: 24
  loopbacks_v6:
    cidr: 2001:db8:ffff::/48
    default_prefix: 64
```

Pool names are identifiers; `cidr` must be an aligned network address, and
`default_prefix` (optional) must lie between the pool prefix and address size.
A pool's identity is its scope path plus name. A Topology pool declared in a
reusable source is instantiated separately per topology instance. A request
resolves the nearest enclosing pool with that name (own topology, ancestors,
then Lab). Distinct pools in the expanded lab may not overlap; overlapping pool
definitions are errors.

A Topology declares allocation requests under `address_allocations`:

```yaml
address_allocations:
  transit:
    pool: lan_subnets
    prefix: 24              # optional when the pool has default_prefix
    cidr: 10.255.7.0/24     # optional explicit pin; prefix must match
```

A request creates a read-only typed CIDR variable in the requesting topology
instance scope, usable lexically by descendant devices and configs exactly like
other variables (including `networkAddress()`, `broadcastAddress()`, `host(n)`,
`prefixLength()` and `subnet(...)`). Allocation names share the variable
namespace: ordinary declarations cannot duplicate, shadow or collide with them,
and ordinary selectors/wildcards cannot assign them (for example the instance
`address_assignments` block is the supported pin mechanism, not variable
selectors). Allocation and pool definitions are static; they never depend on
ordinary variable values, so variable/allocation cycles cannot occur.

A request's effective prefix is its own `prefix`, otherwise the pool's
`default_prefix`, otherwise its explicit pin prefix. A request may pin `cidr`;
an instance entry's `address_assignments` overrides the request pin and keys
are allocation names relative to the child instance (dotted paths may target
descendant allocation scopes; wildcards are rejected). Every pin is validated
for matching prefix, pool containment and non-overlap. Requests without a pin
are allocated first-fit in deterministic stable-identity order: identities are
sorted by `(scope path segments, allocation name)`, and the allocator selects
the first aligned free block of the requested size using packed 128-bit byte
arithmetic. Mixed prefixes are supported. Explicit or automatic allocations
must not overlap any other allocation anywhere in the lab. Pool exhaustion is
an error listing pool scope/name, requested prefix and existing allocations;
no lab is written on failure.

Allocation identity is `(fully qualified requesting topology instance scope,
allocation name)`. Results are exposed in the plan under `allocations` with
identity, pool identity, prefix, CIDR and `retained`/`new`/`changed`/`explicit`/
`lock` flags plus status and change reason; a changed allocation emits an
`allocation_changed` warning diagnostic. On apply to an existing composed lab
the previous `extensions.compose.allocations` ledger is authoritative:
identities are reused when the CIDR still matches the requested prefix and
resolved pool and does not conflict; if a pool or prefix changed the old CIDR
is kept only when still valid under the new parameters, otherwise a new block
is allocated and the change is reported. Removed identities release their
ranges only after a successful apply; a new allocation in the same apply cannot
take a removed identity's range. Failed plan/validation/write leaves the lab
and ledger untouched.

The plan response includes a generated `lock` object with `path`, `content`,
`sha256` and canonical `records`. Lock scalar values are quoted as needed, so
reserved-looking names (`true`, `false`, `null`, `off`) and numeric instance
paths/names round-trip parse/emit/re-plan unchanged. The canonical lock file is
`teralab.lock.yaml` in the project root directory (the same directory as the
root Lab/Topology YAML) and uses this structure:

```yaml
version: 1
allocations:
  - scope_segments: [T1]
    name: transit
    pool_scope_segments: []
    pool_name: lan_subnets
    prefix: 24
    cidr: 10.255.0.0/24
```

Planning does not write into the working copy. To lock a project, save the
returned `lock.content` as `teralab.lock.yaml` and commit it with the project.
On a fresh import with no ledger, lock records seed matching requests after
shape/prefix/pool/overlap validation, and remaining requests auto-allocate in
stable order; lock conflicts with pools, requests or other lock entries fail.
On apply to an existing lab, retained ledger records remain authoritative and
a supplied lock must agree with them; a new identity may take a valid lock
entry. Duplicating a lab copies its ledger and working copy (including any lock
file), and backups include both.

EVE-NG re-saves strip `<extensions>`. If a composed lab is round-tripped
through EVE-NG or otherwise loses `extensions.compose`, the next composed apply
has no ledger and allocates afresh unless a committed `teralab.lock.yaml` is
present; that lock restores reproducible allocation values. Ordinary schema 1
apply clears `extensions.compose` including its allocation ledger.

### Links and networks

Structured link endpoints use `{device, interface}` or `{network}`; the
`"device:interface"` shorthand is also accepted, including descendant device
paths such as `"T1.SP1:Ethernet0/0"` in M4. Device + device links create one
isolated bridge segment (named `link-N` unless `name` is given), while
device + network attaches the interface to a network declared in the same
topology instance. Duplicate attachments — including alias and canonical
spellings of one physical port such as `e0/4` and `e1/0` — self-links,
network-to-network links, upward/sibling references, parent references to child
networks, unknown references and invalid/out-of-range interface names are
errors (`duplicate_attachment`/`invalid_interface` diagnostics). A normalized
slotted alias is accepted and emits an `interface_normalized` warning.

### Project snapshots, staged uploads and planning

Project input is an immutable snapshot: a root plus logical forward-slash
path → UTF-8 text map. Inputs are a completed staged upload, JSON
`{root?, files}`, or a saved lab working copy. Project archives (ZIP/TAR/etc.)
are not accepted by any input and are never extracted; archive extensions and
magic bytes are rejected. Limits are 256 files, 10 MB per file and 10 MB total
source bytes.

`files` at a JSON request boundary (`POST /api/v2/projects/plan`, and
`POST /api/v2/labs/{id}/apply` with the JSON project input) must be a JSON
**object** mapping relative paths to text; a JSON array/list is rejected with
`422` (`files must be a mapping of relative paths to file contents.`). Logical
paths are always text strings: numeric-only names such as `"0"`, `"123"` and a
sequential `"0"`..`"n"` set remain string paths and round-trip unchanged through
upload, snapshot, manifest/hash, plan, import, apply, working-copy load/copy/
save/delete and backup restore (never coerced to a list or lost).

Staged upload endpoints (editor role, CSRF, owner-bound):

- `POST /api/v2/project-uploads` creates a session and returns `id`, `limits`
  and `expiresAt`.
- `PUT /api/v2/project-uploads/{id}/files?path=<encoded-relative-path>` uploads
  one regular file as `application/octet-stream`. A valid `Content-Length`
  header is required; the body is read in bounded chunks against that cap and
  missing, mismatched, shorter/longer or oversized (`> 10 MB`) bodies return
  `413` without buffering unbounded input. Send `X-Content-SHA256` for
  integrity/idempotency. Retrying identical path/content is idempotent;
  conflicting content is `409`; traversal, archives, invalid UTF-8, path-prefix
  collisions and limits fail without changing existing content.
- `GET /api/v2/project-uploads/{id}` inspects files, bytes and, after
  completion, bounded Lab-header `rootCandidates`. It does not validate.
- `POST /api/v2/project-uploads/{id}/complete` verifies blob integrity and
  freezes the session; it is idempotent and rejects later file writes.
- `DELETE /api/v2/project-uploads/{id}` aborts and removes the session.

Sessions expire after the configured TTL (`TERALAB_PROJECT_UPLOAD_TTL`, default
3600 seconds); expired/incomplete/foreign sessions cannot be planned, imported
or applied. Root selection scans bounded YAML headers for `kind: Lab`: exactly
one becomes the root, otherwise supply `root` explicitly. Root discovery does
not validate the project. Plan can be repeated against a frozen upload; import
and apply consume it only after success.

Project file sets may not contain both a file and a directory prefix (`a` and
`a/b`) in either insertion order; violation fails with the stable
`path_conflict` diagnostic on plan/apply and `422` with
`details.code = "path_conflict"` on upload/file saves. Staged uploads also
enforce per-owner aggregate quotas across active sessions: default 16 active
sessions, 1024 total files and 64 MiB total bytes (overridable with
`TERALAB_PROJECT_UPLOAD_MAX_SESSIONS_PER_OWNER`,
`TERALAB_PROJECT_UPLOAD_MAX_FILES_PER_OWNER` and
`TERALAB_PROJECT_UPLOAD_MAX_BYTES_PER_OWNER`). Exceeding a quota returns `429`
with `details = {code: "project_upload_quota_exceeded", quota:
"active_sessions"|"files"|"bytes", limit, current}`; deleting or consuming a
session releases its accounting, and expired sessions are ignored/cleaned.

`POST /api/v2/projects/plan` (editor, CSRF) accepts exactly one of
`{root?, files, includeResolved?}`, `{yaml, filename?}`,
`{uploadId, root?, includeResolved?}` or `{labId, projectRevision,
includeResolved?}`. It returns `valid`, structured `diagnostics` with a stable
shape (`severity`, `code`, `message`, `sourceFile`, `fieldPath`, `resourceId`,
`line`), counts, summary, composition/manifest, effective `variables`,
`instance_tree` and optionally the resolved payload/nodes/networks/links.
Planning writes nothing. Diagnostics include warnings for normalized slotted
interface aliases (`interface_normalized`, with `sourceFile`, `fieldPath`
`links[n].endpoints[m].interface` and the canonical message) and errors such as
`invalid_interface` (unparseable/out-of-range port), `duplicate_attachment`
(alias and canonical spelling of one physical port), `invalid_type` (for
example numeric annotation keys under `metadata.annotations`),
`invalid_rendered_value` (XML non-characters U+FFFE/U+FFFF or unsafe rendered
metadata names) and `budget_exceeded` (see the address-overlap budget below).

`POST /api/v2/labs/import` accepts multipart single-file `.unl`/YAML or JSON
`{uploadId, root?}`; `POST /api/v2/labs/{id}/apply` accepts `{yaml, filename?,
revision?}` (schema 1 or single-file v2), `{uploadId, root?, revision?}`,
`{files, root?, revision?}` for a JSON logical-path map, or
`{projectRevision, revision?}` for the saved working copy. Existing policy,
role, host-network, revision and stopped-lab guards all run on the final
payload. A single-file multipart v2 import or direct v2 apply also stores a
one-file working copy. Applying `{projectRevision, revision?}` compiles
exactly that saved tree; a stale project revision or lab revision returns
`409`, and every node must be stopped.

### Resolved export and diagnostics

Every plan returns structured diagnostics with the same stable keys:
`severity`, `code`, `message`, `sourceFile`, `fieldPath`, `resourceId` and
`line` (null when not applicable). Unparseable YAML/config references carry a
line number where available; semantic errors identify at least source file and
field path.

Pass `includeResolved: true` to `/api/v2/projects/plan` to receive a
`resolved` object in addition to the structured plan: resolved metadata,
payload/nodes/networks, links, node-ID mapping, instances, allocations,
variables, instance tree, manifest, lock and a canonical single-file
`yaml` document. That document is marked `apiVersion: teralab.io/v2`,
`kind: ResolvedPlan`, `resolved: true` and
`format: teralab-resolved-v1`. It is a derived inspection/download artifact,
not authored source: planning it as a project fails with the stable
`invalid_kind` diagnostic. The editor workspace and import/apply dialog show
this read-only resolved preview and offer a resolved YAML download alongside
the ordinary `.unl` lab export link.

### Stored project working copy and composition metadata

Import and successful apply retain the complete accepted source tree and
manifest in a private per-lab store outside `labsDir` and the `.unl`
(`TERALAB_PROJECT_STORE_DIR`, default `<data_dir>/projects`). The manifest
records monotonically increasing `projectRevision`, root, file list with
SHA-256/bytes and a deterministic snapshot hash. There is no source history:
replacement is atomic and deletes superseded trees; startup/maintenance cleanup
removes stale crash orphans. Failed validation/apply leaves the saved draft and
compiled lab untouched.

Working-copy readers hold a shared per-lab lock and replacements hold it
exclusively, so a reader waits through the swap gap and sees a complete old or
new revision rather than a partial tree. Cleanup recognizes only
`.staging-<labId>-<12hex>` and `.old-<labId>-<12hex>` trees (plus per-lab lock
files), skips active or locked trees, deletes stale orphans only after a
300-second grace period, and preserves unknown/suffixless names. If the live
tree is absent and exactly one valid `.old-<labId>-<12hex>` copy (valid manifest
and file hashes) exists, cleanup restores it to the live path; a corrupt
live tree or multiple valid old copies are preserved for manual review.

Composed labs store `extensions.compose` in the `.unl` instead of raw source.
It records the v2 kind/definition id, root and topology source, applied source
SHA-256, used-file manifest, stable node-ID mapping (`node_ids`: logical device
path → stored numeric node ID), the stable CIDR allocation ledger
(`allocations`), applied lab revision, applied project revision and project
hash. Ordinary export, snapshot and duplicate preserve it; duplicate
copies the working copy under the new lab UUID; trash/restore retain it;
permanent deletion removes it; backups include it; snapshot restore leaves the
current source stale relative to the restored compiled topology. Applying
schema 1 over a composed lab deletes the stored working copy, clears
`extensions.compose`, restores the schema 1 source marker and emits a
`compose_metadata_cleared` warning.

On apply, surviving logical devices keep their stored node IDs across reordering,
insertion and display-name changes, removed devices are wiped by their old ID,
and new devices receive unused numeric IDs. The exception is conservative
fallback: if a canvas save or other change made the stored lab stale relative to
the last composed apply, the old mapping is not trusted and the ordinary
id → name wipe-on-change protection applies.

### Stored project file APIs and workspace

Composed labs expose their stored source through lab-scoped endpoints (the
same access rules as the lab; reads work for viewers, mutations require the
editor role and CSRF):

- `GET /api/v2/labs/{id}/project` returns the root, `projectRevision`,
  project hash, file list/tree, applied revision/hash, lab revision,
  staleness and `canEdit`/permissions. It never compiles.
- `GET /api/v2/labs/{id}/project/files?path=<relative-path>` returns one UTF-8
  source file with its SHA-256, byte count and current revision.
- `PUT /api/v2/labs/{id}/project/files?path=<relative-path>` atomically adds
  or replaces a text file and advances `projectRevision` once. Send
  `{"content": "...", "projectRevision": N}` (or an
  `application/octet-stream` body with `projectRevision` in the query or
  `X-Project-Revision` header). It never validates or compiles.
- `DELETE /api/v2/labs/{id}/project/files?path=<relative-path>` removes one
  file with the same expected-revision guard and advances the revision once.
  Emptying the project is rejected.
- `POST /api/v2/labs/{id}/project/replace` atomically replaces the whole
  working copy from a completed upload snapshot (`{uploadId, root?,
  projectRevision}`), advances once, consumes the upload only after success,
  and never compiles.
- `GET /api/v2/labs/{id}/composition` (viewer read) returns schema version,
  applied manifest, instance tree, node-ID mapping, allocations, applied
  project revision/hash, project summary when present, and staleness.

All mutations require the expected `projectRevision`; a stale value returns
`409` with `details.projectRevision` set to the current revision. Saved files
enforce the same path, UTF-8 text, archive-rejection, path-prefix collision,
256-file, 10 MB-per-file and 10 MB-total rules as uploads. Persisted
working-copy manifests are validated on load and backup restore: every entry
path is normalized, non-adjacent prefix conflicts are rejected, the recorded
manifest hash is recomputed and compared with the canonical file list, and
resolved result files must remain under `<labDir>/files/` (symlink escapes
fail safely). Restore and restart recovery honor the same per-lab locks and
reject lock/staging entries from archives. There is no
project-archive download endpoint: read files individually through the
API/workspace, or export the ordinary topology-only `.unl`. No source history
is retained; each save or replace atomically deletes the superseded tree.

Staleness has three non-current states: `source_newer` (the saved project
revision/hash differs from the applied project), `canvas_newer` (the lab
revision differs from the applied lab revision, including after a snapshot
restore or canvas save) and `both`; `current` means they agree. Restoring a
snapshot does not replace source—it leaves the current source stale relative
to the restored topology. Editing a draft is allowed while nodes run; applying
a saved revision still requires every node to be stopped. A failed validation
or apply leaves both the saved draft and the compiled lab untouched.

For a composed lab the editor toolbar shows **Project source** instead of the
schema 1 **YAML** panel (labeled **Simple Teralab YAML source** in the dialog).
The workspace presents the file tree, root file,
saved/applied revision and SHA-256 hashes, staleness, instance tree, resource
counts and allocation ledger. Editors can open and edit files, save drafts,
add or delete files, validate the saved revision, replace the working copy
from a folder upload, preview/download resolved YAML, and apply the saved
revision when stopped. Switching files, reloading or closing with an unsaved
draft prompts for confirmation; Cancel keeps the draft and current file, and
confirming discards it; add/delete/replace also ask before discarding an
unsaved draft. Viewers get a read-only file view and individual file
access. Schema 1 labs keep the existing YAML button/panel and flow unchanged.

The project store retains raw source/config assets and is **not encrypted**;
it is included in backups, and project file APIs expose content to authorized
lab users. Do not store secrets or credentials in project text. Secret-manager
substitution is deferred and not supported.

### UI import flow

Labs → **Import lab** opens one dialog for both flows: the staged folder upload
with a directory picker and folder drop, or the single-file picker and dropped
single lab file for `.unl`, Simple Teralab YAML, and Composed Teralab YAML. The
editor's apply/replace dialogs accept drops too. User-facing format labels are
centered on these names: **Simple Teralab YAML** for one-file schema-1 YAML,
**Composed Teralab YAML** for the composed project format, and `.unl lab file`
for `.unl` exports. For a single generic YAML file the dialog reports Simple or
Composed from the document envelope (`schema: 1` versus
`apiVersion: teralab.io/v2`) while leaving server dispatch unchanged. Folder
files upload with bounded concurrency (at most three at once), per-file
progress plus aggregate counts, failed-file retry and abort; Validate stays
disabled until every file uploads and the session is frozen. Aborting a stalled
upload and starting a new one isolates the new session from late completion or
validation responses, which cannot clear or render into it, and the dialog stays
busy through the completion request until it settles. Ambiguous/no-Lab
roots show a root chooser before Validate; structured diagnostics show
file/field details. The apply flow keeps the same staged session, can preview
the resolved plan, and links the normal `.unl` export. There is no
ZIP/project-archive option, fallback, or download. Labs list rows show
**Simple YAML** for schema-1 `extensions.source` provenance and **Composed
YAML** for composed `extensions.compose` project/working-copy provenance
instead of stacking the generic format/composed badges; canvas, EVE-NG, legacy
and other non-YAML labs keep their normal format badge. Composed labs show a
composition notice and **Project source**; schema 1 paste/validate/YAML panel
behavior is unchanged. No visual schema editor, drag-and-drop hierarchy editor,
or archive workflow is provided.

### Current limitations (through M6)

- Secret-manager substitution is not supported, and the project working-copy
  store is not encrypted.
- Project archive upload/download and visual schema/drag-and-drop hierarchy
  authoring are deliberately not provided.
- `postStart` configs remain unsupported.
- Only CIDR blocks are allocatable; additional resource types remain deferred.
- CLI/automation (M7) and the deferred extensions/migration tooling (M8) are
  out of scope for the initial release.

## Quick start

```yaml
schema: 1
name: OSPF triangle
author: TeraLab contributors
description: |
  Three IOL routers in OSPF area 0, one segment per router pair.
tags: [ospf, ccna]

layout:
  mode: tree            # grid | tree
  root: R1              # tree mode: BFS root node
  spacing: 240          # px between placed items

defaults:               # applied to every node unless overridden
  template: iol
  image: x86_64_crb_linux-adventerprisek9-ms.bin
  ram: 512
  ports: 4              # interface count, not IOL adapters

networks:               # ids 1..N in declaration order
  lan-a: {}
  lan-b:
    name: Branch LAN    # optional display name
    visibility: 0       # preserved metadata; it does not hide the network
  mgmt: {}

links:                  # p2p: one auto-created network per entry
  - [R1.e0/0, R2.e0/0]
  - endpoints: [R2.e0/1, R3.e0/0]
    name: r2-r3         # optional name for the auto network

nodes:                  # ids 1..N in declaration order
  R1:
    ram: 768
    position: {left: 480, top: 160}
    config: |           # startup configs are inline, always
      hostname R1
      interface Ethernet0/1
       ip address 10.0.12.1 255.255.255.252
      router ospf 1
       network 10.0.12.0 0.0.0.3 area 0
    links:              # interface name -> network key
      e0/1: lan-a
      e0/2: lan-b
  R2:
    config: |
      hostname R2
      interface Ethernet0/1
       ip address 10.0.13.1 255.255.255.252
    links:
      e0/2: lan-a
      e0/3: mgmt
  R3:
    links:
      e0/1: lan-b
      e0/2: mgmt
```

Save this as `ospf-triangle.yaml` and import it. The lab name comes from the
YAML, not from the file name; the file name is kept only as provenance. The
same content is published as
[`docs/examples/ospf-triangle.yaml`](examples/ospf-triangle.yaml).

A minimal lab is also valid:

```yaml
schema: 1
name: One PC
defaults:
  template: vpcs
nodes:
  PC1: {}
```

## Document structure

One YAML document describes one lab. Node and network **keys are the
identity**; numeric ids are assigned by the compiler in declaration order.
The schema is strict: unknown fields are rejected rather than ignored.

### Top-level fields

| Field | Required | Meaning |
|---|---|---|
| `schema` | yes | Must be the integer `1`. |
| `name` | yes | Lab name. Trimmed; at most 128 bytes; no `/`, `\`, or control characters. |
| `author` | no | Author shown on the lab. Used on import/apply when present (see [Author](#author)). |
| `description` | no | Lab description text. |
| `body` | no | Lab body text shown in the editor's notes area. |
| `tags` | no | List of strings. Stored tags are trimmed; at most 20 tags of 32 bytes each are kept. |
| `layout` | no | Auto-layout options: `mode`, `root`, `spacing`. |
| `defaults` | no | Defaults applied to every node unless the node overrides them. |
| `networks` | no | Mapping of network key → network options. |
| `links` | no | Point-to-point link list; each entry creates its own network. |
| `nodes` | yes | Mapping of node key → node body. At least one node is required. |

Node keys and network keys must be non-empty text of at most 64 bytes, without
leading or trailing whitespace and without control characters. A node key is
also the node's display name. Keep keys simple; they appear verbatim in the
editor.

### Node fields

| Field | Required | Meaning |
|---|---|---|
| `template` | yes* | Template id (for example `iol`, `vpcs`, `docker`). Required on the node **or** in `defaults`. The template's `kind` becomes the node type; node type is never hand-authored. |
| `image` | no | Image-store reference by name. For a `kind: docker` template this is a container reference and is stored verbatim. An unknown image-store reference (non-docker) is a warning, not an error. |
| `cpu` | no | Virtual CPUs. Clamped to at least 1. |
| `ram` | no | RAM in MiB. Clamped to at least 64. |
| `ports` | no | Number of interfaces (0 or more). This is an interface count, never an IOL adapter count. |
| `console` | no | Console kind, normally `telnet` or `vnc`. Defaults to `telnet`. |
| `serial` | no | Serial port count; clamped to 0–8. |
| `nvram` | no | NVRAM size; clamped to 0–4096. |
| `delay` | no | Start delay; clamped to 0–3600. |
| `icon` | no | Icon file name: a basename from the shared `html/images/icons/` allowlist. Falls back to the template's icon. |
| `position` | no | `{left, top}` in pixels. Each missing axis is filled by auto-layout; negative values become 0. |
| `config` | no | Inline startup config text (see [Configs](#configs)). |
| `links` | no | Mapping of interface name → declared network key. |

### `defaults` fields

`defaults` accepts `template`, `image`, `cpu`, `ram`, `ports`, `console`,
`serial`, `nvram`, `delay`, and `icon`. It does not accept `position`, `config`,
or `links`; those are per-node only.

Precedence for each value is:

1. the node field,
2. the document's `defaults`,
3. the template's own `defaults` (where the template defines it),
4. the compiler's built-in default.

`template` and `image` use only the first two levels. `nvram` and `delay` are
not read from template defaults. The built-in defaults are CPU 1, RAM 512,
serial 0, nvram 0, delay 0, console `telnet`, and no image. `ports` falls back
to the template's `defaults.ethernet`, or 0 when the template does not define
one.

### Network fields

```yaml
networks:
  lan-a: {}                 # key is the identity and the default display name
  lan-b:
    name: Branch LAN        # optional display name
    type: bridge            # default; non-bridge types only warn (see Warnings)
    visibility: 0           # preserved metadata (0/1); it does not hide the network
  wan:
    type: host              # admin-only; direct L2 to a host bridge
    uplink: br0             # required for host, forbidden for every other type
    icon: lan.png           # basename from html/images/icons/ (lan.png, lan-segment.png, cloud.png shipped)
    position: {left: 300, top: 120}
```

| Field | Required | Meaning |
|---|---|---|
| `name` | no | Display name; defaults to the network key. |
| `type` | no | Network type; defaults to `bridge`. Imported non-bridge types run as isolated bridges and produce `network_unsupported`. `host` is administrator-only and binds to an operator-owned Linux bridge; it does not produce that warning. |
| `uplink` | only for `host` | Host bridge name: 1–15 bytes, `^[A-Za-z0-9][A-Za-z0-9_.-]*$`, not `lo`, not `tl*`. Required with `type: host`, rejected on any other type and rejected by an editor at import/apply. Must be in the agent's `TERALAB_HOST_UPLINKS` allowlist to start. |
| `visibility` | no | `0` or `1` (booleans are accepted). Preserved metadata only: it does **not** hide the network in the editor. |
| `icon` | no | Icon file name: a basename from the shared `html/images/icons/` allowlist (`lan.png`, `lan-segment.png` and `cloud.png` are shipped). |
| `position` | no | `{left, top}`; missing axes are placed at the centroid of the member nodes. |

Declared networks receive ids `1..N` in declaration order. Point-to-point
`links` entries then receive the next ids, in link-list order.

### Point-to-point `links`

The top-level `links` list is sugar for "create a network, attach exactly two
interfaces". Both forms are accepted:

```yaml
links:
  - [R1.e0/0, R2.e0/0]                  # two endpoints
  - endpoints: [R2.e0/1, R3.e0/0]       # mapping form
    name: r2-r3                         # optional network name
```

Each entry must have exactly two endpoints written as `node.interface`. The
generated network is named `link-1`, `link-2`, … after the entry's position in
the list, unless `name` is given. Endpoints must reference declared nodes and
must not repeat an interface already used by another link or by the node's own
`links` map. Self-links are rejected.

A `links` entry still creates a stored two-endpoint network, but a `bridge` or
`ovs` network with exactly two attached interfaces on two different devices is
drawn in the editor as a direct device-to-device link with both port labels.
The network remains in the lab and in `network_list`; attach a third interface
to make the network node visible again.

### `layout`

| Field | Required | Meaning |
|---|---|---|
| `mode` | no | `tree` (default) or `grid`. |
| `root` | no | Tree mode: node key to start the breadth-first walk from. Must be a declared node. Defaults to the first declared node. |
| `spacing` | no | Integer 1–10000, in pixels; default 240. |

Auto-layout only fills **missing** coordinates. An authored `left` or `top`
always wins, even if only one axis is given. In `grid` mode nodes are placed
row-major, four per row, starting at 80 px. In `tree` mode the link graph is
walked breadth-first from `root`; each level becomes a column and nodes within
a level are ordered by declaration order. Nodes the walk cannot reach form a
tail row below the last level. Every network without an authored position is
placed at the centroid of its member nodes.

Layout is deterministic: the same document and link graph always produce the
same coordinates. After import the positions are ordinary lab coordinates, so
the editor owns them like any other lab.

## Templates, images, and node types

- The compiler resolves `template` through the normal template repository:
  custom templates take precedence over built-in templates of the same id.
- A node without a template on the node or in `defaults` is an error. An
  unknown template id is an error that names the node.
- The node `type` is the template's `kind` (`qemu`, `vpcs`, `iol`, `dynamips`,
  or `docker`). You cannot choose a type that differs from the template.
- Template defaults (CPU, RAM, interface count, console, serial, icon) are
  merged before the YAML defaults and node values, as described above.
- An unknown image-store reference is not an error: the lab imports with an
  `image_unmapped` warning, and you can map the image later in the Inspector
  or on **Appliances → Images**. This matches `.unl` import.
- For a `kind: docker` node, `image` is a container reference and bypasses the
  image store. Omit it to use the container reference from the template.

### Configs

`config` is inline text only. There is no `config_file`, include, or multi-file
upload in this release. Use a YAML block scalar (`|`) for multi-line configs.
The text must be UTF-8, may be empty, and may not exceed 64 KiB. Configs are
compiled into the lab's normal base64 config storage; the `.unl` format is not
changed.

The text is stored with the lab for every engine, but engines consume it
differently:

| Engine | Startup config behaviour |
|---|---|
| IOL | Applied on first boot; wipe the node to re-apply after an edit |
| QEMU | Stored only; configure the guest from its console |
| Dynamips | Stored only; configure the guest from its console |
| VPCS | Not consumed by the engine |
| Docker | Applied only when the template sets `config_path` |

IOL applies an embedded startup config on the node's first boot; after that the
configuration saved on the device wins. Edit the YAML config and **wipe** the
node before starting it again to re-apply the embedded config. See
[`LAB-FORMAT.md`](LAB-FORMAT.md#what-the-engines-apply-at-boot). QEMU, Dynamips
and VPCS do not apply a stored config. A non-IOL stored config is not lost: it
stays in the lab file, remains editable and can be downloaded from the Inspector;
it is simply not applied by the engine. The Inspector's config label reflects
this distinction — IOL reads "applied on first boot", other non-Docker engines
read "not applied by this engine". Docker follows its own path: a template that
sets `config_path` copies the stored config into the container before each
start, as described in [`INSTALL.md`](INSTALL.md#docker-nodes).

## Interface addressing

Node links use the same interface grammar as `.unl` import:

| Form | Example | Port index |
|---|---|---|
| Slash form | `e0/0`, `ethernet1/2`, `e0/4` | `slot * 4 + port` (must resolve to 0–255) |
| Prefixed index | `eth0`, `e3`, `ethernet12` | the number (0–255) |
| Plain integer | `0`, `12`, `255` | the number (0–255) |

The slash form reflects IOL's four-port adapter layout. `e0/0` is index 0,
`e0/3` is index 3, and `e1/0` is index 4 — the first interface on the second
adapter. Parsing is positional (`slot * 4 + port`), so non-canonical slotted
aliases remain accepted when their resolved physical index is within **0–255**:
`e0/4` resolves to index 4 (`e1/0`), `e1/4` to index 8 (`e2/0`), and `e0/255`
or `e63/3` to index 255. The writer normalizes stored names to the canonical
forms below and emits an `interface_normalized` warning for a non-canonical
slotted alias. The writer materializes names in the same order:

- IOL: `e0/0`, `e0/1`, `e0/2`, `e0/3`, `e1/0`, … through `e63/3` (index 255).
- VPCS: `eth0`, `eth1`, … (`eth255` at index 255).
- Other engines: `e0`, `e1`, … (`e255` at index 255).

The materialized interface list runs from 0 to `max(ports, highest linked
index + 1) - 1`. For example, `ports: 1` with a link on `e0/3` produces four
interfaces, because the linked index forces the list to grow. Interfaces that
are not linked remain present and unconnected (`network_id="0"` in the `.unl`).

Limits and rules:

- There is no per-node interface cap; the highest index is bounded by the
  **physical port range 0–255** and the `ports` count/linked indices.
- Ports are interfaces, not adapters. Do not pre-divide by four for IOL; write
  the interface count you want.
- Indexes above 255 are rejected: `e63/4`, `e64/0`, `e255/255`, `e256/0`,
  `e0/256`, `ethernet64/0`, `e256`, `ethernet256` and `256` are unparseable
  (`422` in schema 1; `invalid_interface` diagnostic in v2).
- Different spellings that resolve to the same physical index cannot both be
  linked on the same node. This includes alias/canonical pairs such as
  `e0/4` + `e1/0`, `e0` + `eth0`, or `e0/1` + `1`; schema 1 reports
  `linked more than once` and v2 reports `duplicate_attachment`.
- An unparseable interface name is an error naming the node and interface.
- `.unl` compatibility: a legacy stored non-canonical slotted alias is accepted
  as its physical index and reported with an `interface_normalized` warning;
  the writer emits the canonical name. A legacy stored slotted name whose
  computed index exceeds 255 is kept as an ordinal interface at parse time
  instead of creating an out-of-range index.
- Serial interfaces are not supported by this format.

## Networks and links: standalone network objects

Declared networks are standalone objects. A declared network is stored even
when no interface uses it, and a network with zero, one or many attached
interfaces stays in `network_list` until it is explicitly deleted. Deleting a
node detaches only that node's interfaces; the network object remains. Only
`network_id` references to networks the lab does not declare are cleared.

A point-to-point `links` entry is sugar for a two-endpoint network: it still
creates a network with exactly the two endpoints named in the entry. A node
interface can be attached to only one network; moving an interface to another
network replaces its attachment. There is no per-lab network cap.

In the editor, a `bridge` or `ovs` network with exactly two attached interfaces
on two different devices is presented as a direct device-to-device link with
both port labels, and its network node is hidden. The stored network is
unchanged and still appears in the Table. Attaching a third interface makes the
network node visible again with one spoke per interface. Zero- and
one-attachment networks, same-device pairs and imported types (`pnet*`, `nat0`,
`internal`, `cloud`) stay visible as network nodes.

`visibility` is preserved metadata and never hides a network in the editor.
Imported `pnet*`, `nat0`, `internal` and `cloud` networks are rendered and
retained, but the editor's Add network dialog offers only `bridge` and `ovs`.
A `pnet*` network with a `uplink` attribute is restored as `type: host`.

A document containing a `type: host` network is administrator-only: import and
apply return `403 Only an administrator may add or change a host network.` for
editors, even when the network is unchanged. Validation is a dry run and does
not enforce roles, so the UI should also disable Apply for editors on such a
lab; the server still rejects it. Duplicate and snapshot restore follow the
same rule. Export stays available to editors, and a host network on an ordinary
canvas save may be preserved and renamed by an editor as long as its binding
and type are unchanged. Demo guest labs reject host networks for every role.

## Caps and clamps

| Limit | Value | Behaviour |
|---|---|---|
| YAML document (input) | 10 MB | Hard error above the cap. |
| Compiled `.unl` (import/apply) | 10 MB | Hard error before writing; separate from the YAML input cap. |
| Nodes | No fixed cap | Subject to the 10 MB caps above. |
| Declared networks | No fixed cap | Subject to the 10 MB caps above. |
| Declared + generated networks | No fixed cap | Subject to the 10 MB caps above. |
| Interfaces per node | No fixed cap | Physical interface/port index range is 0–255 (slotted `slot*4+port`, prefixed index or integer); indexes above 255 are errors. Integer-generated counts (from `ports` or a linked index) must stay within the lab-total input-size-derived generation bound; hard error above it. Explicit entries are bounded by the input caps. |
| Address-overlap comparisons | 1,048,576 | Plan fails with `budget_exceeded` before writing. |
| Inline config | 64 KiB | Hard error; must be UTF-8. |
| Node/network key | 64 bytes | Hard error. |
| Lab name | 128 bytes | Hard error. |
| `cpu` | ≥ 1 | Clamped. |
| `ram` | ≥ 64 | Clamped. |
| `serial` | 0–8 | Clamped. |
| `nvram` | 0–4096 | Clamped. |
| `delay` | 0–3600 | Clamped. |
| `position.left` / `position.top` | ≥ 0 | Negative values become 0. |

The two 10 MB caps are independent. The input cap counts the YAML bytes you
upload or paste. The compiled lab is XML containing base64 configs, topology
metadata, and the embedded YAML source, so it can be larger than the input,
especially with several large inline configs. A YAML under 10 MB that compiles
to a `.unl` over 10 MB is rejected with `422` before anything is written:
import creates no lab, and apply leaves the existing lab file and revision
unchanged. Validate remains a no-write compile check; the compiled-size cap is
enforced by the import and apply paths before they write.

## Errors

A compile error stops the whole document at the first problem. `POST
/api/v2/labs/validate` reports it in `data.errors` with HTTP 200; import and
apply return HTTP 422 with the same message. Messages name the offending node,
network, link, or port wherever one is involved.

| Situation | Example message |
|---|---|
| Empty document | `The YAML document is empty.` |
| Document over 10 MB | `The YAML document is larger than 10 MB.` |
| YAML syntax error | `Invalid YAML at line 12: …` or `Invalid YAML: …` |
| Document is not a mapping | `The YAML document must be a mapping.` |
| Unknown top-level field | `Unknown top-level field "mystery".` |
| Wrong/missing schema | `The YAML document must declare schema: 1.` |
| Missing/invalid lab name | `Lab name is required.` / `Invalid lab name.` |
| Wrong field type | `Author must be text.` / `tags must be a list of strings.` |
| Bad layout | `layout.mode must be "grid" or "tree".` / `layout.spacing must be an integer between 1 and 10000.` |
| Unknown layout root | `The layout root "Z" is not a declared node.` |
| Bad `defaults` | `defaults.ram must be an integer.` / `defaults: unknown field "x".` |
| Bad network block | `networks must be a mapping of network keys.` / `Network "lan": visibility must be 0 or 1.` |
| Missing host uplink | `Network "wan" of type "host" requires an uplink.` |
| Invalid host uplink | `Network "wan" has an invalid host uplink.` |
| Stray uplink | `Network "lan" may not set an uplink unless its type is "host".` |
| Editor authoring a host network | `Only an administrator may add or change a host network.` (403) |
| Missing `nodes` | `nodes is required.` / `nodes must be a mapping of node keys.` |
| Bad node key | `Node keys must be non-empty text without control characters.` / `Duplicate node key "A".` |
| Unknown node field | `Node "R1": unknown field "bogus".` |
| Missing template | `Node "R1": template is required (set "template" on the node or in "defaults").` |
| Unknown template | `Node "R1": template "does-not-exist" was not found.` |
| Bad port count | `Node "A": ports must be 0 or more.` |
| Bad config | `Node "A": config is larger than 64 KiB.` / `Node "A": config must be UTF-8 text.` |
| Malformed node links | `Node "A": links must map interface names to network keys.` |
| Unknown network reference | `Node "A": network "missing" is not declared.` |
| Unparseable/out-of-range interface | `Node "A": interface "foo" cannot be parsed.` / `Node "A": interface "e64/0" cannot be parsed.` |
| Interface linked twice | `Node "A": interface "e0" is linked more than once.` (also alias + canonical, e.g. `e0/4` + `e1/0`) |
| Bad p2p list length | `Link 1: a point-to-point link needs exactly two endpoints.` |
| Bad p2p endpoint string | `Link 1: endpoint "R1" must be written as "node.interface".` |
| Unknown p2p node | `Link 1: node "Z" is not declared.` |
| Self-link | `Link 1: a node cannot link to itself.` |

HTTP status summary:

| Endpoint | Compile error | Other errors |
|---|---|---|
| `POST /api/v2/labs/validate` | `200` with `valid: false` | `422` for a missing/non-string `yaml` or bad `filename` |
| `POST /api/v2/labs/import` | `422` | `413` body too large; `422` empty/oversized upload or compiled `.unl` over 10 MB; `403` role/CSRF |
| `POST /api/v2/labs/{id}/apply` | `422` | `409` running or stale revision; `422` compiled `.unl` over 10 MB; `404` unknown lab; `403` no access, role, or CSRF |
| `POST /api/v2/projects/plan` with JSON `{files}` | n/a (returns `valid:false` diagnostics) | `422` when `files` is a JSON array instead of an object map |

`POST /api/v2/projects/plan` and `POST /api/v2/labs/{id}/apply` JSON bodies must
use `application/json` (`415` otherwise), be a JSON object (malformed JSON or a
non-object top-level body is `400`), keep `files` as a mapping when present
(array/non-object `files` is `422`), and stay within the body cap (`413`).

## Warnings

Warnings never block import or apply. YAML uses the same warning objects as
`.unl` import: each has `type`, `message`, and, where relevant, `node`,
`network`, or `value`.

| Type | Meaning |
|---|---|
| `image_unmapped` | An image reference is not in the image store yet. Map it on **Appliances → Images** or in the Inspector; the node will not start until it is mapped. |
| `image_missing` | A docker node has no container reference in the node or template; it will not start. Normal docker templates require a reference, so this is a defensive/shared case. |
| `network_unsupported` | The network uses a non-bridge `type`; TeraLab runs it as an isolated bridge and never changes host networking. |
| `node_unsupported` | The node type has no engine. Every template kind in current releases has an engine, so a template-derived YAML lab does not normally produce this; it is shared with `.unl` import for forward compatibility. |
| `interface_normalized` | A non-canonical slotted interface alias (for example `e0/4`) was resolved within the 0–255 range and normalized to its canonical stored name (`e1/0`). Schema-1 warnings carry `node`/`value`; v2 plans emit the same code as a warning diagnostic with `fieldPath`; legacy `.unl` aliases emit a warning too. |
| `run_state_reset` | Apply changed the node order or names so a surviving id would map to a different node; all previous node run directories were wiped to prevent cross-inheritance. |

Example warning:

```json
{
  "type": "image_unmapped",
  "node": "R1",
  "value": "missing-image.bin",
  "message": "image \"missing-image.bin\" is not mapped to a stored image."
}
```

## Validate without writing

`POST /api/v2/labs/validate` compiles and resolves templates but writes
nothing and touches no lab. It requires the `editor` role and the CSRF header.

```sh
curl -b jar -X POST -H 'Content-Type: application/json' -H "X-CSRF-Token: $CSRF" \
  -d '{"yaml":"schema: 1\nname: Dry run\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n","filename":"dry-run.yaml"}' \
  $B/api/v2/labs/validate
```

Response, always HTTP 200 for a well-formed request:

```json
{
  "status": "success",
  "data": {
    "valid": true,
    "errors": [],
    "warnings": [],
    "counts": {"nodes": 1, "networks": 0, "links": 0}
  }
}
```

- `valid` is `false` when compilation failed; `errors` then holds the first
  error message and `counts` are all zero.
- `counts.links` is the number of cabled interface ends, not the number of
  `links` entries: a point-to-point entry contributes 2.
- `counts.networks` describes the compiled document: declared networks and
  generated point-to-point networks, including unused standalone networks.

The **Create project → From YAML** dialog and the editor's **YAML** panel use
this endpoint for their Validate button.

## Import

`POST /api/v2/labs/import` (multipart field `file`; `editor` role and CSRF)
accepts `.unl` and YAML:

1. A `.yaml` or `.yml` extension selects the YAML compiler.
2. A `.unl` extension selects the XML parser.
3. Any other extension is sniffed: content whose first non-whitespace byte is
   `<` (a UTF-8 BOM is tolerated) is treated as XML; everything else is
   treated as YAML.
4. If the XML path fails on a file that does not look like XML, the import
   retries as YAML. If both fail, the `422` message contains both errors, each
   prefixed with `XML:` or `YAML:`.

An imported YAML lab is a new lab: new id, revision 1, the uploading account
as owner, and the YAML `author` when it is present. The top-level `name`
becomes the lab name. An empty or oversized upload (over 10 MB) is rejected
with `422`. A YAML document within the input cap can still compile to a `.unl`
over the separate 10 MB compiled-lab cap; that is also rejected with `422`,
before a lab is created. Invalid `apiVersion: teralab.io/v2` documents
(including archive filenames, invalid UTF-8 and schema/path validation
failures) return a structured `422` whose `details.diagnostics` carries the
plan diagnostic objects; they never become a `500` and create no lab.

The import response has the usual shape, with warnings in `meta.warnings`:

```json
{
  "status": "success",
  "data": {"id": "…", "name": "OSPF triangle", "revision": 1, "…": "…"},
  "meta": {"warnings": []}
}
```

The audit entry is `lab.import` with `{"source":"yaml"}` (or `"unl"`).

## Apply and staleness

`POST /api/v2/labs/{id}/apply` replaces an existing lab's topology and
metadata from YAML. It requires the `editor` role, the CSRF header, and access
to the lab. The body is:

```json
{
  "yaml": "schema: 1\nname: OSPF triangle\n…",
  "filename": "ospf-triangle.yaml",
  "revision": 7
}
```

Only `yaml` is required. `filename` is optional; when omitted, the existing
provenance file name is kept (or `lab.yaml` when the lab has no marker).
`revision` is optional: omitting it or sending explicit `null` skips only the
revision conflict check (authorization, stopped-lab, policy and lock checks
still apply), while any other supplied non-integer value answers `422`; a
supplied integer must equal the lab's current revision.

Apply compiles the document and replaces the lab **wholesale**:

- preserved: lab id, file path/folder, owner, and `created_at`;
- replaced: name, description, body, tags, `node_list`, and `network_list`;
- bumped: `revision` by exactly one, with `updated_at` refreshed;
- restamped: the YAML provenance marker (full source, sha256, file name, new
  revision);
- run directories: governed by the old and new `id → name` maps; surviving
  nodes keep their run directories only when their identity is unchanged, and
  some applies wipe all old run directories (see
  [Node identity and run directories](#node-identity-and-run-directories)).

Before writing, apply enforces the separate 10 MB compiled-`.unl` cap. A lab
whose serialized form would exceed it returns `422` and is not modified.

Guards and errors:

| Condition | Response |
|---|---|
| Any node is not `stopped` | `409` — `Stop and wipe the lab before applying YAML.` |
| `revision` is supplied as a non-integer (other than `null`) | `422` — `revision must be an integer.` |
| `revision` is supplied and does not match | `409` — `The lab was modified by another session.`, with `details.revision` set to the current revision |
| Compile error or invalid v2 project source | `422` with the compiler message; v2 validation carries structured `details.diagnostics` |
| Compiled lab would exceed 10 MB | `422`; nothing is written, and the lab file and revision are unchanged |
| Unknown lab | `404` |
| No access, wrong role, or missing CSRF | `403` |

A successful apply returns HTTP 200:

```json
{
  "status": "success",
  "data": {"id": "…", "revision": 8, "…": "…"},
  "meta": {"warnings": []}
}
```

Apply works on any lab you may edit, even one that was created on the canvas.
The editor's **YAML** source panel, however, is shown only for labs that carry
the provenance marker described below.

### Node identity and run directories

YAML node ids are positional: `1..N` in declaration order. Run directories are
keyed by node id, so reusing one after a reorder would hand a node another
node's NVRAM, disks, or saved config. Apply therefore compares the old and new
node `id → name` maps before writing:

- **Safe mapping** — every old id that survives the apply still has the same
  name. Surviving nodes keep their run directories; old ids absent from the new
  topology are stopped and wiped.
- **Changed mapping** — a surviving old id now refers to a different name,
  because nodes were reordered or renamed. Apply stops and wipes **all** old
  node run directories before writing, so no node can inherit another node's
  state. New nodes start with clean run directories.

Adding nodes after the existing ones, or removing only trailing nodes, keeps
surviving ids unchanged and is safe. Inserting or removing a node before the
end renumbers later nodes, and renaming any node changes its mapping; both
situations trigger the wipe-all path.

**Recommendation:** if your change reorders or renames nodes, stop and wipe the
lab yourself before applying. Apply still protects you by wiping all old run
directories, but an explicit wipe makes the reset unambiguous.

### Staleness

The provenance marker records the lab revision at which the YAML was applied.
After a canvas edit and save, the marker revision is lower than the lab
revision:

- the editor's **YAML** panel shows a staleness warning: the canvas and the
  stored source disagree;
- applying always **replaces** the canvas; the YAML source wins;
- if you edited the panel text, apply replaces the canvas with your edited
  YAML;
- if the stored source is unchanged, Apply remains enabled while the lab is
  stale. Applying it re-applies the stored YAML and discards the canvas edits —
  an explicit reset to the last applied source. When the lab is not stale,
  unchanged text disables Apply;
- pass the current `revision` with apply to get a `409` instead of silently
  overwriting a lab that another session changed in the meantime.

### Stopped-lab requirement

Apply never stops a running lab for you. Stop every node first (the API
message says "Stop and wipe"). If you changed a node's embedded startup config,
wipe that node as well, because IOL and other engines may otherwise keep the
configuration saved on the device. Nodes removed by the apply are wiped
automatically, and a reorder or rename wipes all old node run directories (see
[Node identity and run directories](#node-identity-and-run-directories)). Wipe
the lab yourself when reordering or renaming nodes.

### Editor YAML panel

For a lab with a schema-1 provenance marker, the editor toolbar shows a
**YAML** button that opens the wide, editor-dominant **Simple Teralab YAML
source** panel. The panel displays the stored file name, a short sha256, and
the revision at which the source was applied, and lets you edit the source in
place.

- **Validate** calls the validate endpoint and shows errors, warnings, and
  counts without writing.
- **Apply** is disabled while any node is running, while validation reports
  errors, and while the source is unchanged **and the lab is not stale**. A
  stale lab with unchanged text is still applyable: it restores the stored YAML
  over the canvas edits. The tooltip explains the current reason.
- A stale source (marker revision lower than the lab revision) shows a warning
  that applying replaces the canvas changes with the stored source (or with
  your edited text, if you changed it).
- A `409` from apply (running lab or stale revision) is shown inline in the
  panel; a successful apply reloads the editor from the server through the
  normal external-change path.

## Author

The YAML `author` field is used whenever it is present:

- on import it becomes the lab author (otherwise the uploading account is
  used);
- on apply it replaces the lab author (otherwise the existing author is kept).

For reproducible fixtures, set `author: TeraLab contributors` or your own name.
Do not put credentials, tokens, or personal contact details in a lab file.

## Provenance marker

Import and apply store the full YAML source and its metadata inside the lab's
TeraLab-only `<extensions>` block in the `.unl` (the lab's `extensions.source`
object):

```json
{
  "source": {
    "kind": "yaml",
    "name": "ospf-triangle.yaml",
    "sha256": "…",
    "revision": 1,
    "text": "schema: 1\n…"
  }
}
```

`GET /api/v2/labs/{id}` exposes it as `data.extensions.source`. `name` is the
basename of the uploaded/applied file, `sha256` is the hash of the exact text,
`revision` is the lab revision at apply/import time, and `text` is the exact
YAML. The editor's **YAML** button appears only when this marker is present.

The marker keeps the YAML source in the lab file, so any inline configs appear
twice: once inside `text` and once base64-encoded in `<objects><configs>`. The
10 MB input cap and the separate 10 MB compiled-`.unl` cap bound the size;
because the source is embedded in the marker, a YAML near the input cap will
usually exceed the compiled cap. Keep sources and inline configs small.

### EVE-NG re-save caveat

EVE-NG ignores `<extensions>` and drops it when it re-saves a lab. After an
EVE-NG round-trip:

- the lab remains a normal TeraLab v2 lab and its topology/configs are intact;
- the provenance marker is gone, so the editor's YAML source panel no longer
  appears;
- for a composed v2 lab, `extensions.compose` (stable node-ID mapping,
  instance tree and allocation ledger) is gone; the private stored project
  working copy is unaffected, and re-applying it recreates composition
  metadata, but allocations are only reproducible if the project includes the
  committed `teralab.lock.yaml`;
- applying or importing YAML again recreates the marker (or composition
  metadata for v2).

TeraLab's own export and re-import preserve `<extensions>`, so the marker and
composition metadata survive a TeraLab round-trip. Keep `teralab.lock.yaml`
in the project for any allocation history that must survive EVE-NG exports.

## Determinism

The compiler is a pure function of the YAML text and file name:

- ids are assigned in declaration order (declared networks, then p2p networks,
  then nodes);
- interface indexes, names, and materialized port counts follow the fixed
  grammar above;
- grid/tree layout uses fixed origins, spacing, and traversal order;
- there is no randomness and no wall-clock input;
- the provenance sha256 is the hash of the exact source text.

The same YAML always produces the same compiled topology, coordinates, and
provenance hash. Lab identity, owner, timestamps, and file path are storage
metadata assigned per lab, so two imports are two labs with identical topology
but different identity metadata.

## Non-goals

This release deliberately does not include:

- reverse export (`.unl` → YAML); a lab's YAML source is available only if it
  was imported or applied with a marker;
- schema 1 `config_file` and config includes (schema 1 configs stay inline;
  v2 projects use staged multi-file uploads and config fragments);
- serial-interface links;
- text or picture objects;
- cloud, NAT, OVS or other imported non-bridge types as real host attachments
  (they only warn and run as isolated bridges); `type: host` is the separate,
  administrator-only uplink binding described above;
- server-side git integration or automatic re-apply from a repository;
- any change to the editor's save path or to the `.unl` storage format;
- an `organic` layout mode (only `grid` and `tree` are implemented).

## See also

- [`LAB-FORMAT.md`](LAB-FORMAT.md) — the stored `.unl` format, engines, and
  EVE-NG compatibility.
- [`API.md`](API.md) — API quick reference, including validate and apply.
- [`openapi.yaml`](openapi.yaml) — request/response schemas.
- [`examples/composed-v2/`](examples/composed-v2/) — complete multi-file v2
  example with precedence, external config, allocation request and lock file.
- [`examples/ospf-triangle.yaml`](examples/ospf-triangle.yaml),
  [`examples/mixed-iol-vpcs.yaml`](examples/mixed-iol-vpcs.yaml) and
  [`examples/frr-bgp.yaml`](examples/frr-bgp.yaml) — complete, importable
  schema 1 examples; the FRR lab shows an eBGP pair with explicit RFC 8212 policy
  guidance.
