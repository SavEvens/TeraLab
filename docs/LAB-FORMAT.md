<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# Lab file format (`.unl`)

TeraLab stores every lab in a portable XML format that is a superset of the
modern EVE-NG `.unl` format. The reader stays tolerant: it opens TeraLab v1.x
and v2 files as well as legacy UNetLab and modern EVE-NG labs. Import, snapshot
validation and new writes still reject ambiguous engine node identities (see the
rules below); an already-stored ambiguous file stays readable and exportable but
is refused at runtime until repaired.

To author a lab as YAML instead of XML, see [`LAB-YAML.md`](LAB-YAML.md).
YAML is compiled into this format on import and apply; `.unl` remains the only
stored format, and the save path is unchanged.

## Dialects

| Dialect | Marker | Notes |
|---|---|---|
| TeraLab v2 | `format="2"` on `<lab>` | Current save format |
| Legacy TeraLab/UNetLab | absolute image paths, per-node `<config>`, `revision` | Read-only input; saving rewrites as v2 |
| EVE-NG | `scripttimeout`/`countdown`/`linkwidth` and/or `<objects>` | Read-only input; saving rewrites as v2 |

Import accepts all three. Save always writes v2.

## Structure

```xml
<lab name="Lab" id="<uuid>" version="1" format="2" revision="7" author="admin"
     scripttimeout="300" countdown="0" linkwidth="2" lock="0" grid="1" sat="-1">
  <description>…</description>
  <body>…</body>
  <topology>
    <nodes>
      <node id="1" name="R1" type="iol" template="iol"
            image="x86_64_crb_linux-adventerprisek9-ms.bin"
            console="telnet" cpu="1" ram="512" ethernet="1" nvram="1024"
            serial="0" delay="0" sat="-1" icon="Router.png" config="1"
            left="120" top="100">
        <interface id="0"  name="e0/0" type="ethernet" network_id="1"/>
        <interface id="16" name="e0/1" type="ethernet" network_id="0"/>
      </node>
    </nodes>
    <networks>
      <network id="1" type="bridge" name="Net-1" left="300" top="120"
               visibility="0" icon="lan.png"/>
      <network id="2" type="host" name="Uplink" uplink="br0"
               left="300" top="200" visibility="0" icon="cloud.png"/>
    </networks>
  </topology>
  <objects>
    <configs>
      <config id="1">BASE64(startup-config)</config>
    </configs>
    <textobjects>
      <textobject id="3" name="Note" type="text"><data>BASE64(html)</data></textobject>
    </textobjects>
  </objects>
  <extensions format="2">{"version":2}</extensions>
</lab>
```

### Rules

- **Networks are numbered from 1.** `network_id="0"` means “not connected”
  only when the lab declares no network with id `0`. (A legacy file that defines
  a real network with id `0` keeps that meaning.) The editor likewise treats
  `"0"` as a free interface only while network 0 is absent; with a declared
  network 0 it is an attachment like any other.
- **Zero coordinates are valid.** Numeric `left`/`top` values of `0` are
  preserved by authoring, save and the editor; only absent coordinates receive
  layout defaults.
- **Engine node identity.** Every engine node must have a non-empty id that is
  unique within the lab and maps to a distinct derived agent id after
  unsafe-character replacement and 64-character truncation. Invalid, duplicate
  or colliding engine ids on import, save/create or snapshot restore answer
  `422` before any file is written. Display-only text and picture elements stay
  in their own namespace and are exempt. Stored labs with pre-existing
  ambiguous ids remain readable and exportable, but runtime and mutation actions
  refuse them without remapping or wiping state (see
  [`API.md`](API.md#nodes-and-consoles)).
- **Root attributes round-trip.** Known root attributes (`scripttimeout`,
  `countdown`, `linkwidth`, `lock`, `grid`, `sat`) and unknown root attributes
  such as legacy/custom flags are preserved on a TeraLab parse/write round-trip
  (including export). An external EVE-NG re-save may drop attributes it does
  not understand.
- **Display-only IDs.** Valid unique text-object and picture display IDs are
  preserved through a TeraLab round-trip. Colliding or invalid display IDs
  (including collisions with engine node IDs or between display elements) are
  deterministically reallocated to unused valid IDs, without changing engine
  node-ID semantics or B3 identity rules.
- **Network objects are standalone.** A declared `<network>` may have zero, one
  or many attached interfaces and stays in the file until it is explicitly
  deleted. Deleting a node detaches that node's interfaces but does not delete
  the network.
- **Two-endpoint bridge rendering is an editor rule.** The `.unl` format is
  unchanged: a `bridge`/`ovs` network with exactly two attached interfaces on
  different devices is still stored as a `<network>` with both `network_id`
  references. The editor draws one direct link and hides the network node;
  attaching a third interface shows the node again. The legacy HTML UI keeps
  its existing network rendering.
- **Host networks** use `type="host"` with a top-level `uplink="br0"` attribute.
  `uplink` is required for `host` and forbidden for every other type: 1–15
  bytes, `^[A-Za-z0-9][A-Za-z0-9_.-]*$`, never `lo` or `tl*`, with no
  whitespace/control characters. The binding names an operator-owned Linux
  bridge on the agent host; the agent validates it against
  `TERALAB_HOST_UPLINKS` on every ensure. Only authenticated global
  administrators may add, re-bind, re-type or delete it. Editors may keep an
  unchanged binding and rename, move, change the icon or attach/detach
  interfaces; import/apply/duplicate/snapshot restore with a host network are
  admin-only. Demo guest labs reject host networks entirely. The legacy HTML UI
  can display and run such a lab but offers no host-network authoring option.
- **Network icons** use the same allowlist as node and template icons: `""` or
  exactly one existing basename from `html/images/icons/` (`lan.png`,
  `lan-segment.png` and `cloud.png` are shipped). The editor renders
  `/images/icons/<name>`; the legacy HTML UI keeps its `/images/lan.png` and
  `/images/cloud.png` paths.
- **`ethernet`**: for IOL it is the number of four-port adapters
  (`ceil(ports / 4)`); for other engines it is the number of interfaces.
- **Interface ids and names**: IOL `id` uses Cisco's encoding
  `slot | port << 4` (`e0/0` = 0, `e0/1` = 16, `e1/0` = 1); other engines use
  the port index. YAML/v2 physical interface indexes are bounded to **0–255**
  (`slot * 4 + port`), so accepted slotted aliases such as `e0/4` resolve to
  index 4 and are written canonically as `e1/0`; out-of-range indexes above 255
  are rejected. A legacy stored `.unl` slotted alias within 0–255 is accepted,
  reported as `interface_normalized`, and written canonically; a legacy stored
  slotted name whose index exceeds 255 falls back to its ordinal interface slot
  rather than creating an out-of-range index. YAML/v2 duplicate physical ports
  (alias plus canonical spelling) are refused.
- **Startup configs** live in `<objects><configs>` as base64, keyed by node id.
  `config="1"` marks a node that has one. On a `kind: docker` node the decoded
  config is copied into the container at the template's `config_path` before
  every start; the `.unl` format is unchanged.
- **Images are references, never paths.** `image`, `iso`, `kernel` and
  `initrd` hold a single name that matches an image's *reference* in TeraLab
  (editable on Appliances → Images). Absolute paths are never written. On a
  `kind: docker` node, `image` is the container reference (for example
  `quay.io/frrouting/frr:10.7.1`) and is stored verbatim; it is not an
  image-store reference.
- **Text and picture nodes** are not written as `<node>` entries: text becomes
  an EVE-NG `<textobject>`; pictures live in `<extensions>`. Their valid unique
  display IDs are preserved; invalid or colliding display IDs are
  deterministically reallocated to unused valid IDs without changing engine
  node IDs.
- **`<extensions>`** is TeraLab-only, versioned JSON. EVE-NG ignores it. It is
  where future TeraLab features will live. Labs imported or applied from YAML
  also carry a provenance marker here:
  `{"source":{"kind":"yaml","name":"…","sha256":"…","revision":N,"text":"…"}}`.
  The marker stores the full YAML source and drives the editor's YAML source
  panel; see [`LAB-YAML.md`](LAB-YAML.md#provenance-marker). Composed v2 labs
  instead carry `extensions.compose` with composition metadata (v2 kind,
  definition IDs, root/topology source provenance, used-file manifest,
  instance tree, counts, source hashes), applied project revision/hash, the
  logical-device-path → stored-node-ID mapping and the CIDR allocation ledger
  (`allocations`); raw source lives in the private per-lab working-copy store
  outside `labsDir` and is read or edited only through the authorized stored
  project APIs/workspace. EVE-NG re-saves drop `<extensions>`, so markers,
  composition metadata and allocation history disappear after an EVE-NG
  round-trip while the topology and configs survive. Keep the optional
  `teralab.lock.yaml` in the project source working copy to restore exact
  reproducible allocations on the next composed apply without the extension
  ledger. The working-copy store is not encrypted and is included in backups;
  project text can contain configs but must not be used for secrets.

## What the engines apply at boot

- **IOL applies the embedded startup config on a node's first boot.** After
  that, the configuration saved on the device (NVRAM) wins: after editing a
  saved lab's config, **wipe** the node before starting it.
- **IOL L2 VLANs** live in the VLAN database (`vlan.dat`), not in a startup
  config; in the default VTP server mode IOS ignores `vlan` lines. TeraLab
  inserts `vtp mode transparent` ahead of the VLAN definitions for the L2 image
  so they are part of the startup config and are applied. The L2 image is
  recognised by its file name (`linux_l2`, `_l2-`, `linux-l2`); a renamed L2
  image does not get the insertion, so add `vtp mode transparent` yourself.
- IOL may show the initial-configuration dialog and ignore the startup config
  when the file has no loopback interface. Answer `no` / press RETURN; the
  console is usable afterwards.
- **IPv6-only IOL interfaces**: IOS does not restore `no shutdown` for an
  interface that has an IPv6 address and no IPv4 address. The agent replays
  `no shutdown` on those interfaces after boot. It never overrides an explicit
  `shutdown`, and it skips the replay (with a log line) when the config sets an
  `enable` password.
- **`running` is not `ready`**: `running` means the engine process is up;
  `ready` becomes true when the guest answers on its console (IOL/VPCS: a
  prompt; QEMU: the first console output).
- **QEMU guests** apply their own configuration; the embedded `<config>` is not
  delivered to them. Configure c8000v and PAN-OS over the console.

## EVE-NG compatibility

A TeraLab export can be placed in an EVE-NG lab folder and opened: EVE-NG
reads the topology, interface numbering, network types and base64 configs.
When EVE-NG re-saves the lab, it drops `<extensions>` and unknown attributes;
the topology and configs survive.

What is preserved but not emulated:

- Cloud/NAT/OVS network types (`pnetX`, `nat0`, `internal`, `ovs`) are kept in
  the file and shown in the editor, but TeraLab runs them as isolated bridges.
  It never changes host networking. A `pnetX` **with** a TeraLab `uplink`
  attribute is restored as `type="host"` on admin import; without it the
  network stays isolated.
- Exporting a lab with host networks maps them to `pnet0`, `pnet1`, … (`pnet9`
  maximum), retains `uplink` and prepends a warning comment. EVE-NG ignores the
  attribute; an EVE-NG re-save drops it, so re-import then yields an isolated
  `pnetN`. More than ten host networks fails export with 422 rather than
  silently merging segments. Lab STP/LLDP/LACP frames pass through an uplink;
  use a dedicated bridge or VLAN.
- Docker nodes import with their stored `image` (a container reference, not an
  image-store file) and start when Docker is available on the agent host.
  EVE-NG's built-in Ethernet switch and cloud nodes import as visible nodes
  but have no engine and are never started.
- EVE-NG config sets beyond the default set are preserved as opaque XML.

Limits:

- There is no per-node interface cap; imported nodes keep every declared
  interface. Legacy slotted interface names outside the 0–255 physical range
  keep an ordinal slot and are written canonically.
- Text objects import as plain text with a best-effort position; original
  HTML styling is not preserved. Valid unique display IDs survive; invalid or
  colliding display IDs are deterministically reallocated.

## Import warnings

`POST /api/v2/labs/import` returns `meta.warnings`:

| Type | Meaning |
|---|---|
| `image_unmapped` | The node references an image that is not in the store; map it on Appliances → Images or in the Inspector |
| `image_missing` | Docker node with no container reference in the node or template; it will not start |
| `network_unsupported` | Cloud/NAT/OVS network; it will run as an isolated bridge |
| `node_unsupported` | Ethernet-switch or cloud node (a type the agent cannot run); it will not start |
| `interface_gap` | Unconnected EVE-NG ports were reconstructed from the port layout |
| `interface_normalized` | A legacy stored non-canonical slotted interface alias (for example `e0/4`) was resolved to its physical index and written canonically (`e1/0`); `value` holds the original spelling |
| `extensions_invalid` | A malformed TeraLab extension block was ignored |

## Migration

Opening a legacy lab is read-only. The first save (including the editor's
autosave) rewrites it as v2. Back up `/var/lib/teralab` before upgrading if
you may need to return to an older TeraLab release; older releases cannot
read v2 image references.

## EVE-NG round-trip checklist

1. Export the lab from TeraLab (`Export` on the Labs page).
2. Place the `.unl` under `/opt/unetlab/labs/<folder>/` on the EVE-NG host.
3. Open it in EVE-NG and confirm nodes, networks, interfaces and configs.
4. Re-export from EVE-NG, import it back into TeraLab and compare the topology.
