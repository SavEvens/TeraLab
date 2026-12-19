-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: per-user nonsecret AI settings and session-scoped write-only AI
-- credentials. Session rows cascade-delete their credentials on logout,
-- revocation and password changes.

CREATE TABLE user_ai_settings (
    user_id TEXT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    mcp_server TEXT NOT NULL DEFAULT 'builtin',
    mcp_server_url TEXT NOT NULL DEFAULT '/mcp',
    provider TEXT NOT NULL DEFAULT '',
    model TEXT NOT NULL DEFAULT '',
    endpoint TEXT NOT NULL DEFAULT '',
    updated_at INTEGER NOT NULL
);

CREATE TABLE ai_session_secrets (
    session_id_hash TEXT PRIMARY KEY REFERENCES sessions(id_hash) ON DELETE CASCADE,
    mcp_token_enc TEXT,
    provider_api_key_enc TEXT,
    updated_at INTEGER NOT NULL
);
