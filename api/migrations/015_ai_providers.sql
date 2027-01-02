-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: shared administrator-created OpenAI-compatible model provider
-- records. Nonsecret only: session-scoped API keys stay encrypted in
-- ai_session_secrets and are bound to an immutable provider identity.

CREATE TABLE ai_providers (
    id TEXT PRIMARY KEY,
    label TEXT NOT NULL,
    url TEXT NOT NULL UNIQUE,
    created_at INTEGER NOT NULL,
    created_by TEXT REFERENCES users(id) ON DELETE SET NULL
);

CREATE UNIQUE INDEX ai_providers_label_nocase ON ai_providers(label COLLATE NOCASE);

CREATE TABLE ai_provider_sequence (
    singleton INTEGER PRIMARY KEY CHECK (singleton = 1),
    last_value INTEGER NOT NULL
);

INSERT INTO ai_provider_sequence (singleton, last_value) VALUES (1, 0);
