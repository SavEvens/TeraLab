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
     * @param list<string> $logicalIds
     * @param array<string, string>|null $previous logical id => stored id
     * @return array<string, string> logical id => stored id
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
