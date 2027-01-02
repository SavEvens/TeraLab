-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: target-specific administrator approval for a managed RFC1918 or IPv6
-- ULA literal provider origin. Existing providers are intentionally not
-- backfilled; pre-existing rows keep their operator-allowlist compatibility.

CREATE TABLE ai_provider_lan_approvals (
    provider_id TEXT PRIMARY KEY REFERENCES ai_providers(id) ON DELETE CASCADE,
    origin TEXT NOT NULL,
    approved_by TEXT REFERENCES users(id) ON DELETE SET NULL,
    approved_at INTEGER NOT NULL
);
