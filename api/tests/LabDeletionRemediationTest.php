<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Image\ImageReferences;
use TeraLab\Api\Labs\LabLocks;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\Snapshots\SnapshotRepository;

/**
 * B2B: a stopped lab's runtime is reclaimed before anything durable happens.
 * The fake agent records whether the live lab file was still present when it
 * was asked to stop/wipe, which is the property the trash transition relies
 * on. No global reconcile is available to this service instance.
 */
final class LabDeletionRemediationTest extends TestCase
{
    private string $root;
    private Config $config;
    private \PDO $pdo;
    private SnapshotRepository $snapshots;
    /** @var list<array{method: string, path: string, payload: array<string, mixed>}> */
    private array $calls = [];
    /** @var array<string, bool> Agent id => whether the live lab file still existed at stop/wipe. */
    private array $fileLiveAtCleanup = [];
    /** @var list<string> Agent id suffixes whose wipe fails with a non-404 error. */
    private array $failingWipes = [];
    /** @var array<string, bool> Agent ids reported running. */
    private array $running = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-trash-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $this->snapshots = new SnapshotRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testDeleteWipesEveryEngineNodeBeforeTheTrashRename(): void
    {
        $lab = $this->writeLab(['1' => 'vpcs', '2' => 'qemu']);
        $this->snapshots->create((string) $lab['id'], 'before trash', 1, '<lab/>', null);
        $service = $this->service();

        $service->delete((string) $lab['id'], 'user-1');

        $wipes = $this->callsTo('/v1/node.wipe');
        self::assertCount(2, $wipes);
        foreach ($wipes as $call) {
            $id = (string) ($call['payload']['id'] ?? '');
            self::assertArrayHasKey($id, $this->fileLiveAtCleanup);
            self::assertSame(true, $this->fileLiveAtCleanup[$id], 'the live lab file must survive until every wipe succeeds');
        }
        self::assertSame([], $this->snapshots->all((string) $lab['id']), 'trash still deletes snapshots');
        self::assertCount(1, $service->trash());
        self::assertFileDoesNotExist($this->labPath());
    }

    public function testAgentFailureAbortsBeforeTrashAndReportsPartialCleanupHonestly(): void
    {
        $lab = $this->writeLab(['1' => 'vpcs', '2' => 'qemu']);
        $this->failingWipes[] = '2';
        $service = $this->service();

        try {
            $service->delete((string) $lab['id'], 'user-1');
            self::fail('a non-404 agent failure must abort deletion');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
            self::assertStringContainsString('before the lab was moved to Trash', $exception->getMessage());
            self::assertStringContainsString('1 of 2', $exception->getMessage(), 'report the partial wipe count');
            self::assertStringContainsString('No rollback was attempted', $exception->getMessage());
            self::assertSame(true, $exception->details['runtime_cleanup_failed']);
            self::assertSame(true, $exception->details['partial_runtime_cleanup']);
            self::assertSame(['1'], $exception->details['wiped_nodes']);
        }
        self::assertFileExists($this->labPath(), 'topology/config must remain live');
        self::assertSame([], $service->trash());
        self::assertCount(2, $this->callsTo('/v1/node.wipe'), 'both nodes are attempted before the second wipe fails');
        self::assertSame([], $this->callsTo('/api/reconcile', '/v1/maintenance/reconcile'));
    }

    public function testRunningLabIsNeverDeletedOrWiped(): void
    {
        $lab = $this->writeLab(['1' => 'vpcs']);
        $this->running['trash-lab-1'] = true;
        $service = $this->service();

        try {
            $service->delete((string) $lab['id'], 'user-1');
            self::fail('a running lab must not be deleted');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
            self::assertStringContainsString('Stop the lab before deleting it', $exception->getMessage());
        }
        self::assertFileExists($this->labPath());
        self::assertSame([], $this->callsTo('/v1/node.stop', '/v1/node.wipe'));
    }

    public function testRestoreReturnsTopologyAndConfigWithoutRuntime(): void
    {
        $source = $this->writeLab(['1' => 'vpcs'], "hostname R1\n!");
        $service = $this->service();
        $service->delete((string) $source['id'], 'user-1');

        $restored = $service->restore((string) $source['id']);
        $stored = (new UnlParser())->parse($this->config->labsDir . '/' . $restored['path']);
        self::assertSame('Trash Restore', $stored['name']);
        self::assertCount(1, $stored['node_list']);
        self::assertStringContainsString('hostname R1', (string) $stored['node_list'][0]['config']);
        self::assertSame([], $this->callsTo('/v1/node.start'), 'restore must not resurrect runtime');
        $status = $this->service()->nodes((string) $restored['id']);
        self::assertSame('stopped', $status['nodes'][0]['state']);
    }

    public function testAgent404OnStopAndWipeStillAllowsTrash(): void
    {
        $lab = $this->writeLab(['1' => 'vpcs', '2' => 'qemu']);
        $service = $this->service(['1', '2']);

        $service->delete((string) $lab['id'], 'user-1');
        self::assertCount(1, $service->trash());
        self::assertFileDoesNotExist($this->labPath());
    }

    public function testSnapshotCleanupFailureLeavesOriginalOrDiscoverableTrashEntry(): void
    {
        $lab = $this->writeLab(['1' => 'vpcs']);
        $this->snapshots->create((string) $lab['id'], 'before trash', 1, '<lab/>', null);
        $this->pdo->exec(
            "CREATE TRIGGER fail_trash_snapshot_delete BEFORE DELETE ON lab_snapshots "
            . "BEGIN SELECT RAISE(ABORT, 'snapshot cleanup injected'); END"
        );
        $service = $this->service();

        try {
            $service->delete((string) $lab['id'], 'user-1');
        } catch (\Throwable) {
            // The failure may surface; recoverability is asserted below.
        }

        $originalExists = is_file($this->labPath());
        $trash = $service->trash();
        $inTrash = in_array((string) $lab['id'], array_column($trash, 'id'), true);
        self::assertTrue(
            $originalExists || $inTrash,
            'a snapshot cleanup failure must leave the original lab or a discoverable trash entry',
        );
        if ($originalExists) {
            self::assertSame([], $trash, 'rolling back the trash rename leaves no orphan trash entry');
        }
        $orphanFiles = glob($this->config->labsDir . '/.trash/*.unl') ?: [];
        if ($inTrash) {
            self::assertCount(1, $trash);
        } else {
            self::assertSame([], $orphanFiles, 'no invisible .unl may remain in trash');
        }
    }

    public function testTrashMetadataFailureLeavesLabDiscoverable(): void
    {
        $lab = $this->writeLab(['1' => 'vpcs']);
        $trashDir = $this->config->labsDir . '/.trash';
        if (!is_dir($trashDir)) {
            mkdir($trashDir, 0770, true);
        }
        chmod($trashDir, 0500);
        $service = $this->service();

        try {
            $service->delete((string) $lab['id'], 'user-1');
        } catch (\Throwable) {
            // The metadata write failure may surface; recoverability is asserted below.
        } finally {
            chmod($trashDir, 0770);
        }

        $originalExists = is_file($this->labPath());
        $trash = $service->trash();
        $inTrash = in_array((string) $lab['id'], array_column($trash, 'id'), true);
        self::assertTrue(
            $originalExists || $inTrash,
            'a trash metadata failure must leave the original lab or a discoverable trash entry',
        );
    }

    /**
     * @param array<int|string, string> $nodes Node id => engine type
     * @return array<string, mixed>
     */
    private function writeLab(array $nodes, string $config = ''): array
    {
        $nodeList = [];
        foreach ($nodes as $id => $type) {
            $nodeList[] = [
                'id' => (string) $id,
                'name' => 'N' . $id,
                'type' => $type,
                'template' => $type,
                'image' => '',
                'console' => 'telnet',
                'cpu' => 1,
                'ram' => 512,
                'config' => $config,
                'interfaces' => [],
                'attributes' => [],
            ];
        }
        $lab = [
            'id' => 'trash-lab',
            'name' => 'Trash Restore',
            'author' => 'tester',
            'version' => '1',
            'revision' => 1,
            'node_list' => $nodeList,
            'network_list' => [],
            'attributes' => ['owner' => 'user-1'],
            'extra_xml' => [],
        ];
        file_put_contents($this->labPath(), (new UnlWriter())->write($lab));

        return $lab;
    }

    private function labPath(): string
    {
        return $this->config->labsDir . '/trash-lab.unl';
    }

    /**
     * @param list<string> $missing Agent id suffixes answering 404
     */
    private function service(array $missing = []): LabService
    {
        $this->calls = [];
        $this->fileLiveAtCleanup = [];
        $agent = new AgentClient($this->config, function (string $method, string $path, array $payload): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];
            $id = (string) ($payload['id'] ?? '');
            if ($path === '/v1/node.stop' || $path === '/v1/node.wipe') {
                $this->fileLiveAtCleanup[$id] = is_file($this->labPath());
                foreach ($this->missingNodes as $suffix) {
                    if (str_ends_with($id, '-' . $suffix)) {
                        return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
                    }
                }
                if ($path === '/v1/node.wipe') {
                    foreach ($this->failingWipes as $suffix) {
                        if (str_ends_with($id, '-' . $suffix)) {
                            return [500, '{"ok":false,"error":{"code":"wipe_failed","message":"agent busy"}}'];
                        }
                    }
                }
            }
            if (str_starts_with($path, '/v1/node.status')) {
                parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
                $statusID = (string) ($query['id'] ?? '');
                if (isset($this->running[$statusID])) {
                    return [200, '{"ok":true,"result":{"state":"running"}}'];
                }

                return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });

        $this->missingNodes = $missing;

        return new LabService(
            $this->config,
            new UnlParser(),
            new UnlWriter(),
            $agent,
            new LabLocks($this->pdo),
            new ImageReferences($this->pdo, $this->config),
            $this->snapshots,
        );
    }

    /** @var list<string> */
    private array $missingNodes = [];

    /**
     * @param string ...$paths
     * @return list<array{method: string, path: string, payload: array<string, mixed>}>
     */
    private function callsTo(string ...$paths): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => in_array($call['path'], $paths, true),
        ));
    }

    private function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
