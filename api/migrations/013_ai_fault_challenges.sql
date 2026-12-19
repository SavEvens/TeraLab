-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: editor fault-challenge proposals reuse the generation proposal
-- state machine with source/recipe/reveal metadata.

ALTER TABLE ai_generation_proposals ADD COLUMN kind TEXT NOT NULL DEFAULT 'generate';
ALTER TABLE ai_generation_proposals ADD COLUMN source_lab_id TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN source_project_revision INTEGER;
ALTER TABLE ai_generation_proposals ADD COLUMN source_project_hash TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN recipe_id TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN recipe_category TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN fault_mode TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN difficulty TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN target_id TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN target_label TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN expected_symptom TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN narrative TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN teaching_objective TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN reveal_json TEXT;
ALTER TABLE ai_generation_proposals ADD COLUMN revealed_at INTEGER;
