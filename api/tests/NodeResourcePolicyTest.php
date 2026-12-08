<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;
use TeraLab\Api\Labs\NodeResourcePolicy;

final class NodeResourcePolicyTest extends TestCase
{
    public function testOmittedAndIntegerFormValuesUseTheSharedDefaultAndBounds(): void
    {
        self::assertSame(512, NodeResourcePolicy::ram(null, '1'));
        self::assertSame(64, NodeResourcePolicy::ram(64, '1'));
        self::assertSame(131072, NodeResourcePolicy::ram(131072, '1'));
        self::assertSame(512, NodeResourcePolicy::ram('512', '1'));
        self::assertSame(64, NodeResourcePolicy::ram(' 64 ', '1'));
        self::assertSame(8192, NodeResourcePolicy::ram(8192, '1', 'dynamips'));
    }

    public function testInvalidValuesAreRejectedWithFieldNodeSpecificDetails(): void
    {
        foreach ([0, '0', 63, '-1', 1.5, '512.5', 'abc', true, false, 131073, 1048576, []] as $value) {
            try {
                NodeResourcePolicy::ram($value, 'R1', 'qemu');
                self::fail('expected a 422 for ' . var_export($value, true));
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
                self::assertStringContainsString('Node "R1" ram', $exception->getMessage());
                self::assertSame('ram', $exception->details['field']);
                self::assertSame('R1', $exception->details['node']);
                self::assertSame(LabLimits::MIN_RAM_MB, $exception->details['min']);
                self::assertSame(LabLimits::MAX_RAM_MB, $exception->details['max']);
                self::assertSame(LabLimits::DEFAULT_RAM_MB, $exception->details['default']);
            }
        }
    }

    /**
     * @return iterable<string, array{0: int|string, 1: string}>
     */
    public static function rejectedRamValues(): iterable
    {
        yield 'below the minimum' => [63, 'qemu'];
        yield 'above the qemu maximum' => [131073, 'qemu'];
        yield 'above the dynamips maximum' => [8193, 'dynamips'];
        yield 'negative integer-form string' => ['-1', 'qemu'];
    }

    #[DataProvider('rejectedRamValues')]
    public function testOutOfRangeErrorsNameTheRejectedValue(int|string $value, string $type): void
    {
        try {
            NodeResourcePolicy::ram($value, 'R1', $type);
            self::fail('expected a 422 for ' . var_export($value, true));
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString(
                (string) $value . ' is not a valid RAM value',
                $exception->getMessage(),
            );
            self::assertStringNotContainsString('0 is not a valid RAM value', $exception->getMessage());
        }
    }

    public function testDynamipsUsesTheTighterMaximum(): void
    {
        self::assertSame(8192, NodeResourcePolicy::ram(8192, 'D1', 'dynamips'));
        self::assertSame(8193, NodeResourcePolicy::ram(8193, 'Q1', 'qemu'));
        try {
            NodeResourcePolicy::ram(8193, 'D1', 'dynamips');
            self::fail('Dynamips 8193 MiB must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(LabLimits::MAX_DYNAMIPS_RAM_MB, $exception->details['max']);
            self::assertStringContainsString('8192', $exception->getMessage());
        }
    }

    public function testAnnotationTypesAreOutsideEngineRamEnforcement(): void
    {
        self::assertFalse(NodeResourcePolicy::isEngineType('text'));
        self::assertFalse(NodeResourcePolicy::isEngineType(' picture '));
        self::assertTrue(NodeResourcePolicy::isEngineType('qemu'));
        self::assertTrue(NodeResourcePolicy::isEngineType('dynamips'));

        self::assertSame(0, NodeResourcePolicy::ram(0, 'N1', 'text'));
        self::assertSame(131073, NodeResourcePolicy::ram(131073, 'N2', 'picture'));
        self::assertSame(512, NodeResourcePolicy::ram(null, 'N3', 'text'));
    }
}
