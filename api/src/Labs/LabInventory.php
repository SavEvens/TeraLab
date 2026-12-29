<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use Throwable;
use TeraLab\Api\Config;

/**
 * Fail-closed lab inventory scanner.
 *
 * Unlike the tolerant repository listing used for display, every `.unl` file
 * in scope must be readable and parseable with a non-empty id. Directories
 * and files are read conservatively and symlinks are never followed.
 */
final class LabInventory
{
    public function __construct(
        private readonly Config $config,
        private readonly UnlParser $parser,
    ) {
    }

    public function scan(bool $includeTrash = false): LabInventoryScan
    {
        $root = realpath($this->config->labsDir);
        if ($root === false || !is_dir($root) || !is_readable($root)) {
            return new LabInventoryScan(false, [], ['The lab directory is not readable.']);
        }

        $labs = [];
        $problems = [];
        $this->collect($root, '', $includeTrash, $labs, $problems, $root);
        usort(
            $labs,
            static fn (array $left, array $right): int => ((int) ($right['modified'] ?? 0)) <=> ((int) ($left['modified'] ?? 0))
        );

        return new LabInventoryScan(true, $labs, $problems);
    }

    /**
     * @param list<array<string, mixed>> $labs
     * @param list<string> $problems
     */
    private function collect(
        string $directory,
        string $relativeDirectory,
        bool $includeTrash,
        array &$labs,
        array &$problems,
        string $root,
    ): void {
        $entries = @scandir($directory);
        if ($entries === false) {
            $problems[] = 'Cannot read lab directory: ' . ($relativeDirectory === '' ? '.' : $relativeDirectory);

            return;
        }

        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $relative = $relativeDirectory === '' ? $name : $relativeDirectory . '/' . $name;

            if (is_link($path)) {
                // Lab files and subdirectories are never followed through links.
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'unl') {
                    $problems[] = 'Lab file is a symbolic link: ' . $relative;
                }
                continue;
            }
            if (is_dir($path)) {
                if (!$includeTrash && $name === '.trash') {
                    continue;
                }
                $this->collect($path, $relative, $includeTrash, $labs, $problems, $root);
                continue;
            }
            if (!is_file($path) || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'unl') {
                continue;
            }
            if (!is_readable($path)) {
                $problems[] = 'Lab file is unreadable: ' . $relative;
                continue;
            }
            $real = realpath($path);
            if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                $problems[] = 'Lab file resolves outside the lab directory: ' . $relative;
                continue;
            }
            try {
                $lab = $this->parser->parse($real);
            } catch (Throwable) {
                $problems[] = 'Lab file could not be parsed: ' . $relative;
                continue;
            }
            $id = $lab['id'] ?? null;
            if (!is_string($id) || trim($id) === '') {
                $problems[] = 'Lab file has no id: ' . $relative;
                continue;
            }
            $lab['path'] = $relative;
            $lab['modified'] = filemtime($real) ?: 0;
            $labs[] = $lab;
        }
    }
}
