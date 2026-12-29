<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;

/**
 * Interface index/name grammar shared by schema 1 and v2 topology links.
 */
final class InterfaceGrammar
{
    /**
     * The same interface grammar the .unl parser accepts: `e0/0`, `eth0`,
     * `e0`, `ethernet0/0`, or a plain integer index.
     */
    public function portIndex(string $name): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        if (preg_match('/^(?:ethernet|e)(\d+)\/(\d+)$/i', $name, $match) === 1) {
            $slot = (int) $match[1];
            $port = (int) $match[2];
            $index = $slot * 4 + $port;
            if ($index > 255) {
                return null;
            }

            return $index;
        }
        if (preg_match('/^(?:eth|ethernet|e)(\d+)$/i', $name, $match) === 1) {
            $index = (int) $match[1];

            return $index <= 255 ? $index : null;
        }
        if (preg_match('/^\d+$/', $name) === 1) {
            $index = (int) $name;

            return $index <= 255 ? $index : null;
        }

        return null;
    }

    public function resolvePort(string $nodeKey, string $portName): int
    {
        $index = $this->portIndex($portName);
        if ($index === null) {
            throw new HttpException(
                422,
                'Node "' . $nodeKey . '": interface "' . $portName . '" cannot be parsed.'
            );
        }

        return $index;
    }

    /**
     * Return the resolved physical index when a slotted spelling uses a
     * non-canonical port (>3) within the supported 0..255 index range.
     */
    public function normalizedSlottedAliasIndex(string $name): ?int
    {
        $name = trim($name);
        if (preg_match('/^(?:ethernet|e)(\d+)\/(\d+)$/i', $name, $match) !== 1) {
            return null;
        }
        $slot = (int) $match[1];
        $port = (int) $match[2];
        if ($port <= 3) {
            return null;
        }
        $index = $slot * 4 + $port;

        return $index <= 255 ? $index : null;
    }

    public function interfaceName(string $kind, int $index): string
    {
        return match ($kind) {
            'iol' => 'e' . intdiv($index, 4) . '/' . ($index % 4),
            'vpcs' => 'eth' . $index,
            default => 'e' . $index,
        };
    }
}
