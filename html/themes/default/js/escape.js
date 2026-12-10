// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors
//
// HTML-escaping helper for the legacy UNetLab-derived theme.
// Loaded before functions.js/actions.js by index.html so the
// bare `escapeHtml` global is available to those scripts.
// The conditional export keeps the file require()-able under
// Node for unit tests without affecting browser use.

/**
 * Escape a value for interpolation into HTML text or into a
 * double-quoted attribute value.
 *
 * A single global replace pass is used so characters introduced
 * by an earlier escape are never re-escaped. Callers must pass
 * raw (unescaped) values; values already destined for a text
 * context via .text()/.attr() must not be passed through here.
 */
function escapeHtml(value) {
    if (value === null || value === undefined) {
        return '';
    }
    return String(value).replace(/[&<>"'`]/g, function (ch) {
        switch (ch) {
            case '&':
                return '&amp;';
            case '<':
                return '&lt;';
            case '>':
                return '&gt;';
            case '"':
                return '&quot;';
            case "'":
                return '&#39;';
            case '`':
                return '&#96;';
            default:
                return ch;
        }
    });
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { escapeHtml: escapeHtml };
}
