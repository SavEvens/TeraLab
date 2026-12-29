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
use TeraLab\Api\Labs\Compose\ProjectUploadStore;

final class ProjectUploadStoreTest extends TestCase
{
    private string $root;
    private Config $config;
    private int $now = 1700000000;
    private ProjectUploadStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-upload-store-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->store = new ProjectUploadStore($this->config, fn (): int => $this->now);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCreatePutInspectCompleteFreezeAndConsume(): void
    {
        $session = $this->store->create('owner-1');
        $id = (string) $session['id'];
        self::assertSame(64, strlen($id) * 2);
        self::assertFalse($session['completed']);
        self::assertSame(ProjectUploadStore::MAX_FILES, $session['limits']['maxFiles']);
        self::assertSame(ProjectUploadStore::MAX_FILE_BYTES, $session['limits']['maxFileBytes']);
        self::assertSame(ProjectUploadStore::MAX_TOTAL_BYTES, $session['limits']['maxTotalBytes']);
        self::assertSame($this->now + 3600, $session['expires_at']);

        $yaml = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\n";
        $put = $this->store->put($id, 'owner-1', 'lab.yaml', $yaml, hash('sha256', $yaml));
        self::assertSame('lab.yaml', $put['path']);
        self::assertSame(hash('sha256', $yaml), $put['sha256']);
        self::assertFalse($put['idempotent']);

        // Idempotent retry with the same path/content.
        $retry = $this->store->put($id, 'owner-1', 'lab.yaml', $yaml, hash('sha256', $yaml));
        self::assertTrue($retry['idempotent']);
        self::assertSame(1, $retry['file_count']);

        $inspect = $this->store->inspect($id, 'owner-1');
        self::assertFalse($inspect['completed']);
        self::assertSame(1, $inspect['file_count']);
        self::assertSame(strlen($yaml), $inspect['bytes']);
        self::assertSame([], $inspect['rootCandidates']);

        $completed = $this->store->complete($id, 'owner-1');
        self::assertTrue($completed['completed']);
        self::assertTrue($completed['frozen']);
        self::assertSame(['lab.yaml'], $completed['rootCandidates']);
        self::assertIsString($completed['manifest_hash']);
        $again = $this->store->complete($id, 'owner-1');
        self::assertSame($completed['manifest_hash'], $again['manifest_hash']);
        self::assertSame($completed['completed_at'], $again['completed_at']);

        try {
            $this->store->put($id, 'owner-1', 'other.yaml', 'x');
            self::fail('completed upload must be frozen');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }

        $snapshot = $this->store->snapshot($id, 'owner-1');
        self::assertSame(['lab.yaml'], $snapshot->paths());
        self::assertSame($yaml, $snapshot->content('lab.yaml'));

        $consumed = $this->store->consume($id, 'owner-1');
        self::assertSame($yaml, $consumed->content('lab.yaml'));
        try {
            $this->store->inspect($id, 'owner-1');
            self::fail('consumed upload must be gone');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
    }

    public function testPutValidationConflictPathsArchivesUtf8AndOwner(): void
    {
        $id = (string) $this->store->create('owner-1')['id'];
        $this->store->put($id, 'owner-1', 'dir/file.yaml', 'one');

        try {
            $this->store->put($id, 'owner-1', 'dir/file.yaml', 'two');
            self::fail('conflicting content must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
        $files = $this->store->inspect($id, 'owner-1')['files'];
        self::assertSame('dir/file.yaml', $files[0]['path']);
        self::assertSame(hash('sha256', 'one'), $files[0]['sha256']);
        // Snapshot cannot be read before completion.
        try {
            $this->store->snapshot($id, 'owner-1');
            self::fail('incomplete upload must not be snapshotted');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }

        foreach (['../escape.yaml', '/abs.yaml', 'dir\\file.yaml', 'C:/x.yaml', "bad\0.yaml", 'a//b.yaml'] as $bad) {
            try {
                $this->store->put($id, 'owner-1', $bad, 'x');
                self::fail('expected invalid path: ' . $bad);
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $bad);
            }
        }
        foreach ([
            ['archive.zip', 'text'],
            ['bad.yaml', "PK\x03\x04payload"],
            ['bad.yaml', "\x1f\x8bpayload"],
            ['bad.yaml', "bad\xffutf8"],
        ] as [$path, $contents]) {
            try {
                $this->store->put($id, 'owner-1', $path, $contents);
                self::fail('expected rejected content for ' . $path);
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $path);
            }
        }
        try {
            $this->store->put($id, 'owner-1', 'hash.yaml', 'x', str_repeat('0', 64));
            self::fail('SHA mismatch must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        try {
            $this->store->put($id, 'owner-1', 'hash.yaml', 'x', 'not-a-hash');
            self::fail('invalid SHA header must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        try {
            $this->store->put($id, 'owner-2', 'foreign.yaml', 'x');
            self::fail('foreign owner must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        try {
            $this->store->inspect($id, 'owner-2');
            self::fail('foreign inspect must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        // Failed operations did not alter the manifest.
        self::assertSame(['dir/file.yaml'], array_column($this->store->inspect($id, 'owner-1')['files'], 'path'));

        $this->store->delete($id, 'owner-1');
        try {
            $this->store->inspect($id, 'owner-1');
            self::fail('aborted upload must be gone');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
    }

    public function testLimitsFileCountPerFileAndTotalBytes(): void
    {
        $id = (string) $this->store->create('owner-1')['id'];
        try {
            $this->store->put($id, 'owner-1', 'big.txt', str_repeat('a', ProjectUploadStore::MAX_FILE_BYTES + 1));
            self::fail('oversized file must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
        }
        // Total cap across multiple files.
        $chunk = str_repeat('b', 6000000);
        $this->store->put($id, 'owner-1', 'one.txt', $chunk);
        try {
            $this->store->put($id, 'owner-1', 'two.txt', $chunk);
            self::fail('total byte limit must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
        }
        // File count cap (separate root with tiny files).
        $id2 = (string) $this->store->create('owner-1')['id'];
        for ($i = 0; $i < ProjectUploadStore::MAX_FILES; $i++) {
            $this->store->put($id2, 'owner-1', 'f' . $i . '.txt', 'x');
        }
        try {
            $this->store->put($id2, 'owner-1', 'overflow.txt', 'x');
            self::fail('file count limit must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
        }
    }

    public function testExpiryCleanupAndNoValidationOnInspect(): void
    {
        $id = (string) $this->store->create('owner-1')['id'];
        // Header says Lab, but the YAML is otherwise invalid. Upload/inspect
        // must not validate the project and must still report the candidate.
        $this->store->put($id, 'owner-1', 'lab.yaml', "kind: Lab\nname: [broken\n");
        $completed = $this->store->complete($id, 'owner-1');
        self::assertSame(['lab.yaml'], $completed['rootCandidates']);

        $this->now += 3700;
        try {
            $this->store->inspect($id, 'owner-1');
            self::fail('expired session must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(410, $exception->status);
        }
        self::assertDirectoryDoesNotExist($this->config->projectStagingDir . '/' . $id);

        // cleanupExpired removes abandoned sessions.
        $id2 = (string) $this->store->create('owner-1')['id'];
        $this->now += 3700;
        self::assertGreaterThanOrEqual(1, $this->store->cleanupExpired());
        self::assertDirectoryDoesNotExist($this->config->projectStagingDir . '/' . $id2);
    }

    public function testNumericOnlyPathRoundTripsThroughUploadAndSnapshot(): void
    {
        $id = (string) $this->store->create('owner-1')['id'];
        $root = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\n";
        $put = $this->store->put($id, 'owner-1', '123', "payload\n");
        self::assertSame('123', $put['path']);
        $this->store->put($id, 'owner-1', 'lab.yaml', $root);
        $completed = $this->store->complete($id, 'owner-1');
        self::assertSame(['123', 'lab.yaml'], array_column($completed['files'], 'path'));
        self::assertSame(['lab.yaml'], $completed['rootCandidates']);

        $snapshot = $this->store->snapshot($id, 'owner-1');
        self::assertSame(['123', 'lab.yaml'], $snapshot->paths());
        self::assertSame("payload\n", $snapshot->content('123'));
        self::assertSame('123', $snapshot->manifest()[0]['path']);
    }

    public function testSequentialNumericPathsRoundTripThroughUploadAndSnapshot(): void
    {
        $id = (string) $this->store->create('owner-1')['id'];
        $topology = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: zero-path}\n"
            . "devices:\n  - id: D\n    template: vpcs\n    config:\n      startup:\n"
            . "        - source: ./1\n";
        self::assertSame('0', $this->store->put($id, 'owner-1', '0', $topology)['path']);
        self::assertSame('1', $this->store->put($id, 'owner-1', '1', "hostname zero\n")['path']);
        $inspect = $this->store->inspect($id, 'owner-1');
        self::assertSame(['0', '1'], array_column($inspect['files'], 'path'));
        $completed = $this->store->complete($id, 'owner-1');
        self::assertSame(['0', '1'], array_column($completed['files'], 'path'));
        $snapshot = $this->store->snapshot($id, 'owner-1');
        self::assertSame(['0', '1'], $snapshot->paths());
        self::assertSame($topology, $snapshot->content('0'));
        self::assertSame("hostname zero\n", $snapshot->content('1'));
        self::assertSame(['0', '1'], array_column($snapshot->manifest(), 'path'));
    }

    public function testMultipleStoreInstancesShareSessionLocks(): void
    {
        $storeA = new ProjectUploadStore($this->config, fn (): int => $this->now);
        $storeB = new ProjectUploadStore($this->config, fn (): int => $this->now);
        $id = (string) $storeA->create('owner-1')['id'];
        $storeA->put($id, 'owner-1', 'a.yaml', 'a');
        $storeB->put($id, 'owner-1', 'b.yaml', 'b');
        $summary = $storeB->inspect($id, 'owner-1');
        self::assertSame(['a.yaml', 'b.yaml'], array_column($summary['files'], 'path'));
    }

    public function testPerOwnerQuotaCoversSessionsFilesAndBytes(): void
    {
        $quotaConfig = Config::forTests($this->root, $this->root . '/data', [], 2, 3, 10);
        $store = new ProjectUploadStore($quotaConfig, fn (): int => $this->now);

        $first = (string) $store->create('owner-a')['id'];
        $second = (string) $store->create('owner-a')['id'];
        try {
            $store->create('owner-a');
            self::fail('third active session must exceed the owner session quota');
        } catch (HttpException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('project_upload_quota_exceeded', $exception->details['code'] ?? null);
            self::assertSame('active_sessions', $exception->details['quota'] ?? null);
            self::assertSame(2, $exception->details['limit'] ?? null);
            self::assertSame(2, $exception->details['current'] ?? null);
        }
        // Another owner has an independent quota.
        $other = (string) $store->create('owner-b')['id'];
        self::assertNotSame('', $other);

        // File and byte quotas aggregate across all active sessions for an owner.
        $store->put($second, 'owner-a', 'a.txt', '1234');
        $store->put($second, 'owner-a', 'b.txt', '1234');
        $store->put($second, 'owner-a', 'c.txt', 'xx');
        try {
            $store->put($second, 'owner-a', 'd.txt', 'x');
            self::fail('fourth owner file must exceed the file quota');
        } catch (HttpException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('files', $exception->details['quota'] ?? null);
            self::assertSame(3, $exception->details['limit'] ?? null);
        }
        // Adding a byte to the existing files crosses the 10-byte byte quota.
        $store->delete($second, 'owner-a');
        $fresh = (string) $store->create('owner-a')['id'];
        $store->put($fresh, 'owner-a', 'one.txt', '12345678');
        $store->put($first, 'owner-a', 'two.txt', '12');
        try {
            $store->put($fresh, 'owner-a', 'three.txt', 'x');
            self::fail('owner aggregate byte quota must be enforced');
        } catch (HttpException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('bytes', $exception->details['quota'] ?? null);
            self::assertSame(10, $exception->details['limit'] ?? null);
        }
        // Failed quota puts leave manifests unchanged.
        self::assertSame(['one.txt'], array_column($store->inspect($fresh, 'owner-a')['files'], 'path'));
        // Deleting a session frees an active-session slot.
        $store->delete($first, 'owner-a');
        self::assertNotSame('', (string) $store->create('owner-a')['id']);
    }

    public function testPathPrefixCollisionsRejectedInBothOrders(): void
    {
        $snapshotErrors = 0;
        foreach ([['a', 'a/b'], ['a/b', 'a']] as $paths) {
            try {
                ProjectSnapshot::fromMap([$paths[0] => 'x', $paths[1] => 'y']);
                self::fail('snapshot must reject prefix collision: ' . implode(' / ', $paths));
            } catch (ComposeException $exception) {
                $snapshotErrors++;
                self::assertSame('path_conflict', $exception->diagnostic()->code);
            }
        }
        self::assertSame(2, $snapshotErrors);

        $first = (string) $this->store->create('owner-1')['id'];
        $this->store->put($first, 'owner-1', 'a', 'x');
        try {
            $this->store->put($first, 'owner-1', 'a/b', 'y');
            self::fail('a file path must not also be a directory');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('path_conflict', $exception->details['code'] ?? null);
        }
        self::assertSame(['a'], array_column($this->store->inspect($first, 'owner-1')['files'], 'path'));

        $second = (string) $this->store->create('owner-1')['id'];
        $this->store->put($second, 'owner-1', 'a/b', 'y');
        try {
            $this->store->put($second, 'owner-1', 'a', 'x');
            self::fail('a directory path must not also be a file');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('path_conflict', $exception->details['code'] ?? null);
        }
        self::assertSame(['a/b'], array_column($this->store->inspect($second, 'owner-1')['files'], 'path'));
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
