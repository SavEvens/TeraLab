<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use Closure;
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

    private ?Closure $beforeSwap;

    /**
     * @param callable(): void|null $beforeSwap internal failpoint used by tests
     *        to simulate a filesystem swap failure after the caller commit
     */
    public function __construct(private readonly Config $config, ?callable $beforeSwap = null)
    {
        $root = rtrim($config->projectStoreDir, '/');
        if (self::inside($root, $config->labsDir) || self::inside($root, $config->root . '/html')) {
            throw new \RuntimeException('The project working-copy store must be outside lab storage and web-served directories.');
        }
        $this->root = $root;
        $this->beforeSwap = $beforeSwap !== null ? Closure::fromCallable($beforeSwap) : null;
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
            $existing = $this->readValidatedManifest($this->labDir($labId), $labId);
            $current = $existing === null ? 0 : (int) ($existing['projectRevision'] ?? 0);
            if ($expectedProjectRevision !== null && $expectedProjectRevision !== $current) {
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
     * Replace the working copy only after a caller-supplied commit succeeds.
     *
     * The expected project revision is checked while holding the store lock,
     * the new tree is staged before commit, and a commit/swap failure invokes
     * the compensation callback so the caller can restore its prior lab file.
     * This keeps the .unl and working copy aligned under concurrent saves.
     *
     * @param callable(array<string, mixed>): mixed $commit receives the manifest
     * @param callable(): void $rollback compensation for a failed commit/swap
     * @return array<string, mixed>
     */
    public function replaceTransactional(
        string $labId,
        ProjectSnapshot $snapshot,
        ?string $root,
        ?int $expectedProjectRevision,
        callable $commit,
        callable $rollback,
    ): array {
        $this->assertLabId($labId);
        $lock = $this->lock($labId);
        $staging = null;
        $committed = false;
        try {
            $existing = $this->readValidatedManifest($this->labDir($labId), $labId);
            $current = $existing === null ? 0 : (int) ($existing['projectRevision'] ?? 0);
            if ($expectedProjectRevision !== null && $expectedProjectRevision !== $current) {
                throw new HttpException(409, 'The project was modified by another session.', [
                    'projectRevision' => $current,
                ]);
            }
            $manifest = $this->manifestForSnapshot($labId, $snapshot, $root ?? $snapshot->root(), $current + 1);
            $staging = $this->stageTree($labId, $snapshot, $manifest);
            $committed = true;
            $commit($manifest);
            $this->swapStagedTree($labId, $staging);
            $staging = null;

            return $manifest;
        } catch (\Throwable $exception) {
            if ($staging !== null) {
                $this->removeDir($staging);
            }
            if ($committed) {
                $rollback();
            }
            throw $exception;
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
        return $this->readValidatedManifest($this->labDir($labId), $labId);
    }

    /**
     * @return array{snapshot: ProjectSnapshot, manifest: array<string, mixed>}
     */
    public function load(string $labId, ?int $expectedProjectRevision = null): array
    {
        $this->assertLabId($labId);
        $directory = $this->labDir($labId);
        $manifest = $this->readValidatedManifest($directory, $labId);
        if ($manifest === null) {
            throw new HttpException(404, 'No stored project working copy exists for this lab.');
        }
        $revision = (int) ($manifest['projectRevision'] ?? 0);
        if ($expectedProjectRevision !== null && $expectedProjectRevision !== $revision) {
            throw new HttpException(409, 'The project was modified by another session.', [
                'projectRevision' => $revision,
            ]);
        }
        $filesRoot = realpath($directory . '/files');
        if ($filesRoot === false) {
            throw new HttpException(500, 'The stored project working copy is incomplete or corrupt.');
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
            $real = realpath($file);
            if ($path === ''
                || $sha === ''
                || $real === false
                || !str_starts_with($real, $filesRoot . DIRECTORY_SEPARATOR)
                || !is_file($real)
                || !is_readable($real)
                || filesize($real) !== $bytes
                || hash_file('sha256', $real) !== $sha
            ) {
                throw new HttpException(500, 'The stored project working copy is incomplete or corrupt.');
            }
            $contents = file_get_contents($real);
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
            $this->readValidatedManifest($this->labDir($toLabId), $toLabId);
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
            $staging = $this->stageTree($toLabId, $source['snapshot'], $toManifest);
            try {
                $this->swapStagedTree($toLabId, $staging);
            } catch (\Throwable $exception) {
                $this->removeDir($staging);
                throw $exception;
            }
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
            $current = $this->readValidatedManifest($this->labDir($labId), $labId);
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
        $manifest = $this->manifestForSnapshot($labId, $snapshot, $root, $revision);
        $staging = $this->stageTree($labId, $snapshot, $manifest);
        try {
            $this->swapStagedTree($labId, $staging);
        } catch (\Throwable $exception) {
            $this->removeDir($staging);
            throw $exception;
        }

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    private function manifestForSnapshot(
        string $labId,
        ProjectSnapshot $snapshot,
        ?string $root,
        int $revision,
    ): array {
        try {
            ProjectSnapshot::assertNoPrefixConflicts(array_keys($snapshot->files()));
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        $files = [];
        foreach ($snapshot->manifest() as $entry) {
            $files[] = [
                'path' => $entry['path'],
                'sha256' => $entry['sha256'],
                'bytes' => $entry['bytes'],
            ];
        }
        $normalizedRoot = $root === null ? null : ProjectSnapshot::normalizePath($root);

        return [
            'version' => 1,
            'labId' => $labId,
            'projectRevision' => $revision,
            'root' => $normalizedRoot,
            'files' => $files,
            'hash' => self::manifestHash($normalizedRoot, $files),
            'updatedAt' => time(),
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function stageTree(string $labId, ProjectSnapshot $snapshot, array $manifest): string
    {
        $this->ensureRoot();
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

        return $staging;
    }

    private function swapStagedTree(string $labId, string $staging): void
    {
        if ($this->beforeSwap !== null) {
            ($this->beforeSwap)();
        }
        $directory = $this->labDir($labId);
        $old = null;
        if (is_dir($directory)) {
            $old = $this->root . '/.old-' . $labId . '-' . bin2hex(random_bytes(6));
            if (!@rename($directory, $old)) {
                throw new HttpException(500, 'Cannot replace the stored project working copy.');
            }
        }
        if (!@rename($staging, $directory)) {
            if ($old !== null) {
                @rename($old, $directory);
            }
            throw new HttpException(500, 'Cannot install the stored project working copy.');
        }
        @chmod($directory, 0700);
        if ($old !== null) {
            $this->removeDir($old);
        }
    }

    /**
     * Validate and normalize a persisted manifest without touching files.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    public static function validateManifest(array $manifest, ?string $labId = null): array
    {
        $projectRevision = $manifest['projectRevision'] ?? null;
        if (($manifest['version'] ?? null) !== 1
            || !is_int($projectRevision)
            || $projectRevision < 1
            || !is_string($manifest['labId'] ?? null)
            || $manifest['labId'] === ''
        ) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest is invalid.');
        }
        if ($labId !== null && $manifest['labId'] !== $labId) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest belongs to another lab.');
        }
        $root = $manifest['root'] ?? null;
        if ($root !== null && !is_string($root)) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest root is invalid.');
        }
        if (is_string($root)) {
            try {
                $root = ProjectSnapshot::normalizePath($root);
            } catch (ComposeException) {
                throw ComposeException::error('invalid_manifest', 'The stored project manifest root is unsafe.');
            }
        }
        $files = $manifest['files'] ?? null;
        if (!is_array($files) || $files === [] || !array_is_list($files)) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest file list is invalid.');
        }
        if (count($files) > ProjectSnapshot::MAX_FILES) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest has too many files.');
        }
        $normalizedFiles = [];
        $seen = [];
        $total = 0;
        foreach ($files as $entry) {
            if (!is_array($entry)) {
                throw ComposeException::error('invalid_manifest', 'The stored project manifest contains an invalid file entry.');
            }
            $entryPath = $entry['path'] ?? null;
            $sha = $entry['sha256'] ?? null;
            $bytes = $entry['bytes'] ?? null;
            if (!is_string($entryPath) || !is_string($sha) || preg_match('/^[a-f0-9]{64}\z/', $sha) !== 1
                || !is_int($bytes) || $bytes < 0
            ) {
                throw ComposeException::error('invalid_manifest', 'The stored project manifest contains an invalid file entry.');
            }
            try {
                $path = ProjectSnapshot::normalizePath($entryPath);
            } catch (ComposeException) {
                throw ComposeException::error('invalid_manifest', 'The stored project manifest contains an unsafe file path.');
            }
            if (isset($seen[$path])) {
                throw ComposeException::error('invalid_manifest', 'The stored project manifest contains duplicate file paths.');
            }
            $seen[$path] = true;
            $total += $bytes;
            if ($bytes > ProjectSnapshot::MAX_FILE_BYTES || $total > ProjectSnapshot::MAX_TOTAL_BYTES) {
                throw ComposeException::error('invalid_manifest', 'The stored project manifest exceeds the project limit.');
            }
            $normalizedFiles[] = ['path' => $path, 'sha256' => $sha, 'bytes' => $bytes];
        }
        try {
            ProjectSnapshot::assertNoPrefixConflicts(array_keys($seen));
        } catch (ComposeException) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest contains conflicting paths.');
        }
        $hash = $manifest['hash'] ?? null;
        if (!is_string($hash) || $hash === '') {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest hash is invalid.');
        }
        if (!hash_equals(self::manifestHash($root, $normalizedFiles), $hash)) {
            throw ComposeException::error('invalid_manifest', 'The stored project manifest hash does not match its contents.');
        }

        $normalized = $manifest;
        $normalized['root'] = $root;
        $normalized['files'] = $normalizedFiles;

        return $normalized;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readValidatedManifest(string $directory, string $labId): ?array
    {
        $raw = $this->readManifestFile($directory);
        if ($raw === null) {
            return null;
        }
        try {
            return self::validateManifest($raw, $labId);
        } catch (ComposeException $exception) {
            throw new HttpException(500, $exception->getMessage());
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

        return self::manifestHash($root, $files);
    }

    /**
     * @param list<array{path: string, sha256: string, bytes: int}> $files
     */
    private static function manifestHash(?string $root, array $files): string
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
        if (!is_dir($this->root) && (file_exists($this->root) || (!@mkdir($this->root, 0700, true) && !is_dir($this->root)))) {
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
