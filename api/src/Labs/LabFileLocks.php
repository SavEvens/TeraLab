<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use RuntimeException;

/**
 * Cross-process advisory locks for lab mutations and per-guest quota checks.
 *
 * Lock files live under a stable directory keyed by canonical lab or user id,
 * never beside the replaceable `.unl` inode. They are never unlinked while a
 * waiter may hold the inode. Nested calls in one process reuse the outer
 * handle so already-locked helpers and composed mutations cannot self-deadlock.
 */
final class LabFileLocks
{
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    /** @var array<string, array{handle: resource, depth: int}> */
    private static array $held = [];

    public static function labPath(string $labsDir, string $labId): string
    {
        return self::root($labsDir) . '/.locks/lab-' . hash('sha256', $labId) . '.lock';
    }

    public static function guestPath(string $labsDir, string $userId): string
    {
        return self::root($labsDir) . '/.locks/guest-' . hash('sha256', $userId) . '.lock';
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withLab(
        string $labsDir,
        string $labId,
        callable $callback,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): mixed {
        return self::withPath(self::labPath($labsDir, $labId), $callback, $timeoutSeconds);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withGuest(
        string $labsDir,
        string $userId,
        callable $callback,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ): mixed {
        return self::withPath(self::guestPath($labsDir, $userId), $callback, $timeoutSeconds);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private static function withPath(string $path, callable $callback, float $timeoutSeconds): mixed
    {
        if (isset(self::$held[$path])) {
            self::$held[$path]['depth']++;
            try {
                return $callback();
            } finally {
                self::$held[$path]['depth']--;
            }
        }
        $handle = self::acquire($path, $timeoutSeconds);
        self::$held[$path] = ['handle' => $handle, 'depth' => 1];
        try {
            return $callback();
        } finally {
            unset(self::$held[$path]);
            self::release($handle);
        }
    }

    /**
     * @return resource
     */
    private static function acquire(string $path, float $timeoutSeconds): mixed
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the lab lock directory.');
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the lab lock file.');
        }
        @chmod($path, 0600);
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (true) {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if (microtime(true) >= $deadline) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
                throw new RuntimeException('Timed out waiting for the lab mutation lock.');
            }
            usleep(10000);
        }
    }

    /**
     * @param resource $handle
     */
    private static function release(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    private static function root(string $labsDir): string
    {
        return rtrim($labsDir, '/\\');
    }
}
