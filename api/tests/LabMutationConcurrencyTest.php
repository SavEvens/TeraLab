<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\Snapshots\SnapshotRepository;

final class LabMutationConcurrencyTest extends TestCase
{
    private const WORKER_CODE = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$lab = getenv('TERALAB_LAB');
$operation = getenv('TERALAB_OP');
$expected = getenv('TERALAB_EXPECTED');
$snapshot = getenv('TERALAB_SNAPSHOT');
$worker = getenv('TERALAB_WORKER');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$agent = new TeraLab\Api\Agent\AgentClient($config, static function (string $method, string $path, array $payload): array {
    if (str_starts_with($path, '/v1/node.status')) {
        return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
    }
    return [200, '{"ok":true,"result":{}}'];
});
$service = new TeraLab\Api\Labs\LabService(
    $config,
    new TeraLab\Api\Labs\UnlParser(),
    new TeraLab\Api\Labs\UnlWriter(),
    $agent,
    new TeraLab\Api\Labs\LabLocks($pdo),
    new TeraLab\Api\Image\ImageReferences($pdo, $config),
    snapshots: new TeraLab\Api\Snapshots\SnapshotRepository($pdo),
);
file_put_contents($root . '/started-' . $worker, '1');
for ($i = 0; $i < 1000 && !is_file($root . '/go'); $i++) {
    usleep(10000);
}
try {
    if ($operation === 'save') {
        $result = $service->save($lab, ['name' => 'Saved ' . $worker], $expected === '' ? null : (int) $expected, null, false);
    } elseif ($operation === 'apply') {
        $yaml = "schema: 1\nname: Applied " . $worker . "\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";
        $result = $service->applyYaml($lab, $yaml, 'worker.yaml', $expected === '' ? null : (int) $expected, null, false);
    } else {
        $result = $service->restoreSnapshot($lab, $snapshot, null, false);
    }
    $out = ['ok' => true, 'revision' => $result['revision'] ?? null, 'name' => $result['name'] ?? null];
} catch (TeraLab\Api\Http\HttpException $exception) {
    $out = [
        'ok' => false,
        'status' => $exception->status,
        'message' => $exception->getMessage(),
        'details' => $exception->details,
    ];
}
file_put_contents($root . '/result-' . $worker, json_encode($out));
CHILD;

    private string $root;
    private Config $config;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-mutation-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $templateDir = $this->config->templatesDir;
        mkdir($templateDir, 0770, true);
        file_put_contents($templateDir . '/vpcs.yaml', "schema: 1\nid: vpcs\nname: VPCS\nkind: vpcs\n");
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testSaveApplyAndSnapshotRestoreWaitForStableLabMutationLock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for lab mutation concurrency tests');
        }
        foreach (['save' => 1, 'apply' => 1, 'restore' => 1] as $operation => $revision) {
            $labId = 'lock-' . $operation;
            $this->writeLab($labId, 'Lock ' . $operation, $revision);
            $snapshot = '';
            if ($operation === 'restore') {
                $snapshot = $this->createSnapshot($labId, 'Lock Restore');
            }
            $handle = $this->holdLabLock($labId);
            $worker = 'lock-' . $operation;
            $process = $this->spawnWorker($labId, $operation, $revision, $snapshot, $worker);
            file_put_contents($this->root . '/go', '1');
            try {
                $this->waitForFile($this->root . '/started-' . $worker);
                $resultFile = $this->root . '/result-' . $worker;
                for ($attempt = 0; $attempt < 50 && !is_file($resultFile); $attempt++) {
                    usleep(10000);
                }
                self::assertFileDoesNotExist(
                    $resultFile,
                    $operation . ' must wait while the lab mutation lock is held',
                );
            } finally {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
            $this->finishWorker($process);
            $result = $this->readResult($worker);
            self::assertTrue($result['ok'] ?? false, $operation . ': ' . json_encode($result));
            self::assertSame(2, $result['revision'] ?? null, $operation);
        }
    }

    public function testConcurrentSavesWithOneRevisionYieldOneSuccessAndOneConflict(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for lab mutation concurrency tests');
        }
        $this->writeLab('race-save', 'Race Save', 1);
        $processes = [];
        try {
            $processes[] = $this->spawnWorker('race-save', 'save', 1, '', 'a');
            $processes[] = $this->spawnWorker('race-save', 'save', 1, '', 'b');
            $this->waitForFile($this->root . '/started-a');
            $this->waitForFile($this->root . '/started-b');
            file_put_contents($this->root . '/go', '1');
            foreach ($processes as $process) {
                $this->finishWorker($process);
            }
        } finally {
            foreach ($processes as $process) {
                $this->closeWorker($process);
            }
        }
        $results = [$this->readResult('a'), $this->readResult('b')];
        $successes = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) === true));
        $conflicts = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? true) === false));
        self::assertCount(1, $successes, json_encode($results));
        self::assertCount(1, $conflicts, json_encode($results));
        self::assertSame(2, $successes[0]['revision']);
        self::assertSame(409, $conflicts[0]['status']);
        self::assertSame(2, $conflicts[0]['details']['revision']);
    }

    public function testConcurrentSaveAndApplyWithOneRevisionYieldOneSuccessAndOneConflict(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for lab mutation concurrency tests');
        }
        $this->writeLab('race-apply', 'Race Apply', 1);
        $processes = [];
        try {
            $processes[] = $this->spawnWorker('race-apply', 'save', 1, '', 'a');
            $processes[] = $this->spawnWorker('race-apply', 'apply', 1, '', 'b');
            $this->waitForFile($this->root . '/started-a');
            $this->waitForFile($this->root . '/started-b');
            file_put_contents($this->root . '/go', '1');
            foreach ($processes as $process) {
                $this->finishWorker($process);
            }
        } finally {
            foreach ($processes as $process) {
                $this->closeWorker($process);
            }
        }
        $results = [$this->readResult('a'), $this->readResult('b')];
        $successes = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) === true));
        $conflicts = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? true) === false));
        self::assertCount(1, $successes, json_encode($results));
        self::assertCount(1, $conflicts, json_encode($results));
        self::assertSame(409, $conflicts[0]['status']);
        self::assertSame(2, $conflicts[0]['details']['revision']);
    }

    private function writeLab(string $id, string $name, int $revision): string
    {
        $path = $this->config->labsDir . '/' . $id . '.unl';
        $lab = [
            'id' => $id,
            'name' => $name,
            'author' => 'tester',
            'version' => '1',
            'revision' => $revision,
            'node_list' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'template' => '',
                'image' => '',
                'console' => 'telnet',
                'cpu' => 1,
                'ram' => 512,
                'interfaces' => [],
                'attributes' => [],
            ]],
            'network_list' => [],
            'attributes' => [],
            'extra_xml' => [],
        ];
        file_put_contents($path, (new UnlWriter())->write($lab));

        return $path;
    }

    private function createSnapshot(string $labId, string $name): string
    {
        $xml = (string) file_get_contents($this->config->labsDir . '/' . $labId . '.unl');
        $snapshot = (new SnapshotRepository($this->pdo))->create($labId, $name, 1, $xml, null);

        return (string) $snapshot['id'];
    }

    /**
     * @return resource
     */
    private function holdLabLock(string $labId): mixed
    {
        $directory = $this->config->labsDir . '/.locks';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory . '/lab-' . hash('sha256', $labId) . '.lock';
        $handle = fopen($path, 'c+');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX));

        return $handle;
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function spawnWorker(string $labId, string $operation, int $revision, string $snapshot, string $worker): array
    {
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = dirname(__DIR__) . '/vendor/autoload.php';
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_LAB'] = $labId;
        $env['TERALAB_OP'] = $operation;
        $env['TERALAB_EXPECTED'] = (string) $revision;
        $env['TERALAB_SNAPSHOT'] = $snapshot;
        $env['TERALAB_WORKER'] = $worker;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', self::WORKER_CODE],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $worker
     */
    private function finishWorker(array $worker): void
    {
        $stdout = stream_get_contents($worker['pipes'][1]);
        $stderr = stream_get_contents($worker['pipes'][2]);
        $this->closeWorker($worker);
        $status = proc_close($worker['process']);
        self::assertSame(0, $status, 'mutation worker failed: ' . $stderr . $stdout);
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $worker
     */
    private function closeWorker(array $worker): void
    {
        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
    }

    private function waitForFile(string $path): void
    {
        for ($attempt = 0; $attempt < 1000 && !is_file($path); $attempt++) {
            usleep(10000);
        }
        self::assertFileExists($path);
    }

    /**
     * @return array<string, mixed>
     */
    private function readResult(string $worker): array
    {
        $path = $this->root . '/result-' . $worker;
        self::assertFileExists($path);
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
