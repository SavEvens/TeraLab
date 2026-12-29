<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Database;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use TeraLab\Api\Config;

final class Database
{
    private const WAL_SETUP_TIMEOUT_SECONDS = 15.0;

    private const WAL_RETRY_BASE_USEC = 10000;

    private const WAL_RETRY_MAX_USEC = 50000;

    private ?PDO $pdo = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $directory = dirname($this->config->dbPath);
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create the database directory.');
            }
            // mkdir() is filtered by the process umask; pin the mode so a
            // permissive umask cannot leave the data directory writable.
            @chmod($directory, 0750);
        }

        // Hold the shared guard before opening any handle so an exclusive
        // restore replacement waits for this request to finish.
        DatabaseGuard::holdShared($this->config);

        // The database, its WAL and its shared-memory index must be readable
        // only by the API identity. Pin the umask while SQLite creates files
        // and then chmod explicitly so the guarantee does not depend on the
        // service umask.
        $previousUmask = umask(0077);
        try {
            $this->prepareSidecarFiles();
            $pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 15000');
            $this->restrictDatabaseFiles();
            $this->enableWal($pdo);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $this->restrictDatabaseFiles();
        } finally {
            umask($previousUmask);
        }

        $this->pdo = $pdo;

        return $pdo;
    }

    /**
     * Enable WAL mode with a bounded busy retry and recheck.
     *
     * SQLite can report SQLITE_BUSY immediately while concurrent first-boot
     * workers switch the journal mode, even when the connection has a busy
     * timeout. Retry a bounded number of times, recheck the actual mode after
     * each busy result, and fail clearly if WAL cannot be established.
     */
    private function enableWal(PDO $pdo): void
    {
        $deadline = microtime(true) + self::WAL_SETUP_TIMEOUT_SECONDS;
        $attempt = 0;
        $lastError = 'SQLite did not report WAL mode.';
        while (true) {
            $attempt++;
            try {
                $statement = $pdo->query('PRAGMA journal_mode = WAL');
                $mode = $statement === false ? false : $statement->fetchColumn();
                if ($statement instanceof \PDOStatement) {
                    $statement->closeCursor();
                }
                if (is_string($mode) && strcasecmp($mode, 'wal') === 0) {
                    return;
                }
                $lastError = 'SQLite reported journal mode ' . (is_string($mode) ? $mode : 'unknown') . '.';
            } catch (PDOException $exception) {
                if (!BusyRetry::isBusy($exception)) {
                    throw $exception;
                }
                $lastError = $exception->getMessage();
            }
            if ($this->currentJournalMode($pdo) === 'wal') {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Timed out enabling SQLite WAL mode: ' . $lastError);
            }
            $delay = min(self::WAL_RETRY_MAX_USEC, self::WAL_RETRY_BASE_USEC * min($attempt, 5));
            usleep($delay);
        }
    }

    private function currentJournalMode(PDO $pdo): ?string
    {
        try {
            $statement = $pdo->query('PRAGMA journal_mode');
            $mode = $statement === false ? false : $statement->fetchColumn();
            if ($statement instanceof \PDOStatement) {
                $statement->closeCursor();
            }

            return is_string($mode) ? strtolower(trim($mode)) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * SQLite creates the -wal/-shm files on the first write transaction and
     * removes them when the last connection closes. Creating them ahead of
     * time with owner-only permissions stops SQLite from falling back to its
     * 0644 default when it recreates them later.
     */
    private function prepareSidecarFiles(): void
    {
        foreach (['-wal', '-shm'] as $suffix) {
            $sidecar = $this->config->dbPath . $suffix;
            clearstatcache(true, $sidecar);
            if (!file_exists($sidecar) && @touch($sidecar)) {
                @chmod($sidecar, 0600);
            }
        }
    }

    private function restrictDatabaseFiles(): void
    {
        @chmod($this->config->dbPath, 0600);
        foreach (['-wal', '-shm'] as $suffix) {
            // chmod() on a missing sidecar is harmless; @ keeps a first
            // connection (or a read-only database) from raising a warning.
            @chmod($this->config->dbPath . $suffix, 0600);
        }
    }
}
