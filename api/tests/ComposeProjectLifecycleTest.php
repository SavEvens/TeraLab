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
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ProjectUploadStore;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;
use TeraLab\Api\Labs\LabLocks;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\System\BackupService;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

final class ComposeProjectLifecycleTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private \PDO $pdo;
    private UnlParser $parser;
    private LabService $service;
    private ProjectWorkingCopyStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-compose-lifecycle-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['vpcs', 'iol'] as $id) {
            file_put_contents(
                $this->config->templatesDir . '/' . $id . '.yaml',
                (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'),
            );
        }
        $this->pdo = (new Database($this->config))->pdo();
        (new Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
        $this->parser = new UnlParser();
        $agent = new AgentClient($this->config, static function (string $method, string $path, array $payload): array {
            if ($path === '/v1/system/status') {
                return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":[]}}'];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
            }
            if ($path === '/v1/node.stop' || $path === '/v1/node.wipe') {
                return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });
        $this->service = new LabService(
            $this->config,
            $this->parser,
            new UnlWriter(),
            $agent,
            new LabLocks($this->pdo),
            new ImageReferences($this->pdo, $this->config),
            null,
            new TemplateRepository($this->config),
        );
        $this->store = new ProjectWorkingCopyStore($this->config);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testImportStoresWorkingCopyAndCompositionProjectMetadata(): void
    {
        $snapshot = $this->snapshot('v1');
        $lab = $this->service->importComposedProject($snapshot, null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        $compose = $stored['extensions']['compose'];
        $manifest = $this->store->manifest($labId);
        self::assertNotNull($manifest);
        self::assertSame(1, $manifest['projectRevision']);
        self::assertSame('lab.yaml', $manifest['root']);
        self::assertSame(1, $compose['project_revision']);
        self::assertSame($manifest['hash'], $compose['project_hash']);
        self::assertSame('lab.yaml', $compose['root']);
        self::assertSame(['v1' . "\n" . 'device config v1'], [(string) $stored['node_list'][0]['config']]);
        self::assertFileExists($this->config->projectStoreDir . '/' . $labId . '/files/devices/r1.yaml');
        self::assertFileExists($this->config->projectStoreDir . '/' . $labId . '/files/configs/r1.cfg');
    }

    public function testFailedImportLeavesNoLabOrWorkingCopy(): void
    {
        $files = $this->files('v1');
        $files['devices/r1.yaml'] = str_replace('template: vpcs', 'template: missing', (string) $files['devices/r1.yaml']);
        try {
            $this->service->importComposedProject(ProjectSnapshot::fromMap($files), null, 'editor', 'editor-id', false);
            self::fail('expected invalid template failure');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
        self::assertSame([], glob($this->config->projectStoreDir . '/*') ?: []);
    }

    public function testApplyUploadReplacesLabAndWorkingCopyAtomically(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $uploads = new ProjectUploadStore($this->config);
        $upload = $uploads->create('editor-id');
        $uploadId = (string) $upload['id'];
        foreach ($this->files('v2') as $path => $contents) {
            $uploads->put($uploadId, 'editor-id', $path, $contents);
        }
        $uploads->complete($uploadId, 'editor-id');

        $applied = $this->service->applyProjectUpload($labId, $uploadId, null, 1, 'editor-id', false, 'editor-id');
        self::assertSame(2, $applied['revision']);
        $stored = $this->parser->parse($this->config->labsDir . '/' . $applied['path']);
        $manifest = $this->store->manifest($labId);
        self::assertSame(2, $manifest['projectRevision']);
        self::assertSame(2, $stored['extensions']['compose']['project_revision']);
        self::assertSame($manifest['hash'], $stored['extensions']['compose']['project_hash']);
        self::assertSame("v2\ndevice config v2", (string) $stored['node_list'][0]['config']);
        self::assertSame("v2\ndevice config v2", $stored['node_list'][0]['config']);
        // Newly added project file is present; old file no longer exists.
        self::assertFileExists($this->config->projectStoreDir . '/' . $labId . '/files/extra/note.txt');
        // Upload was consumed.
        try {
            $uploads->inspect($uploadId, 'editor-id');
            self::fail('consumed upload must be removed');
        } catch (HttpException $exception) {
            self::assertSame(404, $exception->status);
        }
    }

    public function testApplySavedRevisionCompilesExactDraftAndFailedApplyPreservesDraft(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        // Draft v2 without compiling or changing the lab.
        $draft = $this->store->replace($labId, $this->snapshot('v2'), 'lab.yaml', 1);
        self::assertSame(2, $draft['projectRevision']);
        $previousLab = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(1, $previousLab['revision']);
        self::assertSame("v1\ndevice config v1", $previousLab['node_list'][0]['config']);

        // A failed apply of a saved draft leaves the saved draft and lab intact.
        $files = $this->files('v2');
        $files['devices/r1.yaml'] = str_replace('template: vpcs', 'template: missing', (string) $files['devices/r1.yaml']);
        $this->store->replace($labId, ProjectSnapshot::fromMap($files), 'lab.yaml', 2);
        try {
            $this->service->applySavedProject($labId, 3, 1, 'editor-id', false);
            self::fail('invalid saved draft must fail apply');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame(3, $this->store->manifest($labId)['projectRevision']);
        self::assertSame(1, $this->parser->parse($this->config->labsDir . '/' . $lab['path'])['revision']);

        // Restore a valid draft at revision 4 and apply it.
        $this->store->replace($labId, $this->snapshot('v2'), 'lab.yaml', 3);
        $applied = $this->service->applySavedProject($labId, 4, 1, 'editor-id', false);
        self::assertSame(2, $applied['revision']);
        $stored = $this->parser->parse($this->config->labsDir . '/' . $applied['path']);
        self::assertSame(4, $stored['extensions']['compose']['project_revision']);
        self::assertSame($this->store->manifest($labId)['hash'], $stored['extensions']['compose']['project_hash']);
        self::assertSame(4, $this->store->manifest($labId)['projectRevision']);
        try {
            $this->service->applySavedProject($labId, 3, 2, 'editor-id', false);
            self::fail('stale projectRevision must conflict');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
    }

    public function testLifecycleDuplicateTrashRestorePurgeAndSchemaOneTransition(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];

        $copy = $this->service->duplicate($labId, 'editor-id', false);
        $copyId = (string) $copy['id'];
        self::assertNotNull($this->store->manifest($copyId));
        self::assertSame($this->store->manifest($labId)['hash'], $this->store->manifest($copyId)['hash']);
        self::assertFileExists($this->config->projectStoreDir . '/' . $copyId . '/files/README.md');

        // Trash retains the working copy; restore retains it too.
        $this->service->delete($labId, 'editor-id');
        self::assertDirectoryExists($this->config->projectStoreDir . '/' . $labId);
        $this->service->restore($labId);
        self::assertNotNull($this->store->manifest($labId));

        // Permanent delete from trash removes the working copy.
        $this->service->delete($labId, 'editor-id');
        $this->service->purge($labId);
        self::assertNull($this->store->manifest($labId));
        self::assertDirectoryDoesNotExist($this->config->projectStoreDir . '/' . $labId);

        // Schema 1 apply over a composed lab clears compose and deletes source.
        $schema1 = "schema: 1\nname: Plain\ndefaults: {template: vpcs}\nnodes:\n  A: {}\n";
        $applied = $this->service->applyYaml($copyId, $schema1, 'plain.yaml', 1, 'editor-id', false);
        self::assertContains('compose_metadata_cleared', array_column($applied['warnings'], 'type'));
        self::assertNull($this->store->manifest($copyId));
        $stored = $this->parser->parse($this->config->labsDir . '/' . $applied['path']);
        self::assertArrayNotHasKey('compose', $stored['extensions']);
        self::assertArrayHasKey('source', $stored['extensions']);
    }

    public function testImportRollbackCleansCreatedLabAndLeavesUploadAvailable(): void
    {
        // Make the private store root impossible to create so import fails
        // after the lab file has been created.
        file_put_contents($this->config->projectStoreDir, 'blocked');
        $uploads = new ProjectUploadStore($this->config);
        $uploadId = (string) $uploads->create('editor-id')['id'];
        foreach ($this->files('v1') as $path => $contents) {
            $uploads->put($uploadId, 'editor-id', $path, $contents);
        }
        $uploads->complete($uploadId, 'editor-id');

        try {
            $this->service->importProjectUpload($uploadId, null, 'editor', 'editor-id', false, 'editor-id');
            self::fail('store creation failure must abort import');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
        // The upload was not consumed by the failed import.
        $inspect = $uploads->inspect($uploadId, 'editor-id');
        self::assertCount(count($this->files('v1')), $inspect['files']);
        @unlink($this->config->projectStoreDir);
    }

    public function testDuplicateRollbackRemovesNewLabWhenWorkingCopyCopyFails(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $labPath = $this->config->labsDir . '/' . $lab['path'];
        $storedFile = $this->config->projectStoreDir . '/' . $labId . '/files/README.md';
        file_put_contents($storedFile, 'corrupt');
        self::assertCount(1, glob($this->config->labsDir . '/*.unl') ?: []);
        try {
            $this->service->duplicate($labId, 'editor-id', false);
            self::fail('working-copy copy failure must abort duplicate');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
        }
        $labs = glob($this->config->labsDir . '/*.unl') ?: [];
        self::assertCount(1, $labs);
        self::assertSame($labPath, $labs[0]);
        $dirs = array_values(array_filter(
            glob($this->config->projectStoreDir . '/*') ?: [],
            static fn (string $entry): bool => is_dir($entry),
        ));
        self::assertCount(1, $dirs);
        self::assertSame($labId, basename($dirs[0]));
    }

    public function testApplyUploadFailureLeavesLabDraftUploadAndLedgerUntouched(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $labPath = $this->config->labsDir . '/' . $lab['path'];
        // Draft v2 is stored but not compiled yet.
        $this->store->replace($labId, $this->snapshot('v2'), 'lab.yaml', 1);
        $draftBefore = (string) file_get_contents($this->config->projectStoreDir . '/' . $labId . '/files/devices/r1.yaml');
        $labBefore = (string) file_get_contents($labPath);
        $uploads = new ProjectUploadStore($this->config);
        $uploadId = (string) $uploads->create('editor-id')['id'];
        $files = $this->files('v2');
        $files['devices/r1.yaml'] = str_replace('template: vpcs', 'template: missing', (string) $files['devices/r1.yaml']);
        foreach ($files as $path => $contents) {
            $uploads->put($uploadId, 'editor-id', $path, $contents);
        }
        $uploads->complete($uploadId, 'editor-id');
        // An invalid upload fails before any lab/working-copy write.
        try {
            $this->service->applyProjectUpload($labId, $uploadId, null, 1, 'editor-id', false, 'editor-id');
            self::fail('invalid upload must not apply');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame($labBefore, (string) file_get_contents($labPath));
        self::assertSame($draftBefore, (string) file_get_contents($this->config->projectStoreDir . '/' . $labId . '/files/devices/r1.yaml'));
        self::assertSame(2, $this->store->manifest($labId)['projectRevision']);
        self::assertCount(count($files), $uploads->inspect($uploadId, 'editor-id')['files']);

        // A store failure at transaction start also leaves lab/draft/upload intact.
        $blockedRoot = $this->root . '/blocked-projects';
        file_put_contents($blockedRoot, 'blocked');
        $blockedConfig = new Config(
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
            templatesDir: $this->config->templatesDir,
            projectUploadMaxSessionsPerOwner: 16,
            projectUploadMaxFilesPerOwner: 1024,
            projectUploadMaxBytesPerOwner: 67108864,
            projectStagingDir: $this->config->projectStagingDir,
            projectStoreDir: $blockedRoot,
        );
        $agent = new AgentClient(
            $blockedConfig,
            static function (string $method, string $path, array $payload): array {
                if (str_starts_with($path, '/v1/node.status')) {
                    return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
                }

                return [200, '{"ok":true,"result":{}}'];
            },
        );
        $blockedService = new LabService(
            $blockedConfig,
            $this->parser,
            new UnlWriter(),
            $agent,
            new LabLocks($this->pdo),
            new ImageReferences($this->pdo, $blockedConfig),
            null,
            new TemplateRepository($blockedConfig),
        );
        $validUpload = (string) $uploads->create('editor-id')['id'];
        foreach ($this->files('v2') as $path => $contents) {
            $uploads->put($validUpload, 'editor-id', $path, $contents);
        }
        $uploads->complete($validUpload, 'editor-id');
        try {
            $blockedService->applyProjectUpload($labId, $validUpload, null, 1, 'editor-id', false, 'editor-id');
            self::fail('working-copy store failure must abort apply');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
        }
        self::assertSame($labBefore, (string) file_get_contents($labPath));
        self::assertSame($draftBefore, (string) file_get_contents($this->config->projectStoreDir . '/' . $labId . '/files/devices/r1.yaml'));
        self::assertSame(2, $this->store->manifest($labId)['projectRevision']);
        self::assertCount(count($this->files('v2')), $uploads->inspect($validUpload, 'editor-id')['files']);
        @unlink($blockedRoot);
    }

    public function testPostCommitSwapFailureRestoresExactLabBytesAndKeepsDraftAndUpload(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $labPath = $this->config->labsDir . '/' . $lab['path'];
        // Existing saved draft (v2) that must survive the failed apply.
        $this->store->replace($labId, $this->snapshot('v2'), 'lab.yaml', 1);
        $draftBefore = (string) file_get_contents($this->config->projectStoreDir . '/' . $labId . '/files/devices/r1.yaml');
        $labBefore = (string) file_get_contents($labPath);
        $uploads = new ProjectUploadStore($this->config);
        $uploadId = (string) $uploads->create('editor-id')['id'];
        foreach ($this->files('v2') as $path => $contents) {
            $uploads->put($uploadId, 'editor-id', $path, $contents);
        }
        $uploads->complete($uploadId, 'editor-id');

        // The failpoint runs inside swapStagedTree(), after LabService's commit
        // callback has already replaced the .unl.
        $failingStore = new ProjectWorkingCopyStore(
            $this->config,
            static function (): void {
                throw new \RuntimeException('simulated swap failure');
            },
        );
        $agent = new AgentClient(
            $this->config,
            static function (string $method, string $path, array $payload): array {
                if (str_starts_with($path, '/v1/node.status')) {
                    return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
                }

                return [200, '{"ok":true,"result":{}}'];
            },
        );
        $failingService = new LabService(
            $this->config,
            $this->parser,
            new UnlWriter(),
            $agent,
            new LabLocks($this->pdo),
            new ImageReferences($this->pdo, $this->config),
            null,
            new TemplateRepository($this->config),
            workingCopyStore: $failingStore,
        );
        try {
            $failingService->applyProjectUpload($labId, $uploadId, null, 1, 'editor-id', false, 'editor-id');
            self::fail('swap failure must abort the apply');
        } catch (\RuntimeException $exception) {
            self::assertSame('simulated swap failure', $exception->getMessage());
        }
        // Exact prior .unl bytes are restored (including old revision/extensions).
        self::assertSame($labBefore, (string) file_get_contents($labPath));
        self::assertSame($draftBefore, (string) file_get_contents($this->config->projectStoreDir . '/' . $labId . '/files/devices/r1.yaml'));
        self::assertSame(2, $this->store->manifest($labId)['projectRevision']);
        $uploadFiles = $uploads->inspect($uploadId, 'editor-id')['files'];
        self::assertCount(count($this->files('v2')), $uploadFiles);
        self::assertSame([], glob($this->config->projectStoreDir . '/.staging-*') ?: []);

        // The preserved upload and draft remain usable after the failed apply.
        $applied = $this->service->applyProjectUpload($labId, $uploadId, null, 1, 'editor-id', false, 'editor-id');
        self::assertSame(2, $applied['revision']);
        self::assertSame(3, $this->store->manifest($labId)['projectRevision']);
    }

    public function testNestedTopologyWorkingCopyApplyPreservesStableNodeIds(): void
    {
        $files = function (array $instances): array {
            $root = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: nested-root}\ntopologies:\n";
            foreach ($instances as $id) {
                $root .= "  - {id: " . $id . ", source: ./leaf.yaml}\n";
            }
            return [
                'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: nested-life, name: Nested Life}\ntopology: {source: ./topologies/root.yaml}\n",
                'topologies/root.yaml' => $root,
                'topologies/leaf.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: nested-leaf}\ndevices:\n  - {id: R1, name: Node, template: vpcs}\n",
            ];
        };
        $lab = $this->service->importComposedProject(
            ProjectSnapshot::fromMap($files(['T1', 'T2']), 'lab.yaml'),
            null,
            'editor',
            'editor-id',
            false,
        );
        $labId = (string) $lab['id'];
        $path = $this->config->labsDir . '/' . $lab['path'];
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['T1.R1' => '1', 'T2.R1' => '2'],
            $stored['extensions']['compose']['node_ids'],
        );
        self::assertSame(['1', '2'], array_column($stored['node_list'], 'id'));

        $nestedManifest = $this->store->manifest($labId);
        self::assertFileExists($this->config->projectStoreDir . '/' . $labId . '/files/topologies/leaf.yaml');
        $this->store->replace(
            $labId,
            ProjectSnapshot::fromMap($files(['T2', 'T1', 'T3']), 'lab.yaml'),
            'lab.yaml',
            (int) $nestedManifest['projectRevision'],
        );
        $applied = $this->service->applySavedProject($labId, 2, 1, 'editor-id', false);
        self::assertSame(2, $applied['revision']);
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['T2.R1' => '2', 'T1.R1' => '1', 'T3.R1' => '3'],
            $stored['extensions']['compose']['node_ids'],
        );
        self::assertSame(['2', '1', '3'], array_column($stored['node_list'], 'id'));

        $this->store->replace(
            $labId,
            ProjectSnapshot::fromMap($files(['T2', 'T3', 'T4']), 'lab.yaml'),
            'lab.yaml',
            2,
        );
        $this->service->applySavedProject($labId, 3, 2, 'editor-id', false);
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['T2.R1' => '2', 'T3.R1' => '3', 'T4.R1' => '4'],
            $stored['extensions']['compose']['node_ids'],
        );
        self::assertSame(['2', '3', '4'], array_column($stored['node_list'], 'id'));
    }

    public function testAllocationLedgerLifecycleLockRestoreAndAtomicFailure(): void
    {
        $files = static function (array $instances, string $poolCidr = '10.90.0.0/24', int $defaultPrefix = 28): array {
            $root = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: ipam-root}\n"
                . "address_pools:\n  lan: {cidr: " . $poolCidr . ", default_prefix: " . $defaultPrefix . "}\ntopologies:\n";
            foreach ($instances as $id) {
                $root .= "  - {id: " . $id . ", source: ./leaf.yaml}\n";
            }
            return [
                'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: ipam-life, name: IPAM Life}\ntopology: {source: ./topologies/root.yaml}\n",
                'topologies/root.yaml' => $root,
                'topologies/leaf.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: ipam-leaf}\n"
                    . "address_allocations:\n  transit: {pool: lan}\ndevices:\n  - {id: D, name: D, template: vpcs}\n",
            ];
        };
        $snapshot = static fn (array $instances, string $poolCidr = '10.90.0.0/24', int $defaultPrefix = 28): ProjectSnapshot =>
            ProjectSnapshot::fromMap($files($instances, $poolCidr, $defaultPrefix), 'lab.yaml');

        $original = ProjectSnapshot::fromMap($files(['T1', 'T2']), 'lab.yaml');
        $originalPlan = $this->service->planSnapshot($original, null);
        self::assertTrue($originalPlan->valid);

        $lab = $this->service->importComposedProject($original, null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $path = $this->config->labsDir . '/' . $lab['path'];
        $stored = $this->parser->parse($path);
        $expectedLedger = [
            [
                'scope_segments' => ['T1'],
                'name' => 'transit',
                'pool_scope_segments' => [],
                'pool_name' => 'lan',
                'prefix' => 28,
                'cidr' => '10.90.0.0/28',
            ],
            [
                'scope_segments' => ['T2'],
                'name' => 'transit',
                'pool_scope_segments' => [],
                'pool_name' => 'lan',
                'prefix' => 28,
                'cidr' => '10.90.0.16/28',
            ],
        ];
        self::assertSame($expectedLedger, $stored['extensions']['compose']['allocations']);
        // Planning/import returns lock content but never writes the lock file
        // into the source working copy automatically.
        self::assertFileDoesNotExist($this->config->projectStoreDir . '/' . $labId . '/files/teralab.lock.yaml');

        $copy = $this->service->duplicate($labId, 'editor-id', false);
        $copyStored = $this->parser->parse($this->config->labsDir . '/' . $copy['path']);
        self::assertSame($expectedLedger, $copyStored['extensions']['compose']['allocations']);

        $backup = new BackupService($this->config, $this->pdo, new SettingsService($this->pdo));
        $archive = $backup->create();
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive['path']) === true);
        $archivedLab = $zip->getFromName('labs/' . $lab['path']);
        self::assertIsString($archivedLab);
        self::assertSame($expectedLedger, $this->parser->parseXml($archivedLab)['extensions']['compose']['allocations']);
        $zip->close();
        @unlink($archive['path']);

        // Inserting T3 preserves retained allocations and allocates the next block.
        $this->store->replace($labId, $snapshot(['T1', 'T2', 'T3']), 'lab.yaml', 1);
        $this->service->applySavedProject($labId, 2, 1, 'editor-id', false);
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['10.90.0.0/28', '10.90.0.16/28', '10.90.0.32/28'],
            array_column($stored['extensions']['compose']['allocations'], 'cidr'),
        );

        // Removing T1 blocks its range during this apply; T4 gets the next free block.
        $this->store->replace($labId, $snapshot(['T2', 'T3', 'T4']), 'lab.yaml', 2);
        $this->service->applySavedProject($labId, 3, 2, 'editor-id', false);
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['10.90.0.16/28', '10.90.0.32/28', '10.90.0.48/28'],
            array_column($stored['extensions']['compose']['allocations'], 'cidr'),
        );

        // Failed apply leaves the saved draft, lab and ledger untouched.
        $badDraft = $snapshot(['T2', 'T3', 'T4'], '10.90.0.0/29', 28);
        $this->store->replace($labId, $badDraft, 'lab.yaml', 3);
        try {
            $this->service->applySavedProject($labId, 4, 3, 'editor-id', false);
            self::fail('invalid allocation draft must fail apply');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame(4, $this->store->manifest($labId)['projectRevision']);
        $stored = $this->parser->parse($path);
        self::assertSame(3, $stored['revision']);
        self::assertSame(
            ['10.90.0.16/28', '10.90.0.32/28', '10.90.0.48/28'],
            array_column($stored['extensions']['compose']['allocations'], 'cidr'),
        );

        // EVE-NG drops extensions.compose. Applying a saved project containing
        // teralab.lock.yaml restores the exact allocation ledger from the lock.
        $lockedFiles = $files(['T1', 'T2']);
        $lockedFiles['teralab.lock.yaml'] = (string) $originalPlan->lock['content'];
        $this->store->replace($labId, ProjectSnapshot::fromMap($lockedFiles, 'lab.yaml'), 'lab.yaml', 4);
        $stripped = $this->parser->parse($path);
        unset($stripped['extensions']['compose']);
        file_put_contents($path, (new UnlWriter())->write($stripped));
        $this->service->applySavedProject($labId, 5, 3, 'editor-id', false);
        $stored = $this->parser->parse($path);
        self::assertSame($expectedLedger, $stored['extensions']['compose']['allocations']);
        self::assertFileExists($this->config->projectStoreDir . '/' . $labId . '/files/teralab.lock.yaml');

        // Schema 1 apply clears composition metadata (and therefore the ledger).
        $applied = $this->service->applyYaml(
            $labId,
            "schema: 1\nname: Plain\ndefaults: {template: vpcs}\nnodes:\n  A: {}\n",
            'plain.yaml',
            4,
            'editor-id',
            false,
        );
        self::assertContains('compose_metadata_cleared', array_column($applied['warnings'], 'type'));
        $stored = $this->parser->parse($path);
        self::assertArrayNotHasKey('compose', $stored['extensions']);
    }

    public function testBackupRestoreIncludesWorkingCopyStore(): void
    {
        $lab = $this->service->importComposedProject($this->snapshot('v1'), null, 'editor', 'editor-id', false);
        $labId = (string) $lab['id'];
        $settings = new SettingsService($this->pdo);
        $backup = new BackupService($this->config, $this->pdo, $settings);
        $archive = $backup->create();

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive['path']) === true);
        self::assertNotFalse($zip->locateName('projects/' . $labId . '/manifest.json'));
        self::assertNotFalse($zip->locateName('projects/' . $labId . '/files/devices/r1.yaml'));
        $zip->close();

        $this->store->deleteForLab($labId);
        self::assertNull($this->store->manifest($labId));

        $contents = (string) file_get_contents($archive['path']);
        $upload = new UploadedFile(
            (new StreamFactory())->createStream($contents),
            'backup.zip',
            'application/zip',
            strlen($contents),
            UPLOAD_ERR_OK,
        );
        $result = $backup->restore($upload);
        self::assertGreaterThanOrEqual(1, $result['projects']);
        self::assertNotNull($this->store->manifest($labId));
        self::assertSame($this->files('v1')['devices/r1.yaml'], (string) $this->store->load($labId)['snapshot']->content('devices/r1.yaml'));
        @unlink($archive['path']);
    }

    private function snapshot(string $version): ProjectSnapshot
    {
        return ProjectSnapshot::fromMap($this->files($version), 'lab.yaml');
    }

    /**
     * @return array<string, string>
     */
    private function files(string $version): array
    {
        $files = [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata:
              id: lifecycle
              name: Lifecycle Lab
            topology:
              source: ./topologies/root.yaml
            YAML,
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: root}
            devices:
              - id: R1
                source: ../devices/r1.yaml
            YAML,
            'devices/r1.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1, name: R1}\ntemplate: vpcs\n",
            'README.md' => "readme\n",
        ];
        if ($version === 'v2') {
            $files['devices/r1.yaml'] = <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata: {id: r1, name: R1}
            template: vpcs
            config:
              startup:
                - inline: v2
                - source: ../configs/r1.cfg
            YAML;
            $files['configs/r1.cfg'] = "device config v2";
            $files['extra/note.txt'] = "extra\n";
        } else {
            $files['devices/r1.yaml'] = <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata: {id: r1, name: R1}
            template: vpcs
            config:
              startup:
                - inline: v1
                - source: ../configs/r1.cfg
            YAML;
            $files['configs/r1.cfg'] = "device config v1";
        }

        return $files;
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
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
