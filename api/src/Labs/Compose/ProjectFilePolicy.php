<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Shared project-file safety checks: UTF-8 text only and no archive containers.
 * Project archives are not an input transport; this deliberately recognizes
 * only container extensions and magic bytes and never extracts anything.
 */
final class ProjectFilePolicy
{
    private const ARCHIVE_EXTENSIONS = [
        'zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz2', 'xz', 'txz', '7z', 'rar',
        'jar', 'war', 'ear', 'iso', 'cab', 'zst', 'lz4', 'lzma',
    ];

    public static function assertTextFile(
        string $path,
        string $contents,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
    ): void {
        self::assertNotArchive($path, $contents, $sourceFile ?? $path, $fieldPath);
        if (preg_match('//u', $contents) !== 1) {
            throw ComposeException::error(
                'invalid_utf8',
                'Project file "' . $path . '" must be valid UTF-8 text.',
                $sourceFile ?? $path,
                $fieldPath,
            );
        }
    }

    public static function assertNotArchive(
        string $path,
        string $contents,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
    ): void {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, self::ARCHIVE_EXTENSIONS, true) || self::hasArchiveMagic($contents)) {
            throw ComposeException::error(
                'archive_not_supported',
                'Project archives are not accepted; upload project files individually.',
                $sourceFile ?? $path,
                $fieldPath ?? $path,
            );
        }
    }

    private static function hasArchiveMagic(string $contents): bool
    {
        if ($contents === '') {
            return false;
        }
        foreach (["PK\x03\x04", "PK\x05\x06", "PK\x07\x08", "\x1f\x8b", "BZh", "\xfd7zXZ\x00", "7z\xbc\xaf\x27\x1c", "Rar!\x1a\x07"] as $magic) {
            if (str_starts_with($contents, $magic)) {
                return true;
            }
        }
        if (strlen($contents) >= 262 && substr($contents, 257, 5) === 'ustar') {
            return true;
        }

        return false;
    }
}
