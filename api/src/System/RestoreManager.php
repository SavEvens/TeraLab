<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\System;

use PDO;
use RuntimeException;
use Throwable;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Bootstrap;
use TeraLab\Api\Database\DatabaseFile;
use TeraLab\Api\Database\DatabaseGuard;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Database\ProcessLock;
use TeraLab\Api\Image\ImageUsageLock;

final class RestoreManager
{
    /** Hard ceiling for a staged database file; matches the highest backup setting. */
    public const MAX_DATABASE_BYTES = 10737418240;

    public const JOURNAL_COMMIT_KEY = 'restore_journal_committed';

    private const PENDING_FILE = 'pending';
    private const DATABASE_FILE = 'database.sdb';

    public static function applyPending(Config $config): void
    {
        $root = RestoreJournal::restoreRoot($config);
        $pending = is_file($root . '/' . self::PENDING_FILE);
        $workDirs = is_dir($root) ? (glob($root . '/.work-*') ?: []) : [];
        if (!$pending && $workDirs === []) {
            return;
        }

        $databaseHandle = DatabaseGuard::acquireExclusive($config);
        try {
            (new ImageUsageLock($config))->withShared(static function () use ($config): void {
                ProcessLock::withLock(self::restoreLockPath($config), true, static function () use ($config): void {
                    self::recoverIncompleteLocked($config);
                    if (is_file(RestoreJournal::restoreRoot($config) . '/' . self::PENDING_FILE)) {
                        self::applyPendingLocked($config);
                    }
                });
            });
        } finally {
            DatabaseGuard::release($databaseHandle);
        }
    }

    public static function restoreLockPath(Config $config): string
    {
        return RestoreJournal::restoreRoot($config) . '/.lock';
    }

    /**
     * Recover interrupted publications while the caller holds the restore
     * lock (used by a new restore before it stages anything).
     */
    public static function recoverInterrupted(Config $config): void
    {
        self::recoverIncompleteLocked($config);
    }

    private static function applyPendingLocked(Config $config): void
    {
        $root = RestoreJournal::restoreRoot($config);
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Cannot create the restore staging directory.');
        }
        @chmod($root, 0700);
        $pendingPath = $root . '/' . self::PENDING_FILE;
        $stagedPath = $root . '/' . self::DATABASE_FILE;

        // The staging area holds a full copy of the database: keep it and the
        // staged artifacts owner-only even if an older install left them loose.
        @chmod($pendingPath, 0600);
        if (is_file($stagedPath)) {
            @chmod($stagedPath, 0600);
        }

        $workDir = null;
        $backupPath = null;
        $hadOldDatabase = is_file($config->dbPath);
        $replacementStarted = false;
        $committed = false;
        $prepared = null;

        try {
            $contents = @file_get_contents($pendingPath);
            if ($contents === false) {
                throw new RuntimeException('Cannot read the pending restore descriptor.');
            }
            $descriptor = self::parseDescriptor($contents);
            $operation = $descriptor['operation'];
            if ($operation !== null) {
                $workDir = RestoreJournal::workDirectory($config, $operation);
                if (!is_dir($workDir)) {
                    throw new RuntimeException('The restore journal for the pending operation is missing.');
                }
                $journal = RestoreJournal::loadJournal($workDir);
                if (is_array($journal) && ($journal['phase'] ?? null) === 'committed') {
                    self::cleanupCommitted($config, $workDir, $pendingPath, $stagedPath);

                    return;
                }
            }

            if (!is_file($stagedPath)) {
                throw new RuntimeException('The staged restore database is missing.');
            }
            $size = filesize($stagedPath);
            if ($size === false || $size <= 0 || $size > self::MAX_DATABASE_BYTES) {
                throw new RuntimeException('The staged restore database exceeds the size limit.');
            }
            if ($descriptor['bytes'] !== null && $descriptor['bytes'] !== $size) {
                throw new RuntimeException('The staged restore database does not match its descriptor.');
            }
            if ($descriptor['sha256'] !== null) {
                $hash = hash_file('sha256', $stagedPath);
                if ($hash === false || !hash_equals($descriptor['sha256'], $hash)) {
                    throw new RuntimeException('The staged restore database does not match its descriptor.');
                }
            }

            // Validate and apply supported migrations on the private staged copy
            // before touching the live database.
            DatabaseFile::prepare($stagedPath, $config->migrationsDir());

            if ($hadOldDatabase) {
                $backupPath = self::snapshotDatabase($config);
            }
            if ($workDir !== null) {
                $journal = new RestoreJournal($config, $workDir, $operation, []);
                $journal->markPhase('database');
            }

            $prepared = self::prepareInstalledFile($config->dbPath, $stagedPath);
            foreach (['-wal', '-shm'] as $suffix) {
                $sidecar = $config->dbPath . $suffix;
                if ((is_file($sidecar) || is_link($sidecar)) && !@unlink($sidecar)) {
                    throw new RuntimeException('Cannot clear the old database sidecar before restore.');
                }
            }
            if (!@rename($prepared, $config->dbPath)) {
                throw new RuntimeException('Cannot install the restored database.');
            }
            $prepared = null;
            $replacementStarted = true;
            @chmod($config->dbPath, 0600);

            DatabaseFile::assertCurrent($config->dbPath, $config->migrationsDir());

            $live = new PDO('sqlite:' . $config->dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $live->exec('PRAGMA busy_timeout = 15000');
            (new Bootstrap($config, new Migrator($live, $config->migrationsDir())))->refreshMarker();
            $live = null;

            if ($workDir !== null) {
                $journal = new RestoreJournal($config, $workDir, $operation, []);
                $journal->markPhase('committed');
            }
            $committed = true;
            self::cleanupCommitted($config, $workDir, $pendingPath, $stagedPath);
        } catch (Throwable $exception) {
            if ($prepared !== null && (is_file($prepared) || is_link($prepared))) {
                @unlink($prepared);
            }
            if ($committed) {
                throw $exception instanceof RuntimeException
                    ? $exception
                    : new RuntimeException($exception->getMessage(), 0, $exception);
            }
            if ($replacementStarted) {
                try {
                    if ($hadOldDatabase && $backupPath !== null) {
                        self::restoreSnapshot($backupPath, $config->dbPath);
                    } elseif (!$hadOldDatabase) {
                        @unlink($config->dbPath);
                    }
                } catch (Throwable) {
                    // Preserve the original failure; the pre-restore snapshot
                    // remains next to the database for manual recovery.
                }
            }
            if ($workDir !== null && is_dir($workDir)) {
                try {
                    RestoreJournal::recoverWorkDirectory($config, $workDir);
                } catch (Throwable) {
                    // Quarantine keeps the journal and backups for manual recovery.
                }
            }
            try {
                self::quarantine($config, $workDir);
            } catch (Throwable) {
                // Do not hide the original failure if quarantine itself fails.
            }
            throw $exception instanceof RuntimeException
                ? $exception
                : new RuntimeException($exception->getMessage(), 0, $exception);
        }
    }

    private static function cleanupCommitted(
        Config $config,
        ?string $workDir,
        string $pendingPath,
        string $stagedPath,
    ): void {
        if (!@unlink($pendingPath) && is_file($pendingPath)) {
            throw new RuntimeException('Cannot clear the pending restore descriptor.');
        }
        if (!@unlink($stagedPath) && is_file($stagedPath)) {
            throw new RuntimeException('Cannot clear the staged restore database.');
        }
        if ($workDir !== null) {
            RestoreJournal::removeWorkDirectory($workDir);
        }
        $stagedLock = dirname($stagedPath) . '/.' . basename($stagedPath) . '.migrate.lock';
        if (is_file($stagedLock)) {
            @unlink($stagedLock);
        }
    }

    /**
     * Roll back interrupted filesystem publications and discard stale work
     * directories while leaving any valid pending operation untouched.
     */
    private static function recoverIncompleteLocked(Config $config): void
    {
        $root = RestoreJournal::restoreRoot($config);
        $pendingPath = $root . '/' . self::PENDING_FILE;
        $pendingOperation = null;
        if (is_file($pendingPath)) {
            $contents = @file_get_contents($pendingPath);
            if (is_string($contents)) {
                try {
                    $pendingOperation = self::parseDescriptor($contents)['operation'];
                } catch (Throwable) {
                    $pendingOperation = null;
                }
            }
        }
        $directories = is_dir($root) ? (glob($root . '/.work-*') ?: []) : [];
        foreach ($directories as $workDir) {
            if (!is_dir($workDir) || is_link($workDir)) {
                continue;
            }
            $operation = substr(basename($workDir), strlen('.work-'));
            if ($pendingOperation !== null && $pendingOperation === $operation) {
                continue;
            }
            $journal = RestoreJournal::loadJournal($workDir);
            if ($journal === null) {
                RestoreJournal::removeWorkDirectory($workDir);
                continue;
            }
            $phase = is_string($journal['phase'] ?? null) ? $journal['phase'] : '';
            if ($phase === 'committed') {
                RestoreJournal::removeWorkDirectory($workDir);
                continue;
            }
            if ($phase === 'committing' && self::journalCommittedInDatabase($config, $operation)) {
                RestoreJournal::removeWorkDirectory($workDir);
                continue;
            }
            RestoreJournal::recoverWorkDirectory($config, $workDir);
            if (in_array($phase, ['database', 'pending'], true) && !is_file($pendingPath)) {
                $database = $root . '/' . self::DATABASE_FILE;
                if (is_file($database) || is_link($database)) {
                    @unlink($database);
                }
            }
            RestoreJournal::removeWorkDirectory($workDir);
        }
    }

    private static function journalCommittedInDatabase(Config $config, string $operation): bool
    {
        if (!is_file($config->dbPath)) {
            return false;
        }
        try {
            $pdo = new PDO('sqlite:' . $config->dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $statement = $pdo->prepare('SELECT value FROM settings WHERE key = :key');
            $statement->execute([':key' => self::JOURNAL_COMMIT_KEY]);
            $value = $statement->fetchColumn();
            $pdo = null;

            return is_string($value) && hash_equals($operation, $value);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{operation: ?string, sha256: ?string, bytes: ?int}
     */
    private static function parseDescriptor(string $contents): array
    {
        $trimmed = trim($contents);
        if ($trimmed === '') {
            throw new RuntimeException('The pending restore descriptor is invalid.');
        }
        if (ctype_digit($trimmed)) {
            return ['operation' => null, 'sha256' => null, 'bytes' => null];
        }
        $decoded = json_decode($trimmed, true, 16);
        if (!is_array($decoded)
            || ($decoded['version'] ?? null) !== 1
            || !is_string($decoded['operation'] ?? null)
            || preg_match('/^[a-f0-9]{8,64}\z/', $decoded['operation']) !== 1
            || !is_string($decoded['database_sha256'] ?? null)
            || preg_match('/^[a-f0-9]{64}\z/', $decoded['database_sha256']) !== 1
            || !is_int($decoded['database_bytes'] ?? null)
            || $decoded['database_bytes'] <= 0
        ) {
            throw new RuntimeException('The pending restore descriptor is invalid.');
        }

        return [
            'operation' => $decoded['operation'],
            'sha256' => $decoded['database_sha256'],
            'bytes' => $decoded['database_bytes'],
        ];
    }

    private static function snapshotDatabase(Config $config): string
    {
        $backup = $config->dbPath . '.pre-restore-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
        try {
            $pdo = new PDO('sqlite:' . $config->dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('VACUUM INTO ' . $pdo->quote($backup));
            $pdo = null;
            clearstatcache(true, $backup);
            if (!is_file($backup) || (filesize($backup) ?: 0) === 0) {
                throw new RuntimeException('The pre-restore snapshot is empty.');
            }
            @chmod($backup, 0600);

            return $backup;
        } catch (Throwable) {
            if (is_file($backup)) {
                @unlink($backup);
            }
        }

        // Fallback for a database SQLite cannot open: preserve the raw files
        // so the previous state remains recoverable.
        RestoreJournal::copyFileExact($config->dbPath, $backup);
        @chmod($backup, 0600);
        foreach (['-wal', '-shm'] as $suffix) {
            $sidecar = $config->dbPath . $suffix;
            if (is_file($sidecar)) {
                RestoreJournal::copyFileExact($sidecar, $backup . $suffix);
                @chmod($backup . $suffix, 0600);
            }
        }

        return $backup;
    }

    private static function restoreSnapshot(string $backup, string $database): void
    {
        $temporary = dirname($database) . '/.' . basename($database) . '.rollback-' . bin2hex(random_bytes(4));
        try {
            RestoreJournal::copyFileExact($backup, $temporary);
            @chmod($temporary, 0600);
            foreach (['-wal', '-shm'] as $suffix) {
                $sidecar = $database . $suffix;
                if ((is_file($sidecar) || is_link($sidecar)) && !@unlink($sidecar)) {
                    throw new RuntimeException('Cannot clear a sidecar while recovering the database.');
                }
            }
            if (!@rename($temporary, $database)) {
                throw new RuntimeException('Cannot restore the previous database.');
            }
            $temporary = null;
            @chmod($database, 0600);
            foreach (['-wal', '-shm'] as $suffix) {
                $backupSidecar = $backup . $suffix;
                if (is_file($backupSidecar)) {
                    RestoreJournal::copyFileExact($backupSidecar, $database . $suffix);
                    @chmod($database . $suffix, 0600);
                }
            }
        } finally {
            if ($temporary !== null && (is_file($temporary) || is_link($temporary))) {
                @unlink($temporary);
            }
        }
    }

    private static function prepareInstalledFile(string $database, string $staged): string
    {
        $temporary = dirname($database) . '/.' . basename($database) . '.restore-' . bin2hex(random_bytes(6));
        try {
            RestoreJournal::copyFileExact($staged, $temporary);
            @chmod($temporary, 0600);
            clearstatcache(true, $temporary);
            if (!is_file($temporary) || (filesize($temporary) ?: 0) === 0) {
                throw new RuntimeException('Cannot prepare the restored database file.');
            }
        } catch (Throwable $exception) {
            if (is_file($temporary) || is_link($temporary)) {
                @unlink($temporary);
            }
            throw $exception;
        }

        return $temporary;
    }

    private static function quarantine(Config $config, ?string $workDir): void
    {
        $root = RestoreJournal::restoreRoot($config);
        $quarantineRoot = $root . '/quarantine';
        if (!is_dir($quarantineRoot) && !@mkdir($quarantineRoot, 0700, true) && !is_dir($quarantineRoot)) {
            throw new RuntimeException('Cannot create the restore quarantine directory.');
        }
        @chmod($quarantineRoot, 0700);
        $target = $quarantineRoot . '/' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
        if (!@mkdir($target, 0700, true) && !is_dir($target)) {
            throw new RuntimeException('Cannot create the restore quarantine area.');
        }
        @chmod($target, 0700);
        foreach ([self::PENDING_FILE, self::DATABASE_FILE] as $name) {
            $source = $root . '/' . $name;
            if ((is_file($source) || is_link($source)) && !@rename($source, $target . '/' . $name)) {
                throw new RuntimeException('Cannot quarantine the invalid restore files.');
            }
        }
        if ($workDir !== null && is_dir($workDir)) {
            if (!@rename($workDir, $target . '/work')) {
                throw new RuntimeException('Cannot quarantine the invalid restore journal.');
            }
        }
    }
}
