<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Image\ImageReferences;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;
use TeraLab\Api\System\BackupService;
use TeraLab\Api\System\RestoreManager;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Tests\Support\RestoreFixture;
use ZipArchive;

final class BackupServiceTest extends TestCase
{
    use RestoreFixture;

    private string $root;
    private Config $config;
    private SettingsService $settings;
    private BackupService $backup;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-backup-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->pdo = $this->openLiveDatabase();
        $this->settings = new SettingsService($this->pdo);
        $this->backup = new BackupService($this->config, $this->pdo, $this->settings);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function openLiveDatabase(): PDO
    {
        if (!is_dir(dirname($this->config->dbPath))) {
            mkdir(dirname($this->config->dbPath), 0750, true);
        }
        $pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 15000');
        (new Migrator($pdo, $this->config->migrationsDir()))->migrate();

        return $pdo;
    }

    private function applyPendingAndReopen(): void
    {
        RestoreManager::applyPending($this->config);
        $this->pdo = new PDO('sqlite:' . $this->config->dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->settings = new SettingsService($this->pdo);
        $this->backup = new BackupService($this->config, $this->pdo, $this->settings);
    }

    public function testBackupAndRestoreLabsSettingsAndTemplates(): void
    {
        file_put_contents($this->root . '/labs/Test.unl', $this->labXml());
        file_put_contents($this->root . '/data/templates/custom.yaml', "schema: 1\nid: custom\nname: Custom\nkind: qemu\noptions: {}\n");
        $this->settings->update(['session_ttl' => 900]);

        $archive = $this->backup->create();
        self::assertFileExists($archive['path']);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive['path']) === true);
        self::assertNotFalse($zip->locateName('labs/Test.unl'));
        self::assertNotFalse($zip->locateName('templates/custom.yaml'));
        self::assertNotFalse($zip->locateName('settings.json'));
        $zip->close();

        unlink($this->root . '/labs/Test.unl');
        $contents = file_get_contents($archive['path']);
        self::assertIsString($contents);
        $result = $this->backup->restore($this->uploadArchiveBytes($contents));
        self::assertGreaterThanOrEqual(1, $result['labs']);
        self::assertGreaterThanOrEqual(1, $result['templates']);
        self::assertTrue($result['settings']);
        self::assertFileExists($this->root . '/labs/Test.unl');

        // The staged database carries the reconciled settings and is installed
        // on the next request; the swap must not undo the accepted settings.
        self::assertTrue($result['database']);
        self::assertFileExists($this->root . '/data/restore/database.sdb');
        self::assertFileExists($this->root . '/data/restore/pending');
        $this->applyPendingAndReopen();
        self::assertSame(900, $this->settings->int('session_ttl', 3600));
        @unlink($archive['path']);
    }

    public function testExternalImagesRoundTripAndDanglingTargetsAreSkipped(): void
    {
        $targetDirectory = $this->root . '/addons';
        if (!is_dir($targetDirectory)) {
            mkdir($targetDirectory, 0770, true);
        }
        $target = $targetDirectory . '/hda.qcow2';
        file_put_contents($target, "QFI\xfb" . str_repeat('a', 40));

        $validLink = $this->linkedPath('qemu-linked');
        symlink($target, $validLink);
        $this->insertExternalRow('qemu-linked', $validLink, str_repeat('a', 64), 'qemu-linked', 'keep this note');

        $danglingLink = $this->linkedPath('qemu-dangling');
        symlink($targetDirectory . '/missing.qcow2', $danglingLink);
        $this->insertExternalRow('qemu-dangling', $danglingLink, str_repeat('b', 64), 'qemu-dangling', null);

        $archive = $this->backup->create();
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive['path']) === true);
        $images = json_decode((string) $zip->getFromName('images.json'), true);
        $zip->close();
        self::assertIsArray($images);
        self::assertCount(2, $images);
        self::assertSame(1, $images[0]['external']);
        self::assertSame('qemu-linked', $images[0]['reference']);
        self::assertSame('keep this note', $images[0]['notes']);

        $this->pdo->exec('DELETE FROM images');
        $contents = file_get_contents($archive['path']);
        self::assertIsString($contents);
        $result = $this->backup->restore($this->uploadArchiveBytes($contents));

        self::assertSame(1, $result['images']);
        self::assertSame(1, $result['images_skipped']);
        $this->applyPendingAndReopen();
        $rows = $this->pdo->query('SELECT id, external, reference, notes FROM images')->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);
        self::assertSame('qemu-linked', $rows[0]['id']);
        self::assertSame(1, (int) $rows[0]['external']);
        self::assertSame('qemu-linked', $rows[0]['reference']);
        self::assertSame('keep this note', $rows[0]['notes']);
        $resolved = (new ImageReferences($this->pdo, $this->config))->resolve('qemu-linked');
        self::assertSame($validLink, $resolved);
        self::assertFileExists($resolved);
        self::assertFileExists($target);
        @unlink($archive['path']);
    }

    public function testBackupArchiveAndDirectoryAreOwnerOnly(): void
    {
        $archive = $this->backup->create();
        clearstatcache();

        self::assertFileExists($archive['path']);
        self::assertSame(0600, fileperms($archive['path']) & 0777);
        self::assertSame(0700, fileperms($this->root . '/data/backups') & 0777);
        @unlink($archive['path']);
    }

    public function testRestoreStagingIsOwnerOnly(): void
    {
        $archive = $this->zipBytes(['database.sdb' => $this->fixtureDatabaseBytes($this->config)]);
        $result = $this->backup->restore($this->uploadArchiveBytes($archive));
        clearstatcache();

        self::assertTrue($result['database']);
        $directory = $this->root . '/data/restore';
        self::assertSame(0700, fileperms($directory) & 0777);
        self::assertSame(0600, fileperms($directory . '/database.sdb') & 0777);
        self::assertSame(0600, fileperms($directory . '/pending') & 0777);
    }

    public function testRejectedRestoreWithLateInvalidSettingsLeavesNoStagedStateInEitherOrder(): void
    {
        $this->pdo->exec("INSERT INTO settings (key, value, updated_at) VALUES ('session_ttl', '777', 1) "
            . "ON CONFLICT(key) DO UPDATE SET value = '777'");
        $database = $this->fixtureDatabaseBytes($this->config);
        $lab = $this->labXml();
        $invalidSettings = json_encode(['timezone' => 'Mars/Olympus'], JSON_THROW_ON_ERROR);

        $orders = [
            ['database.sdb' => $database, 'labs/Late.unl' => $lab, 'settings.json' => $invalidSettings],
            ['settings.json' => $invalidSettings, 'labs/Late.unl' => $lab, 'database.sdb' => $database],
        ];
        foreach ($orders as $entries) {
            $upload = $this->uploadArchiveBytes($this->zipBytes($entries));
            try {
                $this->backup->restore($upload);
                self::fail('invalid settings must reject the restore');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
            }
            self::assertFileDoesNotExist($this->root . '/labs/Late.unl');
            self::assertFileDoesNotExist($this->root . '/data/restore/database.sdb');
            self::assertFileDoesNotExist($this->root . '/data/restore/pending');
            $this->applyPendingAndReopen();
            self::assertSame(777, $this->settings->int('session_ttl', 3600));
            self::assertFileDoesNotExist($this->root . '/labs/Late.unl');
        }
    }

    public function testRestoreRejectsCorruptUnrelatedAndNewerDatabases(): void
    {
        $unrelatedPath = $this->root . '/unrelated.sdb';
        $unrelated = new PDO('sqlite:' . $unrelatedPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $unrelated->exec('CREATE TABLE other (id INTEGER PRIMARY KEY)');
        $unrelated = null;

        $newerPath = $this->root . '/newer.sdb';
        $newer = $this->migratedFixtureDatabase($this->config, $newerPath);
        $newer->exec("INSERT INTO schema_migrations (version, applied_at) VALUES ('999_future.sql', 1)");
        $newer = null;

        $cases = [
            'corrupt' => 'not a sqlite database at all',
            'unrelated' => (string) file_get_contents($unrelatedPath),
            'newer' => (string) file_get_contents($newerPath),
        ];
        foreach ($cases as $label => $database) {
            $upload = $this->uploadArchiveBytes($this->zipBytes([
                'database.sdb' => $database,
                'labs/ShouldNotAppear.unl' => $this->labXml(),
            ]));
            try {
                $this->backup->restore($upload);
                self::fail($label . ' database must be rejected');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $label);
            }
            self::assertFileDoesNotExist($this->root . '/labs/ShouldNotAppear.unl', $label);
            self::assertFileDoesNotExist($this->root . '/data/restore/database.sdb', $label);
            self::assertFileDoesNotExist($this->root . '/data/restore/pending', $label);
        }
        @unlink($unrelatedPath);
        @unlink($newerPath);
    }

    public function testRestoreRejectsMalformedMetadataAndUnsupportedEntries(): void
    {
        $cases = [
            'invalid settings json' => ['settings.json' => '{'],
            'invalid images json' => ['images.json' => '{'],
            'unsupported entry' => ['labs/ok.unl' => $this->labXml(), 'unexpected.bin' => 'x'],
        ];
        foreach ($cases as $label => $entries) {
            $upload = $this->uploadArchiveBytes($this->zipBytes($entries));
            try {
                $this->backup->restore($upload);
                self::fail($label . ' must be rejected');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $label);
            }
            self::assertSame([], glob($this->root . '/labs/*.unl') ?: [], $label);
        }
    }

    public function testRestoreRejectsProjectTreeWhoseFilesDoNotMatchManifest(): void
    {
        $manifest = $this->projectManifest('lab1', ['lab.yaml' => 'expected']);
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab1/manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'projects/lab1/files/lab.yaml' => 'tampered',
        ]));
        try {
            $this->backup->restore($upload);
            self::fail('a mismatched project tree must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab1');

        $missing = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab1/manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
        ]));
        try {
            $this->backup->restore($missing);
            self::fail('a project tree missing listed files must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab1');
    }

    public function testRestoreReportsOnlySuccessfulWritesAndRollsBackPartialPublications(): void
    {
        $labs = $this->config->labsDir;
        chmod($labs, 0550);
        try {
            $upload = $this->uploadArchiveBytes($this->zipBytes(['labs/Blocked.unl' => $this->labXml()]));
            try {
                $this->backup->restore($upload);
                self::fail('an unwritable lab directory must fail the restore');
            } catch (\Throwable) {
                // Expected: the failed write must never be reported as restored.
            }
            self::assertFileDoesNotExist($labs . '/Blocked.unl');
        } finally {
            chmod($labs, 0770);
        }

        // A failure after the first publication restores the earlier target.
        file_put_contents($this->root . '/labs/blocked', 'not a directory');
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'labs/First.unl' => $this->labXml(),
            'labs/blocked/Second.unl' => $this->labXml(),
        ]));
        try {
            $this->backup->restore($upload);
            self::fail('a publication failure must fail the restore');
        } catch (\Throwable) {
            // Expected.
        }
        self::assertFileDoesNotExist($this->root . '/labs/First.unl');
        self::assertSame('not a directory', file_get_contents($this->root . '/labs/blocked'));
    }

    public function testRejectedRestoreRestoresPreviouslyPublishedProjectFiles(): void
    {
        $projectDir = $this->config->projectStoreDir . '/lab1/files';
        mkdir($projectDir, 0700, true);
        file_put_contents($projectDir . '/lab.yaml', 'old');
        file_put_contents($this->config->projectStoreDir . '/lab2', 'blocked');

        $manifest1 = $this->projectManifest('lab1', ['lab.yaml' => 'new']);
        $manifest2 = $this->projectManifest('lab2', ['lab.yaml' => 'other']);
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab1/manifest.json' => json_encode($manifest1, JSON_THROW_ON_ERROR),
            'projects/lab1/files/lab.yaml' => 'new',
            'projects/lab2/manifest.json' => json_encode($manifest2, JSON_THROW_ON_ERROR),
            'projects/lab2/files/lab.yaml' => 'other',
        ]));
        try {
            $this->backup->restore($upload);
            self::fail('the blocked project path must fail publication');
        } catch (\Throwable) {
            // Expected.
        }
        self::assertSame('old', file_get_contents($projectDir . '/lab.yaml'));
        self::assertSame('blocked', file_get_contents($this->config->projectStoreDir . '/lab2'));
    }

    public function testRestoreRefusesConflictingPendingWorkAndPreservesEarlierPending(): void
    {
        $first = $this->uploadArchiveBytes($this->zipBytes([
            'database.sdb' => $this->fixtureDatabaseBytes($this->config),
            'labs/FirstPending.unl' => $this->labXml(),
        ]));
        $this->backup->restore($first);
        $pending = (string) file_get_contents($this->root . '/data/restore/pending');
        $staged = (string) file_get_contents($this->root . '/data/restore/database.sdb');

        $second = $this->uploadArchiveBytes($this->zipBytes([
            'database.sdb' => $this->fixtureDatabaseBytes($this->config),
            'labs/SecondConflict.unl' => $this->labXml(),
        ]));
        try {
            $this->backup->restore($second);
            self::fail('a second restore must refuse while one is pending');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
        self::assertSame($pending, file_get_contents($this->root . '/data/restore/pending'));
        self::assertSame($staged, file_get_contents($this->root . '/data/restore/database.sdb'));
        self::assertFileDoesNotExist($this->root . '/labs/SecondConflict.unl');
        self::assertFileExists($this->root . '/labs/FirstPending.unl');
    }

    public function testMetadataOnlyRestorePreservesReferenceNotesAndOlderOptionalFields(): void
    {
        $targetDirectory = $this->root . '/addons';
        if (!is_dir($targetDirectory)) {
            mkdir($targetDirectory, 0770, true);
        }
        $target = $targetDirectory . '/metadata.qcow2';
        file_put_contents($target, "QFI\xfb" . str_repeat('m', 32));

        $rows = [[
            'id' => 'metadata-image',
            'kind' => 'qemu',
            'name' => 'metadata.qcow2',
            'reference' => 'portable-meta',
            'path' => $target,
            'sha256' => hash('sha256', (string) file_get_contents($target)),
            'size' => filesize($target),
            'virtual_size' => 4096,
            'format' => 'qcow2',
            'backing_file' => null,
            'notes' => 'preserved note',
            'template' => null,
            'external' => 1,
            'created_at' => 1234,
        ], [
            'id' => 'older-image',
            'kind' => 'iso',
            'name' => 'older.iso',
            'path' => $target,
            'format' => 'raw',
            'created_at' => 1000,
        ]];
        // The older row must not fail insertion on the sha256 uniqueness index
        // used by fresh stores; use a distinct fixture file for it.
        $olderTarget = $targetDirectory . '/older.iso';
        file_put_contents($olderTarget, 'iso-bytes');
        $rows[1]['path'] = $olderTarget;
        $rows[1]['sha256'] = hash('sha256', 'iso-bytes');
        $rows[1]['size'] = strlen('iso-bytes');

        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'images.json' => json_encode($rows, JSON_THROW_ON_ERROR),
        ]));
        $result = $this->backup->restore($upload);
        self::assertSame(2, $result['images']);
        self::assertSame(0, $result['images_skipped']);
        self::assertFalse($result['database']);

        $restored = $this->pdo->query("SELECT id, reference, notes, external FROM images ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $restored);
        self::assertSame('portable-meta', $restored[0]['reference']);
        self::assertSame('preserved note', $restored[0]['notes']);
        self::assertSame(1, (int) $restored[0]['external']);
        self::assertNull($restored[1]['reference']);
        self::assertNull($restored[1]['notes']);
        self::assertSame(0, (int) $restored[1]['external']);
        self::assertSame(realpath($target), (new ImageReferences($this->pdo, $this->config))->resolve('portable-meta'));
    }

    public function testRestoreRejectsUnsafePathsBeforeExtracting(): void
    {
        $contents = $this->zipBytes(['../evil.unl' => $this->labXml()]);
        $upload = $this->uploadArchiveBytes($contents);

        try {
            $this->backup->restore($upload);
            self::fail('a traversal entry must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('unsafe path', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/evil.unl');
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
    }

    public function testRestoreRejectsNestedArchives(): void
    {
        $upload = $this->uploadArchiveBytes($this->zipBytes(['labs/nested.zip' => 'PK fake']));

        try {
            $this->backup->restore($upload);
            self::fail('a nested archive must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Nested archives', $exception->getMessage());
        }
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
    }

    public function testRestoreRejectsTooManyEntries(): void
    {
        $this->settings->update(['backup_max_entries' => 1]);
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'labs/one.unl' => $this->labXml(),
            'labs/two.unl' => $this->labXml(),
        ]));

        try {
            $this->backup->restore($upload);
            self::fail('an archive over the entry cap must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
            self::assertStringContainsString('too many entries', $exception->getMessage());
        }
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
    }

    public function testRestoreRejectsExpandedSizeAndOversizedDatabase(): void
    {
        $this->settings->update(['backup_max_uncompressed_bytes' => 1048576]);
        $upload = $this->uploadArchiveBytes($this->zipBytes(['labs/big.unl' => $this->labXml() . str_repeat('A', 1100000)]));
        try {
            $this->backup->restore($upload);
            self::fail('an archive that expands past the cap must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
            self::assertStringContainsString('expands beyond', $exception->getMessage());
        }

        $this->settings->update([
            'backup_max_uncompressed_bytes' => 4294967296,
            'backup_max_database_bytes' => 1048576,
        ]);
        $database = $this->uploadArchiveBytes($this->zipBytes(['database.sdb' => str_repeat('D', 1100000)]));
        try {
            $this->backup->restore($database);
            self::fail('an oversized database must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
            self::assertStringContainsString('database exceeds', $exception->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/data/restore/database.sdb');
    }

    public function testRestoreRejectsAnArchiveOverTheUploadCap(): void
    {
        $this->settings->update(['backup_max_archive_bytes' => 1048576]);
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'labs/random.unl' => random_bytes(1200000),
        ]));

        try {
            $this->backup->restore($upload);
            self::fail('an archive over the upload cap must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(413, $exception->status);
            self::assertStringContainsString('size limit', $exception->getMessage());
        }
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
    }

    public function testRestorePreservesSequentialNumericProjectPaths(): void
    {
        $contents = ['0' => "lab root\n", '1' => "first file\n"];
        $entries = [];
        foreach ([['0', "lab root\n"], ['1', "first file\n"]] as [$path, $text]) {
            $entries[] = ['path' => $path, 'sha256' => hash('sha256', $text), 'bytes' => strlen($text)];
        }
        usort($entries, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $manifest = [
            'version' => 1,
            'labId' => 'lab-zero',
            'projectRevision' => 1,
            'root' => '0',
            'files' => $entries,
            'hash' => hash('sha256', json_encode(['root' => '0', 'files' => $entries], JSON_THROW_ON_ERROR)),
            'updatedAt' => time(),
        ];
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab-zero/manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'projects/lab-zero/files/0' => $contents['0'],
            'projects/lab-zero/files/1' => $contents['1'],
        ]));
        $result = $this->backup->restore($upload);
        self::assertSame(3, $result['projects']);
        self::assertFileExists($this->config->projectStoreDir . '/lab-zero/files/0');
        self::assertFileExists($this->config->projectStoreDir . '/lab-zero/files/1');

        $loaded = (new ProjectWorkingCopyStore($this->config))->load('lab-zero');
        self::assertSame(['0', '1'], $loaded['snapshot']->paths());
        self::assertSame('0', $loaded['snapshot']->root());
        self::assertSame("lab root\n", $loaded['snapshot']->content('0'));
        self::assertSame("first file\n", $loaded['snapshot']->content('1'));
    }

    public function testRestoreRejectsUnsafeProjectManifestContentsBeforeExtracting(): void
    {
        $manifest = [
            'version' => 1,
            'labId' => 'lab1',
            'projectRevision' => 1,
            'root' => 'lab.yaml',
            'files' => [[
                'path' => '../escape.yaml',
                'sha256' => str_repeat('a', 64),
                'bytes' => 1,
            ]],
            'hash' => str_repeat('b', 64),
        ];
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab1/manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
            'projects/lab1/files/lab.yaml' => 'x',
        ]));
        try {
            $this->backup->restore($upload);
            self::fail('unsafe project manifest contents must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('project manifest', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab1');

        // A conflicting prefix manifest is rejected as well.
        $manifest['files'] = [
            ['path' => 'a', 'sha256' => str_repeat('a', 64), 'bytes' => 1],
            ['path' => 'a/b', 'sha256' => str_repeat('c', 64), 'bytes' => 1],
        ];
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab1/manifest.json' => json_encode($manifest, JSON_THROW_ON_ERROR),
        ]));
        try {
            $this->backup->restore($upload);
            self::fail('conflicting project manifest paths must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab1');

        // Structurally valid manifest paths with a mismatched recorded hash.
        $badHash = [
            'version' => 1,
            'labId' => 'lab1',
            'projectRevision' => 1,
            'root' => 'lab.yaml',
            'files' => [[
                'path' => 'lab.yaml',
                'sha256' => hash('sha256', 'x'),
                'bytes' => 1,
            ]],
            'hash' => str_repeat('0', 64),
        ];
        $upload = $this->uploadArchiveBytes($this->zipBytes([
            'projects/lab1/manifest.json' => json_encode($badHash, JSON_THROW_ON_ERROR),
            'projects/lab1/files/lab.yaml' => 'x',
        ]));
        try {
            $this->backup->restore($upload);
            self::fail('project manifest hash mismatch must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('project manifest', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/lab1');
    }

    private function linkedPath(string $id): string
    {
        $directory = $this->config->imagesDir . '/qemu/' . $id;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            self::fail('cannot create linked image directory');
        }

        return $directory . '/hda.qcow2';
    }

    private function insertExternalRow(
        string $id,
        string $path,
        string $sha256,
        ?string $reference,
        ?string $notes,
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO images '
            . '(id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, notes, created_at, external) '
            . 'VALUES (:id, :kind, :name, :reference, :path, :sha256, 44, 44, :format, NULL, :notes, :created_at, 1)'
        );
        $statement->execute([
            ':id' => $id,
            ':kind' => 'qemu',
            ':name' => 'hda.qcow2',
            ':reference' => $reference,
            ':path' => $path,
            ':sha256' => $sha256,
            ':format' => 'qcow2',
            ':notes' => $notes,
            ':created_at' => time(),
        ]);
    }

    private function labXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Restore Lab" id="11111111-2222-4333-8444-555555555555" version="1">'
            . '<topology><nodes><node id="1" name="PC1" type="vpcs" console="telnet" cpu="1" ram="128" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';
    }
}
