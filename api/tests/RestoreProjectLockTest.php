<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\System\BackupService;
use TeraLab\Api\System\RestoreManager;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Tests\Support\RestoreFixture;
use ZipArchive;

final class RestoreProjectLockTest extends TestCase
{
    use RestoreFixture;

    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-project-restore-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        if (!is_dir($this->config->projectStoreDir)) {
            mkdir($this->config->projectStoreDir, 0700, true);
        }
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    /**
     * @return string
     */
    private function projectArchive(string $labId = 'lab1'): string
    {
        $manifest = $this->projectManifest($labId, ['lab.yaml' => "lab: $labId\n"]);
        $bytes = $this->zipBytes([
            'projects/' . $labId . '/manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'projects/' . $labId . '/files/lab.yaml' => "lab: $labId\n",
        ]);

        return $bytes;
    }

    private function backupService(): BackupService
    {
        $pdo = $this->migratedFixtureDatabase($this->config, $this->config->dbPath);

        return new BackupService($this->config, $pdo, new SettingsService($pdo));
    }

    public function testRestorePreservesProjectStoreLocksAndRejectsLockEntriesFromArchive(): void
    {
        $lockPath = $this->config->projectStoreDir . '/.lock-lab1';
        file_put_contents($lockPath, 'lock-sentinel');
        chmod($lockPath, 0600);
        $lockHash = hash_file('sha256', $lockPath);

        $backup = $this->backupService();
        $result = $backup->restore($this->uploadArchiveBytes($this->projectArchive()));
        self::assertSame(2, $result['projects']);
        self::assertFileExists($this->config->projectStoreDir . '/lab1/manifest.json');
        self::assertSame($lockHash, hash_file('sha256', $lockPath));
        self::assertSame('lock-sentinel', file_get_contents($lockPath));

        foreach ([
            ['projects/.lock-lab1' => 'overwrite'],
            ['projects/.staging-lab1-aaaaaaaaaaaa/manifest.json' => '{}'],
            ['projects/lab1/../.lock-lab1' => 'overwrite'],
        ] as $entries) {
            try {
                $backup->restore($this->uploadArchiveBytes($this->zipBytes($entries)));
                self::fail('an archive targeting a project store lock must be rejected');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
            }
            self::assertSame($lockHash, hash_file('sha256', $lockPath));
            self::assertSame('lock-sentinel', file_get_contents($lockPath));
        }

        // Backups also exclude lock files from the project store.
        $archive = $backup->create();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive['path']) === true);
        self::assertFalse($zip->locateName('projects/.lock-lab1'));
        self::assertNotFalse($zip->locateName('projects/lab1/manifest.json'));
        $zip->close();
        @unlink($archive['path']);
    }

    public function testRestoreWaitsForProjectWorkingCopyLockHeldByAnotherWorker(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required to hold a project working-copy lock');
        }
        $archive = $this->projectArchive();
        $lockPath = $this->config->projectStoreDir . '/.lock-lab1';
        $code = <<<'CHILD'
$path = getenv('TERALAB_PROJECT_LOCK');
$ready = getenv('TERALAB_READY');
$operation = getenv('TERALAB_LOCK_OPERATION') === 'shared' ? LOCK_SH : LOCK_EX;
$handle = fopen($path, 'c');
if ($handle === false || !flock($handle, $operation)) {
    exit(2);
}
file_put_contents($ready, '1');
usleep(700000);
flock($handle, LOCK_UN);
fclose($handle);
CHILD;
        foreach (['shared', 'exclusive'] as $kind) {
            @unlink($lockPath);
            $ready = $this->root . '/lock-ready-' . $kind;
            $env = getenv();
            $env['TERALAB_PROJECT_LOCK'] = $lockPath;
            $env['TERALAB_READY'] = $ready;
            $env['TERALAB_LOCK_OPERATION'] = $kind;
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $env,
            );
            self::assertIsResource($process);
            try {
                for ($attempt = 0; $attempt < 500 && !is_file($ready); $attempt++) {
                    usleep(10000);
                }
                self::assertFileExists($ready, 'the project lock holder did not start');
                $started = microtime(true);
                $result = $this->backupService()->restore($this->uploadArchiveBytes($archive));
                $elapsed = microtime(true) - $started;
                self::assertSame(2, $result['projects']);
                self::assertGreaterThan(0.3, $elapsed, 'restore must wait for the held project working-copy lock (' . $kind . ')');
                self::assertFileExists($this->config->projectStoreDir . '/lab1/files/lab.yaml');
            } finally {
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                $status = proc_close($process);
            }
            self::assertSame(0, $status);
            $this->removeTree($this->config->projectStoreDir . '/lab1');
        }
    }

    public function testRestartRecoveryWaitsForProjectWorkingCopyLock(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required to hold a project working-copy lock');
        }
        $this->migratedFixtureDatabase($this->config, $this->config->dbPath);
        $labDir = $this->config->projectStoreDir . '/lab1/files';
        mkdir($labDir, 0700, true);
        file_put_contents($labDir . '/lab.yaml', 'old');
        $restore = $this->config->dataDir . '/restore';
        $work = $restore . '/.work-interrupted';
        mkdir($work, 0700, true);
        file_put_contents($work . '/backup-0', 'old');
        $journal = [
            'version' => 1,
            'operation' => 'interrupted',
            'phase' => 'publishing',
            'targets' => [[
                'root' => 'projects',
                'relative' => 'lab1/files/lab.yaml',
                'existed' => true,
                'backup' => 'backup-0',
                'mode' => 0600,
            ]],
            'created_dirs' => [],
        ];
        file_put_contents($work . '/journal.json', json_encode($journal, JSON_THROW_ON_ERROR));
        file_put_contents($work . '/progress.log', "attempt 0\ndone 0\n");
        file_put_contents($labDir . '/lab.yaml', 'new');

        $ready = $this->root . '/recovery-lock-ready';
        $lockPath = $this->config->projectStoreDir . '/.lock-lab1';
        $code = <<<'CHILD'
$path = getenv('TERALAB_PROJECT_LOCK');
$ready = getenv('TERALAB_READY');
$handle = fopen($path, 'c');
if ($handle === false || !flock($handle, LOCK_EX)) {
    exit(2);
}
file_put_contents($ready, '1');
usleep(700000);
flock($handle, LOCK_UN);
fclose($handle);
CHILD;
        $env = getenv();
        $env['TERALAB_PROJECT_LOCK'] = $lockPath;
        $env['TERALAB_READY'] = $ready;
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        try {
            for ($attempt = 0; $attempt < 500 && !is_file($ready); $attempt++) {
                usleep(10000);
            }
            self::assertFileExists($ready, 'the recovery lock holder did not start');
            $started = microtime(true);
            RestoreManager::applyPending($this->config);
            $elapsed = microtime(true) - $started;
            self::assertGreaterThan(0.3, $elapsed, 'restart recovery must wait for the project lock');
            self::assertSame('old', file_get_contents($labDir . '/lab.yaml'));
            self::assertDirectoryDoesNotExist($work);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $status = proc_close($process);
        }
        self::assertSame(0, $status);
    }
}
