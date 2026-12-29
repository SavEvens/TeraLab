<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Image\ImageReferences;
use TeraLab\Api\Image\ImageUsageLock;
use TeraLab\Api\Labs\LabInventory;
use TeraLab\Api\Labs\LabLocks;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\Tests\Support\RestoreFixture;
use TeraLab\Api\Templates\TemplateRepository;

final class ImageUsageLockTest extends TestCase
{
    use RestoreFixture;

    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-image-lock-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testNestedSharedLockIsReentrantWithinOneWorker(): void
    {
        $lock = new ImageUsageLock($this->config);

        $result = $lock->withShared(static fn (): string => $lock->withShared(static fn (): string => 'ok'));

        self::assertSame('ok', $result);
    }

    public function testExclusiveDeletionWaitsForAConcurrentNewUseAndThenSeesIt(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the image usage lock test');
        }
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$lock = new TeraLab\Api\Image\ImageUsageLock($config);
$lock->withShared(static function () use ($root): void {
    file_put_contents($root . '/ready', '1');
    for ($i = 0; $i < 2000 && !is_file($root . '/go'); $i++) {
        usleep(10000);
    }
    file_put_contents(
        $root . '/labs/new-use.unl',
        '<?xml version="1.0" encoding="UTF-8"?><lab name="New Use" id="new-use" version="1">'
        . '<topology><nodes/><networks/></topology></lab>',
    );
    file_put_contents($root . '/written', '1');
    for ($i = 0; $i < 2000 && !is_file($root . '/release'); $i++) {
        usleep(10000);
    }
});
file_put_contents($root . '/released', '1');
CHILD;

        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        try {
            $this->waitForFile($this->root . '/ready');

            $lock = new ImageUsageLock($this->config);
            $exclusiveRan = false;
            try {
                $lock->withExclusive(static function () use (&$exclusiveRan): void {
                    $exclusiveRan = true;
                }, 0.2);
                self::fail('the exclusive lock must wait for the shared new-use lock');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->status);
            }
            self::assertFalse($exclusiveRan, 'the locked callback must not run while a new use holds the lock');

            file_put_contents($this->root . '/go', '1');
            $this->waitForFile($this->root . '/written');
            file_put_contents($this->root . '/release', '1');
            $this->waitForFile($this->root . '/released');

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $status = proc_close($process);
            self::assertSame(0, $status, 'lock worker failed: ' . $stderr . $stdout);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $inventory = new LabInventory($this->config, new UnlParser());
        $scan = $lock->withExclusive(static fn () => $inventory->scan(false), 2.0);
        self::assertTrue($scan->complete());
        self::assertCount(1, $scan->labs);
        self::assertSame('new-use', $scan->labs[0]['id']);
    }

    public function testLabServiceMutationWaitsForTheExclusiveImageUsageLock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the image usage lock test');
        }
        $pdo = (new Database($this->config))->pdo();
        (new Migrator($pdo, $this->config->migrationsDir()))->migrate();
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$agent = new TeraLab\Api\Agent\AgentClient(
    $config,
    static fn (string $method, string $path, array $payload): array => [200, '{"ok":true,"result":{}}'],
);
$service = new TeraLab\Api\Labs\LabService(
    $config,
    new TeraLab\Api\Labs\UnlParser(),
    new TeraLab\Api\Labs\UnlWriter(),
    $agent,
    new TeraLab\Api\Labs\LabLocks($pdo),
    new TeraLab\Api\Image\ImageReferences($pdo, $config),
);
file_put_contents($root . '/entered', '1');
try {
    $lab = $service->create(['name' => 'Wait Lab', 'nodes' => []], 'tester');
    $out = ['ok' => true, 'id' => $lab['id'] ?? null];
} catch (Throwable $exception) {
    $out = ['ok' => false, 'error' => $exception->getMessage()];
}
file_put_contents($root . '/result.json', json_encode($out));
CHILD;

        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $process = null;
        $pipes = [];
        try {
            $lock = new ImageUsageLock($this->config);
            $lock->withExclusive(function () use (&$process, &$pipes, $code, $env): void {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    $env,
                );
                self::assertIsResource($process);
                $this->waitForFile($this->root . '/entered');
                usleep(200000);
                self::assertFileDoesNotExist(
                    $this->root . '/result.json',
                    'LabService create must wait while image deletion holds the exclusive lock',
                );
            });
            $this->waitForFile($this->root . '/result.json');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $pipes = [];
            $status = proc_close($process);
            $process = null;
            self::assertSame(0, $status, 'lab service worker failed: ' . $stderr . $stdout);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $result = json_decode((string) file_get_contents($this->root . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertTrue($result['ok'] ?? false, json_encode($result));
        $labs = glob($this->root . '/labs/*.unl') ?: [];
        self::assertCount(1, $labs);
    }

    public function testTemplatePersistenceWaitsForTheExclusiveImageUsageLock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the image usage lock test');
        }
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$repository = new TeraLab\Api\Templates\TemplateRepository($config);
file_put_contents($root . '/entered', '1');
try {
    $template = $repository->saveCustom(
        'locked-template',
        "schema: 1\nid: locked-template\nname: Locked Template\nkind: vpcs\noptions: {}\n",
    );
    $out = ['ok' => true, 'id' => $template['id'] ?? null];
} catch (Throwable $exception) {
    $out = ['ok' => false, 'error' => $exception->getMessage()];
}
file_put_contents($root . '/result.json', json_encode($out));
CHILD;

        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $process = null;
        $pipes = [];
        try {
            $lock = new ImageUsageLock($this->config);
            $lock->withExclusive(function () use (&$process, &$pipes, $code, $env): void {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    $env,
                );
                self::assertIsResource($process);
                $this->waitForFile($this->root . '/entered');
                usleep(200000);
                self::assertFileDoesNotExist(
                    $this->root . '/result.json',
                    'template persistence must wait while image deletion holds the exclusive lock',
                );
            });
            $this->waitForFile($this->root . '/result.json');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $pipes = [];
            $status = proc_close($process);
            $process = null;
            self::assertSame(0, $status, 'template worker failed: ' . $stderr . $stdout);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $result = json_decode((string) file_get_contents($this->root . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertTrue($result['ok'] ?? false, json_encode($result));
        self::assertFileExists($this->config->templatesDir . '/locked-template.yaml');
    }

    public function testTemplateImportAndDuplicateAreReentrantUnderSharedLock(): void
    {
        $repository = new TemplateRepository($this->config);
        $repository->saveCustom(
            'base-template',
            "schema: 1\nid: base-template\nname: Base Template\nkind: vpcs\noptions: {}\n",
        );
        $imported = $repository->import(
            "schema: 1\nid: imported-template\nname: Imported Template\nkind: vpcs\n",
        );
        $duplicated = $repository->duplicate('base-template');

        self::assertSame('imported-template', $imported['id']);
        self::assertSame('base-template-copy', $duplicated['id']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function startOperations(): iterable
    {
        yield 'start' => ['start'];
        yield 'startNode' => ['startNode'];
    }

    #[DataProvider('startOperations')]
    public function testRuntimeStartWaitsForTheExclusiveImageUsageLock(string $operation): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the image usage lock test');
        }
        $pdo = (new Database($this->config))->pdo();
        (new Migrator($pdo, $this->config->migrationsDir()))->migrate();
        $service = new LabService(
            $this->config,
            new UnlParser(),
            new UnlWriter(),
            new AgentClient(
                $this->config,
                static fn (string $method, string $path, array $payload): array => [200, '{"ok":true,"result":{}}'],
            ),
            new LabLocks($pdo),
            new ImageReferences($pdo, $this->config),
        );
        $lab = $service->create([
            'name' => 'Start Lock Lab',
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'image' => '',
                'console' => 'telnet',
                'cpu' => 1,
                'ram' => 128,
                'interfaces' => [],
            ]],
        ], 'tester');
        $labID = (string) $lab['id'];

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$labId = getenv('TERALAB_LAB');
$operation = getenv('TERALAB_OPERATION');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$agent = new TeraLab\Api\Agent\AgentClient($config, static function (string $method, string $path, array $payload): array {
    if (str_starts_with($path, '/v1/node.status')) {
        return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
    }
    if ($path === '/v1/lab.ensure') {
        return [200, '{"ok":true,"result":{"lab_id":"lab","bridges":{}}}'];
    }
    if ($path === '/v1/node.start') {
        return [200, json_encode([
            'ok' => true,
            'result' => [
                'id' => (string) ($payload['id'] ?? 'node'),
                'name' => (string) ($payload['name'] ?? 'PC1'),
                'state' => 'running',
            ],
        ])];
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
);
file_put_contents($root . '/entered', '1');
try {
    $result = $operation === 'start'
        ? $service->start($labId)
        : $service->startNode($labId, '1');
    $out = ['ok' => true, 'result' => $result];
} catch (Throwable $exception) {
    $out = ['ok' => false, 'error' => $exception->getMessage(), 'class' => get_class($exception)];
}
file_put_contents($root . '/result.json', json_encode($out));
CHILD;

        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_LAB'] = $labID;
        $env['TERALAB_OPERATION'] = $operation;
        $process = null;
        $pipes = [];
        try {
            $lock = new ImageUsageLock($this->config);
            $lock->withExclusive(function () use (&$process, &$pipes, $code, $env, $operation): void {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    $env,
                );
                self::assertIsResource($process);
                $this->waitForFile($this->root . '/entered');
                usleep(200000);
                self::assertFileDoesNotExist(
                    $this->root . '/result.json',
                    $operation . ' must wait while image deletion holds the exclusive lock',
                );
            });
            $this->waitForFile($this->root . '/result.json');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $pipes = [];
            $status = proc_close($process);
            $process = null;
            self::assertSame(0, $status, 'runtime start worker failed: ' . $stderr . $stdout);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $result = json_decode((string) file_get_contents($this->root . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertTrue($result['ok'] ?? false, json_encode($result));
    }

    public function testApplyPendingWaitsForTheExclusiveImageUsageLock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the image usage lock test');
        }
        $live = $this->migratedFixtureDatabase($this->config, $this->config->dbPath);
        $live->exec(
            "INSERT INTO settings (key, value, updated_at) VALUES ('session_ttl', '111', 1) "
            . "ON CONFLICT(key) DO UPDATE SET value = '111'"
        );
        $live = null;
        $restoreDir = $this->config->dataDir . '/restore';
        if (!is_dir($restoreDir)) {
            mkdir($restoreDir, 0700, true);
        }
        $staged = $this->migratedFixtureDatabase($this->config, $restoreDir . '/database.sdb');
        $staged->exec(
            "INSERT INTO settings (key, value, updated_at) VALUES ('session_ttl', '222', 1) "
            . "ON CONFLICT(key) DO UPDATE SET value = '222'"
        );
        $staged = null;
        file_put_contents($restoreDir . '/pending', '1');

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
file_put_contents($root . '/entered', '1');
try {
    TeraLab\Api\System\RestoreManager::applyPending($config);
    $out = ['ok' => true];
} catch (Throwable $exception) {
    $out = ['ok' => false, 'error' => $exception->getMessage(), 'class' => get_class($exception)];
}
file_put_contents($root . '/result.json', json_encode($out));
CHILD;

        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $process = null;
        $pipes = [];
        try {
            $lock = new ImageUsageLock($this->config);
            $lock->withExclusive(function () use (&$process, &$pipes, $code, $env): void {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    $env,
                );
                self::assertIsResource($process);
                $this->waitForFile($this->root . '/entered');
                usleep(200000);
                self::assertFileDoesNotExist(
                    $this->root . '/result.json',
                    'applyPending must wait while image deletion holds the exclusive lock',
                );
            });
            $this->waitForFile($this->root . '/result.json');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $pipes = [];
            $status = proc_close($process);
            $process = null;
            self::assertSame(0, $status, 'restore apply worker failed: ' . $stderr . $stdout);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $result = json_decode((string) file_get_contents($this->root . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertTrue($result['ok'] ?? false, json_encode($result));
        $check = new \PDO('sqlite:' . $this->config->dbPath, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        self::assertSame('222', (string) $check->query(
            "SELECT value FROM settings WHERE key = 'session_ttl'"
        )->fetchColumn());
        $check = null;
    }

    public function testBackupRestoreWaitsForTheExclusiveImageUsageLock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the image usage lock test');
        }
        $live = $this->migratedFixtureDatabase($this->config, $this->config->dbPath);
        $live = null;
        $archive = $this->root . '/restore-input.zip';
        $this->zipArchive([
            'labs/Restored.unl' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<lab name="Restored" id="restored-lab" version="1">'
                . '<topology><nodes/><networks/></topology></lab>',
        ], $archive);

        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$archive = getenv('TERALAB_ARCHIVE');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$backup = new TeraLab\Api\System\BackupService(
    $config,
    $pdo,
    new TeraLab\Api\System\SettingsService($pdo),
);
$bytes = file_get_contents($archive);
$file = new \Slim\Psr7\UploadedFile(
    (new \Slim\Psr7\Factory\StreamFactory())->createStream($bytes),
    'backup.zip',
    'application/zip',
    strlen($bytes),
    UPLOAD_ERR_OK,
);
file_put_contents($root . '/entered', '1');
try {
    $result = $backup->restore($file);
    $out = ['ok' => true, 'result' => $result];
} catch (Throwable $exception) {
    $out = ['ok' => false, 'error' => $exception->getMessage(), 'class' => get_class($exception)];
}
file_put_contents($root . '/result.json', json_encode($out));
CHILD;

        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_ARCHIVE'] = $archive;
        $process = null;
        $pipes = [];
        try {
            $lock = new ImageUsageLock($this->config);
            $lock->withExclusive(function () use (&$process, &$pipes, $code, $env): void {
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    $env,
                );
                self::assertIsResource($process);
                $this->waitForFile($this->root . '/entered');
                usleep(200000);
                self::assertFileDoesNotExist(
                    $this->root . '/result.json',
                    'backup restore must wait while image deletion holds the exclusive lock',
                );
            });
            $this->waitForFile($this->root . '/result.json');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $pipes = [];
            $status = proc_close($process);
            $process = null;
            self::assertSame(0, $status, 'backup restore worker failed: ' . $stderr . $stdout);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }

        $result = json_decode((string) file_get_contents($this->root . '/result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertTrue($result['ok'] ?? false, json_encode($result));
        self::assertFileExists($this->config->labsDir . '/Restored.unl');
    }

    private function waitForFile(string $path): void
    {
        for ($attempt = 0; $attempt < 1000; $attempt++) {
            if (is_file($path)) {
                return;
            }
            usleep(10000);
        }
        self::fail('timed out waiting for ' . basename($path));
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
