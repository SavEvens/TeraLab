<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;

final class DatabaseWalConcurrencyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-wal-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testDatabaseInitializationWaitsForLockedWalSetup(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the locked WAL setup test');
        }
        $config = Config::forTests($this->root, $this->root . '/data');
        $holder = new PDO('sqlite:' . $config->dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $holder->exec('CREATE TABLE probe (id INTEGER PRIMARY KEY)');
        $holder = null;

        $ready = $this->root . '/ready';
        $release = $this->root . '/release';
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $holderCode = <<<'CHILD'
$db = getenv('TERALAB_DB');
$ready = getenv('TERALAB_READY');
$release = getenv('TERALAB_RELEASE');
$holder = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$holder->exec('BEGIN EXCLUSIVE');
$holder->exec('INSERT INTO probe (id) VALUES (1)');
file_put_contents($ready, '1');
for ($i = 0; $i < 1000 && !is_file($release); $i++) {
    usleep(10000);
}
$holder->exec('COMMIT');
$holder = null;
CHILD;
        $holderEnv = getenv();
        $holderEnv['TERALAB_DB'] = $config->dbPath;
        $holderEnv['TERALAB_READY'] = $ready;
        $holderEnv['TERALAB_RELEASE'] = $release;
        $holderProcess = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $holderCode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $holderPipes,
            null,
            $holderEnv,
        );
        self::assertIsResource($holderProcess);
        for ($attempt = 0; $attempt < 500 && !is_file($ready); $attempt++) {
            usleep(10000);
        }
        self::assertFileExists($ready, 'the fixture lock holder did not start');

        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
file_put_contents(getenv('TERALAB_READY'), '1');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$mode = $pdo->query('PRAGMA journal_mode')->fetchColumn();
$timeout = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
echo $mode . ':' . $timeout;
CHILD;
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_READY'] = $this->root . '/initializer-ready';
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        try {
            for ($attempt = 0; $attempt < 500 && !is_file($this->root . '/initializer-ready'); $attempt++) {
                usleep(10000);
            }
            self::assertFileExists($this->root . '/initializer-ready', 'the database initializer did not start');
            usleep(600000);
            file_put_contents($release, '1');
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $status = proc_close($process);
            foreach ($holderPipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $holderStatus = proc_close($holderProcess);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            foreach ($holderPipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($holderProcess)) {
                proc_close($holderProcess);
            }
        }
        self::assertSame(0, $holderStatus);
        self::assertSame(0, $status, 'WAL setup failed while another connection held a lock: ' . $stderr . $stdout);
        self::assertSame('wal:15000', trim((string) $stdout));

        clearstatcache();
        self::assertSame(0600, fileperms($config->dbPath) & 0777);
        foreach (['-wal', '-shm'] as $suffix) {
            $sidecar = $config->dbPath . $suffix;
            if (is_file($sidecar)) {
                self::assertSame(0600, fileperms($sidecar) & 0777, $suffix . ' must be owner-only');
            }
        }
        $check = new PDO('sqlite:' . $config->dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        self::assertSame('wal', strtolower((string) $check->query('PRAGMA journal_mode')->fetchColumn()));
        $check = null;
    }

    public function testParallelFreshDatabaseInitializationAllWorkersUseProtectedWal(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the parallel WAL setup test');
        }
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$worker = getenv('TERALAB_WORKER');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
file_put_contents($root . '/ready-' . $worker, '1');
for ($i = 0; $i < 500 && !is_file($root . '/go'); $i++) {
    usleep(10000);
}
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
echo $pdo->query('PRAGMA journal_mode')->fetchColumn();
CHILD;
        for ($round = 0; $round < 8; $round++) {
            $root = $this->root . '/round-' . $round;
            mkdir($root . '/labs', 0770, true);
            mkdir($root . '/data', 0770, true);
            $processes = [];
            try {
                for ($worker = 0; $worker < 8; $worker++) {
                    $env = getenv();
                    $env['TERALAB_AUTOLOAD'] = $autoload;
                    $env['TERALAB_ROOT'] = $root;
                    $env['TERALAB_WORKER'] = (string) $worker;
                    $process = proc_open(
                        [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                        $pipes,
                        null,
                        $env,
                    );
                    self::assertIsResource($process);
                    $processes[] = ['process' => $process, 'pipes' => $pipes];
                }
                for ($attempt = 0; $attempt < 500; $attempt++) {
                    $ready = true;
                    for ($worker = 0; $worker < 8; $worker++) {
                        $ready = $ready && is_file($root . '/ready-' . $worker);
                    }
                    if ($ready) {
                        break;
                    }
                    usleep(10000);
                }
                file_put_contents($root . '/go', '1');
                foreach ($processes as $entry) {
                    $stdout = stream_get_contents($entry['pipes'][1]);
                    $stderr = stream_get_contents($entry['pipes'][2]);
                    foreach ($entry['pipes'] as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    $status = proc_close($entry['process']);
                    self::assertSame(0, $status, 'a parallel initializer failed: ' . $stderr . $stdout);
                    self::assertSame('wal', strtolower(trim((string) $stdout)));
                }
            } finally {
                foreach ($processes as $entry) {
                    foreach ($entry['pipes'] as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                }
            }
            $config = Config::forTests($root, $root . '/data');
            clearstatcache();
            self::assertSame(0600, fileperms($config->dbPath) & 0777);
            foreach (['-wal', '-shm'] as $suffix) {
                $sidecar = $config->dbPath . $suffix;
                if (is_file($sidecar)) {
                    self::assertSame(0600, fileperms($sidecar) & 0777, $suffix . ' must be owner-only');
                }
            }
            $check = new PDO('sqlite:' . $config->dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            self::assertSame('wal', strtolower((string) $check->query('PRAGMA journal_mode')->fetchColumn()));
            $check = null;
        }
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
