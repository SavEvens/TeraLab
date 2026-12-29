<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Per-plan collector of used project files and their SHA-256 hashes.
 */
final class ProjectManifest
{
    /** @var array<string, string> path => sha256 */
    private array $files = [];

    public function __construct(private readonly ProjectSnapshot $snapshot)
    {
    }

    public function mark(string $path): void
    {
        if (isset($this->files[$path])) {
            return;
        }
        $hash = $this->snapshot->sha256($path);
        if ($hash === null) {
            throw ComposeException::error(
                'file_not_found',
                'Project file "' . $path . '" was not found.',
                $path,
            );
        }
        $this->files[$path] = $hash;
    }

    /**
     * @return list<array{path: string, sha256: string}>
     */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->files as $path => $sha256) {
            $entries[] = ['path' => (string) $path, 'sha256' => $sha256];
        }

        return $entries;
    }

    /**
     * @return array<string, string>
     */
    public function map(): array
    {
        return $this->files;
    }
}
