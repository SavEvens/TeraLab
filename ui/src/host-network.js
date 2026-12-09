// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Shared, read-only helpers for the admin-only host network (uplink) flow.
// The API remains authoritative for the policy; these helpers only decide what
// the UI offers and what hint it shows.

export const HOST_NETWORK_TYPE = 'host'
export const HOST_ADMIN_CHANGE_MESSAGE = 'Only an administrator may add or change a host network.'
export const HOST_UPLINK_SECURITY_HINT = 'Host networks are a direct L2 connection: no NAT, no DHCP and no TeraLab-assigned address. Guests need their own IP addressing, and lab STP/LLDP/LACP frames can reach the host LAN.'

export function isHostNetwork(node) {
  return String(node?.data?.type || node?.type || '').toLowerCase() === HOST_NETWORK_TYPE
}

export function hasHostNetwork(nodes) {
  return (Array.isArray(nodes) ? nodes : []).some((node) => node.type === 'network' && isHostNetwork(node))
}

// The allowlist is agent configuration. Newer agents report it directly; older
// status payloads can be derived from the interfaces flagged as uplinks.
export function hostUplinksFrom(data) {
  const configured = Array.isArray(data?.host_uplinks) ? data.host_uplinks : []
  const names = configured
    .map((name) => String(name).trim())
    .filter((name) => name !== '')
  if (names.length) return [...new Set(names)]

  const interfaces = Array.isArray(data?.interfaces) ? data.interfaces : []
  return [...new Set(interfaces
    .filter((iface) => iface?.uplink === true && iface?.name)
    .map((iface) => String(iface.name).trim())
    .filter((name) => name !== ''))]
}
