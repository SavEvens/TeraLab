<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

// Example additions for /etc/teralab/config.php. Copy only what you need.
// AI model endpoints may be HTTP or HTTPS; HTTP is unencrypted, so use it only
// on a trusted LAN or for a deliberately chosen endpoint. Model provider URLs
// in config/environment are trusted operator configuration (including private
// hostnames and keyless loopback daemons); provider API keys are optional for
// keyless self-hosted endpoints. Remote MCP servers keep their existing
// HTTPS-only policy (loopback HTTP is the only exception) and still require a
// manually supplied token; the built-in MCP server has an automatic read-only
// session credential for basic signed-in assistant/test use.
return [
    // Default only: with no saved override this enables AI. An administrator
    // can toggle the effective server-wide value at the top of System -> AI &
    // MCP (or PUT /api/v2/ai/enabled); a saved choice always wins over this
    // default, including an explicit false, and applies without editing this
    // file or reloading the service. The AI switch never changes MCP.
    'ai_enabled' => true,
    'ai_providers' => [
        'approved-model' => 'https://model.example.test/v1',
        'trusted-lan-service' => 'http://192.168.10.5:8000/v1',
    ],
    // Optional operator-only exact origins (scheme://IP-literal:port; default
    // ports normalized). RFC1918 and IPv6 ULA providers added from the GUI are
    // approved per provider in the Manage providers modal with no config edit;
    // this list is only needed for pre-migration GUI records and explicitly
    // operator-approved loopback literals (loopback is never self-approved in
    // the GUI). Wildcards, CIDRs and hostnames are ignored; link-local,
    // metadata (169.254.169.254 and AWS IPv6 ULA fd00:ec2::/32), multicast,
    // reserved and exotic forms are denied even if listed.
    'ai_provider_lan_origins' => [
        // 'http://192.168.10.5:8000',     // legacy GUI row compatibility
        // 'https://[fd12:3456::10]:8443', // legacy GUI row compatibility
        // 'http://127.0.0.1:11434',       // operator-approved loopback
    ],
    // Remote MCP servers still require HTTPS (except loopback HTTP).
    'ai_mcp_servers' => [
        'peer' => 'https://peer.example.test/mcp',
    ],
];
