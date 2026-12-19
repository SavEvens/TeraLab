<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Tests\Support\PasswordHash;

final class PasswordHashTest extends TestCase
{
    public function testFixtureHashIsAReusableRealArgon2idHash(): void
    {
        $first = PasswordHash::forFixture('Reusable-Fixture-Pass-2026!');
        $second = PasswordHash::forFixture('Reusable-Fixture-Pass-2026!');

        self::assertSame($first, $second, 'the fixture hash must be reused in-process');
        self::assertStringStartsWith('$argon2id$', $first);
        self::assertTrue(password_verify('Reusable-Fixture-Pass-2026!', $first));
        self::assertFalse(password_verify('Different-Pass-2026!', $first));

        $other = PasswordHash::forFixture('Other-Fixture-Pass-2026!');
        self::assertNotSame($first, $other);
        self::assertTrue(password_verify('Other-Fixture-Pass-2026!', $other));
    }

    public function testFixtureHashHonoursExplicitProductArgon2idOptions(): void
    {
        $options = [
            'memory_cost' => 65536,
            'time_cost' => 3,
            'threads' => 2,
        ];
        $hash = PasswordHash::forFixture('Product-Options-Pass-2026!', $options);
        $info = password_get_info($hash);

        self::assertSame(PASSWORD_ARGON2ID, $info['algo']);
        self::assertSame(65536, $info['options']['memory_cost'] ?? null);
        self::assertSame(3, $info['options']['time_cost'] ?? null);
        self::assertSame(2, $info['options']['threads'] ?? null);
        self::assertTrue(password_verify('Product-Options-Pass-2026!', $hash));
        self::assertSame(
            $hash,
            PasswordHash::forFixture('Product-Options-Pass-2026!', $options),
        );
    }
}
