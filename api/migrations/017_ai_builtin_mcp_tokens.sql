-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: internal session-bound read-only credentials for the built-in MCP
-- server. These tokens are never listed, returned or accepted by public
-- `/mcp` or ordinary bearer REST routes; they are only honored through the
-- internal in-process MCP gateway while their browser session is active.

CREATE TABLE ai_builtin_mcp_tokens (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    session_id_hash TEXT NOT NULL UNIQUE REFERENCES sessions(id_hash) ON DELETE CASCADE,
    token_hash TEXT NOT NULL UNIQUE,
    scopes TEXT NOT NULL DEFAULT 'read' CHECK (scopes = 'read'),
    created_at INTEGER NOT NULL,
    last_used_at INTEGER,
    expires_at INTEGER NOT NULL
);

CREATE INDEX ai_builtin_mcp_tokens_user ON ai_builtin_mcp_tokens (user_id);
