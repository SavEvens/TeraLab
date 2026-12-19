<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\LabYamlCompiler;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

/**
 * Byte-level golden guard for schema 1 output around shared leaf extraction.
 *
 * The fixtures were recorded before the reusable compiler leaves were
 * extracted; any change to the compiled payload is a schema 1 regression.
 */
final class LabYamlCompilerGoldenTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private LabYamlCompiler $compiler;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-yaml-golden-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['iol', 'vpcs', 'docker', 'linux'] as $id) {
            $this->template($id, (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'));
        }
        $this->compiler = new LabYamlCompiler(new TemplateRepository($this->config));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testOspfTriangleGoldenPayload(): void
    {
        $this->assertGolden('ospf-triangle');
    }

    public function testMixedIolVpcsGoldenPayload(): void
    {
        $this->assertGolden('mixed-iol-vpcs');
    }

    private function assertGolden(string $name): void
    {
        $sourcePath = __DIR__ . '/fixtures/labs/' . $name . '.yaml';
        $goldenPath = __DIR__ . '/fixtures/golden/' . $name . '.json';
        self::assertFileExists($sourcePath);
        self::assertFileExists($goldenPath);
        $yaml = (string) file_get_contents($sourcePath);
        $golden = json_decode((string) file_get_contents($goldenPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($golden);

        $compiled = $this->compiler->compile($yaml, $name . '.yaml');

        self::assertSame($golden['payload'], $compiled['payload']);
        self::assertSame($golden['counts'], $compiled['counts']);
        self::assertSame($golden['source'], [
            'kind' => $compiled['source']['kind'],
            'name' => $compiled['source']['name'],
            'sha256' => $compiled['source']['sha256'],
        ]);
        // Canonical JSON comparison is the byte-level guard for ordering/types.
        self::assertSame(
            json_encode($golden['payload'], JSON_THROW_ON_ERROR),
            json_encode($compiled['payload'], JSON_THROW_ON_ERROR),
        );
    }

    private function template(string $id, string $yaml): void
    {
        $directory = $this->config->templatesDir;
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        file_put_contents($directory . '/' . $id . '.yaml', $yaml);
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
