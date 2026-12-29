<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Image\AgentImageInventory;

final class AgentImageInventoryTest extends TestCase
{
    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function invalidImagePaths(): iterable
    {
        yield 'relative file name' => ['relative.qcow2'];
        yield 'dot relative' => ['./relative.qcow2'];
        yield 'parent relative' => ['../escape.qcow2'];
        yield 'absolute traversal' => ['/var/lib/teralab/images/../escape.qcow2'];
        yield 'empty segment' => ['/var/lib//teralab/images/a.qcow2'];
        yield 'trailing slash' => ['/var/lib/teralab/images/qemu/a/'];
        yield 'root only' => ['/'];
        yield 'nul byte' => ["/var/lib/teralab/images/a.qcow2\0tail"];
        yield 'newline' => ["/var/lib/teralab/images/a.qcow2\n"];
        yield 'windows path' => ['C:\\images\\a.qcow2'];
        yield 'backslash in absolute path' => ['/var/lib/teralab\\images\\a.qcow2'];
        yield 'non-string' => [42];
        yield 'empty string' => [''];
    }

    #[DataProvider('invalidImagePaths')]
    public function testRejectsInvalidActiveImagePaths(mixed $path): void
    {
        $inventory = new AgentImageInventory();
        $status = [
            'image_inventory_version' => 1,
            'nodes' => [[
                'id' => 'n1',
                'state' => 'running',
                'images' => [$path],
            ]],
        ];

        try {
            $inventory->activePaths($status);
            self::fail('invalid active image path must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->status);
        }
    }

    public function testPreservesNoHostImageEnginesAndStoppedPaths(): void
    {
        $inventory = new AgentImageInventory();
        $status = [
            'image_inventory_version' => 1,
            'nodes' => [
                ['id' => 'docker-1', 'state' => 'running', 'images' => []],
                ['id' => 'vpcs-1', 'state' => 'running', 'images' => []],
                [
                    'id' => 'stopped-qemu',
                    'state' => 'stopped',
                    'images' => ['/var/lib/teralab/images/qemu/stopped.qcow2'],
                ],
                [
                    'id' => 'running-qemu',
                    'state' => 'running',
                    'images' => [
                        '/var/lib/teralab/images/qemu/disk.qcow2',
                        '/var/lib/teralab/images/iso/boot.iso',
                    ],
                ],
            ],
        ];

        self::assertSame([
            '/var/lib/teralab/images/qemu/disk.qcow2',
            '/var/lib/teralab/images/iso/boot.iso',
        ], $inventory->activePaths($status));
    }
}
