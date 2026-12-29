<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Bootstrap;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\System\RestoreManager;
use TeraLab\Api\Tests\Support\RestoreFixture;

final class RestoreManagerTest extends TestCase
{
    use RestoreFixture;

    private string $root;
    private Config $config;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-restore-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data/restore', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function createLiveDatabase(?string $sessionTtl = null): void
    {
        $pdo = $this->migratedFixtureDatabase($this->config, $this->config->dbPath);
        if ($sessionTtl !== null) {
            $pdo->prepare(
                "INSERT INTO settings (key, value, updated_at) VALUES ('session_ttl', :value, 1) "
                . 'ON CONFLICT(key) DO UPDATE SET value = :value'
            )->execute([':value' => $sessionTtl]);
        }
        $pdo = null;
    }

    private function fixtureBytes(?string $sessionTtl = null): string
    {
        $path = $this->root . '/staged-' . bin2hex(random_bytes(5)) . '.sdb';
        $pdo = $this->migratedFixtureDatabase($this->config, $path);
        if ($sessionTtl !== null) {
            $pdo->prepare(
                "INSERT INTO settings (key, value, updated_at) VALUES ('session_ttl', :value, 1) "
                . 'ON CONFLICT(key) DO UPDATE SET value = :value'
            )->execute([':value' => $sessionTtl]);
        }
        $pdo = null;
        clearstatcache(true, $path);
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        @unlink($path);
        @unlink($path . '-wal');
        @unlink($path . '-shm');

        return $bytes;
    }

    private function stageDatabase(string $bytes, string $marker = '1'): void
    {
        $directory = $this->config->dataDir . '/restore';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents($directory . '/database.sdb', $bytes);
        file_put_contents($directory . '/pending', $marker);
    }

    private function sessionTtl(): int
    {
        $pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statement = $pdo->query("SELECT value FROM settings WHERE key = 'session_ttl'");
        $value = $statement === false ? false : $statement->fetchColumn();
        $pdo = null;

        return is_string($value) || is_int($value) ? (int) $value : -1;
    }

    public function testAppliesStagedDatabaseAndKeepsABackup(): void
    {
        $this->createLiveDatabase('111');
        $this->stageDatabase($this->fixtureBytes('222'));

        RestoreManager::applyPending($this->config);

        self::assertSame(222, $this->sessionTtl());
        self::assertFileDoesNotExist($this->config->dataDir . '/restore/database.sdb');
        self::assertFileDoesNotExist($this->config->dataDir . '/restore/pending');
        $backups = glob($this->config->dbPath . '.pre-restore-*') ?: [];
        self::assertCount(1, $backups);
        $backup = new PDO('sqlite:' . $backups[0], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('111', (string) $backup->query(
            "SELECT value FROM settings WHERE key = 'session_ttl'"
        )->fetchColumn());
        $backup = null;
    }

    public function testStagedRestoreIsTightenedBeforeApplying(): void
    {
        $this->createLiveDatabase('111');
        $staged = $this->config->dataDir . '/restore/database.sdb';
        $marker = $this->config->dataDir . '/restore/pending';
        file_put_contents($staged, $this->fixtureBytes('222'));
        file_put_contents($marker, '1');
        chmod($this->config->dataDir . '/restore', 0770);
        chmod($staged, 0644);
        chmod($marker, 0644);

        RestoreManager::applyPending($this->config);
        clearstatcache();

        self::assertSame(222, $this->sessionTtl());
        self::assertSame(0600, fileperms($this->config->dbPath) & 0777);
        self::assertSame(0700, fileperms($this->config->dataDir . '/restore') & 0777);
        $backups = glob($this->config->dbPath . '.pre-restore-*') ?: [];
        self::assertCount(1, $backups);
        self::assertSame(0600, fileperms((string) $backups[0]) & 0777);
    }

    public function testDoesNothingWithoutAMarker(): void
    {
        $this->createLiveDatabase('111');
        $stagedBytes = $this->fixtureBytes('222');
        file_put_contents($this->config->dataDir . '/restore/database.sdb', $stagedBytes);

        RestoreManager::applyPending($this->config);

        self::assertSame(111, $this->sessionTtl());
        self::assertFileExists($this->config->dataDir . '/restore/database.sdb');
    }

    public function testAppliesSupportedOlderDatabaseAndRefreshesBootstrapMarker(): void
    {
        $this->createLiveDatabase('111');
        $pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $bootstrap = new Bootstrap($this->config, new Migrator($pdo, $this->config->migrationsDir()));
        $fingerprint = $bootstrap->fingerprint();
        $pdo = null;
        file_put_contents(
            $this->config->dataDir . '/.bootstrap.json',
            json_encode(['fingerprint' => $fingerprint, 'version' => $this->config->version(), 'migrated_at' => 1], JSON_THROW_ON_ERROR)
        );

        $oldMigrations = $this->partialMigrationDir($this->config, ['001_initial.sql']);
        $oldPath = $this->root . '/old.sdb';
        $old = $this->migratedFixtureDatabase($this->config, $oldPath, $oldMigrations);
        $old->exec(
            "INSERT INTO users (id, username, password_hash, role, expiration, created_at, updated_at) "
            . "VALUES ('legacy-id', 'legacy-user', 'unused', 'admin', -1, 1, 1)"
        );
        $old = null;
        $oldBytes = (string) file_get_contents($oldPath);
        @unlink($oldPath);
        $this->stageDatabase($oldBytes);

        RestoreManager::applyPending($this->config);

        $live = new PDO('sqlite:' . $this->config->dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $applied = $live->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $expected = [];
        foreach (glob($this->config->migrationsDir() . '/*') ?: [] as $file) {
            $expected[] = basename($file);
        }
        sort($expected);
        self::assertSame($expected, $applied, 'the staged older database must be migrated before installation');
        self::assertSame(
            'legacy-user',
            (string) $live->query("SELECT username FROM users WHERE id = 'legacy-id'")->fetchColumn()
        );
        $live = null;

        $marker = json_decode((string) file_get_contents($this->config->dataDir . '/.bootstrap.json'), true);
        self::assertIsArray($marker);
        self::assertSame($fingerprint, $marker['fingerprint'] ?? null);
    }

    public function testRejectsMalformedStagedDatabaseQuarantinesAndDoesNotRepeat(): void
    {
        $this->createLiveDatabase('111');
        $this->stageDatabase('broken database bytes');

        try {
            RestoreManager::applyPending($this->config);
            self::fail('a malformed staged database must be rejected');
        } catch (\Throwable $exception) {
            self::assertNotSame('', $exception->getMessage());
        }
        self::assertSame(111, $this->sessionTtl());
        self::assertFileDoesNotExist($this->config->dataDir . '/restore/database.sdb');
        self::assertFileDoesNotExist($this->config->dataDir . '/restore/pending');
        $quarantine = glob($this->config->dataDir . '/restore/quarantine/*') ?: [];
        self::assertNotSame([], $quarantine, 'invalid pending work must be quarantined');

        // A second request must not fail again on the same invalid work.
        RestoreManager::applyPending($this->config);
        self::assertSame(111, $this->sessionTtl());
    }

    public function testApplyReplacesDatabaseByRenameAndKeepsRecoverableSnapshot(): void
    {
        $this->createLiveDatabase('111');
        $oldLink = $this->root . '/live-before.sdb';
        self::assertTrue(link($this->config->dbPath, $oldLink));
        $oldHash = hash_file('sha256', $oldLink);
        $this->stageDatabase($this->fixtureBytes('222'));

        RestoreManager::applyPending($this->config);

        self::assertSame(222, $this->sessionTtl());
        self::assertSame($oldHash, hash_file('sha256', $oldLink), 'the live database must be replaced by rename, not edited in place');
        $backups = glob($this->config->dbPath . '.pre-restore-*') ?: [];
        self::assertCount(1, $backups);
        $backup = new PDO('sqlite:' . $backups[0], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('111', (string) $backup->query(
            "SELECT value FROM settings WHERE key = 'session_ttl'"
        )->fetchColumn());
        $backup = null;
    }

    public function testWalWritesSurviveInRollbackSnapshot(): void
    {
        $this->createLiveDatabase('111');
        $writer = new PDO('sqlite:' . $this->config->dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $writer->exec('PRAGMA journal_mode = WAL');
        $writer->exec('PRAGMA wal_autocheckpoint = 0');
        $writer->exec("INSERT INTO settings (key, value, updated_at) VALUES ('wal_probe', 'present', 1) "
            . 'ON CONFLICT(key) DO UPDATE SET value = \'present\'');
        $wal = $this->config->dbPath . '-wal';
        clearstatcache(true, $wal);
        if (!is_file($wal) || (filesize($wal) ?: 0) === 0) {
            $writer = null;
            self::markTestSkipped('this SQLite build did not retain a WAL file for the fixture');
        }
        $this->stageDatabase($this->fixtureBytes('222'));

        RestoreManager::applyPending($this->config);

        $writer = null;
        self::assertSame(222, $this->sessionTtl());
        $backups = glob($this->config->dbPath . '.pre-restore-*') ?: [];
        self::assertCount(1, $backups);
        $backup = new PDO('sqlite:' . $backups[0], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('present', (string) $backup->query(
            "SELECT value FROM settings WHERE key = 'wal_probe'"
        )->fetchColumn());
        $backup = null;
    }

    public function testSameSecondRestoresProduceDistinctRollbackBackups(): void
    {
        $this->createLiveDatabase('100');
        $fixtures = [];
        for ($i = 1; $i <= 5; $i++) {
            $fixtures[$i] = $this->fixtureBytes((string) (100 + $i));
        }
        for ($i = 1; $i <= 5; $i++) {
            $this->stageDatabase($fixtures[$i]);
            RestoreManager::applyPending($this->config);
            self::assertSame(100 + $i, $this->sessionTtl());
        }
        $backups = glob($this->config->dbPath . '.pre-restore-*') ?: [];
        self::assertCount(5, $backups, 'same-second restores must not overwrite earlier rollback snapshots');
        self::assertSame(count($backups), count(array_unique($backups)));
    }

    public function testActiveRequestSharedGuardBlocksReplacementUntilReleased(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required to hold a shared database guard');
        }
        $this->createLiveDatabase('111');
        $this->stageDatabase($this->fixtureBytes('222'));
        $ready = $this->root . '/reader-ready';
        $autoload = dirname(__DIR__) . '/vendor/autoload.php';
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$pdo = (new TeraLab\Api\Database\Database($config))->pdo();
file_put_contents(getenv('TERALAB_READY'), '1');
usleep(700000);
CHILD;
        $env = getenv();
        $env['TERALAB_AUTOLOAD'] = $autoload;
        $env['TERALAB_ROOT'] = $this->root;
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
            self::assertFileExists($ready, 'the reader did not acquire its database handle');
            $started = microtime(true);
            RestoreManager::applyPending($this->config);
            $elapsed = microtime(true) - $started;
            self::assertGreaterThan(0.3, $elapsed, 'replacement must wait for active request handles to drain');
            self::assertSame(222, $this->sessionTtl());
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

    public function testApplyPendingRefusesToUpgradeAnInProcessSharedGuard(): void
    {
        $this->createLiveDatabase('111');
        $this->stageDatabase($this->fixtureBytes('222'));
        $pdo = (new Database($this->config))->pdo();
        self::assertNotFalse($pdo->query('SELECT 1'));

        try {
            RestoreManager::applyPending($this->config);
            self::fail('a request already holding a shared guard must not upgrade to an exclusive replacement');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('shared', strtolower($exception->getMessage()));
        }
        self::assertSame(111, $this->sessionTtl());
    }

    public function testRestartRecoveryRollsBackInterruptedPublications(): void
    {
        $this->createLiveDatabase('111');
        $labs = $this->config->labsDir;
        file_put_contents($labs . '/Existing.unl', 'old');
        $restore = $this->config->dataDir . '/restore';
        $work = $restore . '/.work-interrupted';
        mkdir($work, 0700, true);
        file_put_contents($work . '/backup-0', 'old');
        $journal = [
            'version' => 1,
            'operation' => 'interrupted',
            'phase' => 'publishing',
            'targets' => [
                [
                    'root' => 'labs',
                    'relative' => 'Existing.unl',
                    'existed' => true,
                    'backup' => 'backup-0',
                    'mode' => 0640,
                ],
                [
                    'root' => 'labs',
                    'relative' => 'Interrupted.unl',
                    'existed' => false,
                    'backup' => null,
                    'mode' => 0640,
                ],
            ],
            'created_dirs' => [],
        ];
        file_put_contents($work . '/journal.json', json_encode($journal, JSON_THROW_ON_ERROR));
        file_put_contents($work . '/progress.log', "attempt 0\ndone 0\nattempt 1\ndone 1\n");
        file_put_contents($labs . '/Existing.unl', 'new');
        file_put_contents($labs . '/Interrupted.unl', 'partial');

        RestoreManager::applyPending($this->config);

        self::assertSame('old', file_get_contents($labs . '/Existing.unl'));
        self::assertFileDoesNotExist($labs . '/Interrupted.unl');
        self::assertDirectoryDoesNotExist($work);
        self::assertSame(111, $this->sessionTtl());
    }

    public function testTwoWorkersRacingApplyInstallTheDatabaseOnce(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for the concurrent apply test');
        }
        $this->createLiveDatabase('111');
        $this->stageDatabase($this->fixtureBytes('222'));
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
TeraLab\Api\System\RestoreManager::applyPending($config);
echo 'ok';
CHILD;
        $processes = [];
        try {
            for ($worker = 0; $worker < 2; $worker++) {
                $env = getenv();
                $env['TERALAB_AUTOLOAD'] = $autoload;
                $env['TERALAB_ROOT'] = $this->root;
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
            for ($attempt = 0; $attempt < 500 && (!is_file($this->root . '/ready-0') || !is_file($this->root . '/ready-1')); $attempt++) {
                usleep(10000);
            }
            file_put_contents($this->root . '/go', '1');
            foreach ($processes as $entry) {
                $stdout = stream_get_contents($entry['pipes'][1]);
                $stderr = stream_get_contents($entry['pipes'][2]);
                foreach ($entry['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                $status = proc_close($entry['process']);
                self::assertSame(0, $status, 'both racing workers must exit cleanly: ' . $stderr . $stdout);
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
        self::assertSame(222, $this->sessionTtl());
        self::assertFileDoesNotExist($this->config->dataDir . '/restore/pending');
        self::assertFileDoesNotExist($this->config->dataDir . '/restore/database.sdb');
        self::assertCount(1, glob($this->config->dbPath . '.pre-restore-*') ?: []);
        $pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('ok', (string) $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $pdo = null;
    }
}
