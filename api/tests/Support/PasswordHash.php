<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests\Support;

/**
 * Reuse one real Argon2id hash per fixed fixture password in a PHPUnit process.
 *
 * Tests that seed a user directly only need a valid, verifiable product hash;
 * generating a fresh hash for the same fixed password in every test setup adds
 * no coverage. Product password hashing and verification stay untouched, and
 * tests that exercise hashing, rehashing, or rate limiting still go through the
 * real product paths.
 */
final class PasswordHash
{
    /** @var array<string, string> */
    private static array $cache = [];

    /**
     * @param array{memory_cost?: int, time_cost?: int, threads?: int} $options
     */
    public static function forFixture(string $password, array $options = []): string
    {
        $key = $password . "\0" . serialize($options);
        $cached = self::$cache[$key] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $hash = password_hash($password, PASSWORD_ARGON2ID, $options);
        self::$cache[$key] = $hash;
        return $hash;
    }
}
