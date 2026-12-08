<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use TeraLab\Api\Http\HttpException;

/**
 * The single authoring RAM policy shared by JSON node normalization, `.unl`
 * import and YAML compilation.
 *
 * An omitted/null value means the 512 MiB default; integers and integer-form
 * strings are accepted (HTML number inputs send strings). Booleans, fractions,
 * non-numeric text, explicit zero, negatives and values above the applicable
 * maximum are rejected with a field/node-specific 422 instead of being silently
 * clamped. Dynamips uses the agent's tighter 8192 MiB bound; every other engine
 * node uses 131072 MiB. Text and picture annotations have no engine RAM.
 *
 * This is an authoring bound, not a host-admission guarantee: the demo quota
 * and the Go agent's own checks still apply at start time.
 */
final class NodeResourcePolicy
{
    /** Non-engine objects have no RAM and are not subject to engine bounds. */
    private const ANNOTATION_TYPES = ['text', 'picture'];

    public static function ramMax(string $type): int
    {
        return strtolower(trim($type)) === 'dynamips'
            ? LabLimits::MAX_DYNAMIPS_RAM_MB
            : LabLimits::MAX_RAM_MB;
    }

    public static function isEngineType(string $type): bool
    {
        return !in_array(strtolower(trim($type)), self::ANNOTATION_TYPES, true);
    }

    /**
     * @param string|null $node Node id or name used in the error message/details.
     * @return array<string, int|string> Structured 422 details for API clients.
     */
    public static function errorDetails(?string $node, string $type): array
    {
        $details = [
            'field' => 'ram',
            'min' => LabLimits::MIN_RAM_MB,
            'max' => self::ramMax($type),
            'default' => LabLimits::DEFAULT_RAM_MB,
        ];
        if ($node !== null && $node !== '') {
            $details['node'] = $node;
        }

        return $details;
    }

    public static function ram(mixed $value, ?string $node = null, string $type = 'qemu'): int
    {
        $field = ($node !== null && $node !== '') ? 'Node "' . $node . '" ram' : 'ram';
        if (!self::isEngineType($type)) {
            return self::annotationRam($value);
        }

        if ($value === null) {
            return LabLimits::DEFAULT_RAM_MB;
        }
        if (is_bool($value) || is_float($value) || (!is_int($value) && !is_string($value))) {
            throw new HttpException(
                422,
                $field . ' must be an integer number of MiB.',
                self::errorDetails($node, $type),
            );
        }
        if (is_string($value)) {
            $text = trim($value);
            if ($text === '' || preg_match('/^[+-]?[0-9]+$/D', $text) !== 1) {
                throw new HttpException(
                    422,
                    $field . ' must be an integer number of MiB.',
                    self::errorDetails($node, $type),
                );
            }
            $ram = (int) $text;
        } else {
            $ram = $value;
        }

        $max = self::ramMax($type);
        if ($ram < LabLimits::MIN_RAM_MB || $ram > $max) {
            throw new HttpException(
                422,
                $field . ' must be between ' . LabLimits::MIN_RAM_MB . ' and ' . $max
                    . ' MiB; ' . $ram . ' is not a valid RAM value (omit ram for the '
                    . LabLimits::DEFAULT_RAM_MB . ' MiB default).',
                self::errorDetails($node, $type),
            );
        }

        return $ram;
    }

    /**
     * Text/picture objects keep any stored integer value but never fail an
     * engine RAM check; an absent or malformed value uses the ordinary default.
     */
    private static function annotationRam(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $text = trim($value);
            if ($text !== '' && preg_match('/^[+-]?[0-9]+$/D', $text) === 1) {
                return (int) $text;
            }
        }

        return LabLimits::DEFAULT_RAM_MB;
    }
}
