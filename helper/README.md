<!-- SPDX-License-Identifier: AGPL-3.0-or-later -->
<!-- Copyright (C) 2026 TeraLab contributors -->

# TeraLab Capture Helper

The Capture Helper is an **optional, separate, unprivileged per-user desktop
application**. It lets the TeraLab web UI's **Open in desktop Wireshark**
action hand a live, authenticated pcapng stream to a Wireshark installation on
the user's own computer. It is not a browser extension, a custom URI handler,
a Windows service, a root daemon, or a privileged helper. Wireshark is
installed by the user and is never bundled; no logo or endorsement is implied.

## Requirements

- Go 1.27 or later to build; the helper module uses only the Go standard
  library (see `DEPENDENCIES.md`).
- A compatible desktop Wireshark (major version 3 or later) installed by the
  user. Windows, macOS and Linux installation locations plus `PATH` are
  searched. An explicit user-selected executable can be configured locally;
  the browser and server can never choose it or inject arguments.
- An enrolled TeraLab browser origin. The helper has no default enrolment.

## Configuration

Create a per-user JSON settings file, for example
`~/.config/teralab-capture-helper/settings.json`:

```json
{
  "origins": ["https://lab.example.com"],
  "wireshark_path": ""
}
```

`origins` is a required list of **exact** serialised origins
(`scheme://host[:port]`). Wildcards, subdomains, paths and user information are
rejected. `wireshark_path` is optional; leave it empty for automatic discovery.
The optional bind, timeout and rate-limit fields are documented in
`internal/config/config.go`; the listener is always the fixed numeric
`127.0.0.1:17654` and cannot be changed to a LAN address or another port.

Run in the foreground:

```sh
go run ./cmd/teralab-capture-helper --config /path/to/settings.json
# or a built binary
teralab-capture-helper --config /path/to/settings.json
```

`TERALAB_CAPTURE_HELPER_CONFIG` can supply the config path instead of the flag.
The helper logs only fixed status codes to stderr, never codes, verifiers,
capabilities, cookies, capture filters or Wireshark paths.

## Local API contract

`POST http://127.0.0.1:17654/v1/handshake` with `{"v":1}` returns
`{"v":1,"launch_id":...,"code_challenge":...,"code_challenge_method":"S256","wireshark_installed":true}`.
The verifier stays in helper memory.

`POST http://127.0.0.1:17654/v1/launch` with
`{"v":1,"launch_id":...,"launch_code":...,"code_challenge":...,"server_base":...}`
exchanges the code over TLS and starts the relay. `code_challenge` is the exact
S256 value from the handshake reply and is mandatory: a missing, malformed or
mismatched challenge is rejected as `invalid_launch`. The launch reply is
`{"v":1,"status":"launched"}`.

Both endpoints require the exact enrolled `Origin`, JSON content type, no
cookies/authorization, a small body, and support narrow CORS and private
network preflight for that one origin only. Errors use
`{"v":1,"error":{"code":...,"message":...}}` with codes
`origin_not_enrolled|wireshark_missing|unsupported_version|busy|invalid_launch|exchange_failed|relay_failed`.

The exchange posts only `{launch_id, launch_code, code_verifier}` to
`{server_base}/api/v2/capture/desktop/exchange`. It validates the server with
the system TLS trust store (TLS 1.2+, no skip-verify option), accepts plain
HTTP only for a loopback development server, and discards the PHP-only `audit`
object. HTTP redirects are refused: an enrolled server's 3xx is treated as a
failure, so neither the exchange proof nor the capability header can be
replayed to another host. The one-shot stream capability never reaches the
browser and is never written to disk or logged.

The helper binds an ephemeral `127.0.0.1` port, starts exactly one Wireshark
process as `wireshark -k -i TCP@127.0.0.1:<port>` (no shell, no elevation),
accepts one loopback connection with a short deadline, closes the listener,
then copies only the pcapng response body bytes into that socket with a fixed
buffer. Closing Wireshark cancels the HTTP request; a remote stop or limit
closes the local socket. Nothing is buffered to a file.

The exchange request uses a bounded 15-second timeout. The capture stream uses
bounded connection/TLS and response-header waits with no whole-body timeout, so
a legitimate long capture is not truncated; intentional local cancellation
(Wireshark closing) succeeds, while a post-header body or framing failure is
reported as `relay_failed`. Local API failure rate-limit history is bounded to
the configured failure count per key within its window and to 1024 tracked
client keys, pruning expired entries.

## Installation and updates

See `packaging/helper/README.md` for Windows, macOS and Linux per-user
installers, optional startup registration, signing/notarisation inputs,
uninstall and manual update instructions. Generated binaries and installers
stay in the ignored `helper/build/` directory and are never committed. No
signing key is stored in the repository. There is no update beacon or
telemetry.

## Tests

```sh
cd helper
gofmt -l .
go vet ./...
go test ./...
go test -race ./...
sh ../packaging/helper/build.sh
```

The deterministic suites use a fake Wireshark child process and in-memory mock
servers; no GUI, root, or real capture is required. One optional workstation
test remains manual: start a real capture from a TeraLab UI, confirm the
`TCP@127.0.0.1:<port>` GUI path shows live packets, and close Wireshark to
confirm the remote stream stops. Do not commit screenshots or captures.

## Licence

AGPL-3.0-or-later. Helper source and build instructions are published with the
corresponding TeraLab source offer. Wireshark and its components remain
separate user-installed programs under their own licences.
