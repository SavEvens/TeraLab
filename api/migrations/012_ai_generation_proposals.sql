-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: active AI Generate-a-Lab proposals and idempotent import binding.
-- Only the active proposal is stored; generated files are cleared after import.

CREATE TABLE ai_generation_proposals (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    status TEXT NOT NULL CHECK (status IN ('valid', 'invalid', 'importing', 'imported')),
    revision INTEGER NOT NULL DEFAULT 1,
    request_text TEXT NOT NULL DEFAULT '',
    root TEXT NOT NULL DEFAULT '',
    lab_name TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    files_json TEXT NOT NULL,
    preview_json TEXT NOT NULL,
    diagnostics_json TEXT NOT NULL,
    required_images_json TEXT NOT NULL,
    upload_id TEXT,
    upload_manifest_hash TEXT,
    proposal_hash TEXT NOT NULL,
    project_hash TEXT NOT NULL DEFAULT '',
    import_started_at INTEGER,
    imported_at INTEGER,
    lab_id TEXT,
    lab_revision INTEGER,
    import_result_json TEXT,
    last_error_code TEXT,
    last_error_message TEXT,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL
);

CREATE INDEX ai_generation_proposals_user ON ai_generation_proposals (user_id, created_at);
CREATE INDEX ai_generation_proposals_expires ON ai_generation_proposals (expires_at);
