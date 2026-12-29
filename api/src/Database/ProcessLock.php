<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Database;

use RuntimeException;

/**
 * Cross-process advisory lock based on flock(2).
 *
 * Lock files are never unlinked while they may be waited on: unlinking a lock
 * inode allows a new process to create a different inode and bypass a waiter.
 */
final class ProcessLock
{
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    /**
     * @return resource
     */
    public static function acquire(
        string $path,
        bool $exclusive,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): mixed {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the lock directory.');
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the lock file.');
        }
        @chmod($path, 0600);
        $operation = ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB;
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (true) {
            if (@flock($handle, $operation)) {
                return $handle;
            }
            if (microtime(true) >= $deadline) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
                throw new RuntimeException('Timed out waiting for the lock ' . basename($path) . '.');
            }
            usleep(10000);
        }
    }

    /**
     * @param resource $handle
     */
    public static function release(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withLock(
        string $path,
        bool $exclusive,
        callable $callback,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): mixed {
        $handle = self::acquire($path, $exclusive, $timeoutSeconds);
        try {
            return $callback();
        } finally {
            self::release($handle);
        }
    }
}
