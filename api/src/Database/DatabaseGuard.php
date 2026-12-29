<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Database;

use RuntimeException;
use TeraLab\Api\Config;

/**
 * Shared/exclusive guard spanning normal database users and an exclusive
 * database replacement.
 *
 * A request holds a shared guard from before opening its PDO until the request
 * ends; restore installation takes the exclusive guard, so it cannot replace
 * the database under an active connection. A request that already holds the
 * shared guard must not attempt an upgrade: the pending restore is handed to
 * the next request instead.
 */
final class DatabaseGuard
{
    /** @var array<string, mixed> */
    private static array $shared = [];

    public static function lockPath(Config $config): string
    {
        $database = $config->dbPath;

        return dirname($database) . '/.' . basename($database) . '.lock';
    }

    public static function holdShared(Config $config): void
    {
        $path = self::lockPath($config);
        if (isset(self::$shared[$path]) && is_resource(self::$shared[$path])) {
            return;
        }
        self::$shared[$path] = ProcessLock::acquire($path, false);
    }

    /**
     * @return resource
     */
    public static function acquireExclusive(
        Config $config,
        float $timeoutSeconds = ProcessLock::DEFAULT_TIMEOUT_SECONDS,
    ): mixed {
        $path = self::lockPath($config);
        if (isset(self::$shared[$path])) {
            throw new RuntimeException(
                'Cannot replace the database while this process holds a shared database guard.'
            );
        }

        return ProcessLock::acquire($path, true, $timeoutSeconds);
    }

    /**
     * @param resource $handle
     */
    public static function release(mixed $handle): void
    {
        ProcessLock::release($handle);
    }

    /**
     * Release all process-held shared guards. Normal request lifecycle code
     * lets the process release them; this is used by controlled shutdown and
     * tests that simulate the end of a request in the same process.
     */
    public static function releaseShared(): void
    {
        foreach (self::$shared as $handle) {
            ProcessLock::release($handle);
        }
        self::$shared = [];
    }
}
