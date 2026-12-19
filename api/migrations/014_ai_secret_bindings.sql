-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Copyright (C) 2026 TeraLab contributors
--
-- v1.7: bind session-scoped AI credentials to the approved MCP server or
-- provider target they were entered for. Legacy rows with NULL bindings are
-- treated as unbound and are never decrypted or sent until re-entered.

ALTER TABLE ai_session_secrets ADD COLUMN mcp_token_binding TEXT;
ALTER TABLE ai_session_secrets ADD COLUMN provider_key_binding TEXT;
