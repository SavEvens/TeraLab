<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLocks;

final class LabLocksTest extends TestCase
{
    private string $root;
    private Config $config;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-lablocks-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $this->insertUser('user-a', 'editor');
        $this->insertUser('user-b', 'editor');
        $this->insertUser('admin-a', 'admin');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testConcurrentAcquireAllowsExactlyOneNonAdminOwner(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the concurrent lab lock test');
        }
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$worker = getenv('TERALAB_WORKER');
$user = getenv('TERALAB_USER');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$locks = new TeraLab\Api\Labs\LabLocks($pdo);
file_put_contents($root . '/ready-' . $worker, '1');
for ($i = 0; $i < 1000 && !is_file($root . '/go'); $i++) {
    usleep(10000);
}
try {
    $lease = $locks->acquire('race-lab', $user, false);
    $out = ['ok' => true, 'user' => $lease['user_id'] ?? null];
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
        $processes = [];
        try {
            for ($worker = 0; $worker < 2; $worker++) {
                $env = getenv();
                $env['TERALAB_AUTOLOAD'] = $autoload;
                $env['TERALAB_ROOT'] = $this->root;
                $env['TERALAB_WORKER'] = (string) $worker;
                $env['TERALAB_USER'] = $worker === 0 ? 'user-a' : 'user-b';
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
            for ($attempt = 0; $attempt < 1000; $attempt++) {
                if (is_file($this->root . '/ready-0') && is_file($this->root . '/ready-1')) {
                    break;
                }
                usleep(10000);
            }
            self::assertFileExists($this->root . '/ready-0');
            self::assertFileExists($this->root . '/ready-1');

            // Hold SQLite's writer lock while both workers attempt acquire().
            // Without an atomic transaction both finish their stale read first
            // and then overwrite each other; the transaction serializes them.
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                file_put_contents($this->root . '/go', '1');
                usleep(300000);
            } finally {
                $this->pdo->exec('COMMIT');
            }
            foreach ($processes as $entry) {
                $stdout = stream_get_contents($entry['pipes'][1]);
                $stderr = stream_get_contents($entry['pipes'][2]);
                foreach ($entry['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                $status = proc_close($entry['process']);
                self::assertSame(0, $status, 'lab lock worker failed: ' . $stderr . $stdout);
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

        $results = [];
        for ($worker = 0; $worker < 2; $worker++) {
            $results[] = json_decode((string) file_get_contents($this->root . '/result-' . $worker), true, 512, JSON_THROW_ON_ERROR);
        }
        $successes = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) === true));
        $conflicts = array_values(array_filter($results, static fn (array $r): bool => ($r['ok'] ?? true) === false));
        self::assertCount(1, $successes, 'exactly one worker may acquire the lock: ' . json_encode($results));
        self::assertCount(1, $conflicts, 'the other worker must get a conflict: ' . json_encode($results));
        self::assertSame(409, $conflicts[0]['status']);
        self::assertArrayHasKey('owner', $conflicts[0]['details']);
        self::assertArrayHasKey('expires_at', $conflicts[0]['details']);
        $owner = (string) $successes[0]['user'];
        self::assertSame($owner, (string) $this->pdo->query("SELECT user_id FROM lab_locks WHERE lab_id = 'race-lab'")->fetchColumn());
    }

    public function testExpiredLockIsReplacedAndRenewalKeepsCreatedAt(): void
    {
        $locks = new LabLocks($this->pdo);
        $now = time();
        $statement = $this->pdo->prepare(
            'INSERT INTO lab_locks (lab_id, user_id, created_at, expires_at) VALUES (:lab, :user, :created, :expires)'
        );
        $statement->execute([':lab' => 'expired-lab', ':user' => 'user-a', ':created' => 100, ':expires' => $now - 10]);
        self::assertNull($locks->current('expired-lab'));
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM lab_locks WHERE lab_id = 'expired-lab'")->fetchColumn());

        $replacement = $locks->acquire('expired-lab', 'user-b', false);
        self::assertSame('user-b', $replacement['user_id']);
        self::assertGreaterThan($now - 5, (int) $replacement['created_at']);

        $statement->execute([':lab' => 'renew-lab', ':user' => 'user-a', ':created' => 100, ':expires' => $now + 100]);
        $renewed = $locks->acquire('renew-lab', 'user-a', false);
        self::assertSame(100, (int) $renewed['created_at'], 'renewal must not replace the lease identity');
        self::assertGreaterThan($now + 100, (int) $renewed['expires_at']);

        try {
            $locks->acquire('renew-lab', 'user-b', false);
            self::fail('another non-admin must not replace an active lease');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
            self::assertSame('user-a', $exception->details['owner']);
        }
        $takeover = $locks->acquire('renew-lab', 'admin-a', true);
        self::assertSame('admin-a', $takeover['user_id']);
    }

    public function testReleaseHonorsOwnerAdminAndStaleLeaseIdentity(): void
    {
        $locks = new LabLocks($this->pdo);
        $now = time();
        $statement = $this->pdo->prepare(
            'INSERT INTO lab_locks (lab_id, user_id, created_at, expires_at) VALUES (:lab, :user, :created, :expires)'
        );
        $statement->execute([':lab' => 'owner-lab', ':user' => 'user-a', ':created' => 100, ':expires' => $now + 100]);

        $locks->release('owner-lab', 'user-b', false);
        self::assertNotNull($locks->current('owner-lab'), 'a non-owner must not release another lease');

        // A stale lease handle must not delete a newer lease for the same lab.
        $locks->release('owner-lab', 'user-a', false, [
            'user_id' => 'user-a',
            'created_at' => 50,
            'expires_at' => $now + 50,
        ]);
        self::assertNotNull($locks->current('owner-lab'), 'a stale lease release must not delete the newer lease');

        $locks->release('owner-lab', 'user-a', false, [
            'user_id' => 'user-a',
            'created_at' => 100,
            'expires_at' => $now + 100,
        ]);
        self::assertNull($locks->current('owner-lab'));

        $statement->execute([':lab' => 'admin-release', ':user' => 'user-a', ':created' => 100, ':expires' => $now + 100]);
        $locks->release('admin-release', 'admin-a', true);
        self::assertNull($locks->current('admin-release'));
    }

    private function insertUser(string $id, string $role): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, guest, created_at, updated_at) '
            . 'VALUES (:id, :username, :password_hash, :role, -1, 0, :now, :now)'
        );
        $statement->execute([
            ':id' => $id,
            ':username' => $id,
            ':password_hash' => 'unused',
            ':role' => $role,
            ':now' => time(),
        ]);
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
