<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab UI

Vue 3 single-page application for TeraLab v1.6.0-rc1.

## Design

Synthwave tokens: deep indigo background, neon cyan primary, magenta accent,
monospace uppercase chrome, and a subtle perspective grid. Layout follows a
compact simulator model: a left section rail for workspace pages and a
full-bleed editor with a floating inspector, toolbar, and a persistent bottom
console dock. No external UI kit or web fonts are used.

## Features

- Right-click canvas, node, and link menus: add nodes/links/text/pictures,
  paste, fit, validate, open consoles, start/stop/wipe, delete/rename links,
  duplicate, and delete. Running nodes offer a **Capture** submenu with one
  child per canonical interface; disconnected interfaces are disabled, and the
  submenu opens left near the viewport edge with keyboard/focus support.
- “+ Add node” opens a template menu grouped into templates that have an image
  mapped and templates that still need one. Repeated top-bar adds allocate the
  next free grid position (five columns, then new rows; 210/130 spacing), so a
  new node never lands on top of an existing device, network, text or picture.
  Canvas context-menu adds keep the clicked position as their explicit base.
- “Add link” selects the node and interface (`e0/0`, `e0/1`, `eth1`, …) on
  each end. Hover a device icon to reveal a link badge; drag it onto another
  device to open the device-to-device link dialog with both ends selected, or
  drop it on a network to open Attach to network with the network and device
  selected.
- Icon-first topology nodes with names underneath; link ends show interface
  tags and stop at the node body.
- A lab is editable only after its complete load succeeds. A missing lab returns
  to Labs; a transient failure offers Retry and Back to Labs. While a lab is not
  ready, authoring controls, dialogs, context menus and editing shortcuts are
  hidden and their handlers are inert. An unknown URL shows a 404 page with a
  link to Labs.
- The Add node dialog closes with Escape from its focused search field, its
  close button, or a backdrop click.
- The administrator timezone list always includes UTC and any stored value the
  browser does not enumerate, so a saved `Etc/UTC` survives a settings reload.
- First-run setup link appears only when public health reports
  `setup.required: true`. A stale or failed health probe hides it.
- First-run setup, login, session/CSRF handling. A stale CSRF token (for
  example after another tab reloads) is refreshed from `GET /auth/me` and the
  rejected mutation is replayed once; only the exact `403 Invalid CSRF token.`
  response triggers the refresh, so permission errors and failed logins stay
  local.
- Session expiry (`401`) redirects to login with the current route in `next`.
  A dirty editor warns before the redirect discards its in-memory draft, and
  Cancel keeps the draft in the tab. A native tab-close warning also protects a
  dirty draft (including a cancelled conflict); it is removed once the editor is
  clean or unmounted.
- Lab list with the current owner's username (searched as well as displayed;
  unknown owners show `—`), running status, format badge, conditional stop,
  create, drag-and-drop/import (legacy, UNetLab, EVE-NG and TeraLab v2), export,
  duplicate, move, delete, and a 30-day trash with restore. Deleting a stopped
  lab wipes its runtime first; Trash restores topology/configuration, not
  runtime. Owner actions still use the raw owner id, never the display name.
- Portable lab files: EVE-NG-compatible saves with named image references,
  decoded base64 configs and an import report (see `docs/LAB-FORMAT.md`).
- Host networks: administrators can add a **Host network** bound to one
  allowlisted host uplink from the Add network dialog, rebind/retype/delete it
  in the Network Inspector, and bind an imported pnet/cloud network to an
  uplink. Each host network adds exactly one segment and shows a cloud icon.
  It is a direct L2 connection with no TeraLab NAT or DHCP: guests need their
  own IP addressing, and lab STP/LLDP/LACP frames can reach the host LAN.
  Other roles never see the option or request the admin-only host status; they
  can rename, attach interfaces to, move and save an unchanged admin-created
  host network. Adding, rebinding or deleting one is rejected by the server.
  YAML Apply, Duplicate and snapshot Restore are shown as administrator-only
  for a lab containing a host network; the API enforces the same rule.
- Template library: YAML import/export, duplicate, custom editing.
- Vue Flow topology editor: inspector (name, template, image, CPU, RAM, NIC
  driver, port/serial counts, console), drag-to-link, links, undo/redo,
  copy/paste, duplicate, align, snap-to-grid, grid toggle, fit, minimap, table
  fallback. The floating inspector is always present for the current selection.
- RAM is validated when the field changes/blurs rather than on every keystroke:
  64–131072 MiB for engine nodes, 64–8192 MiB for Dynamips. The editor requires
  an explicit valid value: an empty field, zero or an out-of-range value is
  rejected inline and cannot be saved or started. API clients that omit `ram`
  still get the 512 MiB default; an explicit zero sent through the API is
  rejected rather than silently saved as 512. Invalid drafts stay visible, keep
  the editor dirty and show an inline/server error; text and picture objects are
  outside engine RAM enforcement.
- Inspector and context-menu node deletion asks for confirmation first: the
  message names the node, states that its interfaces are detached, declared
  networks remain, and runtime state is stopped/wiped when the save lands.
  Cancelling is a no-op; keyboard/multi-delete keeps its undo-based workflow.
  Lab wipe, single-node wipe and bulk **Wipe selected** share the same
  before-the-fact confirmation: running nodes stop, runtime/disks are cleared,
  and saved topology/configuration remain. Cancel issues no save and no runtime
  request.
- Table view has a State column using the API's node states (`running`,
  `stopped`, or `unknown` when state is unavailable). It never infers `running`
  from an icon or readiness. Each device row has one State cell under one State
  header, with Ports kept under Ports.
- Autosave with revision conflict detection, reload/overwrite, and a persistent
  **Resolve conflict** control after Cancel. Cancelling pauses automatic PUTs
  but keeps the remote revision and the dirty draft; Resolve reopens the dialog
  and Ctrl+S still retries. Reload and a successful Overwrite clear the banner
  and recompute dirty state from the canonical baseline.
- Global administrators keep free-text Docker image overrides and pulled-image
  suggestions. Other roles see the selected template's configured image as a
  read-only value and never request the administrator-only suggestion list.
  Absolute image paths and backing files are only rendered for administrators;
  reference, hash, format, size, template and catalogue access stay available.
  Administrator-only System panels (Host, Logs, Backup, Demo, Users) are absent
  from the DOM for other roles. Token creation validates that at least one scope
  is selected before calling the API.
- Validation surface for duplicate names, missing images, and port limits.
- xterm.js telnet and noVNC VNC console tabs that survive route changes.
  **Reconnect** asks the API for a fresh short-lived capability instead of
  replaying an expired token; the capability travels only in the WebSocket
  subprotocol, never in a URL or log. Activating an existing tab does not
  allocate another token, and an unexpected network close retries the
  still-valid capability with backoff.
- Live packet capture on a running, connected interface: optional BPF filter,
  snaplen and packet/byte/time limits. **View in browser** streams pcapng and
  normalized TShark packet rows/details/hex into the shared bottom dock with
  counters, stop/clear and a bounded pcapng export. A clean stop keeps the
  session for export; an interrupted capture is labelled partial and is never
  automatically retried. Capabilities travel only in the WebSocket
  subprotocol and are discarded on logout.
- **Open in desktop Wireshark** is a separate action: it performs a fresh
  PKCE handshake with the optional loopback TeraLab Capture Helper, authorizes
  through the normal capture-creation request and hands only a single-use
  launch code to the helper. No cookie, CSRF, bearer token or raw stream
  capability is sent to the helper, no custom URI is used, and the browser
  view/API stay available as fallbacks when the helper or Wireshark is absent.
- Toast notifications and job progress.
- Node startup configuration editing/download (IOL injection).
- Keyboard shortcuts: Ctrl/Cmd+S save, Ctrl/Cmd+Z/Y undo/redo, Ctrl/Cmd+C/V
  copy/paste, Delete, arrow-key nudge.

## Development

```sh
npm ci
npm run dev        # http://127.0.0.1:5173/ui/
npm test           # Vitest unit tests
npm run build      # dist/
npm run e2e        # mock API/WebSocket + Chromium E2E, including live capture
npm run e2e:real   # real API/agent via Vite + SSH tunnels
npm run e2e:apache # installed Apache /ui/ + /api + /ws (real stack)
```

The dev server proxies `/api` to `TERALAB_UI_API` (default
`http://127.0.0.1:8094`) and `/ws` to `TERALAB_UI_WS` (default
`ws://127.0.0.1:8091`). `/ws/capture` is proxied to `/capture` before the
generic `/ws` rule. The optional desktop helper is contacted only at the fixed
`http://127.0.0.1:17654` origin when the desktop action is used or the dialog
checks availability.

## Production

`packaging/teralab/install.sh` builds the app and installs `dist/` at
`html/ui`; Apache serves it at `/ui/` with SPA fallback. The app expects the
API on the same origin and the console gateway at `/ws/*`.

## Apache E2E

`e2e/apache.mjs` drives the installed `/ui/` through Apache and checks login
over HTTP (non-Secure cookie), `/api/v2/version`, template import/export,
image upload/rename/map, drag-drop import, VNC, telnet WebSocket, and a
100-node interaction FPS budget.

Environment: `TERALAB_APACHE_URL` (default `http://127.0.0.1:18080`),
`TERALAB_TEST_IMAGE` (small qcow2), `TERALAB_ADMIN_PASSWORD`.

## Licence

AGPL-3.0-or-later. Third-party notices: `docs/SBOM.md`.
