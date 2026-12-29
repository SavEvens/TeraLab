<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Image;

use TeraLab\Api\Http\HttpException;

/**
 * Validates the agent's runtime image inventory before it authorizes deletion.
 *
 * The status contract is versioned. A missing or unsupported marker, a node
 * carrying an unknown runtime state, or a node without the complete `images`
 * list means the inventory is old, mixed or incomplete and image deletion must
 * fail closed.
 */
final class AgentImageInventory
{
    public const VERSION_FIELD = 'image_inventory_version';
    public const VERSION = 1;

    private const KNOWN_STATES = ['running', 'stopped'];

    /**
     * @param array<string, mixed> $status
     * @return list<string>
     */
    public function activePaths(array $status): array
    {
        $version = $status[self::VERSION_FIELD] ?? null;
        if (!is_int($version) || $version !== self::VERSION) {
            throw new HttpException(
                503,
                'The agent status does not include the complete image inventory.',
            );
        }

        $nodes = $status['nodes'] ?? null;
        if (!is_array($nodes) || !array_is_list($nodes)) {
            throw new HttpException(
                503,
                'The agent status does not include a complete node inventory.',
            );
        }

        $paths = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || ($node !== [] && array_is_list($node))) {
                throw new HttpException(503, 'The agent returned a malformed node inventory entry.');
            }
            $state = $node['state'] ?? null;
            if (!is_string($state) || !in_array($state, self::KNOWN_STATES, true)) {
                throw new HttpException(
                    503,
                    'The agent reported an unknown node runtime status; refusing to delete an image.',
                );
            }
            $images = $node['images'] ?? null;
            if (!is_array($images) || !array_is_list($images)) {
                throw new HttpException(
                    503,
                    'The agent node inventory is missing its image list.',
                );
            }
            foreach ($images as $image) {
                if (!$this->isValidAbsolutePath($image)) {
                    throw new HttpException(503, 'The agent node inventory contains an invalid image path.');
                }
            }
            if ($state !== 'running') {
                continue;
            }
            foreach ($images as $image) {
                $paths[] = $image;
            }
        }

        return array_values(array_unique($paths));
    }

    private function isValidAbsolutePath(mixed $path): bool
    {
        if (!is_string($path) || $path === '' || $path[0] !== '/') {
            return false;
        }
        if (str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return false;
        }
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
