<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;

final class ProjectWorkingCopyStoreTest extends TestCase
{
    private string $root;
    private Config $config;
    private ProjectWorkingCopyStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-working-copy-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->store = new ProjectWorkingCopyStore($this->config);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCreateLoadReplaceAndNoHistory(): void
    {
        $v1 = ProjectSnapshot::fromMap([
            'lab.yaml' => "lab v1\n",
            'devices/d1.yaml' => "device v1\n",
        ], 'lab.yaml');
        $manifest = $this->store->create('lab-one', $v1);
        self::assertSame(1, $manifest['projectRevision']);
        self::assertSame('lab-one', $manifest['labId']);
        self::assertSame('lab.yaml', $manifest['root']);
        self::assertCount(2, $manifest['files']);
        $byPath = [];
        foreach ($manifest['files'] as $entry) {
            $byPath[$entry['path']] = $entry['sha256'];
        }
        self::assertSame(hash('sha256', "lab v1\n"), $byPath['lab.yaml']);
        self::assertSame(
            ProjectWorkingCopyStore::snapshotHash($v1, 'lab.yaml'),
            $manifest['hash'],
        );

        $loaded = $this->store->load('lab-one');
        self::assertSame($v1->files(), $loaded['snapshot']->files());
        self::assertSame('lab.yaml', $loaded['snapshot']->root());
        self::assertSame(1, $loaded['manifest']['projectRevision']);

        // Without an expected revision replace succeeds and increments.
        $v2 = ProjectSnapshot::fromMap([
            'lab.yaml' => "lab v2\n",
            'configs/new.cfg' => "new config\n",
        ], 'lab.yaml');
        $replaced = $this->store->replace('lab-one', $v2);
        self::assertSame(2, $replaced['projectRevision']);
        $loaded = $this->store->load('lab-one', 2);
        self::assertSame($v2->files(), $loaded['snapshot']->files());
        // Superseded tree is gone; no source history is kept.
        self::assertFileDoesNotExist($this->config->projectStoreDir . '/lab-one/files/devices/d1.yaml');
        self::assertFileExists($this->config->projectStoreDir . '/lab-one/files/configs/new.cfg');

        // Stale expected revision conflicts.
        try {
            $this->store->replace('lab-one', $v1, 'lab.yaml', 1);
            self::fail('stale project revision must conflict');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
            self::assertSame(2, $exception->details['projectRevision'] ?? null);
        }
        self::assertSame($v2->files(), $this->store->load('lab-one')['snapshot']->files());

        try {
            $this->store->load('lab-one', 1);
            self::fail('stale load must conflict');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
    }

    public function testSaveDeleteFileCopyAndDeleteStore(): void
    {
        $snapshot = ProjectSnapshot::fromMap([
            'lab.yaml' => "lab\n",
            'devices/a.yaml' => "a\n",
        ], 'lab.yaml');
        $this->store->create('lab-a', $snapshot);

        $edited = $this->store->saveFile('lab-a', 'devices/b.yaml', "b\n", 1);
        self::assertSame(2, $edited['projectRevision']);
        self::assertFileExists($this->config->projectStoreDir . '/lab-a/files/devices/b.yaml');
        $loaded = $this->store->load('lab-a');
        self::assertSame("b\n", $loaded['snapshot']->content('devices/b.yaml'));

        $deleted = $this->store->deleteFile('lab-a', 'devices/a.yaml', 2);
        self::assertSame(3, $deleted['projectRevision']);
        self::assertNull($this->store->load('lab-a')['snapshot']->content('devices/a.yaml'));

        try {
            $this->store->saveFile('lab-a', 'devices/c.yaml', "c\n", 2);
            self::fail('stale save must conflict');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }

        $this->store->copy('lab-a', 'lab-b');
        $copy = $this->store->load('lab-b');
        self::assertSame('lab-b', $copy['manifest']['labId']);
        self::assertSame(3, $copy['manifest']['projectRevision']);
        self::assertSame($this->store->load('lab-a')['snapshot']->files(), $copy['snapshot']->files());

        $this->store->deleteForLab('lab-a');
        self::assertNull($this->store->manifest('lab-a'));
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab-a');
        self::assertNotNull($this->store->manifest('lab-b'));
    }

    public function testOrphanCleanupAndPrivatePermissions(): void
    {
        $snapshot = ProjectSnapshot::fromMap(['lab.yaml' => "x\n"], 'lab.yaml');
        $this->store->create('lab-p', $snapshot);
        clearstatcache();
        self::assertSame(0700, fileperms($this->config->projectStoreDir) & 0777);
        self::assertSame(0700, fileperms($this->config->projectStoreDir . '/lab-p') & 0777);
        self::assertSame(0600, fileperms($this->config->projectStoreDir . '/lab-p/files/lab.yaml') & 0777);
        self::assertSame(0600, fileperms($this->config->projectStoreDir . '/lab-p/manifest.json') & 0777);

        mkdir($this->config->projectStoreDir . '/.staging-orphan/files', 0700, true);
        mkdir($this->config->projectStoreDir . '/.old-orphan/files', 0700, true);
        self::assertSame(2, $this->store->cleanupOrphans());
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/.staging-orphan');
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/.old-orphan');
        self::assertNotNull($this->store->manifest('lab-p'));

        try {
            $this->store->manifest('../escape');
            self::fail('invalid lab id should not resolve');
        } catch (\Throwable $exception) {
            self::assertInstanceOf(\Throwable::class, $exception);
        }
        self::assertNull($this->store->manifest('../escape'));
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
