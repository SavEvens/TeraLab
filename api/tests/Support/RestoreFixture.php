<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests\Support;

use PDO;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Migrator;
use ZipArchive;

trait RestoreFixture
{
    private function migratedFixtureDatabase(Config $config, string $path, ?string $migrationsDir = null): PDO
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 15000');
        (new Migrator($pdo, $migrationsDir ?? $config->migrationsDir()))->migrate();

        return $pdo;
    }

    private function fixtureDatabaseBytes(Config $config, ?string $migrationsDir = null): string
    {
        $path = $config->dataDir . '/fixture-' . bin2hex(random_bytes(5)) . '.sdb';
        $pdo = $this->migratedFixtureDatabase($config, $path, $migrationsDir);
        $pdo = null;
        clearstatcache(true, $path);
        $bytes = file_get_contents($path);
        if (!is_string($bytes)) {
            throw new \RuntimeException('Cannot read database fixture.');
        }
        @unlink($path);
        @unlink($path . '-wal');
        @unlink($path . '-shm');

        return $bytes;
    }

    /**
     * @param list<string> $names
     */
    private function partialMigrationDir(Config $config, array $names): string
    {
        $directory = $config->root . '/migrations-partial-' . bin2hex(random_bytes(4));
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        foreach ($names as $name) {
            $source = $config->migrationsDir() . '/' . $name;
            if (!copy($source, $directory . '/' . $name)) {
                throw new \RuntimeException('Cannot copy migration ' . $name);
            }
        }

        return $directory;
    }

    /**
     * @param array<string, string> $entries
     */
    private function zipArchive(array $entries, ?string $path = null): string
    {
        $path ??= sys_get_temp_dir() . '/teralab-fixture-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot create fixture archive.');
        }
        foreach ($entries as $name => $contents) {
            if (!$zip->addFromString($name, $contents)) {
                $zip->close();
                throw new \RuntimeException('Cannot add fixture entry ' . $name);
            }
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Cannot close fixture archive.');
        }

        return $path;
    }

    /**
     * @param array<string, string> $entries
     */
    private function zipBytes(array $entries): string
    {
        $path = $this->zipArchive($entries);
        $bytes = file_get_contents($path);
        @unlink($path);
        if (!is_string($bytes)) {
            throw new \RuntimeException('Cannot read fixture archive.');
        }

        return $bytes;
    }

    private function uploadArchiveFile(string $path): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStreamFromFile($path, 'rb'),
            basename($path),
            'application/zip',
            filesize($path) ?: 0,
            UPLOAD_ERR_OK,
        );
    }

    private function uploadArchiveBytes(string $bytes): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            'backup.zip',
            'application/zip',
            strlen($bytes),
            UPLOAD_ERR_OK,
        );
    }

    /**
     * Build a working-copy manifest whose recorded hash matches the supplied
     * files (the private store implementation hashes the sorted file list).
     *
     * @param array<string, string> $files
     * @return array<string, mixed>
     */
    private function projectManifest(string $labId, array $files, ?string $root = null): array
    {
        $entries = [];
        foreach ($files as $path => $contents) {
            $entries[] = [
                'path' => $path,
                'sha256' => hash('sha256', $contents),
                'bytes' => strlen($contents),
            ];
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $hash = hash('sha256', json_encode(['root' => $root, 'files' => $entries], JSON_THROW_ON_ERROR));

        return [
            'version' => 1,
            'labId' => $labId,
            'projectRevision' => 1,
            'root' => $root,
            'files' => $entries,
            'hash' => $hash,
            'updatedAt' => time(),
        ];
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory) && !is_link($directory)) {
            return;
        }
        if (is_link($directory) || !is_dir($directory)) {
            @unlink($directory);

            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @chmod($path, 0700);
                @rmdir($path);
            } else {
                @chmod($path, 0600);
                @unlink($path);
            }
        }
        @chmod($directory, 0700);
        @rmdir($directory);
    }
}
