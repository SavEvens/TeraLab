<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\Compose\InterfaceGrammar;

final class InterfaceGrammarTest extends TestCase
{
    public function testSlottedInterfacesPreserveAliasesWithinSupportedRange(): void
    {
        $grammar = new InterfaceGrammar();

        foreach ([
            'e0/0' => 0,
            'e0/3' => 3,
            'e1/0' => 4,
            'e0/4' => 4,
            'e0/7' => 7,
            'e1/4' => 8,
            'e4/0' => 16,
            'e63/3' => 255,
            'e0/255' => 255,
            'ethernet0/0' => 0,
            'Ethernet1/2' => 6,
        ] as $name => $expected) {
            self::assertSame($expected, $grammar->portIndex($name), $name);
        }

        foreach ([
            'e63/4',
            'e64/0',
            'e255/255',
            'e256/0',
            'e0/256',
            'ethernet64/0',
        ] as $name) {
            self::assertNull($grammar->portIndex($name), $name);
        }

        foreach ([['eth255', 255], ['e255', 255], ['ethernet255', 255], ['255', 255]] as [$name, $expected]) {
            self::assertSame($expected, $grammar->portIndex($name), $name);
        }
        foreach (['eth256', 'e256', 'ethernet256', '256', 'e-1', 'e0/-1'] as $name) {
            self::assertNull($grammar->portIndex($name), $name);
        }
    }

    public function testSlottedAliasResolutionIsControlledAndReportsNormalization(): void
    {
        $grammar = new InterfaceGrammar();

        foreach (['e0/4' => 4, 'e1/4' => 8, 'e0/255' => 255] as $name => $expected) {
            self::assertSame($expected, $grammar->resolvePort('R1', $name), $name);
            self::assertSame($expected, $grammar->normalizedSlottedAliasIndex($name), $name);
        }
        foreach (['e0/3', 'e1/0', 'e4/0', 'e0/0'] as $name) {
            self::assertNull($grammar->normalizedSlottedAliasIndex($name), $name);
        }
        foreach (['e64/0', 'e255/255'] as $name) {
            try {
                $grammar->resolvePort('R1', $name);
                self::fail('out-of-range interface must be rejected: ' . $name);
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $name);
                self::assertStringContainsString('cannot be parsed', $exception->getMessage(), $name);
            }
        }
    }

    public function testInterfaceNamesInvertToTheirPortIndexWithinRange(): void
    {
        $grammar = new InterfaceGrammar();

        for ($index = 0; $index <= 255; $index++) {
            foreach (['iol' => 'iol', 'vpcs' => 'vpcs', 'qemu' => 'qemu'] as $kind) {
                $name = $grammar->interfaceName($kind, $index);
                self::assertSame($index, $grammar->portIndex($name), $kind . ' ' . $name);
            }
        }
    }
}
