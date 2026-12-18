<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Strict v2 authored resource identifier grammar.
 *
 * IDs are explicit, case-sensitive ASCII slugs. Dots, slashes, colons,
 * whitespace, wildcards and braces are rejected so structured paths remain
 * unambiguous.
 */
final class ComposeIdentifier
{
    public const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }
}
