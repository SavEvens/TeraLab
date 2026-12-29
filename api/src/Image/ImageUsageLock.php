<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Image;

use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Cross-process reader/writer lock coordinating image deletion with new use.
 *
 * Deletion takes the exclusive lock around its final reference check and the
 * store removal. Lab mutations and node starts that introduce a new use take
 * the shared lock for the same interval so a new reference cannot slip in
 * between the last check and the unlink.
 */
final class ImageUsageLock
{
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    /** @var array<string, array{handle: resource, depth: int, mode: int}> */
    private static array $held = [];

    public function __construct(private readonly Config $config)
    {
    }

    public function path(): string
    {
        return rtrim($this->config->dataDir, '/\\') . '/locks/image-usage.lock';
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withShared(callable $callback, float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS): mixed
    {
        return $this->withMode(LOCK_SH, $callback, $timeoutSeconds);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withExclusive(callable $callback, float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS): mixed
    {
        return $this->withMode(LOCK_EX, $callback, $timeoutSeconds);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withMode(int $mode, callable $callback, float $timeoutSeconds): mixed
    {
        $path = $this->path();
        if (isset(self::$held[$path])) {
            $held = self::$held[$path];
            if ($held['mode'] === $mode || ($held['mode'] === LOCK_EX && $mode === LOCK_SH)) {
                self::$held[$path]['depth']++;
                try {
                    return $callback();
                } finally {
                    self::$held[$path]['depth']--;
                }
            }
            throw new HttpException(503, 'Cannot upgrade the image usage lock in place.');
        }

        $handle = $this->acquire($path, $mode, $timeoutSeconds);
        self::$held[$path] = ['handle' => $handle, 'depth' => 1, 'mode' => $mode];
        try {
            return $callback();
        } finally {
            unset(self::$held[$path]);
            $this->release($handle);
        }
    }

    /**
     * @return resource
     */
    private function acquire(string $path, int $mode, float $timeoutSeconds): mixed
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new HttpException(503, 'Cannot create the image usage lock directory.');
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            throw new HttpException(503, 'Cannot open the image usage lock file.');
        }
        @chmod($path, 0600);
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);
        while (true) {
            if (@flock($handle, $mode | LOCK_NB)) {
                return $handle;
            }
            if (microtime(true) >= $deadline) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
                throw new HttpException(409, 'The image store is busy; retry the image deletion.');
            }
            usleep(10000);
        }
    }

    /**
     * @param resource $handle
     */
    private function release(mixed $handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }
}
