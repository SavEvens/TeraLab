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
use TeraLab\Api\Labs\LabRepository;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\System\DemoGuard;
use TeraLab\Api\System\DemoPolicy;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Templates\TemplateRepository;

final class GuestQuotaConcurrencyTest extends TestCase
{
    private const WORKER_CODE = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$operation = getenv('TERALAB_OP');
$guest = getenv('TERALAB_GUEST');
$worker = getenv('TERALAB_WORKER');
$lab = getenv('TERALAB_LAB');
$pad = (int) getenv('TERALAB_PAD');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$settings = new TeraLab\Api\System\SettingsService($pdo);
$guard = new TeraLab\Api\System\DemoGuard(
    $pdo,
    $settings,
    new TeraLab\Api\System\DemoPolicy(),
    new TeraLab\Api\Templates\TemplateRepository($config),
    new TeraLab\Api\Labs\LabRepository($config->labsDir, new TeraLab\Api\Labs\UnlParser()),
);
$agent = new TeraLab\Api\Agent\AgentClient($config, static fn (string $method, string $path, array $payload): array => [200, '{"ok":true,"result":{}}']);
$service = new TeraLab\Api\Labs\LabService(
    $config,
    new TeraLab\Api\Labs\UnlParser(),
    new TeraLab\Api\Labs\UnlWriter(),
    $agent,
    new TeraLab\Api\Labs\LabLocks($pdo),
    new TeraLab\Api\Image\ImageReferences($pdo, $config),
    demoGuard: $guard,
    settings: $settings,
);
file_put_contents($root . '/started-' . $worker, '1');
try {
    if ($operation === 'create') {
        $result = $service->create([
            'name' => 'Quota ' . $worker,
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'template' => 'vpcs',
                'interfaces' => [],
            ]],
        ], 'author', $guest, null, false);
        $out = ['ok' => true, 'id' => $result['id'] ?? null, 'revision' => $result['revision'] ?? null];
    } else {
        $result = $service->save($lab, ['description' => str_repeat('x', $pad)], null, $guest, false);
        $out = ['ok' => true, 'id' => $result['id'] ?? null, 'revision' => $result['revision'] ?? null];
    }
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
    private SettingsService $settings;
    private string $guest;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-quota-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $templateDir = $this->config->templatesDir;
        mkdir($templateDir, 0770, true);
        file_put_contents($templateDir . '/vpcs.yaml', "schema: 1\nid: vpcs\nname: VPCS\nkind: vpcs\n");
        $this->guest = 'guest-quota';
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, guest, created_at, updated_at) '
            . 'VALUES (:id, :id, :hash, :role, :expiration, 1, :now, :now)'
        );
        $statement->execute([
            ':id' => $this->guest,
            ':hash' => 'unused',
            ':role' => 'editor',
            ':expiration' => time() + 3600,
            ':now' => time(),
        ]);
        $this->settings = new SettingsService($this->pdo);
        $this->settings->update([
            'demo_allowed_templates' => 'vpcs',
            'demo_max_labs_per_guest' => 10,
            'demo_max_nodes_per_lab' => 16,
            'demo_max_lab_bytes_per_guest' => 20971520,
        ]);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testConcurrentGuestCreatesWithCapOneAreSerialized(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for guest quota concurrency tests');
        }
        $this->settings->update(['demo_max_labs_per_guest' => 1]);
        $handle = $this->holdGuestLock();
        $processes = [];
        $blocked = true;
        try {
            $processes[] = $this->spawnWorker('create', 'a', '');
            $processes[] = $this->spawnWorker('create', 'b', '');
            $this->waitForFile($this->root . '/started-a');
            $this->waitForFile($this->root . '/started-b');
            for ($attempt = 0; $attempt < 50; $attempt++) {
                if (is_file($this->root . '/result-a') || is_file($this->root . '/result-b')) {
                    $blocked = false;
                    break;
                }
                usleep(10000);
            }
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
            foreach ($processes as $process) {
                $this->finishWorker($process);
            }
        }
        self::assertTrue($blocked, 'guest creates must wait while the guest quota lock is held');
        $results = [$this->readResult('a'), $this->readResult('b')];
        $successes = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) === true));
        $rejected = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? true) === false));
        self::assertCount(1, $successes, json_encode($results));
        self::assertCount(1, $rejected, json_encode($results));
        self::assertSame(422, $rejected[0]['status']);
        self::assertStringContainsString('at most 1 labs per guest', (string) $rejected[0]['message']);

        $second = (new Database($this->config))->pdo();
        $stats = (new LabRepository($this->config->labsDir, new UnlParser()))->ownedStats($this->guest);
        self::assertSame(1, $stats['count'], 'the cap-one pool must contain exactly one lab');
        self::assertSame(1, (int) $second->query(
            'SELECT COUNT(*) FROM users WHERE id = ' . $second->quote($this->guest)
        )->fetchColumn());
        self::assertCount(1, glob($this->config->labsDir . '/*.unl') ?: []);
    }

    public function testConcurrentGuestReplacementsRespectByteCapAndReserveNothingOnFailure(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for guest quota concurrency tests');
        }
        $service = $this->service();
        $nodes = [];
        for ($index = 1; $index <= 9; $index++) {
            $nodes[] = [
                'id' => (string) $index,
                'name' => 'PC' . $index,
                'type' => 'vpcs',
                'template' => 'vpcs',
                'config' => str_repeat('c', 60000),
                'interfaces' => [],
            ];
        }
        $first = $service->create(['name' => 'Replacement One', 'nodes' => $nodes], 'author', $this->guest, null, false);
        $second = $service->create(['name' => 'Replacement Two', 'nodes' => $nodes], 'author', $this->guest, null, false);
        $firstPath = $this->config->labsDir . '/' . $first['path'];
        $secondPath = $this->config->labsDir . '/' . $second['path'];
        $cap = filesize($firstPath) + filesize($secondPath) + 150;
        self::assertGreaterThanOrEqual(1048576, $cap);
        $this->settings->update(['demo_max_lab_bytes_per_guest' => $cap]);

        $handle = $this->holdGuestLock();
        $processes = [];
        $blocked = true;
        try {
            $processes[] = $this->spawnWorker('save', 'a', (string) $first['id'], 100);
            $processes[] = $this->spawnWorker('save', 'b', (string) $second['id'], 100);
            $this->waitForFile($this->root . '/started-a');
            $this->waitForFile($this->root . '/started-b');
            for ($attempt = 0; $attempt < 50; $attempt++) {
                if (is_file($this->root . '/result-a') || is_file($this->root . '/result-b')) {
                    $blocked = false;
                    break;
                }
                usleep(10000);
            }
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
            foreach ($processes as $process) {
                $this->finishWorker($process);
            }
        }
        self::assertTrue($blocked, 'guest replacements must wait while the guest quota lock is held');
        $results = ['a' => $this->readResult('a'), 'b' => $this->readResult('b')];
        $successes = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) === true));
        $rejected = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? true) === false));
        self::assertCount(1, $successes, json_encode($results));
        self::assertCount(1, $rejected, json_encode($results));
        self::assertSame(422, $rejected[0]['status']);
        self::assertStringContainsString('bytes of lab data', (string) $rejected[0]['message']);

        $stats = (new LabRepository($this->config->labsDir, new UnlParser()))->ownedStats($this->guest);
        self::assertSame(2, $stats['count']);
        self::assertLessThanOrEqual($cap, $stats['bytes'], 'the final guest bytes must stay under the cap');

        $failedWorker = ($results['a']['ok'] ?? false) ? 'b' : 'a';
        $failedLab = $failedWorker === 'a' ? $first : $second;
        $failedPath = $failedWorker === 'a' ? $firstPath : $secondPath;
        $beforeFailed = (string) file_get_contents($failedPath);

        try {
            $service->save((string) $failedLab['id'], ['description' => str_repeat('x', 200)], null, $this->guest, false);
            self::fail('an over-cap replacement must be rejected without consuming quota');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame($beforeFailed, (string) file_get_contents($failedPath));

        $fitted = $service->save(
            (string) $failedLab['id'],
            ['description' => str_repeat('x', 10)],
            null,
            $this->guest,
            false,
        );
        self::assertSame(2, $fitted['revision']);
        $finalStats = (new LabRepository($this->config->labsDir, new UnlParser()))->ownedStats($this->guest);
        self::assertLessThanOrEqual($cap, $finalStats['bytes']);
    }

    private function service(): LabService
    {
        $agent = new AgentClient($this->config, static fn (string $method, string $path, array $payload): array => [200, '{"ok":true,"result":{}}']);

        return new LabService(
            $this->config,
            new UnlParser(),
            new UnlWriter(),
            $agent,
            new LabLocks($this->pdo),
            new ImageReferences($this->pdo, $this->config),
            demoGuard: new DemoGuard(
                $this->pdo,
                $this->settings,
                new DemoPolicy(),
                new TemplateRepository($this->config),
                new LabRepository($this->config->labsDir, new UnlParser()),
            ),
            settings: $this->settings,
        );
    }

    /**
     * @return resource
     */
    private function holdGuestLock(): mixed
    {
        $directory = $this->config->labsDir . '/.locks';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory . '/guest-' . hash('sha256', $this->guest) . '.lock';
        $handle = fopen($path, 'c+');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX));

        return $handle;
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function spawnWorker(string $operation, string $worker, string $lab, int $pad = 0): array
    {
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = dirname(__DIR__) . '/vendor/autoload.php';
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_OP'] = $operation;
        $env['TERALAB_GUEST'] = $this->guest;
        $env['TERALAB_WORKER'] = $worker;
        $env['TERALAB_LAB'] = $lab;
        $env['TERALAB_PAD'] = (string) $pad;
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
        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $status = proc_close($worker['process']);
        self::assertSame(0, $status, 'guest quota worker failed: ' . $stderr . $stdout);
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
