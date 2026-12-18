<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Stable stored-node-ID assignment.
 *
 * Surviving logical devices keep their previous stored IDs; new devices receive
 * unused numeric IDs. Previous IDs reserved by devices removed in the same
 * apply are not reused immediately so a removed run directory can be wiped
 * before its number is ever handed to a new device.
 */
final class NodeIdAllocator
{
    private const STORED_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}\z/';

    /**
     * Accept decoded JSON maps where numeric-looking keys arrive as integers
     * and return a map with every logical ID cast back to string keys.
     * PHP arrays internally store numeric-string keys as integers, so the
     * key type stays int|string until output conversion.
     *
     * @param array<array-key, mixed> $map
     * @return array<array-key, string>
     */
    public static function normalizeMap(array $map): array
    {
        /** @var array<array-key, string> $normalized */
        $normalized = [];
        foreach ($map as $logicalId => $storedId) {
            $logical = (string) $logicalId;
            if ($logical === '' || !is_string($storedId) || $storedId === '') {
                continue;
            }
            $normalized[$logical] = $storedId;
        }

        return $normalized;
    }

    /**
     * Keep ordinary string-key maps as arrays (JSON objects naturally), but
     * cast list-like numeric-key maps to objects so JSON/YAML preserve string
     * keys such as "0"/"1" instead of emitting a sequence.
     *
     * @param array<array-key, mixed> $map
     * @return array<array-key, string>|object
     */
    public static function forOutput(array $map): array|object
    {
        $normalized = self::normalizeMap($map);
        if ($normalized === []) {
            return [];
        }

        return array_is_list($normalized) ? (object) $normalized : $normalized;
    }

    /**
     * @param list<string> $logicalIds
     * @param array<array-key, string>|null $previous logical id => stored id
     * @return array<array-key, string> logical id => stored id
     */
    public function assign(array $logicalIds, ?array $previous = null): array
    {
        $assigned = [];
        $used = [];
        $reserved = [];
        if ($previous !== null && $previous !== []) {
            foreach ($previous as $storedId) {
                if (preg_match(self::STORED_ID_PATTERN, $storedId) === 1) {
                    $reserved['id:' . $storedId] = true;
                }
            }
            foreach ($logicalIds as $logicalId) {
                $candidate = $previous[$logicalId] ?? null;
                if ($candidate === null
                    || preg_match(self::STORED_ID_PATTERN, $candidate) !== 1
                    || isset($used['id:' . $candidate])
                ) {
                    continue;
                }
                $assigned[$logicalId] = $candidate;
                $used['id:' . $candidate] = true;
            }
        }
        $next = 1;
        foreach ($logicalIds as $logicalId) {
            if (isset($assigned[$logicalId])) {
                continue;
            }
            while (isset($used['id:' . $next]) || isset($reserved['id:' . $next])) {
                $next++;
            }
            $id = (string) $next;
            $assigned[$logicalId] = $id;
            $used['id:' . $id] = true;
            $next++;
        }

        // Preserve the declaration order of the logical ids for callers.
        $ordered = [];
        foreach ($logicalIds as $logicalId) {
            $ordered[$logicalId] = $assigned[$logicalId];
        }

        return $ordered;
    }
}
