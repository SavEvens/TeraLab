<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use Closure;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Owner-bound temporary staged project upload store.
 *
 * Sessions are stored under the API-configured private staging directory with
 * opaque random IDs. Files are stored as content-addressed blobs addressed by
 * the manifest, never by a user-supplied filesystem path. Completion freezes
 * the manifest into an immutable snapshot; no project validation runs here.
 */
final class ProjectUploadStore
{
    private const ID_PATTERN = '/^[a-f0-9]{32}$/';
    private const SESSION_FILE = 'session.json';
    public const MAX_FILES = ProjectSnapshot::MAX_FILES;
    public const MAX_FILE_BYTES = ProjectSnapshot::MAX_FILE_BYTES;
    public const MAX_TOTAL_BYTES = ProjectSnapshot::MAX_TOTAL_BYTES;

    private readonly string $root;
    private readonly Closure $clock;

    public function __construct(
        private readonly Config $config,
        ?callable $clock = null,
    ) {
        $root = rtrim($config->projectStagingDir, '/');
        if (self::inside($root, $config->labsDir) || self::inside($root, $config->root . '/html')) {
            throw new \RuntimeException('The project upload staging directory must be outside lab storage and web-served directories.');
        }
        $this->root = $root;
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $ownerId): array
    {
        $this->cleanupExpired();
        return $this->withOwnerLock($ownerId, function () use ($ownerId): array {
            $usage = $this->ownerUsage($ownerId);
            $maxSessions = max(1, $this->config->projectUploadMaxSessionsPerOwner);
            if ($usage['sessions'] >= $maxSessions) {
                throw $this->quotaExceeded(
                    'active_sessions',
                    $maxSessions,
                    $usage['sessions'],
                    'Too many active project upload sessions for this account.',
                );
            }
            $this->ensureRoot();
            $id = bin2hex(random_bytes(16));
            $now = $this->now();
            $ttl = max(1, $this->config->projectUploadTtl);
            $session = [
                'version' => 1,
                'id' => $id,
                'owner_id' => $ownerId,
                'created_at' => $now,
                'expires_at' => $now + $ttl,
                'completed_at' => null,
                'manifest_hash' => null,
                'files' => [],
            ];
            $directory = $this->sessionDir($id);
            if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new HttpException(500, 'Cannot create the project upload staging directory.');
            }
            @chmod($directory, 0700);
            if (!mkdir($directory . '/blobs', 0700) && !is_dir($directory . '/blobs')) {
                $this->removeDir($directory);
                throw new HttpException(500, 'Cannot create the project upload blob directory.');
            }
            @chmod($directory . '/blobs', 0700);
            $this->writeSession($directory, $session);

            return $this->summary($session, $directory);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function put(
        string $id,
        string $ownerId,
        string $path,
        string $contents,
        ?string $expectedSha256 = null,
    ): array {
        try {
            $logicalPath = ProjectSnapshot::normalizePath($path);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        try {
            ProjectFilePolicy::assertTextFile($logicalPath, $contents);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        if (strlen($contents) > self::MAX_FILE_BYTES) {
            throw new HttpException(413, 'A project file may be at most 10 MB.');
        }
        $sha = hash('sha256', $contents);
        if ($expectedSha256 !== null && $expectedSha256 !== '') {
            $expected = strtolower(trim($expectedSha256));
            if (preg_match('/^[a-f0-9]{64}\z/', $expected) !== 1) {
                throw new HttpException(422, 'The SHA-256 header must be 64 hexadecimal characters.');
            }
            if (!hash_equals($expected, $sha)) {
                throw new HttpException(422, 'The uploaded file does not match the supplied SHA-256.');
            }
        }

        return $this->withOwnerLock($ownerId, fn (): array => $this->locked($id, $ownerId, function (array $session, string $directory) use ($ownerId, $logicalPath, $contents, $sha): array {
            if ($session['completed_at'] !== null) {
                throw new HttpException(409, 'The project upload is complete and frozen.');
            }
            $files = is_array($session['files'] ?? null) ? $session['files'] : [];
            $bytes = strlen($contents);
            if (isset($files[$logicalPath])) {
                $existing = $files[$logicalPath];
                if (!is_array($existing)) {
                    throw new HttpException(500, 'The project upload manifest is invalid.');
                }
                if ((string) ($existing['sha256'] ?? '') !== $sha || (int) ($existing['bytes'] ?? -1) !== $bytes) {
                    throw new HttpException(409, 'The project path already exists with different content.');
                }
                return [[
                    'path' => $logicalPath,
                    'sha256' => $sha,
                    'bytes' => $bytes,
                    'file_count' => count($files),
                    'total_bytes' => $this->totalBytes($files),
                    'idempotent' => true,
                ], null];
            }
            try {
                ProjectSnapshot::assertNoPrefixConflicts(array_merge(array_keys($files), [$logicalPath]));
            } catch (ComposeException $exception) {
                throw new HttpException(422, $exception->getMessage(), [
                    'code' => 'path_conflict',
                ]);
            }
            $usage = $this->ownerUsage($ownerId);
            $maxOwnerFiles = max(1, $this->config->projectUploadMaxFilesPerOwner);
            $maxOwnerBytes = max(1, $this->config->projectUploadMaxBytesPerOwner);
            if ($usage['files'] + 1 > $maxOwnerFiles) {
                throw $this->quotaExceeded(
                    'files',
                    $maxOwnerFiles,
                    $usage['files'],
                    'Project upload file quota exceeded for this account.',
                );
            }
            if ($usage['bytes'] + $bytes > $maxOwnerBytes) {
                throw $this->quotaExceeded(
                    'bytes',
                    $maxOwnerBytes,
                    $usage['bytes'],
                    'Project upload byte quota exceeded for this account.',
                );
            }
            if (count($files) >= self::MAX_FILES) {
                throw new HttpException(413, 'A project may contain at most ' . self::MAX_FILES . ' files.');
            }
            $total = $this->totalBytes($files) + $bytes;
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new HttpException(413, 'The project source is larger than 10 MB.');
            }
            $blobs = $directory . '/blobs';
            $blob = $blobs . '/' . $sha;
            if (!is_file($blob)) {
                $temporary = $blobs . '/.blob-' . bin2hex(random_bytes(8)) . '.tmp';
                if (file_put_contents($temporary, $contents) === false) {
                    @unlink($temporary);
                    throw new HttpException(500, 'Cannot store the uploaded project file.');
                }
                @chmod($temporary, 0600);
                if (!@rename($temporary, $blob)) {
                    @unlink($temporary);
                    if (!is_file($blob)) {
                        throw new HttpException(500, 'Cannot store the uploaded project file.');
                    }
                }
                @chmod($blob, 0600);
            }
            $files[$logicalPath] = [
                'path' => $logicalPath,
                'sha256' => $sha,
                'bytes' => $bytes,
            ];
            ksort($files);
            $session['files'] = $files;

            return [[
                'path' => $logicalPath,
                'sha256' => $sha,
                'bytes' => $bytes,
                'file_count' => count($files),
                'total_bytes' => $this->totalBytes($files),
                'idempotent' => false,
            ], $session];
        }));
    }

    /**
     * @return array<string, mixed>
     */
    public function inspect(string $id, string $ownerId): array
    {
        return $this->locked($id, $ownerId, fn (array $session, string $directory): array => [$this->summary($session, $directory), null]);
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(string $id, string $ownerId): array
    {
        return $this->locked($id, $ownerId, function (array $session, string $directory): array {
            $files = is_array($session['files'] ?? null) ? $session['files'] : [];
            foreach ($files as $entry) {
                if (!is_array($entry)) {
                    throw new HttpException(422, 'The project upload manifest is invalid.');
                }
                $sha = (string) ($entry['sha256'] ?? '');
                $bytes = (int) ($entry['bytes'] ?? -1);
                $blob = $directory . '/blobs/' . $sha;
                if ($sha === '' || !is_file($blob) || filesize($blob) !== $bytes || hash_file('sha256', $blob) !== $sha) {
                    throw new HttpException(422, 'The project upload manifest failed integrity verification.');
                }
            }
            $updated = null;
            if ($session['completed_at'] === null) {
                $session['completed_at'] = $this->now();
                $session['manifest_hash'] = $this->manifestHash($files);
                $updated = $session;
            }

            return [$this->summary($session, $directory), $updated];
        });
    }

    public function delete(string $id, string $ownerId): void
    {
        $this->withOwnerLock($ownerId, function () use ($id, $ownerId): void {
            $directory = $this->locked($id, $ownerId, static fn (array $session, string $directory): array => [$directory, null]);
            $this->removeDir($directory);
        });
    }

    public function snapshot(string $id, string $ownerId): ProjectSnapshot
    {
        return $this->locked($id, $ownerId, function (array $session, string $directory): array {
            if ($session['completed_at'] === null) {
                throw new HttpException(409, 'The project upload is not complete.');
            }
            return [$this->snapshotFromSession($session, $directory), null];
        });
    }

    public function consume(string $id, string $ownerId): ProjectSnapshot
    {
        return $this->withOwnerLock($ownerId, function () use ($id, $ownerId): ProjectSnapshot {
            $directory = $this->sessionDir($id);
            $snapshot = $this->locked($id, $ownerId, function (array $session, string $directory): array {
                if ($session['completed_at'] === null) {
                    throw new HttpException(409, 'The project upload is not complete.');
                }
                return [$this->snapshotFromSession($session, $directory), null];
            });
            $this->removeDir($directory);

            return $snapshot;
        });
    }

    public function cleanupExpired(): int
    {
        if (!is_dir($this->root)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($this->root . '/*') ?: [] as $entry) {
            if (!is_dir($entry) || !preg_match('/^[a-f0-9]{32}$/', basename($entry))) {
                continue;
            }
            $session = $this->readSessionFile($entry);
            if ($session === null || (int) ($session['expires_at'] ?? 0) < $this->now()) {
                $this->removeDir($entry);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @return array<string, int>
     */
    public function limits(): array
    {
        return [
            'maxFiles' => self::MAX_FILES,
            'maxFileBytes' => self::MAX_FILE_BYTES,
            'maxTotalBytes' => self::MAX_TOTAL_BYTES,
            'maxOwnerSessions' => max(1, $this->config->projectUploadMaxSessionsPerOwner),
            'maxOwnerFiles' => max(1, $this->config->projectUploadMaxFilesPerOwner),
            'maxOwnerBytes' => max(1, $this->config->projectUploadMaxBytesPerOwner),
        ];
    }

    /**
     * @param array<string, mixed> $session
     */
    private function snapshotFromSession(array $session, string $directory): ProjectSnapshot
    {
        $files = [];
        foreach (($session['files'] ?? []) as $entry) {
            if (!is_array($entry)) {
                throw new HttpException(500, 'The project upload manifest is invalid.');
            }
            $path = (string) ($entry['path'] ?? '');
            $sha = (string) ($entry['sha256'] ?? '');
            $bytes = (int) ($entry['bytes'] ?? -1);
            $blob = $directory . '/blobs/' . $sha;
            if ($sha === '' || !is_file($blob) || filesize($blob) !== $bytes || hash_file('sha256', $blob) !== $sha) {
                throw new HttpException(422, 'The project upload manifest failed integrity verification.');
            }
            $contents = file_get_contents($blob);
            if ($contents === false) {
                throw new HttpException(500, 'Cannot read the staged project file.');
            }
            $files[$path] = $contents;
        }
        try {
            return ProjectSnapshot::fromMap($files);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
    }

    /**
     * @param callable(array<string, mixed>, string): array{0: mixed, 1: ?array<string, mixed>} $callback
     */
    private function locked(string $id, string $ownerId, callable $callback): mixed
    {
        $this->assertId($id);
        $directory = $this->sessionDir($id);
        if (!is_dir($directory)) {
            throw new HttpException(404, 'Project upload not found.');
        }
        $lockPath = $directory . '/.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new HttpException(404, 'Project upload not found.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new HttpException(500, 'Cannot lock the project upload.');
            }
            $session = $this->readSessionFile($directory);
            if ($session === null) {
                throw new HttpException(404, 'Project upload not found.');
            }
            if ((int) ($session['expires_at'] ?? 0) >= $this->now()) {
                if (!hash_equals((string) ($session['owner_id'] ?? ''), $ownerId)) {
                    throw new HttpException(403, 'You do not have access to this project upload.');
                }
                [$result, $updated] = $callback($session, $directory);
                if ($updated !== null) {
                    $this->writeSession($directory, $updated);
                }
                return $result;
            }
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
        $this->removeDir($directory);
        throw new HttpException(410, 'The project upload has expired.');
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function summary(array $session, string $directory): array
    {
        $files = [];
        foreach (($session['files'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $files[] = [
                'path' => (string) ($entry['path'] ?? ''),
                'sha256' => (string) ($entry['sha256'] ?? ''),
                'bytes' => (int) ($entry['bytes'] ?? 0),
            ];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $total = 0;
        foreach ($files as $file) {
            $total += $file['bytes'];
        }
        $completed = $session['completed_at'] !== null;
        $rootCandidates = [];
        if ($completed) {
            $map = [];
            foreach ($files as $file) {
                $contents = @file_get_contents($directory . '/blobs/' . $file['sha256']);
                if ($contents !== false) {
                    $map[$file['path']] = $contents;
                }
            }
            $rootCandidates = ProjectSnapshot::labRootCandidatesInFiles($map);
        }

        return [
            'id' => (string) ($session['id'] ?? ''),
            'completed' => $completed,
            'frozen' => $completed,
            'created_at' => (int) ($session['created_at'] ?? 0),
            'expires_at' => (int) ($session['expires_at'] ?? 0),
            'expiresAt' => gmdate('c', (int) ($session['expires_at'] ?? 0)),
            'completed_at' => $session['completed_at'] !== null ? (int) $session['completed_at'] : null,
            'limits' => $this->limits(),
            'files' => $files,
            'file_count' => count($files),
            'bytes' => $total,
            'rootCandidates' => $rootCandidates,
            'manifest_hash' => $session['manifest_hash'] ?? null,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $files
     */
    private function manifestHash(array $files): string
    {
        ksort($files);
        $canonical = [];
        foreach ($files as $path => $entry) {
            $canonical[] = [(string) $path, (string) ($entry['sha256'] ?? ''), (int) ($entry['bytes'] ?? 0)];
        }

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $files
     */
    private function totalBytes(array $files): int
    {
        $total = 0;
        foreach ($files as $entry) {
            if (is_array($entry)) {
                $total += (int) ($entry['bytes'] ?? 0);
            }
        }

        return $total;
    }

    /**
     * @return array{sessions: int, files: int, bytes: int}
     */
    private function ownerUsage(string $ownerId): array
    {
        $sessions = 0;
        $filesCount = 0;
        $bytes = 0;
        $now = $this->now();
        foreach (glob($this->root . '/*') ?: [] as $entry) {
            if (!is_dir($entry) || preg_match('/^[a-f0-9]{32}$/', basename($entry)) !== 1) {
                continue;
            }
            $session = $this->readSessionFile($entry);
            if ($session === null || (string) ($session['owner_id'] ?? '') !== $ownerId) {
                continue;
            }
            if ((int) ($session['expires_at'] ?? 0) < $now) {
                continue;
            }
            $sessions++;
            $sessionFiles = is_array($session['files'] ?? null) ? $session['files'] : [];
            $filesCount += count($sessionFiles);
            foreach ($sessionFiles as $file) {
                if (is_array($file)) {
                    $bytes += max(0, (int) ($file['bytes'] ?? 0));
                }
            }
        }

        return ['sessions' => $sessions, 'files' => $filesCount, 'bytes' => $bytes];
    }

    private function withOwnerLock(string $ownerId, callable $callback): mixed
    {
        $this->ensureRoot();
        $path = $this->root . '/.owner-lock-' . hash('sha256', $ownerId);
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new HttpException(500, 'Cannot lock the project upload quota.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new HttpException(500, 'Cannot lock the project upload quota.');
            }

            return $callback();
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
            @chmod($path, 0600);
        }
    }

    private function quotaExceeded(string $quota, int $limit, int $current, string $message): HttpException
    {
        return new HttpException(429, $message, [
            'code' => 'project_upload_quota_exceeded',
            'quota' => $quota,
            'limit' => $limit,
            'current' => $current,
        ]);
    }

    private function assertId(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new HttpException(404, 'Project upload not found.');
        }
    }

    private function sessionDir(string $id): string
    {
        return $this->root . '/' . $id;
    }

    private function ensureRoot(): void
    {
        if (!is_dir($this->root) && !mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw new HttpException(500, 'Cannot create the project upload staging directory.');
        }
        @chmod($this->root, 0700);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readSessionFile(string $directory): ?array
    {
        $path = $directory . '/' . self::SESSION_FILE;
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

    /**
     * @param array<string, mixed> $session
     */
    private function writeSession(string $directory, array $session): void
    {
        $temporary = $directory . '/.session-' . bin2hex(random_bytes(8)) . '.tmp';
        $json = json_encode($session, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($temporary, $json) === false) {
            @unlink($temporary);
            throw new HttpException(500, 'Cannot save the project upload session.');
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $directory . '/' . self::SESSION_FILE)) {
            @unlink($temporary);
            throw new HttpException(500, 'Cannot save the project upload session.');
        }
        @chmod($directory . '/' . self::SESSION_FILE, 0600);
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

    private function now(): int
    {
        return (int) ($this->clock)();
    }


    private static function inside(string $path, string $parent): bool
    {
        $path = rtrim($path, '/');
        $parent = rtrim($parent, '/');

        return $parent !== '' && ($path === $parent || str_starts_with($path, $parent . '/'));
    }
}
