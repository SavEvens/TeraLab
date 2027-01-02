<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Validate, identify and migrate a TeraLab SQLite database file.
 *
 * Used on private copies during backup restore (staging and installation) and
 * by tests to verify installed databases.
 */
final class DatabaseFile
{
    private const HEADER = "SQLite format 3\0";

    /** @var list<string> */
    private const BASE_TABLES = [
        'schema_migrations',
        'users',
        'sessions',
        'login_attempts',
        'audit_log',
        'settings',
    ];

    /** @var list<string> */
    private const CURRENT_TABLES = [
        'schema_migrations',
        'users',
        'sessions',
        'login_attempts',
        'audit_log',
        'settings',
        'images',
        'permissions',
        'lab_locks',
        'jobs',
        'lab_snapshots',
        'api_tokens',
        'ai_builtin_mcp_tokens',
        'user_ai_settings',
        'ai_session_secrets',
        'ai_generation_proposals',
        'ai_providers',
        'ai_provider_sequence',
        'ai_provider_lan_approvals',
    ];

    /**
     * Validate SQLite integrity and the TeraLab schema/migration prefix
     * without changing the file.
     */
    public static function validate(string $path, string $migrationsDir): void
    {
        $pdo = self::open($path);
        try {
            self::assertIntegrity($pdo, $path);
            self::assertTables($pdo, self::BASE_TABLES);
            $known = self::migrationVersions($migrationsDir);
            $applied = self::appliedVersions($pdo);
            if ($applied === []) {
                throw new RuntimeException('The backup database is not a supported TeraLab database.');
            }
            foreach ($applied as $version) {
                if (!in_array($version, $known, true)) {
                    throw new RuntimeException(
                        'The backup database uses a newer or unsupported migration history.'
                    );
                }
            }
            if (array_slice($known, 0, count($applied)) !== $applied) {
                throw new RuntimeException('The backup database has an unsupported TeraLab migration history.');
            }
        } finally {
            $pdo = null;
        }
    }

    /**
     * Validate a private copy, apply supported migrations, and verify it is
     * current before it can be used.
     */
    public static function prepare(string $path, string $migrationsDir): void
    {
        self::validate($path, $migrationsDir);
        $pdo = self::open($path);
        try {
            $pdo->exec('PRAGMA foreign_keys = ON');
            (new Migrator($pdo, $migrationsDir))->migrate();
        } finally {
            $pdo = null;
        }
        self::assertCurrent($path, $migrationsDir);
    }

    /**
     * Verify an installed database is a valid, fully migrated TeraLab schema.
     */
    public static function assertCurrent(string $path, string $migrationsDir): void
    {
        $pdo = self::open($path);
        try {
            self::assertIntegrity($pdo, $path);
            self::assertTables($pdo, self::CURRENT_TABLES);
            $known = self::migrationVersions($migrationsDir);
            $applied = self::appliedVersions($pdo);
            if ($applied !== $known) {
                throw new RuntimeException('The database schema is not fully migrated.');
            }
        } finally {
            $pdo = null;
        }
    }

    /**
     * @return list<string>
     */
    public static function migrationVersions(string $directory): array
    {
        $files = [];
        foreach (['*.sql', '*.php'] as $pattern) {
            foreach (glob($directory . '/' . $pattern) ?: [] as $file) {
                $files[] = basename($file);
            }
        }
        sort($files);

        return $files;
    }

    private static function open(string $path): PDO
    {
        if (!is_file($path)) {
            throw new RuntimeException('The backup database is missing.');
        }
        $size = filesize($path);
        if ($size === false || $size < 16) {
            throw new RuntimeException('The backup database is not a valid SQLite database.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read the backup database.');
        }
        $header = fread($handle, 16);
        fclose($handle);
        if ($header !== self::HEADER) {
            throw new RuntimeException('The backup database is not a valid SQLite database.');
        }
        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA busy_timeout = 15000');
        } catch (Throwable $exception) {
            throw new RuntimeException('The backup database is not a valid SQLite database.', 0, $exception);
        }

        return $pdo;
    }

    private static function assertIntegrity(PDO $pdo, string $path): void
    {
        try {
            $statement = $pdo->query('PRAGMA integrity_check');
            $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $exception) {
            throw new RuntimeException('The backup database is corrupt or unreadable.', 0, $exception);
        }
        if ($rows !== ['ok']) {
            throw new RuntimeException('The backup database failed SQLite integrity checks.');
        }
    }

    /**
     * @param list<string> $required
     */
    private static function assertTables(PDO $pdo, array $required): void
    {
        $statement = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'");
        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        $tables = [];
        foreach ($rows as $name) {
            if (is_string($name)) {
                $tables[$name] = true;
            }
        }
        foreach ($required as $table) {
            if (!isset($tables[$table])) {
                throw new RuntimeException('The backup database is not a supported TeraLab database.');
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function appliedVersions(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT version FROM schema_migrations');
        $rows = $statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN);
        $versions = [];
        foreach ($rows as $version) {
            if (is_string($version)) {
                $versions[] = $version;
            }
        }
        sort($versions);

        return $versions;
    }
}
