<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Jobs\JobService;

/**
 * Terminal job transitions must not overwrite another terminal state.
 * Actual producers create synchronous running jobs; queued-only cancellation
 * stays unreachable from production producers.
 */
final class JobStateTransitionsTest extends TestCase
{
    private string $root;
    private PDO $pdo;
    private JobService $jobs;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-c5-jobs-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = (new Database($config))->pdo();
        (new Migrator($this->pdo, $config->migrationsDir()))->migrate();
        $this->jobs = new JobService($this->pdo);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testTerminalTransitionsDoNotOverwriteAnotherTerminalState(): void
    {
        $now = time();
        $this->insertJob('reconciled', 'running', $now - 7200);
        self::assertSame(1, $this->jobs->reconcile());
        self::assertSame('failed', $this->state('reconciled'));
        $interrupted = $this->error('reconciled');
        self::assertSame('interrupted by restart', $interrupted);
        $this->jobs->succeed('reconciled', ['late' => true]);
        self::assertSame('failed', $this->state('reconciled'), 'succeed must not overwrite a reconciled failure');
        self::assertNull($this->jobResult('reconciled'));
        $this->jobs->fail('reconciled', 'late failure');
        self::assertSame($interrupted, $this->error('reconciled'));

        $this->insertJob('succeeded-job', 'running', $now);
        $this->jobs->succeed('succeeded-job', ['ok' => true]);
        self::assertSame('succeeded', $this->state('succeeded-job'));
        $this->jobs->fail('succeeded-job', 'late failure');
        self::assertSame('succeeded', $this->state('succeeded-job'), 'fail must not overwrite success');
        self::assertSame(['ok' => true], $this->jobResult('succeeded-job'));
        self::assertNull($this->error('succeeded-job'));

        $this->insertJob('failed-job', 'running', $now);
        $this->jobs->fail('failed-job', 'first failure');
        $this->jobs->succeed('failed-job', ['late' => true]);
        self::assertSame('failed', $this->state('failed-job'), 'succeed must not overwrite failure');
        self::assertSame('first failure', $this->error('failed-job'));
        self::assertNull($this->jobResult('failed-job'));

        // Synthetic queued rows cover the conditional cancel contract.
        $this->insertJob('queued-job', 'queued', $now);
        $this->jobs->cancel('queued-job');
        $cancelledState = $this->state('queued-job');
        self::assertSame('cancelled', $cancelledState);
        $this->jobs->succeed('queued-job', ['late' => true]);
        $this->jobs->fail('queued-job', 'late failure');
        self::assertSame($cancelledState, $this->state('queued-job'));
        self::assertNull($this->jobResult('queued-job'));
        self::assertNull($this->error('queued-job'));
    }

    private function insertJob(string $id, string $state, int $createdAt): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO jobs (id, type, state, progress, created_at) '
            . 'VALUES (:id, :type, :state, 0, :created)'
        );
        $statement->execute([
            ':id' => $id,
            ':type' => 'lab.start',
            ':state' => $state,
            ':created' => $createdAt,
        ]);
    }

    private function state(string $id): string
    {
        $job = $this->jobs->find($id);
        self::assertIsArray($job);

        return (string) $job['state'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jobResult(string $id): ?array
    {
        $job = $this->jobs->find($id);
        self::assertIsArray($job);
        $result = $job['result'] ?? null;
        self::assertTrue($result === null || is_array($result));

        /** @var array<string, mixed>|null $result */
        return $result;
    }

    private function error(string $id): ?string
    {
        $job = $this->jobs->find($id);
        self::assertIsArray($job);
        $error = $job['error'] ?? null;

        return is_string($error) ? $error : null;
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
