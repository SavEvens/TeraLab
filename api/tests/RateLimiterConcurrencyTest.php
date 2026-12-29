<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Auth\RateLimiter;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;

/**
 * Count-based decisions and reservations must be one atomic step.
 */
final class RateLimiterConcurrencyTest extends TestCase
{
    private const WORKER_CODE = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$worker = getenv('TERALAB_WORKER');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
$limiter = new TeraLab\Api\Auth\RateLimiter($pdo);
$key = getenv('TERALAB_KEY');
$ip = getenv('TERALAB_IP');
$cap = (int) getenv('TERALAB_CAP');
file_put_contents($root . '/ready-' . $worker, '1');
while (!is_file($root . '/go')) {
    usleep(5000);
}
$out = ['ok' => false];
try {
    if (method_exists($limiter, 'reserve')) {
        $limiter->reserve($key, $ip, $cap, 900, 'limited');
        $out = ['ok' => true];
    } else {
        // Parent reproduction: the decision (SELECT) and reservation (INSERT)
        // are separate. Pause all workers after the decision, then let every
        // worker reserve; the cap is bypassed on the parent commit.
        $limiter->assertCountBelow($key, $ip, $cap, 900, 'limited');
        file_put_contents($root . '/decided-' . $worker, '1');
        while (!is_file($root . '/release')) {
            usleep(5000);
        }
        $limiter->consume($key, $ip);
        $out = ['ok' => true];
    }
} catch (TeraLab\Api\Http\HttpException $exception) {
    $out = ['ok' => false, 'status' => $exception->status];
}
file_put_contents($root . '/result-' . $worker, json_encode($out));
CHILD;

    private string $root;
    private Config $config;
    private PDO $pdo;
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-c5-ratelimit-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $this->limiter = new RateLimiter($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testParallelWorkersAdmitAtMostTheCountBudgetCap(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the rate-limit concurrency test');
        }
        $workers = 8;
        $cap = 3;
        $key = 'budget:parallel';
        $ip = '192.0.2.1';
        $processes = [];
        try {
            for ($worker = 0; $worker < $workers; $worker++) {
                $processes[] = $this->spawnWorker($worker, $key, $ip, $cap);
            }
            $this->waitForFiles($this->root, 'ready-', $workers);
            file_put_contents($this->root . '/go', '1');

            // On the fixed atomic path workers complete and write results.
            // On the parent path they pause after the separate SELECT, so wait
            // for all decisions and then release every reservation.
            for ($attempt = 0; $attempt < 500; $attempt++) {
                if ($this->allFilesExist($this->root, 'result-', $workers)) {
                    break;
                }
                if ($this->allFilesExist($this->root, 'decided-', $workers)) {
                    file_put_contents($this->root . '/release', '1');
                    break;
                }
                usleep(10000);
            }

            $results = [];
            foreach ($processes as $worker => [$process, $pipes]) {
                $stdout = (string) stream_get_contents($pipes[1]);
                $stderr = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit = proc_close($process);
                self::assertSame(0, $exit, 'worker ' . $worker . ' failed: ' . $stdout . $stderr);
                $path = $this->root . '/result-' . $worker;
                self::assertFileExists($path);
                $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($decoded);
                $results[] = $decoded;
            }
        } finally {
            if (!is_file($this->root . '/go')) {
                @file_put_contents($this->root . '/go', '1');
            }
            if (!is_file($this->root . '/release')) {
                @file_put_contents($this->root . '/release', '1');
            }
            foreach ($processes as [$process, $pipes]) {
                if (is_resource($process)) {
                    foreach ($pipes as $pipe) {
                        if (is_resource($pipe)) {
                            @fclose($pipe);
                        }
                    }
                    @proc_close($process);
                }
            }
        }

        $admitted = array_filter($results, static fn (array $row): bool => ($row['ok'] ?? false) === true);
        $limited = array_filter($results, static fn (array $row): bool => ($row['status'] ?? null) === 429);
        self::assertCount($cap, $admitted, 'at most the cap may be admitted: ' . json_encode($results));
        self::assertCount($workers - $cap, $limited, 'remaining workers must get 429');

        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE username = :username AND ip = :ip'
        );
        $statement->execute([':username' => $key, ':ip' => $ip]);
        self::assertSame($cap, (int) $statement->fetchColumn());
    }

    public function testReserveHonorsExpiryClearAndMultiBudgetAtomicity(): void
    {
        $this->limiter->reserve('budget:key', '192.0.2.1', 2, 900, 'limited');
        $this->limiter->reserve('budget:key', '192.0.2.1', 2, 900, 'limited');
        try {
            $this->limiter->reserve('budget:key', '192.0.2.1', 2, 900, 'limited');
            self::fail('The count budget admitted past the cap.');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(429, $exception->status);
        }

        // Rows older than the window no longer count.
        $this->pdo->exec(
            'UPDATE login_attempts SET attempted_at = ' . (time() - 901)
            . " WHERE username = 'budget:key'"
        );
        $this->limiter->reserve('budget:key', '192.0.2.1', 2, 900, 'limited');

        // clear() resets the budget.
        $this->limiter->clear('budget:key', '192.0.2.1');
        $this->limiter->reserve('budget:key', '192.0.2.1', 2, 900, 'limited');
        $this->limiter->reserve('budget:key', '192.0.2.1', 2, 900, 'limited');

        // A multi-budget reservation rolls back every bucket when one is full.
        $this->limiter->reserveMany([
            ['key' => 'multi:a', 'ip' => '192.0.2.2', 'max' => 1, 'windowSeconds' => 900, 'message' => 'a'],
            ['key' => 'multi:b', 'ip' => '192.0.2.2', 'max' => 1, 'windowSeconds' => 900, 'message' => 'b'],
        ]);
        try {
            $this->limiter->reserveMany([
                ['key' => 'multi:a', 'ip' => '192.0.2.2', 'max' => 1, 'windowSeconds' => 900, 'message' => 'a'],
                ['key' => 'multi:b', 'ip' => '192.0.2.2', 'max' => 1, 'windowSeconds' => 900, 'message' => 'b'],
            ]);
            self::fail('A multi-budget reservation exceeded its cap.');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('a', $exception->getMessage());
        }
        self::assertSame(
            1,
            $this->limiter->count('multi:b', '192.0.2.2', 900),
            'a rejected multi-budget reservation must not add rows to any bucket'
        );
    }

    public function testSuccessfulLoginClearsOnlyItsReservationsAmongSimultaneousFailures(): void
    {
        $ip = '198.51.100.44';
        $alice = $this->limiter->reserveLoginFailure('alice', $ip);
        $bob = $this->limiter->reserveLoginFailure('bob', $ip);
        $carolPrior = $this->limiter->reserveLoginFailure('carol', $ip);
        $carolSuccess = $this->limiter->reserveLoginFailure('carol', $ip);
        // Simulate concurrent failures reserving while the successful attempt
        // is verifying, including one for the same username and source.
        $carolLate = $this->limiter->reserveLoginFailure('carol', $ip);
        $dave = $this->limiter->reserveLoginFailure('dave', $ip);

        $this->limiter->clearLoginSuccess(
            'carol',
            $ip,
            $carolSuccess['username_id'],
            $carolSuccess['ip_id'],
        );

        self::assertFalse($this->rowExists($carolPrior['username_id']), 'prior failures reset on success');
        self::assertFalse($this->rowExists($carolSuccess['username_id']));
        self::assertFalse($this->rowExists($carolSuccess['ip_id']), 'only the successful IP reservation clears');
        self::assertTrue($this->rowExists($alice['ip_id']));
        self::assertTrue($this->rowExists($bob['ip_id']));
        self::assertTrue($this->rowExists($carolLate['ip_id']), 'concurrent failure IP reservation survives');
        self::assertTrue($this->rowExists($dave['ip_id']));
        self::assertTrue($this->rowExists($carolLate['username_id']), 'concurrent same-name failure survives');
        self::assertTrue($this->rowExists($alice['username_id']));
        self::assertTrue($this->rowExists($bob['username_id']));

        self::assertSame(1, $this->limiter->count('carol', $ip, 900));
        $ipRows = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE username = :key AND ip = :ip AND success = 0'
        );
        $ipRows->execute([':key' => RateLimiter::LOGIN_IP_KEY_PREFIX . $ip, ':ip' => '*']);
        self::assertSame(5, (int) $ipRows->fetchColumn());
    }

    private function rowExists(int $id): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE id = :id');
        $statement->execute([':id' => $id]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function spawnWorker(int $worker, string $key, string $ip, int $cap): array
    {
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = dirname(__DIR__) . '/vendor/autoload.php';
        $env['TERALAB_ROOT'] = $this->root;
        $env['TERALAB_WORKER'] = (string) $worker;
        $env['TERALAB_KEY'] = $key;
        $env['TERALAB_IP'] = $ip;
        $env['TERALAB_CAP'] = (string) $cap;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', self::WORKER_CODE],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process, 'cannot spawn rate-limit worker');
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    private function waitForFiles(string $directory, string $prefix, int $count): void
    {
        for ($attempt = 0; $attempt < 500; $attempt++) {
            if ($this->allFilesExist($directory, $prefix, $count)) {
                return;
            }
            usleep(10000);
        }
        self::fail('Timed out waiting for ' . $prefix . '* worker markers.');
    }

    private function allFilesExist(string $directory, string $prefix, int $count): bool
    {
        for ($index = 0; $index < $count; $index++) {
            if (!is_file($directory . '/' . $prefix . $index)) {
                return false;
            }
        }

        return true;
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
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
