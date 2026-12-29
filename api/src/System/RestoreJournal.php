<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\System;

use RuntimeException;
use TeraLab\Api\Config;

/**
 * Journal and reversible backups for filesystem publications of a restore.
 *
 * The complete publication plan and backups are written before any live file
 * is touched; each publication is atomic (temp file + rename) and recorded in
 * a small progress log so an interrupted restore can be rolled back from the
 * journal on the next request.
 */
final class RestoreJournal
{
    public const JOURNAL_FILE = 'journal.json';
    public const PROGRESS_FILE = 'progress.log';

    private string $journalPath;
    private string $progressPath;

    /** @var array<string, mixed>|null */
    private ?array $journal = null;

    /** @var list<int> */
    private array $modified = [];

    /** @var array<string, mixed> */
    private array $projectLocks = [];

    /**
     * @param list<array{root: string, relative: string, source: string, mode: int}> $publications
     */
    public function __construct(
        private readonly Config $config,
        private readonly string $workDir,
        private readonly string $operation,
        private readonly array $publications,
    ) {
        $this->journalPath = $workDir . '/' . self::JOURNAL_FILE;
        $this->progressPath = $workDir . '/' . self::PROGRESS_FILE;
    }

    public function __destruct()
    {
        $this->releaseProjectLocks();
    }

    public function releaseProjectLocks(): void
    {
        foreach ($this->projectLocks as $handle) {
            if (is_resource($handle)) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        }
        $this->projectLocks = [];
    }

    public static function restoreRoot(Config $config): string
    {
        return rtrim($config->dataDir, '/') . '/restore';
    }

    public static function workDirectory(Config $config, string $operation): string
    {
        return self::restoreRoot($config) . '/.work-' . $operation;
    }

    public static function createWorkDirectory(Config $config, string $operation): string
    {
        $root = self::restoreRoot($config);
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Cannot create the restore staging directory.');
        }
        @chmod($root, 0700);
        $work = self::workDirectory($config, $operation);
        if (!@mkdir($work, 0700, true) && !is_dir($work)) {
            throw new RuntimeException('Cannot create a restore operation directory.');
        }
        @chmod($work, 0700);

        return $work;
    }

    /**
     * Prepare backups and write the complete journal before modifying anything
     * on disk.
     */
    public function prepare(): void
    {
        if (!is_dir($this->workDir)) {
            throw new RuntimeException('The restore operation directory is missing.');
        }
        $normalized = [];
        /** @var array<string, true> $seenTargets */
        $seenTargets = [];
        /** @var list<string> $projectLabs */
        $projectLabs = [];
        foreach ($this->publications as $index => $publication) {
            $root = $publication['root'];
            $relative = self::assertRelative($publication['relative']);
            $this->assertRoot($root);
            $labId = self::assertTargetRelative($root, $relative);
            if ($labId !== '') {
                $projectLabs[] = $labId;
            }
            $source = $publication['source'];
            if (!self::isInside($source, $this->workDir) || !is_file($source) || is_link($source)) {
                throw new RuntimeException('A staged restore file is missing or unsafe.');
            }
            $key = $root . '/' . $relative;
            if (isset($seenTargets[$key])) {
                throw new RuntimeException('The restore plan publishes the same file twice.');
            }
            $seenTargets[$key] = true;
            $normalized[] = [
                'index' => $index,
                'root' => $root,
                'relative' => $relative,
                'source' => $source,
                'mode' => $publication['mode'] & 0777,
            ];
        }

        $targets = [];
        $createdDirs = [];
        /** @var array<string, true> $seenDirs */
        $seenDirs = [];
        try {
            $this->projectLocks = self::acquireProjectLocks($this->config, $projectLabs);
            foreach ($normalized as $publication) {
                $index = $publication['index'];
                $root = $publication['root'];
                $relative = $publication['relative'];
                $target = $this->targetPath($root, $relative);
                $existed = false;
                $backup = null;
                $mode = $publication['mode'];
                if (is_link($target)) {
                    throw new RuntimeException('A restore target must not be a symbolic link.');
                }
                if (file_exists($target)) {
                    if (!is_file($target)) {
                        throw new RuntimeException('A restore target is not a regular file.');
                    }
                    $backup = 'backup-' . $index;
                    self::copyFileExact($target, $this->workDir . '/' . $backup);
                    @chmod($this->workDir . '/' . $backup, 0600);
                    $permissions = fileperms($target);
                    $mode = $permissions === false ? $mode : ($permissions & 0777);
                    $existed = true;
                }
                $targets[] = [
                    'root' => $root,
                    'relative' => $relative,
                    'existed' => $existed,
                    'backup' => $backup,
                    'mode' => $mode,
                ];
                $parent = dirname($relative);
                if ($parent !== '.' && $parent !== '') {
                    $current = '';
                    foreach (explode('/', $parent) as $segment) {
                        $current = $current === '' ? $segment : $current . '/' . $segment;
                        $dirKey = $root . '/' . $current;
                        if (isset($seenDirs[$dirKey])) {
                            continue;
                        }
                        if (!file_exists($this->targetPath($root, $current))) {
                            $seenDirs[$dirKey] = true;
                            $createdDirs[] = ['root' => $root, 'relative' => $current];
                        }
                    }
                }
            }
            $this->journal = [
                'version' => 1,
                'operation' => $this->operation,
                'phase' => 'publishing',
                'targets' => $targets,
                'created_dirs' => $createdDirs,
            ];
            $this->writeJournal();
        } catch (\Throwable $exception) {
            $this->releaseProjectLocks();
            throw $exception;
        }
    }

    public function markPhase(string $phase): void
    {
        if ($this->journal === null) {
            $loaded = self::loadJournal($this->workDir);
            if ($loaded === null) {
                throw new RuntimeException('The restore journal is missing.');
            }
            $this->journal = $loaded;
        }
        $this->journal['phase'] = $phase;
        $this->writeJournal();
    }

    public function publish(): void
    {
        if ($this->journal === null) {
            throw new RuntimeException('An unprepared restore journal cannot publish files.');
        }
        /** @var list<array{root: string, relative: string, existed: bool, backup: ?string, mode: int}> $targets */
        $targets = $this->journal['targets'] ?? [];
        if (count($targets) !== count($this->publications)) {
            throw new RuntimeException('The restore journal does not match the restore plan.');
        }
        foreach ($this->publications as $index => $publication) {
            $this->appendProgress('attempt ' . $index . "\n");
            $target = $targets[$index];
            $root = $publication['root'];
            $relative = self::assertRelative($publication['relative']);
            $this->ensureParentDirectories($root, $relative);
            $targetPath = $this->targetPath($root, $relative);
            $temporary = dirname($targetPath) . '/.restore-' . bin2hex(random_bytes(6));
            try {
                self::copyFileExact($publication['source'], $temporary);
                @chmod($temporary, $target['mode'] & 0777);
                if (!@rename($temporary, $targetPath)) {
                    @unlink($temporary);
                    throw new RuntimeException('Cannot publish a restored file.');
                }
            } catch (\Throwable $exception) {
                if (is_file($temporary) || is_link($temporary)) {
                    @unlink($temporary);
                }
                throw $exception;
            }
            $this->modified[] = $index;
            $this->appendProgress('done ' . $index . "\n");
        }
    }

    /**
     * Roll back the files published by this instance before a later failure.
     */
    public function rollbackPublished(): void
    {
        if ($this->journal === null) {
            return;
        }
        $targets = self::validatedTargets($this->journal['targets'] ?? null);
        $createdDirs = self::validatedDirs($this->journal['created_dirs'] ?? []);
        self::rollbackTargets($this->config, $this->workDir, $targets, $this->modified, $createdDirs);
    }

    /**
     * Recover an interrupted publication from its journal and progress log.
     */
    public static function recoverWorkDirectory(Config $config, string $workDir): void
    {
        $journal = self::loadJournal($workDir);
        if ($journal === null) {
            return;
        }
        $attempted = self::attemptedIndices($workDir . '/' . self::PROGRESS_FILE);
        $targets = self::validatedTargets($journal['targets'] ?? null);
        $createdDirs = self::validatedDirs($journal['created_dirs'] ?? []);
        if ($attempted === []) {
            return;
        }
        $projectLabs = [];
        foreach ($attempted as $index) {
            if (isset($targets[$index]) && $targets[$index]['root'] === 'projects') {
                $segments = explode('/', $targets[$index]['relative']);
                $projectLabs[] = $segments[0];
            }
        }
        $locks = self::acquireProjectLocks($config, $projectLabs);
        try {
            self::rollbackTargets($config, $workDir, $targets, $attempted, $createdDirs);
        } finally {
            self::releaseLockHandles($locks);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function loadJournal(string $workDir): ?array
    {
        $path = $workDir . '/' . self::JOURNAL_FILE;
        if (!is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read the restore journal.');
        }
        $decoded = json_decode($contents, true, 32);
        if (!is_array($decoded)) {
            throw new RuntimeException('The restore journal is invalid.');
        }

        return $decoded;
    }

    public static function removeWorkDirectory(string $workDir): void
    {
        self::removeTree($workDir);
    }

    public static function removeTree(string $directory): void
    {
        if (is_link($directory)) {
            @unlink($directory);

            return;
        }
        if (!is_dir($directory)) {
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

    /**
     * @param list<array{root: string, relative: string, existed: bool, backup: ?string, mode: int}> $targets
     * @param list<int> $indices
     * @param list<array{root: string, relative: string}> $createdDirs
     */
    private static function rollbackTargets(
        Config $config,
        string $workDir,
        array $targets,
        array $indices,
        array $createdDirs,
    ): void {
        $unique = [];
        foreach ($indices as $index) {
            if ($index >= 0 && $index < count($targets)) {
                $unique[$index] = true;
            }
        }
        $ordered = array_keys($unique);
        rsort($ordered);
        foreach ($ordered as $index) {
            $target = $targets[$index];
            $path = self::targetPathFor($config, $target['root'], $target['relative']);
            if ($target['existed']) {
                $backup = $target['backup'];
                if (!is_string($backup) || !is_file($workDir . '/' . $backup)) {
                    throw new RuntimeException('A restore backup is missing; cannot roll back safely.');
                }
                self::ensureDirectory(dirname($path), 0770);
                $temporary = dirname($path) . '/.restore-rollback-' . bin2hex(random_bytes(6));
                try {
                    self::copyFileExact($workDir . '/' . $backup, $temporary);
                    @chmod($temporary, $target['mode'] & 0777);
                    if (!@rename($temporary, $path)) {
                        @unlink($temporary);
                        throw new RuntimeException('Cannot restore a file during rollback.');
                    }
                } catch (\Throwable $exception) {
                    if (is_file($temporary) || is_link($temporary)) {
                        @unlink($temporary);
                    }
                    throw $exception;
                }
            } elseif (is_link($path) || is_file($path)) {
                if (!@unlink($path)) {
                    throw new RuntimeException('Cannot remove a partially published restore file.');
                }
            }
        }
        usort($createdDirs, static fn (array $a, array $b): int =>
            substr_count($b['relative'], '/') <=> substr_count($a['relative'], '/'));
        foreach ($createdDirs as $directory) {
            $path = self::targetPathFor($config, $directory['root'], $directory['relative']);
            if (is_dir($path) && !is_link($path)) {
                @rmdir($path);
            }
        }
    }

    /**
     * @return list<int>
     */
    private static function attemptedIndices(string $progressPath): array
    {
        if (!is_file($progressPath)) {
            return [];
        }
        $lines = @file($progressPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('Cannot read the restore progress log.');
        }
        $indices = [];
        foreach ($lines as $line) {
            if (preg_match('/^(?:attempt|done) ([0-9]+)$/', trim($line), $matches) === 1) {
                $indices[(int) $matches[1]] = true;
            }
        }
        $result = array_keys($indices);
        sort($result);

        return $result;
    }

    /**
     * @return list<array{root: string, relative: string, existed: bool, backup: ?string, mode: int}>
     */
    private static function validatedTargets(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new RuntimeException('The restore journal targets are invalid.');
        }
        $targets = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)
                || !is_string($entry['root'] ?? null)
                || !is_string($entry['relative'] ?? null)
                || !is_bool($entry['existed'] ?? null)
                || !is_int($entry['mode'] ?? null)
            ) {
                throw new RuntimeException('The restore journal targets are invalid.');
            }
            $root = $entry['root'];
            self::assertRoot($root);
            $relative = self::assertRelative($entry['relative']);
            self::assertTargetRelative($root, $relative);
            $backup = $entry['backup'] ?? null;
            if ($backup !== null && (!is_string($backup) || preg_match('/^backup-[0-9]+\z/', $backup) !== 1)) {
                throw new RuntimeException('The restore journal backup name is invalid.');
            }
            if ($entry['existed'] === true && $backup === null) {
                throw new RuntimeException('The restore journal is missing a backup reference.');
            }
            $targets[] = [
                'root' => $root,
                'relative' => $relative,
                'existed' => $entry['existed'],
                'backup' => $backup,
                'mode' => $entry['mode'],
            ];
        }

        return $targets;
    }

    /**
     * @return list<array{root: string, relative: string}>
     */
    private static function validatedDirs(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new RuntimeException('The restore journal directories are invalid.');
        }
        $dirs = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || !is_string($entry['root'] ?? null) || !is_string($entry['relative'] ?? null)) {
                throw new RuntimeException('The restore journal directories are invalid.');
            }
            $root = $entry['root'];
            self::assertRoot($root);
            $relative = self::assertRelative($entry['relative']);
            if ($root === 'projects'
                && preg_match('#^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}(?:/[A-Za-z0-9_.-]+)*\z#', $relative) !== 1
            ) {
                throw new RuntimeException('The restore journal directory path is invalid.');
            }
            $dirs[] = [
                'root' => $root,
                'relative' => $relative,
            ];
        }

        return $dirs;
    }

    private function writeJournal(): void
    {
        if ($this->journal === null) {
            throw new RuntimeException('No restore journal to write.');
        }
        $payload = json_encode($this->journal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $temporary = $this->workDir . '/' . self::JOURNAL_FILE . '.' . bin2hex(random_bytes(4));
        self::writeFileExact($temporary, $payload, 0600);
        if (!@rename($temporary, $this->journalPath)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot publish the restore journal.');
        }
    }

    private function appendProgress(string $line): void
    {
        $handle = @fopen($this->progressPath, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the restore progress log.');
        }
        try {
            $offset = 0;
            $length = strlen($line);
            while ($offset < $length) {
                $written = @fwrite($handle, substr($line, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Cannot write the restore progress log.');
                }
                $offset += $written;
            }
            if (!@fflush($handle)) {
                throw new RuntimeException('Cannot flush the restore progress log.');
            }
        } finally {
            if (!@fclose($handle)) {
                throw new RuntimeException('Cannot close the restore progress log.');
            }
        }
    }

    private function ensureParentDirectories(string $root, string $relative): void
    {
        $mode = $root === 'projects' ? 0700 : 0770;
        self::ensureDirectory($this->rootPath($root), $mode);
        $parent = dirname($relative);
        if ($parent === '.' || $parent === '') {
            return;
        }
        $current = $this->rootPath($root);
        foreach (explode('/', $parent) as $segment) {
            $current .= '/' . $segment;
            if (is_link($current)) {
                throw new RuntimeException('A restore directory must not be a symbolic link.');
            }
            if (file_exists($current) && !is_dir($current)) {
                throw new RuntimeException('A restore path component is not a directory.');
            }
            if (!is_dir($current) && !@mkdir($current, $mode) && !is_dir($current)) {
                throw new RuntimeException('Cannot create a restore directory.');
            }
            @chmod($current, $mode);
        }
    }

    private static function ensureDirectory(string $path, int $mode): void
    {
        if (is_link($path)) {
            throw new RuntimeException('A restore directory must not be a symbolic link.');
        }
        if (is_dir($path)) {
            return;
        }
        if (file_exists($path)) {
            throw new RuntimeException('A restore path component is not a directory.');
        }
        if (!@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create a restore directory.');
        }
        @chmod($path, $mode);
    }

    private static function assertRoot(string $root): void
    {
        if (!in_array($root, ['labs', 'templates', 'projects'], true)) {
            throw new RuntimeException('The restore target root is invalid.');
        }
    }

    private function rootPath(string $root): string
    {
        return match ($root) {
            'labs' => $this->config->labsDir,
            'templates' => $this->config->templatesDir,
            'projects' => $this->config->projectStoreDir,
            default => throw new RuntimeException('The restore target root is invalid.'),
        };
    }

    private function targetPath(string $root, string $relative): string
    {
        return self::targetPathFor($this->config, $root, $relative);
    }

    private static function targetPathFor(Config $config, string $root, string $relative): string
    {
        $base = match ($root) {
            'labs' => $config->labsDir,
            'templates' => $config->templatesDir,
            'projects' => $config->projectStoreDir,
            default => throw new RuntimeException('The restore target root is invalid.'),
        };

        return rtrim($base, '/') . '/' . $relative;
    }

    /**
     * Validate a target path for its root and return the project lab id when
     * the target belongs to the project working-copy store.
     */
    private static function assertTargetRelative(string $root, string $relative): string
    {
        if ($root === 'projects') {
            if (preg_match(
                '#^([A-Za-z0-9][A-Za-z0-9_.-]{0,63})/(?:manifest\.json|files/.+)\z#',
                $relative,
                $matches
            ) !== 1) {
                throw new RuntimeException('The restore project target path is invalid.');
            }

            return $matches[1];
        }

        return '';
    }

    /**
     * @param list<string> $labIds
     * @return array<string, mixed>
     */
    private static function acquireProjectLocks(Config $config, array $labIds): array
    {
        $labIds = array_values(array_unique($labIds));
        sort($labIds);
        if ($labIds === []) {
            return [];
        }
        $root = rtrim($config->projectStoreDir, '/');
        if (is_link($root)) {
            throw new RuntimeException('The project working-copy store must not be a symbolic link.');
        }
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Cannot create the project working-copy store.');
        }
        @chmod($root, 0700);
        $locks = [];
        try {
            foreach ($labIds as $labId) {
                $path = $root . '/.lock-' . $labId;
                if (is_link($path)) {
                    throw new RuntimeException('A project working-copy lock path is unsafe.');
                }
                $handle = @fopen($path, 'c');
                if ($handle === false) {
                    throw new RuntimeException('Cannot lock the project working-copy store.');
                }
                $deadline = microtime(true) + 30.0;
                while (!@flock($handle, LOCK_EX | LOCK_NB)) {
                    if (microtime(true) >= $deadline) {
                        @fclose($handle);
                        throw new RuntimeException('Timed out waiting for a project working-copy lock.');
                    }
                    usleep(10000);
                }
                $locks[$path] = $handle;
            }
        } catch (\Throwable $exception) {
            self::releaseLockHandles($locks);
            throw $exception;
        }

        return $locks;
    }

    /**
     * @param array<string, mixed> $locks
     */
    private static function releaseLockHandles(array $locks): void
    {
        foreach ($locks as $handle) {
            if (is_resource($handle)) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        }
    }

    private static function assertRelative(string $relative): string
    {
        if ($relative === ''
            || str_contains($relative, "\0")
            || str_contains($relative, '\\')
            || str_starts_with($relative, '/')
            || str_ends_with($relative, '/')
        ) {
            throw new RuntimeException('The restore target path is unsafe.');
        }
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('The restore target path is unsafe.');
            }
        }

        return $relative;
    }

    private static function isInside(string $path, string $directory): bool
    {
        $realDirectory = realpath($directory);
        $realPath = realpath($path);
        if ($realDirectory === false || $realPath === false) {
            return false;
        }

        return str_starts_with($realPath, rtrim($realDirectory, '/') . '/');
    }

    public static function copyFileExact(string $source, string $destination): void
    {
        $input = @fopen($source, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot read a restore file.');
        }
        try {
            $output = @fopen($destination, 'wb');
            if ($output === false) {
                throw new RuntimeException('Cannot write a restore file.');
            }
            try {
                while (!feof($input)) {
                    $chunk = @fread($input, 65536);
                    if ($chunk === false) {
                        throw new RuntimeException('Cannot read a restore file.');
                    }
                    if ($chunk === '') {
                        if (!feof($input)) {
                            throw new RuntimeException('Short read while copying a restore file.');
                        }
                        break;
                    }
                    self::writeChunk($output, $chunk);
                }
                if (!@fflush($output)) {
                    throw new RuntimeException('Cannot flush a restore file.');
                }
            } finally {
                if (!@fclose($output)) {
                    throw new RuntimeException('Cannot close a restore file.');
                }
            }
        } finally {
            if (!@fclose($input)) {
                throw new RuntimeException('Cannot close a restore source file.');
            }
        }
    }

    public static function writeFileExact(string $path, string $contents, int $mode): void
    {
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot write a restore journal file.');
        }
        $offset = 0;
        $length = strlen($contents);
        try {
            while ($offset < $length) {
                $written = @fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Cannot write a restore journal file.');
                }
                $offset += $written;
            }
            if (!@fflush($handle)) {
                throw new RuntimeException('Cannot flush a restore journal file.');
            }
        } finally {
            if (!@fclose($handle)) {
                throw new RuntimeException('Cannot close a restore journal file.');
            }
        }
        @chmod($path, $mode);
    }

    /**
     * @param resource $handle
     */
    private static function writeChunk(mixed $handle, string $chunk): void
    {
        $offset = 0;
        $length = strlen($chunk);
        while ($offset < $length) {
            $written = @fwrite($handle, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Short write while copying a restore file.');
            }
            $offset += $written;
        }
    }
}
