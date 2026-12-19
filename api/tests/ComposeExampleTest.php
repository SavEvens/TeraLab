<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ComposeExampleTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-compose-example-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['iol', 'vpcs'] as $id) {
            file_put_contents(
                $this->config->templatesDir . '/' . $id . '.yaml',
                (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'),
            );
        }
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testComposedV2ExamplePlansWithPrecedenceConfigAndLock(): void
    {
        $directory = dirname(__DIR__, 2) . '/docs/examples/composed-v2';
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            $files[$path] = (string) file_get_contents($file->getPathname());
        }
        self::assertArrayHasKey('lab.yaml', $files);
        self::assertArrayHasKey('teralab.lock.yaml', $files);

        $planner = new PlanService(new TemplateRepository($this->config));
        $plan = $planner->plan(ProjectSnapshot::fromMap($files, 'lab.yaml'));
        self::assertTrue($plan->valid, json_encode(array_map(
            static fn ($diagnostic): array => $diagnostic->toArray(),
            $plan->diagnostics,
        ), JSON_THROW_ON_ERROR));

        // Lab wildcard wins over the root topology's exact selector.
        self::assertSame('10.0.0.1', $plan->variables['R1.ntp_server']);
        self::assertSame('composed-v2', $plan->variables['R2.banner']);
        self::assertSame('10.255.0.0/24', $plan->variables['transit']);
        self::assertCount(1, $plan->allocations);
        self::assertSame('10.255.0.0/24', $plan->allocations[0]['cidr']);
        self::assertTrue($plan->allocations[0]['lock']);
        self::assertSame('lock', $plan->allocations[0]['status']);

        $nodes = $plan->payload['nodes'];
        self::assertCount(2, $nodes);
        self::assertStringContainsString('ntp server 10.0.0.1', (string) $nodes[0]['config']);
        self::assertStringContainsString('ip address 10.255.0.1 255.255.255.0', (string) $nodes[0]['config']);
        self::assertStringContainsString('echo composed-v2', (string) $nodes[1]['config']);
        self::assertContains('teralab.lock.yaml', array_column($plan->manifest, 'path'));
        self::assertArrayHasKey('instance_tree', $plan->composition);
    }

    private function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
