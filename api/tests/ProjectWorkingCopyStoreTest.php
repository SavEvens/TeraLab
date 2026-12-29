<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\Compose\ComposeException;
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

    public function testSequentialNumericPathsRoundTripThroughWorkingCopyStore(): void
    {
        $snapshot = ProjectSnapshot::fromMap([
            '0' => "lab root\n",
            '1' => "first file\n",
        ], '0');
        $manifest = $this->store->create('lab-zero', $snapshot);
        self::assertSame('0', $manifest['root']);
        self::assertSame(['0', '1'], array_column($manifest['files'], 'path'));
        $loaded = $this->store->load('lab-zero');
        self::assertSame(['0', '1'], $loaded['snapshot']->paths());
        self::assertSame('0', $loaded['snapshot']->root());
        self::assertSame("first file\n", $loaded['snapshot']->content('1'));

        $saved = $this->store->saveFile('lab-zero', '2', "second file\n", 1);
        self::assertSame(2, $saved['projectRevision']);
        self::assertSame(['0', '1', '2'], array_column($saved['files'], 'path'));
        $reloaded = $this->store->load('lab-zero', 2);
        self::assertSame(['0', '1', '2'], $reloaded['snapshot']->paths());
        self::assertSame("second file\n", $reloaded['snapshot']->content('2'));

        $deleted = $this->store->deleteFile('lab-zero', '0', 2);
        self::assertSame(3, $deleted['projectRevision']);
        self::assertSame(['1', '2'], array_column($deleted['files'], 'path'));
        self::assertNull($this->store->load('lab-zero', 3)['snapshot']->content('0'));

        $this->store->copy('lab-zero', 'lab-zero-copy');
        $copy = $this->store->load('lab-zero-copy');
        self::assertSame(['1', '2'], $copy['snapshot']->paths());
        self::assertSame("first file\n", $copy['snapshot']->content('1'));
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

        $dated = time() - 7200;
        $staging = $this->config->projectStoreDir . '/.staging-lab-p-aaaaaaaaaaaa';
        $old = $this->config->projectStoreDir . '/.old-lab-p-bbbbbbbbbbbb';
        $preserved = [
            $this->config->projectStoreDir . '/.staging-orphan',
            $this->config->projectStoreDir . '/.old-orphan',
            $this->config->projectStoreDir . '/.staging-not-a-lab-orphan',
        ];
        foreach (array_merge([$staging, $old], $preserved) as $directory) {
            mkdir($directory . '/files', 0700, true);
            touch($directory, $dated);
        }
        self::assertSame(2, $this->store->cleanupOrphans());
        self::assertDirectoryDoesNotExist($staging);
        self::assertDirectoryDoesNotExist($old);
        foreach ($preserved as $directory) {
            self::assertDirectoryExists($directory);
        }
        self::assertNotNull($this->store->manifest('lab-p'));

        try {
            $this->store->manifest('../escape');
            self::fail('invalid lab id should not resolve');
        } catch (\Throwable $exception) {
            self::assertInstanceOf(\Throwable::class, $exception);
        }
        self::assertNull($this->store->manifest('../escape'));
    }

    public function testSaveFileRejectsPathPrefixCollisions(): void
    {
        $snapshot = ProjectSnapshot::fromMap([
            'lab.yaml' => "lab\n",
            'a' => "file\n",
        ], 'lab.yaml');
        $this->store->create('lab-prefix', $snapshot);
        try {
            $this->store->saveFile('lab-prefix', 'a/b', "child\n", 1);
            self::fail('saveFile must reject a prefix collision');
        } catch (ComposeException $exception) {
            self::assertSame('path_conflict', $exception->diagnostic()->code);
        }
        self::assertSame(1, $this->store->manifest('lab-prefix')['projectRevision']);
        // Reverse direction: existing nested file then add its parent name.
        $nested = ProjectSnapshot::fromMap([
            'lab.yaml' => "lab\n",
            'dir/file.yaml' => "nested\n",
        ], 'lab.yaml');
        $this->store->create('lab-prefix-reverse', $nested);
        try {
            $this->store->saveFile('lab-prefix-reverse', 'dir', "parent\n", 1);
            self::fail('saveFile must reject a directory prefix file');
        } catch (ComposeException $exception) {
            self::assertSame('path_conflict', $exception->diagnostic()->code);
        }
    }

    public function testManifestPathsAreValidatedAndConfined(): void
    {
        $snapshot = ProjectSnapshot::fromMap([
            'lab.yaml' => "original\n",
        ], 'lab.yaml');
        $this->store->create('lab-safe', $snapshot);
        $directory = $this->config->projectStoreDir . '/lab-safe';
        $manifestPath = $directory . '/manifest.json';
        $original = (string) file_get_contents($manifestPath);
        $manifest = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);

        // Crafted traversal manifest with a matching external file.
        $escapeFile = $directory . '/escape.yaml';
        file_put_contents($escapeFile, "escape\n");
        $manifest['files'][0]['path'] = '../escape.yaml';
        $manifest['files'][0]['sha256'] = hash('sha256', "escape\n");
        $manifest['files'][0]['bytes'] = strlen("escape\n");
        file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
        try {
            $this->store->load('lab-safe');
            self::fail('traversal manifest path must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
            self::assertStringContainsString('unsafe', $exception->getMessage());
        }
        try {
            $this->store->manifest('lab-safe');
            self::fail('manifest() must reject the same crafted manifest');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
        }
        unlink($escapeFile);
        file_put_contents($manifestPath, $original);

        // A manifest whose recorded hash does not match its contents is rejected.
        $badHash = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($badHash);
        $badHash['hash'] = str_repeat('f', 64);
        file_put_contents($manifestPath, json_encode($badHash, JSON_THROW_ON_ERROR));
        try {
            $this->store->load('lab-safe');
            self::fail('hash mismatch must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
            self::assertStringContainsString('hash does not match', $exception->getMessage());
        }
        try {
            $this->store->manifest('lab-safe');
            self::fail('manifest() must reject the hash mismatch');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
        }
        file_put_contents($manifestPath, $original);

        // Symlink escaping the files root is rejected even when hashes match.
        $outside = $this->root . '/outside.yaml';
        file_put_contents($outside, "original\n");
        $storedFile = $directory . '/files/lab.yaml';
        unlink($storedFile);
        if (@symlink($outside, $storedFile)) {
            try {
                $this->store->load('lab-safe');
                self::fail('symlink escape must be rejected');
            } catch (HttpException $exception) {
                self::assertSame(500, $exception->status);
            }
        }
        @unlink($storedFile);
        @unlink($outside);
    }

    public function testNonAdjacentPrefixCollisionsRejectedForSaveAndManifest(): void
    {
        $sets = [
            ['a', 'a-b', 'a/b'],
            ['a', 'a.yaml', 'a/b'],
        ];
        $case = 0;
        foreach ($sets as $set) {
            foreach ([$set, array_reverse($set)] as $order) {
                $labId = 'lab-nonadj-' . (++$case);
                $files = ['lab.yaml' => "lab\n"];
                $files[$order[0]] = 'first';
                $files[$order[1]] = 'second';
                $this->store->create($labId, ProjectSnapshot::fromMap($files, 'lab.yaml'));
                try {
                    $this->store->saveFile($labId, $order[2], 'third', 1);
                    self::fail('saveFile must reject non-adjacent prefix collision: ' . implode(' / ', $order));
                } catch (ComposeException $exception) {
                    self::assertSame('path_conflict', $exception->diagnostic()->code);
                }
                self::assertSame(1, $this->store->manifest($labId)['projectRevision']);
            }
        }

        // Manifest validation rejects the same non-adjacent conflicts in both orders.
        $manifestCase = 0;
        foreach ($sets as $set) {
            foreach ([$set, array_reverse($set)] as $order) {
                $labId = 'lab-manifest-nonadj-' . (++$manifestCase);
                $this->store->create($labId, ProjectSnapshot::fromMap(['lab.yaml' => "lab\n"], 'lab.yaml'));
                $manifestPath = $this->config->projectStoreDir . '/' . $labId . '/manifest.json';
                $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($manifest);
                $manifest['files'] = [];
                foreach ($order as $index => $path) {
                    $manifest['files'][] = [
                        'path' => $path,
                        'sha256' => hash('sha256', 'value-' . $index),
                        'bytes' => strlen('value-' . $index),
                    ];
                }
                file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
                try {
                    $this->store->load($labId);
                    self::fail('manifest validation must reject non-adjacent conflict: ' . implode(' / ', $order));
                } catch (HttpException $exception) {
                    self::assertSame(500, $exception->status);
                    self::assertStringContainsString('conflicting paths', $exception->getMessage());
                }
            }
        }
    }

    public function testReplaceTransactionalHonorsRevisionAndRollsBackFailedCommit(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $v2 = ProjectSnapshot::fromMap(['lab.yaml' => "v2\n"], 'lab.yaml');
        $this->store->create('lab-txn', $v1);

        $commitCalled = false;
        $rollbackCalled = 0;
        try {
            $this->store->replaceTransactional(
                'lab-txn',
                $v2,
                'lab.yaml',
                99,
                static function (array $manifest) use (&$commitCalled): void {
                    $commitCalled = true;
                },
                static function () use (&$rollbackCalled): void {
                    $rollbackCalled++;
                },
            );
            self::fail('stale expected revision must conflict before commit');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
        self::assertFalse($commitCalled);
        self::assertSame(0, $rollbackCalled);
        self::assertSame(1, $this->store->manifest('lab-txn')['projectRevision']);

        // Commit failure invokes rollback and leaves the prior working copy.
        try {
            $this->store->replaceTransactional(
                'lab-txn',
                $v2,
                'lab.yaml',
                1,
                static function (array $manifest): void {
                    throw new \RuntimeException('simulated lab commit failure');
                },
                static function () use (&$rollbackCalled): void {
                    $rollbackCalled++;
                },
            );
            self::fail('commit failure must propagate');
        } catch (\RuntimeException $exception) {
            self::assertSame('simulated lab commit failure', $exception->getMessage());
        }
        self::assertSame(1, $rollbackCalled);
        $loaded = $this->store->load('lab-txn');
        self::assertSame(1, $loaded['manifest']['projectRevision']);
        self::assertSame("v1\n", $loaded['snapshot']->content('lab.yaml'));
        self::assertSame([], glob($this->config->projectStoreDir . '/.staging-*') ?: []);

        // A successful transaction commits once with the new manifest.
        $received = null;
        $manifest = $this->store->replaceTransactional(
            'lab-txn',
            $v2,
            'lab.yaml',
            1,
            static function (array $next) use (&$received): void {
                $received = $next;
            },
            static function () use (&$rollbackCalled): void {
                $rollbackCalled++;
            },
        );
        self::assertSame(2, $received['projectRevision'] ?? null);
        self::assertSame($manifest['projectRevision'], $this->store->manifest('lab-txn')['projectRevision']);
        self::assertSame(2, $this->store->manifest('lab-txn')['projectRevision']);
        self::assertSame("v2\n", $this->store->load('lab-txn')['snapshot']->content('lab.yaml'));
        self::assertSame(1, $rollbackCalled);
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
