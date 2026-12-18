<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Private per-lab current source working-copy store.
 *
 * Each lab UUID maps to one directory under the API-configured project store,
 * outside labsDir and the portable .unl. Only the current tree and manifest
 * are retained; replacements are atomic and superseded trees are deleted.
 */
final class ProjectWorkingCopyStore
{
    private const LAB_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/';
    private const MANIFEST = 'manifest.json';

    private readonly string $root;

    public function __construct(private readonly Config $config)
    {
        $root = rtrim($config->projectStoreDir, '/');
        if (self::inside($root, $config->labsDir) || self::inside($root, $config->root . '/html')) {
            throw new \RuntimeException('The project working-copy store must be outside lab storage and web-served directories.');
        }
        $this->root = $root;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $labId, ProjectSnapshot $snapshot, ?string $root = null): array
    {
        return $this->writeSnapshot($labId, $snapshot, $root ?? $snapshot->root(), 1, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function replace(
        string $labId,
        ProjectSnapshot $snapshot,
        ?string $root = null,
        ?int $expectedProjectRevision = null,
    ): array {
        $this->assertLabId($labId);
        $lock = $this->lock($labId);
        try {
            $existing = $this->readManifestFile($this->labDir($labId));
            $current = $existing === null ? 0 : (int) ($existing['projectRevision'] ?? 0);
            if ($existing !== null && $expectedProjectRevision !== null && $expectedProjectRevision !== $current) {
                throw new HttpException(409, 'The project was modified by another session.', [
                    'projectRevision' => $current,
                ]);
            }
            $revision = $current + 1;
            return $this->writeSnapshotLocked($labId, $snapshot, $root ?? $snapshot->root(), $revision);
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function saveFile(
        string $labId,
        string $path,
        string $contents,
        ?int $expectedProjectRevision = null,
    ): array {
        try {
            $logical = ProjectSnapshot::normalizePath($path);
            ProjectFilePolicy::assertTextFile($logical, $contents);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        $current = $this->load($labId, $expectedProjectRevision);
        $files = $current['snapshot']->files();
        $files[$logical] = $contents;
        $snapshot = ProjectSnapshot::fromMap($files, $current['manifest']['root'] ?? null);
        return $this->replace($labId, $snapshot, $current['manifest']['root'] ?? null, $expectedProjectRevision);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteFile(
        string $labId,
        string $path,
        ?int $expectedProjectRevision = null,
    ): array {
        try {
            $logical = ProjectSnapshot::normalizePath($path);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        $current = $this->load($labId, $expectedProjectRevision);
        $files = $current['snapshot']->files();
        if (!array_key_exists($logical, $files)) {
            throw new HttpException(404, 'Project file not found.');
        }
        unset($files[$logical]);
        if ($files === []) {
            throw new HttpException(422, 'A project may not be empty.');
        }
        $snapshot = ProjectSnapshot::fromMap($files, $current['manifest']['root'] ?? null);
        return $this->replace($labId, $snapshot, $current['manifest']['root'] ?? null, $expectedProjectRevision);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function manifest(string $labId): ?array
    {
        if (preg_match(self::LAB_PATTERN, $labId) !== 1) {
            return null;
        }
        return $this->readManifestFile($this->labDir($labId));
    }

    /**
     * @return array{snapshot: ProjectSnapshot, manifest: array<string, mixed>}
     */
    public function load(string $labId, ?int $expectedProjectRevision = null): array
    {
        $this->assertLabId($labId);
        $directory = $this->labDir($labId);
        $manifest = $this->readManifestFile($directory);
        if ($manifest === null) {
            throw new HttpException(404, 'No stored project working copy exists for this lab.');
        }
        $revision = (int) ($manifest['projectRevision'] ?? 0);
        if ($expectedProjectRevision !== null && $expectedProjectRevision !== $revision) {
            throw new HttpException(409, 'The project was modified by another session.', [
                'projectRevision' => $revision,
            ]);
        }
        $files = [];
        foreach (($manifest['files'] ?? []) as $entry) {
            if (!is_array($entry)) {
                throw new HttpException(500, 'The stored project manifest is invalid.');
            }
            $path = (string) ($entry['path'] ?? '');
            $sha = (string) ($entry['sha256'] ?? '');
            $bytes = (int) ($entry['bytes'] ?? -1);
            $file = $directory . '/files/' . $path;
            if ($path === '' || $sha === '' || !is_file($file) || filesize($file) !== $bytes || hash_file('sha256', $file) !== $sha) {
                throw new HttpException(500, 'The stored project working copy is incomplete or corrupt.');
            }
            $contents = file_get_contents($file);
            if ($contents === false) {
                throw new HttpException(500, 'Cannot read the stored project working copy.');
            }
            $files[$path] = $contents;
        }
        try {
            $snapshot = ProjectSnapshot::fromMap($files, is_string($manifest['root'] ?? null) ? $manifest['root'] : null);
        } catch (ComposeException $exception) {
            throw new HttpException(500, $exception->getMessage());
        }

        return ['snapshot' => $snapshot, 'manifest' => $manifest];
    }

    public function copy(string $fromLabId, string $toLabId): void
    {
        $this->assertLabId($fromLabId);
        $this->assertLabId($toLabId);
        $source = $this->load($fromLabId);
        $manifest = $source['manifest'];
        $this->assertLabId($toLabId);
        $lock = $this->lock($toLabId);
        try {
            $existing = $this->readManifestFile($this->labDir($toLabId));
            $revision = max(1, (int) ($manifest['projectRevision'] ?? 1));
            $toManifest = [
                'version' => 1,
                'labId' => $toLabId,
                'projectRevision' => $revision,
                'root' => is_string($manifest['root'] ?? null) ? $manifest['root'] : null,
                'files' => $manifest['files'] ?? [],
                'hash' => (string) ($manifest['hash'] ?? ''),
                'updatedAt' => time(),
            ];
            $this->writeTreeLocked($toLabId, $source['snapshot'], $toManifest);
        } finally {
            $this->unlock($lock);
        }
    }

    public function deleteForLab(string $labId): void
    {
        if (preg_match(self::LAB_PATTERN, $labId) !== 1) {
            return;
        }
        $directory = $this->labDir($labId);
        if (!is_dir($directory)) {
            return;
        }
        $lock = $this->lock($labId);
        try {
            $this->removeDir($directory);
        } finally {
            $this->unlock($lock);
        }
    }

    public function cleanupOrphans(): int
    {
        if (!is_dir($this->root)) {
            return 0;
        }
        $removed = 0;
        foreach (array_merge(glob($this->root . '/.staging-*') ?: [], glob($this->root . '/.old-*') ?: []) as $entry) {
            if (is_dir($entry)) {
                $this->removeDir($entry);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @return array<string, mixed>
     */
    private function writeSnapshot(
        string $labId,
        ProjectSnapshot $snapshot,
        ?string $root,
        int $revision,
        bool $rejectExisting,
    ): array {
        $this->assertLabId($labId);
        $lock = $this->lock($labId);
        try {
            $current = $this->readManifestFile($this->labDir($labId));
            if ($rejectExisting && $current !== null) {
                throw new HttpException(409, 'A stored project working copy already exists for this lab.');
            }
            return $this->writeSnapshotLocked($labId, $snapshot, $root, $revision);
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function writeSnapshotLocked(
        string $labId,
        ProjectSnapshot $snapshot,
        ?string $root,
        int $revision,
    ): array {
        $files = [];
        foreach ($snapshot->manifest() as $entry) {
            $files[] = [
                'path' => $entry['path'],
                'sha256' => $entry['sha256'],
                'bytes' => $entry['bytes'],
            ];
        }
        $normalizedRoot = $root === null ? null : ProjectSnapshot::normalizePath($root);
        $manifest = [
            'version' => 1,
            'labId' => $labId,
            'projectRevision' => $revision,
            'root' => $normalizedRoot,
            'files' => $files,
            'hash' => $this->manifestHash($normalizedRoot, $files),
            'updatedAt' => time(),
        ];
        $this->writeTreeLocked($labId, $snapshot, $manifest);

        return $manifest;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeTreeLocked(string $labId, ProjectSnapshot $snapshot, array $manifest): void
    {
        $this->ensureRoot();
        $directory = $this->labDir($labId);
        $staging = $this->root . '/.staging-' . $labId . '-' . bin2hex(random_bytes(6));
        if (!mkdir($staging . '/files', 0700, true) && !is_dir($staging . '/files')) {
            throw new HttpException(500, 'Cannot create the project working-copy staging directory.');
        }
        @chmod($staging, 0700);
        try {
            foreach ($snapshot->files() as $path => $contents) {
                $target = $staging . '/files/' . $path;
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
                    throw new HttpException(500, 'Cannot create the project working-copy directory.');
                }
                if (file_put_contents($target, $contents) === false) {
                    throw new HttpException(500, 'Cannot write the project working copy.');
                }
                @chmod($target, 0600);
            }
            $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (file_put_contents($staging . '/' . self::MANIFEST, $manifestJson) === false) {
                throw new HttpException(500, 'Cannot write the project working-copy manifest.');
            }
            @chmod($staging . '/' . self::MANIFEST, 0600);
        } catch (\Throwable $exception) {
            $this->removeDir($staging);
            throw $exception;
        }

        $old = null;
        if (is_dir($directory)) {
            $old = $this->root . '/.old-' . $labId . '-' . bin2hex(random_bytes(6));
            if (!@rename($directory, $old)) {
                $this->removeDir($staging);
                throw new HttpException(500, 'Cannot replace the stored project working copy.');
            }
        }
        if (!@rename($staging, $directory)) {
            if ($old !== null) {
                @rename($old, $directory);
            }
            $this->removeDir($staging);
            throw new HttpException(500, 'Cannot install the stored project working copy.');
        }
        @chmod($directory, 0700);
        if ($old !== null) {
            $this->removeDir($old);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readManifestFile(string $directory): ?array
    {
        $path = $directory . '/' . self::MANIFEST;
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($path), true, 32);
        if (!is_array($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public static function snapshotHash(ProjectSnapshot $snapshot, ?string $root): string
    {
        $files = [];
        foreach ($snapshot->manifest() as $entry) {
            $files[] = [
                'path' => $entry['path'],
                'sha256' => $entry['sha256'],
                'bytes' => $entry['bytes'],
            ];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return hash('sha256', json_encode(['root' => $root, 'files' => $files], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array{path: string, sha256: string, bytes: int}> $files
     */
    private function manifestHash(?string $root, array $files): string
    {
        $sorted = $files;
        usort($sorted, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return hash('sha256', json_encode(['root' => $root, 'files' => $sorted], JSON_THROW_ON_ERROR));
    }

    private function assertLabId(string $labId): void
    {
        if (preg_match(self::LAB_PATTERN, $labId) !== 1) {
            throw new HttpException(422, 'Invalid lab id for a project working copy.');
        }
    }

    private function labDir(string $labId): string
    {
        return $this->root . '/' . $labId;
    }

    private function lockPath(string $labId): string
    {
        return $this->root . '/.lock-' . $labId;
    }

    /**
     * @return resource
     */
    private function lock(string $labId): mixed
    {
        $this->ensureRoot();
        $handle = @fopen($this->lockPath($labId), 'c');
        if ($handle === false) {
            throw new HttpException(500, 'Cannot lock the project working-copy store.');
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new HttpException(500, 'Cannot lock the project working-copy store.');
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private function unlock(mixed $handle): void
    {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }

    private function ensureRoot(): void
    {
        if (!is_dir($this->root) && !mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new HttpException(500, 'Cannot create the project working-copy store.');
        }
        @chmod($this->root, 0700);
    }

    private function removeDir(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink()
                ? @rmdir($item->getPathname())
                : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }


    private static function inside(string $path, string $parent): bool
    {
        $path = rtrim($path, '/');
        $parent = rtrim($parent, '/');

        return $parent !== '' && ($path === $parent || str_starts_with($path, $parent . '/'));
    }
}
