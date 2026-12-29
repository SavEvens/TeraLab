<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

/**
 * UTF-8-safe byte-bounded text truncation shared by AI prompt context,
 * model answers and bounded audit/diagnostic fields. The byte limit includes
 * the ellipsis suffix so callers can rely on the returned length bound.
 */
final class TextTruncator
{
    public const ELLIPSIS = '…';

    public static function truncate(string $value, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        $suffixBytes = strlen(self::ELLIPSIS);
        if ($maxBytes <= $suffixBytes) {
            return self::prefixBytes($value, $maxBytes);
        }

        return self::prefixBytes($value, $maxBytes - $suffixBytes) . self::ELLIPSIS;
    }

    private static function prefixBytes(string $value, int $maxBytes): string
    {
        if ($maxBytes <= 0) {
            return '';
        }
        if ($maxBytes >= strlen($value)) {
            return $value;
        }
        $cut = $maxBytes;
        // Back off while the first excluded byte is a UTF-8 continuation byte
        // so the prefix ends on a complete character boundary.
        while ($cut > 0 && (ord($value[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }

        return substr($value, 0, $cut);
    }
}
