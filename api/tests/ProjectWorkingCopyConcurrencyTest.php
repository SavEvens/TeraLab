<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;

final class ProjectWorkingCopyConcurrencyTest extends TestCase
{
    private string $root;
    private Config $config;
    private ProjectWorkingCopyStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-working-copy-concurrency-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->store = new ProjectWorkingCopyStore($this->config);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testCleanupSkipsActiveStagingDuringConcurrentReplace(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-active', $v1);
        $ready = $this->root . '/writer-ready';
        $go = $this->root . '/writer-go';
        $writer = $this->startReplaceWorker(
            'lab-active',
            ['lab.yaml' => "v2\n", 'devices/r1.yaml' => "device v2\n"],
            1,
            $ready,
            $go,
            null,
        );

        try {
            self::assertTrue($this->waitForPath($ready, $writer), 'writer did not pause before swap');
            $staging = glob($this->config->projectStoreDir . '/.staging-lab-active-*') ?: [];
            self::assertCount(1, $staging, 'writer must hold one active staging tree');
            self::assertDirectoryExists($staging[0]);

            $removed = $this->store->cleanupOrphans();

            self::assertSame(0, $removed, 'cleanup must not remove an active staging tree');
            self::assertDirectoryExists($staging[0], 'cleanup must preserve the active staging tree');
            file_put_contents($go, '1');
            $result = $this->finishChild($writer);
            self::assertSame(0, $result['status'], $result['stderr']);
            self::assertSame('2', trim($result['stdout']));
            $loaded = $this->store->load('lab-active');
            self::assertSame(2, $loaded['manifest']['projectRevision']);
            self::assertSame("v2\n", $loaded['snapshot']->content('lab.yaml'));
            self::assertSame("device v2\n", $loaded['snapshot']->content('devices/r1.yaml'));
        } finally {
            if (is_dir($this->root) && !is_file($go)) {
                file_put_contents($go, '1');
            }
            $this->closeChild($writer);
        }
    }

    public function testCleanupRecoversTheOnlyOldTreeWhenLiveIsMissing(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-recover', $v1);
        $live = $this->config->projectStoreDir . '/lab-recover';
        $old = $this->config->projectStoreDir . '/.old-lab-recover-0123456789ab';
        self::assertTrue(@rename($live, $old));

        self::assertSame(0, $this->store->cleanupOrphans());
        self::assertDirectoryExists($live);
        self::assertDirectoryDoesNotExist($old);
        $loaded = $this->store->load('lab-recover');
        self::assertSame(1, $loaded['manifest']['projectRevision']);
        self::assertSame("v1\n", $loaded['snapshot']->content('lab.yaml'));
    }

    public function testCleanupRecoversUniqueValidOldAlongsideIncompleteOld(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-mixed-old', $v1);
        $root = $this->config->projectStoreDir;
        $live = $root . '/lab-mixed-old';
        $validOld = $root . '/.old-lab-mixed-old-aaaaaaaaaaaa';
        $partialOld = $root . '/.old-lab-mixed-old-bbbbbbbbbbbb';
        self::assertTrue(@rename($live, $validOld));
        mkdir($partialOld . '/files', 0700, true);
        touch($partialOld, time() - 7200);

        self::assertSame(1, $this->store->cleanupOrphans());
        self::assertDirectoryExists($live);
        self::assertDirectoryDoesNotExist($validOld);
        self::assertDirectoryDoesNotExist($partialOld);
        self::assertSame("v1\n", $this->store->load('lab-mixed-old')['snapshot']->content('lab.yaml'));
    }

    public function testCleanupHonorsAgeNameRecognitionAndLiveState(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-aged', $v1);
        $root = $this->config->projectStoreDir;
        $aged = time() - 7200;

        $agedStaging = $root . '/.staging-lab-aged-aaaaaaaaaaaa';
        $freshStaging = $root . '/.staging-lab-aged-bbbbbbbbbbbb';
        $agedOld = $root . '/.old-lab-aged-cccccccccccc';
        $freshOld = $root . '/.old-lab-aged-dddddddddddd';
        $ambiguous = [
            $root . '/.staging-not-a-lab-orphan',
            $root . '/.staging-',
            $root . '/.staging-orphan',
            $root . '/.old-orphan',
        ];
        foreach (array_merge([$agedStaging, $freshStaging, $agedOld, $freshOld], $ambiguous) as $directory) {
            mkdir($directory . '/files', 0700, true);
            touch($directory, $aged);
        }
        touch($freshStaging);
        touch($freshOld);

        self::assertSame(2, $this->store->cleanupOrphans());
        self::assertDirectoryDoesNotExist($agedStaging);
        self::assertDirectoryDoesNotExist($agedOld);
        self::assertDirectoryExists($freshStaging);
        self::assertDirectoryExists($freshOld);
        foreach ($ambiguous as $directory) {
            self::assertDirectoryExists($directory);
        }
        self::assertNotNull($this->store->manifest('lab-aged'));
    }

    public function testCleanupPreservesAmbiguousOldCopiesAndCorruptLiveTrees(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-multiple', $v1);
        $root = $this->config->projectStoreDir;
        $live = $root . '/lab-multiple';
        $oldA = $root . '/.old-lab-multiple-aaaaaaaaaaaa';
        $oldB = $root . '/.old-lab-multiple-bbbbbbbbbbbb';
        $this->copyDirectory($live, $oldA);
        $this->copyDirectory($live, $oldB);
        $this->removeDirectory($live);
        touch($oldA, time() - 7200);
        touch($oldB, time() - 7200);

        self::assertSame(0, $this->store->cleanupOrphans());
        self::assertDirectoryExists($oldA);
        self::assertDirectoryExists($oldB);
        self::assertDirectoryDoesNotExist($live);

        // Once only one valid old copy remains it is recovered, not deleted.
        $oldBPath = $root . '/.old-lab-multiple-bbbbbbbbbbbb';
        // Remove the second old tree using a name that no longer parses so the
        // test only leaves the recoverable candidate.
        $this->removeDirectory($oldA);
        touch($oldBPath, time() - 7200);
        self::assertSame(0, $this->store->cleanupOrphans());
        self::assertDirectoryExists($live);
        self::assertDirectoryDoesNotExist($oldBPath);
        self::assertSame("v1\n", $this->store->load('lab-multiple')['snapshot']->content('lab.yaml'));

        $this->store->create('lab-corrupt', $v1);
        $corruptLive = $root . '/lab-corrupt';
        $corruptOld = $root . '/.old-lab-corrupt-cccccccccccc';
        $this->copyDirectory($corruptLive, $corruptOld);
        touch($corruptOld, time() - 7200);
        file_put_contents($corruptLive . '/manifest.json', '{not-json');
        self::assertSame(0, $this->store->cleanupOrphans());
        self::assertDirectoryExists($corruptOld);
        $this->removeDirectory($corruptOld);
    }

    public function testLoadBlocksDuringSwapAndObservesCompleteRevision(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-read', $v1);
        $root = $this->config->projectStoreDir;
        $live = $root . '/lab-read';
        $old = $root . '/.old-lab-read-0123456789ab';
        $result = $this->root . '/reader-result.json';
        $started = $this->root . '/reader-started';

        $lock = fopen($root . '/.lock-lab-read', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        self::assertTrue(@rename($live, $old));

        $reader = null;
        try {
            $reader = $this->startInterfaceReader('lab-read', $started, $result, 'lab.yaml');
            self::assertTrue($this->waitForPath($started, $reader), 'reader did not start');
            // The writer lock is held across the rename gap, so a coherent
            // reader must wait instead of observing the missing live tree.
            usleep(300000);
            self::assertFileDoesNotExist($result, 'reader must wait for the shared lock');
            self::assertTrue(@rename($old, $live));
            self::assertTrue(flock($lock, LOCK_UN));
            fclose($lock);
            $lock = null;
            $joined = $this->finishChild($reader);
            self::assertSame(0, $joined['status'], $joined['stderr']);
            $decoded = json_decode((string) file_get_contents($result), true);
            self::assertIsArray($decoded);
            self::assertTrue($decoded['ok'] ?? null);
            self::assertSame(1, $decoded['revision'] ?? null);
            self::assertSame("v1\n", $decoded['lab'] ?? null);
        } finally {
            if (is_resource($lock)) {
                @flock($lock, LOCK_UN);
                @fclose($lock);
            }
            if (is_dir($this->root) && !is_dir($live) && is_dir($old)) {
                @rename($old, $live);
            }
            if ($reader !== null) {
                $this->closeChild($reader);
            }
        }
    }

    public function testConcurrentSwapPausesBetweenRenamesAndCompletesForReader(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $this->store->create('lab-swap', $v1);
        $paused = $this->root . '/swap-paused';
        $go = $this->root . '/swap-go';
        $result = $this->root . '/swap-reader.json';
        $started = $this->root . '/swap-reader-started';
        $writer = $this->startReplaceWorker(
            'lab-swap',
            ['lab.yaml' => "v2\n", 'devices/r1.yaml' => "new\n"],
            1,
            null,
            $go,
            $paused,
        );

        $reader = null;
        try {
            self::assertTrue($this->waitForPath($paused, $writer), 'writer did not pause between renames');
            self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab-swap');
            self::assertCount(1, glob($this->config->projectStoreDir . '/.old-lab-swap-*') ?: []);
            self::assertCount(1, glob($this->config->projectStoreDir . '/.staging-lab-swap-*') ?: []);
            $reader = $this->startInterfaceReader('lab-swap', $started, $result, 'lab.yaml');
            self::assertTrue($this->waitForPath($started, $reader), 'reader did not start');
            usleep(300000);
            self::assertFileDoesNotExist($result, 'reader must wait during the swap gap');
            file_put_contents($go, '1');
            $writerResult = $this->finishChild($writer);
            $readerResult = $this->finishChild($reader);
            $reader = null;
            self::assertSame(0, $writerResult['status'], $writerResult['stderr']);
            self::assertSame(0, $readerResult['status'], $readerResult['stderr']);
            $decoded = json_decode((string) file_get_contents($result), true);
            self::assertIsArray($decoded);
            self::assertTrue($decoded['ok'] ?? null);
            self::assertSame(2, $decoded['revision'] ?? null);
            self::assertSame("v2\n", $decoded['lab'] ?? null);
        } finally {
            if (is_dir($this->root) && !is_file($go)) {
                file_put_contents($go, '1');
            }
            $this->closeChild($writer);
            if ($reader !== null) {
                $this->closeChild($reader);
            }
        }
    }

    public function testInterruptedSwapLeavesRecoverableOldAndStaleStagingCleansLater(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $v2 = ProjectSnapshot::fromMap(['lab.yaml' => "v2\n"], 'lab.yaml');
        $this->store->create('lab-crash', $v1);
        $retired = $this->root . '/crash-retired';
        $child = $this->spawnPhp(<<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$retired = getenv('TERALAB_RETIRED');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$store = new TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore(
    $config,
    null,
    static function () use ($retired): void {
        file_put_contents($retired, 'retired');
        exit(0);
    },
);
$snapshot = TeraLab\Api\Labs\Compose\ProjectSnapshot::fromMap(['lab.yaml' => "v2\n"], 'lab.yaml');
$manifest = $store->replace('lab-crash', $snapshot, 'lab.yaml', 1);
echo (string) $manifest['projectRevision'];
CHILD, [
            'TERALAB_AUTOLOAD' => dirname(__DIR__) . '/vendor/autoload.php',
            'TERALAB_ROOT' => $this->root,
            'TERALAB_RETIRED' => $retired,
        ]);
        $result = $this->finishChild($child);
        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertFileExists($retired);
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab-crash');
        $olds = glob($this->config->projectStoreDir . '/.old-lab-crash-*') ?: [];
        $stagings = glob($this->config->projectStoreDir . '/.staging-lab-crash-*') ?: [];
        self::assertCount(1, $olds);
        self::assertCount(1, $stagings);

        self::assertSame(0, $this->store->cleanupOrphans());
        self::assertDirectoryExists($this->config->projectStoreDir . '/lab-crash');
        self::assertDirectoryDoesNotExist($olds[0]);
        self::assertDirectoryExists($stagings[0], 'fresh staging must remain until aged');
        $recovered = $this->store->load('lab-crash');
        self::assertSame(1, $recovered['manifest']['projectRevision']);
        self::assertSame("v1\n", $recovered['snapshot']->content('lab.yaml'));

        touch($stagings[0], time() - 7200);
        self::assertSame(1, $this->store->cleanupOrphans());
        self::assertDirectoryDoesNotExist($stagings[0]);

        $retried = $this->store->replace('lab-crash', $v2, 'lab.yaml', 1);
        self::assertSame(2, $retried['projectRevision']);
        self::assertSame("v2\n", $this->store->load('lab-crash')['snapshot']->content('lab.yaml'));
    }

    public function testReplaceTransactionalCallbacksReenterWithoutSelfDeadlock(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $v2 = ProjectSnapshot::fromMap(['lab.yaml' => "v2\n"], 'lab.yaml');
        $this->store->create('lab-txn-lock', $v1);
        $store = new ProjectWorkingCopyStore(
            $this->config,
            static function (): void {
                throw new \RuntimeException('swap failpoint');
            },
        );
        $commitRevision = null;
        $rollbackRevision = null;
        $rollbackContent = null;
        try {
            $store->replaceTransactional(
                'lab-txn-lock',
                $v2,
                'lab.yaml',
                1,
                static function () use ($store, &$commitRevision): void {
                    $commitRevision = $store->manifest('lab-txn-lock')['projectRevision'] ?? null;
                    $store->load('lab-txn-lock');
                },
                static function () use ($store, &$rollbackRevision, &$rollbackContent): void {
                    $rollbackRevision = $store->manifest('lab-txn-lock')['projectRevision'] ?? null;
                    $rollbackContent = $store->load('lab-txn-lock')['snapshot']->content('lab.yaml');
                },
            );
            self::fail('swap failpoint must propagate');
        } catch (\RuntimeException $exception) {
            self::assertSame('swap failpoint', $exception->getMessage());
        }
        self::assertSame(1, $commitRevision);
        self::assertSame(1, $rollbackRevision);
        self::assertSame("v1\n", $rollbackContent);
        self::assertSame("v1\n", $this->store->load('lab-txn-lock')['snapshot']->content('lab.yaml'));
        self::assertSame([], glob($this->config->projectStoreDir . '/.staging-*') ?: []);
    }

    public function testBetweenRenameFailpointRestoresOldTreeAndRunsRollback(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $v2 = ProjectSnapshot::fromMap(['lab.yaml' => "v2\n"], 'lab.yaml');
        $this->store->create('lab-retire-fail', $v1);
        $rollback = 0;
        $store = new ProjectWorkingCopyStore(
            $this->config,
            null,
            static function (): void {
                throw new \RuntimeException('between renames');
            },
        );
        try {
            $store->replaceTransactional(
                'lab-retire-fail',
                $v2,
                'lab.yaml',
                1,
                static function (): void {
                },
                static function () use (&$rollback): void {
                    $rollback++;
                },
            );
            self::fail('between-rename failpoint must propagate');
        } catch (\RuntimeException $exception) {
            self::assertSame('between renames', $exception->getMessage());
        }
        self::assertSame(1, $rollback);
        self::assertSame(1, $this->store->manifest('lab-retire-fail')['projectRevision']);
        self::assertSame("v1\n", $this->store->load('lab-retire-fail')['snapshot']->content('lab.yaml'));
        self::assertSame([], glob($this->config->projectStoreDir . '/.old-lab-retire-fail-*') ?: []);
        self::assertSame([], glob($this->config->projectStoreDir . '/.staging-lab-retire-fail-*') ?: []);
    }

    public function testSharedReadOnMissingProjectDoesNotBreakFirstAccess(): void
    {
        $storeRoot = $this->config->projectStoreDir;
        self::assertDirectoryDoesNotExist($storeRoot);
        self::assertNull($this->store->manifest('lab-first'));
        try {
            $this->store->load('lab-first');
            self::fail('missing working copy must report not found');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
        self::assertDirectoryDoesNotExist($storeRoot, 'reads must not create the missing store root');
        $created = $this->store->create(
            'lab-first',
            ProjectSnapshot::fromMap(['lab.yaml' => "first\n"], 'lab.yaml'),
        );
        self::assertSame(1, $created['projectRevision']);
        self::assertSame("first\n", $this->store->load('lab-first')['snapshot']->content('lab.yaml'));

        // An existing store root with a missing project must also stay readable
        // and allow the first create afterwards.
        self::assertNull($this->store->manifest('lab-second'));
        try {
            $this->store->load('lab-second');
            self::fail('missing working copy must report not found');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
        $second = $this->store->create(
            'lab-second',
            ProjectSnapshot::fromMap(['lab.yaml' => "second\n"], 'lab.yaml'),
        );
        self::assertSame(1, $second['projectRevision']);
        self::assertSame("second\n", $this->store->load('lab-second')['snapshot']->content('lab.yaml'));

        // A non-directory store path reports missing without throwing during
        // shared reads; writes still fail cleanly.
        $blockedRoot = $this->root . '/blocked-projects';
        file_put_contents($blockedRoot, 'blocked');
        $blocked = new Config(
            root: $this->root,
            dataDir: $this->root . '/data',
            dbPath: $this->root . '/data/database.sdb',
            labsDir: $this->config->labsDir,
            cookieSecure: false,
            sessionTtl: 3600,
            environment: 'test',
            agentSocket: $this->root . '/data/agent.sock',
            agentSecretFile: $this->root . '/data/agent.secret',
            imagesDir: $this->root . '/data/images',
            templatesDir: $this->root . '/data/templates',
            projectStoreDir: $blockedRoot,
        );
        $blockedStore = new ProjectWorkingCopyStore($blocked);
        self::assertNull($blockedStore->manifest('lab-blocked'));
        try {
            $blockedStore->load('lab-blocked');
            self::fail('missing working copy must report not found');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
        try {
            $blockedStore->create(
                'lab-blocked',
                ProjectSnapshot::fromMap(['lab.yaml' => "blocked\n"], 'lab.yaml'),
            );
            self::fail('write must fail when the store path is not a directory');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(500, $exception->status);
        }
        @unlink($blockedRoot);
    }

    public function testNestedLockRegistryReleasesAfterCallbackFailure(): void
    {
        $v1 = ProjectSnapshot::fromMap(['lab.yaml' => "v1\n"], 'lab.yaml');
        $v2 = ProjectSnapshot::fromMap(['lab.yaml' => "v2\n"], 'lab.yaml');
        $this->store->create('lab-nested-failure', $v1);
        $rollback = 0;
        $commitEntered = false;
        try {
            $this->store->replaceTransactional(
                'lab-nested-failure',
                $v2,
                'lab.yaml',
                1,
                function () use (&$commitEntered): void {
                    $commitEntered = true;
                    $this->store->manifest('lab-nested-failure');
                    $this->store->load('lab-nested-failure', 999);
                },
                static function () use (&$rollback): void {
                    $rollback++;
                },
            );
            self::fail('nested conflict must abort the transaction');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
        self::assertTrue($commitEntered);
        self::assertSame(1, $rollback);
        self::assertSame("v1\n", $this->store->load('lab-nested-failure')['snapshot']->content('lab.yaml'));
        self::assertSame([], glob($this->config->projectStoreDir . '/.staging-lab-nested-failure-*') ?: []);

        // The outer exclusive lock must be fully released after the nested
        // failure: a fresh OS lock succeeds and a subsequent write works.
        $handle = fopen($this->config->projectStoreDir . '/.lock-lab-nested-failure', 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB), 'nested failure leaked the lab lock');
        self::assertTrue(flock($handle, LOCK_UN));
        fclose($handle);

        $next = $this->store->replace('lab-nested-failure', $v2, 'lab.yaml', 1);
        self::assertSame(2, $next['projectRevision']);
        self::assertSame("v2\n", $this->store->load('lab-nested-failure')['snapshot']->content('lab.yaml'));
    }

    /**
     * @param array<string, string>|null $files
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startReplaceWorker(
        string $labId,
        ?array $files,
        int $expectedRevision,
        ?string $ready,
        string $go,
        ?string $paused,
    ): array {
        $payload = $files === null ? null : json_encode($files, JSON_THROW_ON_ERROR);
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$labId = getenv('TERALAB_LAB_ID');
$files = json_decode((string) getenv('TERALAB_FILES'), true, 512, JSON_THROW_ON_ERROR);
$expected = (int) getenv('TERALAB_REVISION');
$ready = (string) getenv('TERALAB_READY');
$go = (string) getenv('TERALAB_GO');
$paused = (string) getenv('TERALAB_PAUSED');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$beforeSwap = null;
if ($ready !== '') {
    $beforeSwap = static function () use ($ready, $go): void {
        file_put_contents($ready, 'ready');
        for ($i = 0; $i < 2000 && !is_file($go); $i++) {
            usleep(5000);
        }
    };
}
$afterRetire = null;
if ($paused !== '') {
    $afterRetire = static function () use ($paused, $go): void {
        file_put_contents($paused, 'paused');
        for ($i = 0; $i < 2000 && !is_file($go); $i++) {
            usleep(5000);
        }
    };
}
$store = new TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore($config, $beforeSwap, $afterRetire);
$snapshot = TeraLab\Api\Labs\Compose\ProjectSnapshot::fromMap($files, 'lab.yaml');
try {
    $manifest = $store->replace($labId, $snapshot, 'lab.yaml', $expected);
    echo (string) $manifest['projectRevision'];
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception) . ': ' . $exception->getMessage() . "\n");
    exit(2);
}
CHILD;
        return $this->spawnPhp($code, [
            'TERALAB_AUTOLOAD' => dirname(__DIR__) . '/vendor/autoload.php',
            'TERALAB_ROOT' => $this->root,
            'TERALAB_LAB_ID' => $labId,
            'TERALAB_FILES' => $payload ?? 'null',
            'TERALAB_REVISION' => (string) $expectedRevision,
            'TERALAB_READY' => $ready ?? '',
            'TERALAB_GO' => $go,
            'TERALAB_PAUSED' => $paused ?? '',
        ]);
    }

    /**
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startInterfaceReader(
        string $labId,
        string $started,
        string $resultPath,
        ?string $path = null,
    ): array {
        $code = <<<'CHILD'
require getenv('TERALAB_AUTOLOAD');
$root = getenv('TERALAB_ROOT');
$labId = getenv('TERALAB_LAB_ID');
$started = getenv('TERALAB_READER_STARTED');
$resultPath = getenv('TERALAB_READER_RESULT');
$path = getenv('TERALAB_READER_PATH');
$config = TeraLab\Api\Config::forTests($root, $root . '/data');
$store = new TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore($config);
file_put_contents($started, 'started');
try {
    $loaded = $store->load($labId);
    $payload = [
        'ok' => true,
        'revision' => $loaded['manifest']['projectRevision'],
        'lab' => $path !== '' ? $loaded['snapshot']->content($path) : null,
    ];
} catch (Throwable $exception) {
    $payload = [
        'ok' => false,
        'status' => $exception instanceof TeraLab\Api\Http\HttpException ? $exception->status : 0,
        'message' => $exception->getMessage(),
    ];
}
file_put_contents($resultPath, json_encode($payload, JSON_THROW_ON_ERROR));
CHILD;
        return $this->spawnPhp($code, [
            'TERALAB_AUTOLOAD' => dirname(__DIR__) . '/vendor/autoload.php',
            'TERALAB_ROOT' => $this->root,
            'TERALAB_LAB_ID' => $labId,
            'TERALAB_READER_STARTED' => $started,
            'TERALAB_READER_RESULT' => $resultPath,
            'TERALAB_READER_PATH' => $path ?? '',
        ]);
    }

    /**
     * @param array<string, string> $env
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function spawnPhp(string $code, array $env): array
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is required for project working-copy concurrency tests');
        }
        $environment = getenv();
        foreach ($env as $key => $value) {
            $environment[$key] = $value;
        }
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $environment,
        );
        self::assertIsResource($process);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $child
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function finishChild(array $child): array
    {
        $stdout = (string) stream_get_contents($child['pipes'][1]);
        $stderr = (string) stream_get_contents($child['pipes'][2]);
        foreach ([1, 2] as $index) {
            if (is_resource($child['pipes'][$index])) {
                fclose($child['pipes'][$index]);
            }
        }
        $status = proc_close($child['process']);

        return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $child
     */
    private function closeChild(array $child): void
    {
        if (!is_resource($child['process'])) {
            return;
        }
        foreach ([1, 2] as $index) {
            if (is_resource($child['pipes'][$index])) {
                fclose($child['pipes'][$index]);
            }
        }
        proc_terminate($child['process']);
        proc_close($child['process']);
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $child
     */
    private function waitForPath(string $path, array $child): bool
    {
        for ($attempt = 0; $attempt < 600; $attempt++) {
            if (is_file($path)) {
                return true;
            }
            usleep(10000);
        }

        return false;
    }

    private function copyDirectory(string $source, string $destination): void
    {
        mkdir($destination, 0700, true);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $target = $destination . '/' . $iterator->getSubPathName();
            if ($item->isDir() && !$item->isLink()) {
                mkdir($target, 0700, true);
            } else {
                copy($item->getPathname(), $target);
                @chmod($target, 0600);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink()
                ? @rmdir($item->getPathname())
                : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
