<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Ai\GenerationProposalStore;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;

final class GenerationProposalStoreTest extends TestCase
{
    private string $root;
    private Config $config;
    private PDO $pdo;
    private GenerationProposalStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-proposal-store-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $this->store = new GenerationProposalStore($this->config, $this->pdo);
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, guest, created_at, updated_at) '
            . 'VALUES (:id, :username, :hash, :role, -1, 0, :created, :created)'
        );
        $statement->execute([
            ':id' => 'store-user',
            ':username' => 'store-user',
            ':hash' => 'unused',
            ':role' => 'admin',
            ':created' => time(),
        ]);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCleanupSkipsLockedInFlightProposalAndRechecksUpdatedTimestamps(): void
    {
        $now = time();
        $importing = $this->createRow('importing', [
            'import_started_at' => $now - 8 * 86400,
            'created_at' => $now - 8 * 86400,
            'updated_at' => $now - 8 * 86400,
        ]);
        self::assertIsString($importing['id'] ?? null);
        $id = (string) $importing['id'];
        $deletedWhileLocked = null;
        $this->store->withLock($id, function () use (&$deletedWhileLocked, $id, $now): void {
            $deletedWhileLocked = $this->store->cleanupExpired($now);
            self::assertNotNull($this->store->find($id), 'locked importing row must survive cleanup');
            // Simulate reconciliation completing while the import lock is held:
            // fresh imported_at/status must be respected after the lock releases.
            $this->store->update($id, [
                'status' => 'imported',
                'imported_at' => time(),
                'lab_id' => 'lab-reconciled',
                'files_json' => [],
            ]);
        });
        self::assertSame(0, $deletedWhileLocked);
        self::assertNotNull($this->store->find($id));
        self::assertSame(0, $this->store->cleanupExpired($now), 'fresh imported_at must be retained');
        self::assertNotNull($this->store->find($id));

        // Past the retention window for the fresh imported_at, it is purged.
        self::assertSame(1, $this->store->cleanupExpired($now + 8 * 86400));
        self::assertNull($this->store->find($id));

        $lockedExpired = $this->createRow('valid', [
            'expires_at' => $now - 10,
            'created_at' => $now - 20,
            'updated_at' => $now - 20,
        ]);
        $lockedId = (string) $lockedExpired['id'];
        $deletedLockedValid = null;
        $this->store->withLock($lockedId, function () use (&$deletedLockedValid, $lockedId, $now): void {
            $deletedLockedValid = $this->store->cleanupExpired($now);
            self::assertNotNull($this->store->find($lockedId));
        });
        self::assertSame(0, $deletedLockedValid);
        self::assertSame(1, $this->store->cleanupExpired($now));
        self::assertNull($this->store->find($lockedId));
    }

    public function testCleanupRespectsFreshImportedAndImportingTimestamps(): void
    {
        $now = time();
        $old = $now - 8 * 86400;
        $staleImported = $this->createRow('imported', [
            'imported_at' => $old,
            'created_at' => $old,
            'updated_at' => $old,
        ]);
        $freshImportedOldOtherColumns = $this->createRow('imported', [
            'imported_at' => $now - 60,
            'created_at' => $old,
            'updated_at' => $old,
        ]);
        $staleImporting = $this->createRow('importing', [
            'import_started_at' => $old,
            'created_at' => $old,
            'updated_at' => $old,
        ]);
        $freshImportingOldOtherColumns = $this->createRow('importing', [
            'import_started_at' => $now - 60,
            'created_at' => $old,
            'updated_at' => $old,
        ]);
        $expiredValid = $this->createRow('valid', [
            'expires_at' => $now - 10,
            'created_at' => $old,
            'updated_at' => $old,
        ]);
        $currentValid = $this->createRow('valid', [
            'expires_at' => $now + 3600,
            'created_at' => $old,
            'updated_at' => $old,
        ]);

        self::assertSame(3, $this->store->cleanupExpired($now));
        self::assertNull($this->store->find((string) $staleImported['id']));
        self::assertNotNull($this->store->find((string) $freshImportedOldOtherColumns['id']));
        self::assertNull($this->store->find((string) $staleImporting['id']));
        self::assertNotNull($this->store->find((string) $freshImportingOldOtherColumns['id']));
        self::assertNull($this->store->find((string) $expiredValid['id']));
        self::assertNotNull($this->store->find((string) $currentValid['id']));
    }

    public function testRepeatedDiscardAndExpiryDoNotGrowLockFiles(): void
    {
        $now = time();
        for ($index = 0; $index < 200; $index++) {
            $row = $this->createRow('valid', ['expires_at' => $now + 3600]);
            $id = (string) $row['id'];
            $this->store->withLock($id, function () use ($id): void {
                $this->store->delete($id);
            });
        }
        $lockDirectory = $this->config->dataDir . '/ai-generation-locks';
        $files = $this->lockFiles($lockDirectory);
        self::assertNotEmpty($files);
        self::assertLessThanOrEqual(64, count($files), 'repeated discard must not accumulate per-proposal lock files');

        for ($index = 0; $index < 100; $index++) {
            $this->createRow('valid', [
                'expires_at' => $now - 10,
                'created_at' => $now - 20,
                'updated_at' => $now - 20,
            ]);
        }
        self::assertSame(100, $this->store->cleanupExpired($now));
        $files = $this->lockFiles($lockDirectory);
        self::assertNotEmpty($files);
        self::assertLessThanOrEqual(64, count($files), 'expiry cleanup must not accumulate per-proposal lock files');
    }

    public function testConcurrentWaitersAreSerializedWhenHolderDeletesProposal(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the concurrent proposal lock test');
        }
        $row = $this->createRow('valid', ['expires_at' => time() + 3600]);
        $id = (string) $row['id'];
        $acquired = $this->root . '/waiter-acquired.log';
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_PROPOSAL_AUTOLOAD');
$root = getenv('TERALAB_PROPOSAL_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$store = new TeraLab\Api\Ai\GenerationProposalStore($config, $pdo);
$acquired = getenv('TERALAB_PROPOSAL_ACQUIRED');
file_put_contents(getenv('TERALAB_PROPOSAL_STARTED'), '1');
$store->withLock(getenv('TERALAB_PROPOSAL_ID'), static function () use ($acquired): void {
    file_put_contents($acquired, getmypid() . "\n", FILE_APPEND | LOCK_EX);
});
CHILD;
        $processes = [];
        $startWaiter = function (string $label) use ($autoload, $id, $acquired, $code, &$processes): string {
            $started = $this->root . '/waiter-' . $label . '-started';
            $env = getenv();
            $env['TERALAB_PROPOSAL_AUTOLOAD'] = $autoload;
            $env['TERALAB_PROPOSAL_ROOT'] = $this->root;
            $env['TERALAB_PROPOSAL_ID'] = $id;
            $env['TERALAB_PROPOSAL_STARTED'] = $started;
            $env['TERALAB_PROPOSAL_ACQUIRED'] = $acquired;
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            self::assertIsResource($process);
            $processes[] = ['process' => $process, 'pipes' => $pipes];

            return $started;
        };
        try {
            $this->store->withLock($id, function () use ($acquired, $id, $startWaiter): void {
                $startedFirst = $startWaiter('first');
                self::assertTrue($this->waitForPath($startedFirst), 'first waiter did not start');
                usleep(150000);
                $this->store->delete($id);
                $startedSecond = $startWaiter('second');
                self::assertTrue($this->waitForPath($startedSecond), 'second waiter did not start');
                usleep(300000);
                self::assertFileDoesNotExist($acquired, 'a waiter must not acquire a split lock while the holder is active');
            });
            $this->finishProcesses($processes);
            $processes = [];
            self::assertFileExists($acquired);
            $lines = array_values(array_filter(array_map('trim', file($acquired) ?: [])));
            self::assertCount(2, $lines, 'both waiters must acquire and complete after the holder releases');
        } finally {
            $this->closeProcesses($processes);
        }
    }

    /**
     * @return list<string>
     */
    private function lockFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $entries = scandir($directory);
        if ($entries === false) {
            return [];
        }
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_file($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    private function waitForPath(string $path): bool
    {
        for ($attempt = 0; $attempt < 300; $attempt++) {
            if (is_file($path)) {
                return true;
            }
            usleep(10000);
        }

        return false;
    }

    /**
     * @param list<array{process: resource, pipes: array<int, resource>}> $processes
     */
    private function finishProcesses(array &$processes): void
    {
        foreach ($processes as $entry) {
            $stderr = (string) stream_get_contents($entry['pipes'][2]);
            foreach ([1, 2] as $index) {
                if (is_resource($entry['pipes'][$index])) {
                    fclose($entry['pipes'][$index]);
                }
            }
            $status = proc_close($entry['process']);
            self::assertSame(0, $status, 'proposal waiter failed: ' . $stderr);
        }
    }

    /**
     * @param list<array{process: resource, pipes: array<int, resource>}> $processes
     */
    private function closeProcesses(array &$processes): void
    {
        foreach ($processes as $entry) {
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($entry['process'])) {
                proc_terminate($entry['process']);
                proc_close($entry['process']);
            }
        }
        $processes = [];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function createRow(string $status, array $overrides = []): array
    {
        $now = time();

        return $this->store->create(array_merge([
            'user_id' => 'store-user',
            'status' => $status,
            'files_json' => [],
            'preview_json' => [],
            'diagnostics_json' => [],
            'required_images_json' => [],
            'proposal_hash' => hash('sha256', $status . bin2hex(random_bytes(8))),
            'created_at' => $now,
            'updated_at' => $now,
            'expires_at' => $now + 3600,
        ], $overrides));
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
