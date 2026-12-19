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
