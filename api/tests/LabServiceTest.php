<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Symfony\Component\Yaml\Yaml;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLocks;
use TeraLab\Api\Labs\LabRepository;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Image\ImageReferences;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\Snapshots\SnapshotRepository;
use TeraLab\Api\System\DemoGuard;
use TeraLab\Api\System\DemoPolicy;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class LabServiceTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private UnlParser $parser;
    private UnlWriter $writer;
    private \PDO $pdo;

    /** @var list<array{method: string, path: string, payload: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<string> Uplinks reported by the fake agent status. */
    private array $hostUplinks = [];

    /** @var list<string> Uplinks the fake agent status call must fail for. */
    private array $failingStatusUplinks = [];

    /** @var list<string> Uplinks the fake agent must reject at lab.ensure. */
    private array $failingEnsureUplinks = [];

    /** When true the fake agent fails every lab.ensure with 503. */
    private bool $failingEnsure = false;

    /** @var list<string> Node id suffixes whose /v1/node.wipe must fail. */
    private array $failingWipes = [];

    /** @var array<string, string> Agent node id => node name, for running nodes. */
    private array $running = [];

    /** @var list<string> Node names whose /v1/node.start must fail. */
    private array $failingStarts = [];

    /** @var list<string> Node names whose /v1/node.stop must fail. */
    private array $failingStops = [];

    /** @var list<string> Agent id suffixes whose /v1/node.stop answers 404. */
    private array $missingStops = [];

    /** @var list<string> Agent id suffixes whose /v1/node.wipe answers 404. */
    private array $missingWipes = [];

    /**
     * Node names whose /v1/node.start reports the agent's "already running"
     * error after the node has genuinely become running (status/start race).
     *
     * @var list<string>
     */
    private array $racesToRunning = [];

    /**
     * Node names whose /v1/node.start reports "already running" without the
     * node actually running, so a status re-read must not confirm it.
     *
     * @var list<string>
     */
    private array $unconfirmedAlreadyRunning = [];

    /**
     * Agent node id suffixes whose /v1/node.status fails only after a stop, so
     * the rollback cleanup path sees an unknown state instead of "stopped".
     *
     * @var list<string>
     */
    private array $failingStatusesAfterStop = [];

    /** @var array<string, string> Agent node id => name for stopped-but-known nodes. */
    private array $stopped = [];

    /** @var list<string> Agent node id suffixes whose /v1/node.status returns an unknown state. */
    private array $unknownStatuses = [];

    /** @var list<string> Agent node id suffixes whose /v1/node.status returns an intermediate "stopping" state. */
    private array $stoppingStatuses = [];

    /** RFC3339 activity the fake reports for running nodes; null omits it. */
    private ?string $nodeLastActivity = null;

    /**
     * Agent node id suffixes (`<lab-id>-<node-id>`) whose /v1/node.status must
     * fail with HTTP 500, so the service reports an `unknown` node state.
     *
     * @var list<string>
     */
    private array $failingStatuses = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-labsvc-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->parser = new UnlParser();
        $this->writer = new UnlWriter();
        $this->pdo = (new \TeraLab\Api\Database\Database($this->config))->pdo();
        (new \TeraLab\Api\Database\Migrator($this->pdo, $this->config->migrationsDir()))->migrate();
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCreateSaveAndRevisionConflict(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Vertical Slice',
            'description' => 'desc',
            'networks' => [['id' => '0', 'name' => 'Net-1'], ['id' => '1', 'name' => 'Net-2']],
            'nodes' => [
                $this->node('1', 'QEMU1', 'qemu', 'alpine.qcow2', [0]),
                $this->node('2', 'PC1', 'vpcs', '', [1]),
                $this->node('3', 'IOL1', 'iol', 'iol.bin', [0]),
            ],
        ]);

        self::assertSame(1, $lab['revision']);
        self::assertSame(3, $lab['nodes']);
        self::assertFileExists($this->config->labsDir . '/' . $lab['path']);

        $saved = $service->save((string) $lab['id'], [
            'name' => 'Vertical Slice 2',
            'revision' => 1,
        ], 1);
        self::assertSame(2, $saved['revision']);
        self::assertSame('Vertical Slice 2', $saved['name']);

        try {
            $service->save((string) $lab['id'], ['revision' => 1], 1);
            self::fail('expected a revision conflict');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
    }

    public function testLabWithMoreThan64NodesIsAccepted(): void
    {
        $service = $this->service();

        $nodes = [];
        for ($index = 0; $index < 100; $index++) {
            $nodes[] = $this->node((string) ($index + 1), 'N' . ($index + 1), 'vpcs', '', []);
        }
        $lab = $service->create(['name' => '100 nodes', 'nodes' => $nodes]);
        self::assertCount(100, $lab['node_list']);
        self::assertSame(100, $lab['nodes']);
    }

    public function testLabWithMoreThan64NetworksAnd16InterfacesPerNodeIsAccepted(): void
    {
        $service = $this->service();

        // Past both former caps (64 networks, 16 interfaces per node): every
        // network is attached to its own interface so none is pruned away.
        $networks = [];
        $interfaces = [];
        for ($index = 0; $index < 100; $index++) {
            $networks[] = ['id' => (string) $index, 'name' => 'Net-' . $index];
            $interfaces[] = ['id' => $index, 'name' => 'eth' . $index, 'network_id' => (string) $index];
        }
        $node = $this->node('1', 'PC1', 'vpcs', '', []);
        $node['interfaces'] = $interfaces;
        $lab = $service->create(['name' => 'Oversized topology', 'networks' => $networks, 'nodes' => [$node]]);

        self::assertCount(100, $lab['network_list']);
        self::assertCount(100, $lab['node_list'][0]['interfaces']);
        self::assertSame(100, $lab['node_list'][0]['ethernet']);
    }

    public function testLabelsAndTextFieldsAreBoundedAndControlFree(): void
    {
        $service = $this->service();
        $name128 = str_repeat('a', LabService::MAX_NAME_BYTES);
        $node = $this->node('1', $name128, 'vpcs', '', []);
        $lab = $service->create(['name' => $name128, 'nodes' => [$node]]);
        self::assertSame($name128, $lab['name']);
        self::assertSame($name128, $lab['node_list'][0]['name']);

        foreach ([
            ['name' => str_repeat('b', LabService::MAX_NAME_BYTES + 1), 'nodes' => []],
            ['name' => "bad\nlab", 'nodes' => []],
            ['name' => 'Bad node', 'nodes' => [$this->node('1', str_repeat('b', 129), 'vpcs', '', [])]],
            ['name' => 'Bad node control', 'nodes' => [$this->node('1', "bad\nname", 'vpcs', '', [])]],
            ['name' => 'Bad network', 'networks' => [['id' => '0', 'name' => str_repeat('c', 129)]], 'nodes' => []],
            ['name' => 'Bad network control', 'networks' => [['id' => '0', 'name' => "bad\tname"]], 'nodes' => []],
        ] as $payload) {
            try {
                $service->create($payload);
                self::fail('expected rejection for ' . var_export($payload['name'], true));
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
            }
        }

        $description = str_repeat('d', LabService::MAX_DESCRIPTION_BYTES);
        $body = str_repeat('e', LabService::MAX_BODY_BYTES);
        $accepted = $service->create(['name' => 'Max text', 'description' => $description, 'body' => $body]);
        self::assertSame($description, $accepted['description']);
        self::assertSame($body, $accepted['body']);

        foreach ([
            ['description' => $description . 'x'],
            ['body' => $body . 'x'],
            ['description' => "bad\x00text"],
            ['body' => "bad\x7ftext"],
        ] as $payload) {
            try {
                $service->create(['name' => 'Bad text', 'nodes' => []] + $payload);
                self::fail('expected rejection for an over-cap or control-bearing text field');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
            }
        }
    }

    public function testNodeConfigIsBoundedAndControlFree(): void
    {
        $service = $this->service();
        $config = str_repeat('c', LabService::MAX_CONFIG_BYTES);
        $node = $this->node('1', 'PC1', 'vpcs', '', []);
        $node['config'] = $config;
        $lab = $service->create(['name' => 'Max config', 'nodes' => [$node]]);
        self::assertSame($config, $lab['node_list'][0]['config']);

        foreach ([$config . 'x', "hostname PC1\x00\n"] as $bad) {
            $node['config'] = $bad;
            try {
                $service->create(['name' => 'Bad config', 'nodes' => [$node]]);
                self::fail('expected rejection for an invalid config');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
            }
        }
    }

    public function testExportImportRoundTripPreservesTopology(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Round Trip',
            'networks' => [['id' => '7', 'name' => 'Net-7']],
            'nodes' => [
                $this->node('1', 'R1', 'qemu', 'router.qcow2', [7]),
                $this->node('2', 'SW1', 'qemu', 'switch.qcow2', [7]),
            ],
        ]);

        $export = $service->export((string) $lab['id']);
        $parsed = $this->parser->parseXml($export['xml']);
        self::assertSame('Round Trip', $parsed['name']);
        self::assertCount(2, $parsed['node_list']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('7', $parsed['node_list'][0]['interfaces'][0]['network_id']);
        self::assertSame('router.qcow2', $parsed['node_list'][0]['image']);

        $import = $service->import($this->upload($export['xml'], 'round-trip.unl'), 'admin');
        $imported = $this->parser->parse($this->config->labsDir . '/' . $import['path']);
        self::assertNotSame($lab['id'], $import['id']);
        self::assertCount(2, $imported['node_list']);
        self::assertSame('switch.qcow2', $imported['node_list'][1]['image']);
        self::assertSame('7', $imported['network_list'][0]['id']);
    }

    public function testStartMapsNetworksAndNodes(): void
    {
        $this->registerImage('base.qcow2');
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Start Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [
                $this->node('1', 'QEMU1', 'qemu', '/var/lib/teralab/images/qemu/base.qcow2', [0]),
                $this->node('2', 'PC1', 'vpcs', '', [0]),
            ],
        ]);

        $result = $service->start((string) $lab['id']);

        self::assertCount(2, $result['nodes']);
        self::assertSame('/v1/lab.ensure', $this->calls[0]['path']);
        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertCount(2, $starts);
        self::assertSame('qemu', $starts[0]['payload']['engine']);
        self::assertSame(['tl-test-bridge-0'], $starts[0]['payload']['networks']);
        self::assertSame('vpcs', $starts[1]['payload']['engine']);
        self::assertSame(['tl-test-bridge-0'], $starts[1]['payload']['networks']);
        self::assertStringStartsWith((string) $lab['id'] . '-', (string) $starts[0]['payload']['id']);
        foreach ($starts as $start) {
            self::assertArrayNotHasKey('docker', $start['payload'], 'non-docker specs carry no docker block');
            self::assertArrayNotHasKey('config', $start['payload'], 'non-docker nodes have no config here');
        }
    }

    public function testNodesReportsLastActivityAndNullWhenTheAgentOmitsIt(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Activity Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);
        $activity = '2026-01-02T03:04:05Z';
        $this->nodeLastActivity = $activity;
        $service->startNode((string) $lab['id'], '1');

        $nodes = $service->nodes((string) $lab['id'])['nodes'];

        self::assertSame(strtotime($activity), $nodes[0]['last_activity']);
        self::assertNull($nodes[1]['last_activity']);
    }

    public function testFailedNodeStartKeepsLabLinks(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Already Running Lab',
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [])],
        ]);
        $labID = (string) $lab['id'];
        $service->start($labID);
        $this->calls = [];

        try {
            $service->startNode($labID, '1');
            self::fail('starting an already running node must fail');
        } catch (HttpException $exception) {
            self::assertSame(400, $exception->status);
        }

        self::assertSame([], $this->cleanupCalls(), 'a rejected node start must not delete the lab links');
        self::assertNotSame([], $this->calls);
    }

    public function testStartRejectsAnOverCapLabForGuestsAndKeepsAdminsExempt(): void
    {
        $guest = $this->insertUser('guest-start', 'editor', 1, time() + 600);
        $admin = $this->insertUser('admin-start', 'admin', 0, -1);

        $nodes = [];
        for ($index = 1; $index <= 6; $index++) {
            $nodes[] = $this->node((string) $index, 'PC' . $index, 'vpcs', '', []);
        }
        // Author the lab without a guard (as an admin/CLI path would), then
        // lower the effective cap by being a guest at start time.
        $lab = $this->service()->create(['name' => 'Over Cap Start', 'nodes' => $nodes]);
        $service = $this->service($this->demoGuard());

        try {
            $service->start((string) $lab['id'], $guest);
            self::fail('a guest must not start a lab above the node cap');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'The demo allows at most 5 nodes per lab; this lab has 6.',
                $exception->getMessage(),
            );
        }
        self::assertCount(0, $this->calls, 'the rejected start must not reach the agent');

        $result = $service->start((string) $lab['id'], $admin);
        self::assertCount(6, $result['nodes']);
        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertCount(6, $starts, 'the admin start is untouched by the guest caps');
    }

    public function testDuplicateRejectsAnOverCapLabForGuestsButAdminsCanCopyIt(): void
    {
        $guest = $this->insertUser('guest-duplicate', 'editor', 1, time() + 600);
        $admin = $this->insertUser('admin-duplicate', 'admin', 0, -1);
        $nodes = [];
        for ($index = 1; $index <= 6; $index++) {
            $nodes[] = $this->node((string) $index, 'PC' . $index, 'vpcs', '', []);
        }
        $lab = $this->service()->create(['name' => 'Duplicate Cap', 'nodes' => $nodes]);
        $before = count(glob($this->config->labsDir . '/*.unl') ?: []);

        $service = $this->service($this->demoGuard());
        try {
            $service->duplicate((string) $lab['id'], $guest);
            self::fail('a guest must not duplicate an over-cap lab');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'The demo allows at most 5 nodes per lab; this lab has 6.',
                $exception->getMessage(),
            );
        }
        self::assertCount($before, glob($this->config->labsDir . '/*.unl') ?: [], 'nothing may be written');

        $copy = $service->duplicate((string) $lab['id'], $admin);
        self::assertSame(6, $copy['nodes']);
        self::assertCount($before + 1, glob($this->config->labsDir . '/*.unl') ?: []);
    }

    public function testSnapshotRestoreRejectsAnOverCapSnapshotForGuestsButAdminsCanRestoreIt(): void
    {
        $guest = $this->insertUser('guest-snapshot', 'editor', 1, time() + 600);
        $admin = $this->insertUser('admin-snapshot', 'admin', 0, -1);
        $snapshots = new SnapshotRepository($this->pdo);
        $nodes = [];
        for ($index = 1; $index <= 6; $index++) {
            $nodes[] = $this->node((string) $index, 'PC' . $index, 'vpcs', '', []);
        }

        $service = $this->service(null, $snapshots);
        $lab = $service->create(['name' => 'Snapshot Cap', 'nodes' => $nodes]);
        $snapshot = $service->createSnapshot((string) $lab['id'], 'six nodes', $admin);
        $service->save((string) $lab['id'], ['nodes' => [$nodes[0]]], null);

        $path = $this->config->labsDir . '/' . $lab['path'];
        $before = $this->parser->parse($path);
        self::assertCount(1, $before['node_list']);
        $revision = (int) $before['revision'];

        $guarded = $this->service($this->demoGuard(), $snapshots);
        try {
            $guarded->restoreSnapshot((string) $lab['id'], (string) $snapshot['id'], $guest, false);
            self::fail('a guest must not restore an over-cap snapshot');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'The demo allows at most 5 nodes per lab; this lab has 6.',
                $exception->getMessage(),
            );
        }
        $after = $this->parser->parse($path);
        self::assertCount(1, $after['node_list'], 'the rejected restore must leave the lab untouched');
        self::assertSame($revision, (int) $after['revision']);

        $restored = $guarded->restoreSnapshot((string) $lab['id'], (string) $snapshot['id'], $admin, true);
        self::assertCount(6, $restored['node_list']);
    }

    public function testSaveRejectsAnOverCapGuestLabButPartialSavesStillWork(): void
    {
        $guest = $this->insertUser('guest-save', 'editor', 1, time() + 600);
        $nodes = [];
        for ($index = 1; $index <= 6; $index++) {
            $nodes[] = $this->node((string) $index, 'PC' . $index, 'vpcs', '', []);
        }
        $lab = $this->service()->create(['name' => 'Save Cap', 'nodes' => $nodes]);
        $service = $this->service($this->demoGuard());

        try {
            $service->save((string) $lab['id'], ['nodes' => $nodes], null, $guest);
            self::fail('a guest must not save an over-cap node list');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'The demo allows at most 5 nodes per lab; this lab has 6.',
                $exception->getMessage(),
            );
        }

        // A metadata-only save carries no nodes key, so it does not re-run the
        // topology caps against the stored over-cap lab.
        $saved = $service->save((string) $lab['id'], ['name' => 'Save Cap Renamed'], null, $guest);
        self::assertSame('Save Cap Renamed', $saved['name']);
        self::assertSame(2, $saved['revision']);
        self::assertSame(6, $saved['nodes']);
    }

    public function testApplyYamlRejectsAnOverCapGuestPayload(): void
    {
        $this->template('vpcs', "schema: 1\nid: vpcs\nname: VPCS\nkind: vpcs\n");
        $guest = $this->insertUser('guest-apply', 'editor', 1, time() + 600);
        $lab = $this->service()->create([
            'name' => 'Apply Cap',
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [])],
        ]);

        $yaml = "schema: 1\nname: Guest Apply\ndefaults:\n  template: vpcs\nnodes:\n";
        for ($index = 1; $index <= 6; $index++) {
            $yaml .= '  PC' . $index . ": {}\n";
        }

        $service = $this->service($this->demoGuard());
        try {
            $service->applyYaml((string) $lab['id'], $yaml, 'six.yaml', null, $guest, false);
            self::fail('a guest must not apply an over-cap YAML lab');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'The demo allows at most 5 nodes per lab; this lab has 6.',
                $exception->getMessage(),
            );
        }

        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('Apply Cap', $stored['name']);
        self::assertCount(1, $stored['node_list']);
    }

    public function testStartNodeRejectsAnOverCapGuestLabBeforeTheAgent(): void
    {
        $guest = $this->insertUser('guest-start-node', 'editor', 1, time() + 600);
        $nodes = [];
        for ($index = 1; $index <= 6; $index++) {
            $nodes[] = $this->node((string) $index, 'PC' . $index, 'vpcs', '', []);
        }
        $lab = $this->service()->create(['name' => 'Start Node Cap', 'nodes' => $nodes]);
        $service = $this->service($this->demoGuard());

        try {
            $service->startNode((string) $lab['id'], '1', $guest);
            self::fail('a guest must not start a node from an over-cap lab');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'The demo allows at most 5 nodes per lab; this lab has 6.',
                $exception->getMessage(),
            );
        }
        self::assertCount(0, $this->calls, 'the rejected node start must not reach the agent');
    }

    public function testFailedFullStartKeepsLinksWhileANodeStillRuns(): void
    {
        $this->failingStarts = ['PC2'];
        $this->failingStops = ['PC1'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Rollback Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);

        try {
            $service->start((string) $lab['id']);
            self::fail('the start must fail when the second node cannot start');
        } catch (HttpException $exception) {
            self::assertSame(400, $exception->status);
        }

        $stops = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.stop',
        ));
        self::assertCount(1, $stops, 'the rollback must still try to stop the started node');
        self::assertSame([], $this->cleanupCalls(), 'a surviving node must keep the lab links');
    }

    public function testFailedFullStartCleansUpAfterRollback(): void
    {
        $this->failingStarts = ['PC2'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Rollback Cleanup Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);

        try {
            $service->start((string) $lab['id']);
            self::fail('the start must fail when the second node cannot start');
        } catch (HttpException $exception) {
            self::assertSame(400, $exception->status);
        }

        self::assertCount(1, $this->cleanupCalls(), 'a fully rolled back start must release the lab links');
    }

    public function testFailedFullStartKeepsLinksWhenNodeStateIsUnknown(): void
    {
        $this->failingStarts = ['PC2'];
        // Preflight sees PC1 as not started; only after the rollback stop does
        // its status become unreadable, so cleanup must keep the links.
        $this->failingStatusesAfterStop = ['1'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Rollback Unknown State Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);

        try {
            $service->start((string) $lab['id']);
            self::fail('the start must fail when the second node cannot start');
        } catch (HttpException $exception) {
            self::assertSame(400, $exception->status);
        }

        self::assertSame([], $this->cleanupCalls(), 'an unknown node state must keep the lab links');
    }

    /**
     * B-15: a mixed lab must repair the stopped node and never touch a healthy
     * one, whichever order they appear in.
     */
    public function testStartSkipsRunningNodesAndStartsAStoppedNode(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Mixed Running Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];
        // PC2 has a real stopped record; PC1 is healthy.
        $service->startNode($labID, '2');
        $service->stopNode($labID, '2');
        $service->startNode($labID, '1');
        $this->calls = [];

        $result = $service->start($labID);

        self::assertSame($labID, $result['lab_id']);
        self::assertCount(1, $result['nodes'], 'only the stopped node is started');
        self::assertSame('PC2', $result['nodes'][0]['name'] ?? null);
        $starts = $this->nodeCalls('/v1/node.start');
        self::assertCount(1, $starts);
        self::assertSame('PC2', $starts[0]['payload']['name']);
        self::assertSame([], $this->nodeCalls('/v1/node.stop'), 'a healthy node is never stopped');
        self::assertSame([], $this->nodeCalls('/v1/node.wipe'), 'a healthy node is never wiped');
    }

    /**
     * B-15: a node without any agent record (never started or wiped) is not
     * treated as an error; the lab start attempts it.
     */
    public function testStartAttemptsANodeWithoutAnAgentRecord(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Never Started Lab',
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [])],
        ]);

        $result = $service->start((string) $lab['id']);

        self::assertCount(1, $result['nodes']);
        self::assertSame('PC1', $result['nodes'][0]['name'] ?? null);
        self::assertCount(1, $this->nodeCalls('/v1/node.start'));
    }

    /**
     * B-15: a node that was previously started and stopped still has an agent
     * record; it must start without rolling back when a peer is already running.
     */
    public function testStartStartsAStoppedNodeAndLeavesTheRunningNodeAlone(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Stopped Before Running',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];
        $service->startNode($labID, '1');
        $service->stopNode($labID, '1');
        $service->startNode($labID, '2');
        $this->calls = [];

        $result = $service->start($labID);

        self::assertCount(1, $result['nodes']);
        self::assertSame('PC1', $result['nodes'][0]['name'] ?? null);
        $starts = $this->nodeCalls('/v1/node.start');
        self::assertCount(1, $starts);
        self::assertSame('PC1', $starts[0]['payload']['name']);
        self::assertSame([], $this->nodeCalls('/v1/node.stop'), 'the pre-existing running node is never stopped');
        self::assertSame([], $this->nodeCalls('/v1/node.wipe'), 'nothing is wiped by a repair start');

        $nodes = $service->nodes($labID)['nodes'];
        self::assertSame('running', $nodes[0]['state'], 'the repaired node stays running');
        self::assertSame('running', $nodes[1]['state'], 'the healthy node was not disturbed');
    }

    /**
     * B-15: starting an all-running lab is an idempotent success with the
     * existing job/API shape, not an "already running" failure.
     */
    public function testStartIsIdempotentWhenEveryNodeIsRunning(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'All Running Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', [0]),
                $this->node('2', 'PC2', 'vpcs', '', [0]),
            ],
        ]);
        $labID = (string) $lab['id'];
        $service->startNode($labID, '1');
        $service->startNode($labID, '2');
        $this->calls = [];

        $result = $service->start($labID);

        self::assertSame($labID, $result['lab_id']);
        self::assertSame([], $result['nodes'], 'no node is started, so the response lists none');
        self::assertSame([], $this->nodeCalls('/v1/node.start'));
        self::assertSame([], $this->nodeCalls('/v1/node.stop'));
        self::assertSame([], $this->nodeCalls('/v1/node.wipe'));
        self::assertCount(1, $this->nodeCalls('/v1/lab.ensure'), 'bridge preparation is unchanged');
    }

    /**
     * B-15: an intermediate runtime state means the node is already on its way
     * up (or down) and must never receive a duplicate start; the lab request
     * still succeeds as an idempotent no-op.
     */
    public function testStartSkipsANodeInAnIntermediateState(): void
    {
        $this->stoppingStatuses = ['1'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Stopping State Lab',
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [])],
        ]);

        $result = $service->start((string) $lab['id']);

        self::assertSame([], $result['nodes'], 'a stopping node is not started twice');
        self::assertSame([], $this->nodeCalls('/v1/node.start'), 'no duplicate process is launched');
        self::assertSame([], $this->nodeCalls('/v1/node.stop'), 'the intermediate node is not stopped by this request');
        self::assertSame([], $this->nodeCalls('/v1/node.wipe'));
    }

    /**
     * B-15: an unexpected status failure aborts the lab start before any node
     * is launched, with the existing per-node context.
     */
    public function testStartSurfacesAPreflightStatusFailureBeforeStartingAnything(): void
    {
        $this->failingStatuses = ['2'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Preflight Failure Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);

        try {
            $service->start((string) $lab['id']);
            self::fail('a preflight status failure must fail the lab start');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
            self::assertSame('Node PC2: agent error', $exception->getMessage());
        }

        self::assertSame(
            [],
            $this->nodeCalls('/v1/node.start'),
            'the first node is not started before the preflight completes',
        );
        self::assertSame([], $this->nodeCalls('/v1/node.stop'));
    }

    /**
     * B-15: "unknown" is not "stopped". An unreadable runtime state aborts the
     * whole preflight rather than launching a node that may already exist.
     */
    public function testStartRefusesAnUnknownRuntimeStateBeforeStartingAnything(): void
    {
        $this->unknownStatuses = ['2'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Unknown State Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);

        try {
            $service->start((string) $lab['id']);
            self::fail('an unknown runtime state must fail the lab start');
        } catch (HttpException $exception) {
            self::assertSame(502, $exception->status);
            self::assertSame(
                'Node PC2: the agent reported an unknown runtime state.',
                $exception->getMessage(),
            );
        }

        self::assertSame([], $this->nodeCalls('/v1/node.start'), 'an unknown state is never started over');
    }

    /**
     * B-15: rollback owns only the nodes this request started. A healthy
     * pre-existing node must survive a later new-node failure untouched.
     */
    public function testFailedNewNodeRollsBackOnlyStartsFromThisRequest(): void
    {
        $this->failingStarts = ['PC3'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Partial Rollback Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
                $this->node('3', 'PC3', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];
        $service->startNode($labID, '1');
        $this->calls = [];

        try {
            $service->start($labID);
            self::fail('the start must fail when the third node cannot start');
        } catch (HttpException $exception) {
            self::assertSame(400, $exception->status);
            self::assertSame('Node PC3: the engine failed to launch', $exception->getMessage());
        }

        $stops = $this->nodeCalls('/v1/node.stop');
        self::assertCount(1, $stops, 'only the node started by this request is rolled back');
        self::assertSame($this->agentID($lab, '2'), $stops[0]['payload']['id']);
        self::assertSame([], $this->nodeCalls('/v1/node.wipe'));
        self::assertArrayHasKey($this->agentID($lab, '1'), $this->running, 'the healthy node stays running');
    }

    /**
     * B-15: when start reports "already running" after preflight, a fresh
     * status read that confirms running turns the race into success.
     */
    public function testStartAcceptsAStatusConfirmedAlreadyRunningRace(): void
    {
        $this->racesToRunning = ['PC1'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Confirmed Race Lab',
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [])],
        ]);

        $result = $service->start((string) $lab['id']);

        self::assertSame([], $result['nodes'], 'the raced node was not started by this request');
        self::assertSame([], $this->nodeCalls('/v1/node.stop'), 'an accepted race is not rolled back');
        self::assertSame([], $this->nodeCalls('/v1/node.wipe'));
        self::assertArrayHasKey($this->agentID($lab, '1'), $this->running);
    }

    /**
     * B-15: an "already running" error that a fresh status read cannot confirm
     * keeps the original contextual error and rolls back only this request's
     * earlier new starts.
     */
    public function testStartDoesNotAcceptAnUnconfirmedAlreadyRunningResult(): void
    {
        $this->unconfirmedAlreadyRunning = ['PC2'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Unconfirmed Race Lab',
            'nodes' => [
                $this->node('1', 'PC1', 'vpcs', '', []),
                $this->node('2', 'PC2', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];

        try {
            $service->start($labID);
            self::fail('an unconfirmed already-running result must keep the start failure');
        } catch (HttpException $exception) {
            self::assertSame(400, $exception->status);
            self::assertSame('Node PC2: node is already running', $exception->getMessage());
        }

        $stops = $this->nodeCalls('/v1/node.stop');
        self::assertCount(1, $stops);
        self::assertSame($this->agentID($lab, '1'), $stops[0]['payload']['id']);

        // The status confirmation is attempted for the failed node before any
        // rollback; the original start error is never matched by message.
        $start = null;
        $status = null;
        $stop = null;
        foreach ($this->calls as $index => $call) {
            if ($call['path'] === '/v1/node.start' && ($call['payload']['name'] ?? '') === 'PC2') {
                $start = $index;
            }
            if ($start !== null && $index > $start && $status === null
                && str_starts_with($call['path'], '/v1/node.status')
                && str_contains($call['path'], rawurlencode($this->agentID($lab, '2')))
            ) {
                $status = $index;
            }
            if ($call['path'] === '/v1/node.stop'
                && ($call['payload']['id'] ?? '') === $this->agentID($lab, '1')
            ) {
                $stop = $index;
            }
        }
        self::assertNotNull($start);
        self::assertNotNull($status);
        self::assertNotNull($stop);
        self::assertLessThan($stop, $status, 'status is re-read before rollback');
    }

    public function testTextObjectsAreSavedButNotStarted(): void
    {
        $service = $this->service();
        $text = [
            'id' => '9',
            'name' => 'Notes',
            'type' => 'text',
            'image' => '',
            'console' => 'telnet',
            'cpu' => 1,
            'ram' => 64,
            'interfaces' => [],
        ];
        $engine = $this->node('1', 'PC1', 'vpcs', '', []);
        $engine['config'] = "hostname PC1\n";
        $lab = $service->create([
            'name' => 'Text Lab',
            'nodes' => [$text, $engine],
        ]);

        $result = $service->start((string) $lab['id']);
        self::assertCount(1, $result['nodes']);
        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertCount(1, $starts);

        $export = $service->export((string) $lab['id']);
        self::assertStringContainsString('type="text"', $export['xml']);
        self::assertStringContainsString('name="Notes"', $export['xml']);
        self::assertStringContainsString(base64_encode("hostname PC1\n"), $export['xml']);
        self::assertStringNotContainsString('<node id="2"', $export['xml']);
        $parsed = $this->parser->parseXml($export['xml']);
        $engine = null;
        foreach ($parsed['node_list'] as $parsedNode) {
            if (($parsedNode['type'] ?? '') !== 'text') {
                $engine = $parsedNode;
            }
        }
        self::assertIsArray($engine);
        self::assertSame("hostname PC1\n", $engine['config']);
    }

    public function testImportNormalisesLegacyPathsAndWritesPortableFormat(): void
    {
        $service = $this->service();
        $xml = (string) file_get_contents(__DIR__ . '/fixtures/legacy-lab.unl');
        $lab = $service->import($this->upload($xml, 'legacy.unl'), 'tester');

        self::assertSame('teralab-2', $lab['format']);
        $export = $service->export((string) $lab['id'])['xml'];
        self::assertStringNotContainsString('/var/lib/teralab', $export);
        self::assertStringContainsString('image="x86_64.bin"', $export);
        self::assertStringContainsString(base64_encode("hostname R1\n!"), $export);
        self::assertStringContainsString('<config id="1">', $export);
    }

    public function testImportEveNgReportsWarningsAndPreservesObjects(): void
    {
        $service = $this->service();
        $xml = (string) file_get_contents(__DIR__ . '/fixtures/eve-ng-lab.unl');
        $lab = $service->import($this->upload($xml, 'eve.unl'), 'tester');

        self::assertSame('teralab-2', $lab['format']);
        $types = array_column($lab['warnings'], 'type');
        self::assertContains('image_unmapped', $types);
        self::assertContains('interface_gap', $types);
        // The unused EVE-NG cloud is preserved as a standalone network, so it
        // is reported as an unsupported type instead of being pruned away.
        self::assertContains('network_unsupported', $types);

        $export = $service->export((string) $lab['id'])['xml'];
        self::assertStringContainsString('<configsets>', $export);
        self::assertStringContainsString('type="pnet0"', $export);
        self::assertDoesNotMatchRegularExpression('/<node[^>]*type="text"/', $export);
    }

    public function testDeleteMovesToTrashAndRestore(): void
    {
        $service = $this->service();
        $lab = $service->create(['name' => 'Trash Me']);
        $service->delete((string) $lab['id'], 'user-1');

        self::assertFileDoesNotExist($this->config->labsDir . '/' . $lab['path']);
        $trash = $service->trash();
        self::assertCount(1, $trash);
        self::assertSame($lab['id'], $trash[0]['id']);
        self::assertSame('Trash Me', $trash[0]['name']);
        self::assertSame('user-1', $trash[0]['deleted_by']);

        $restored = $service->restore((string) $lab['id']);
        self::assertSame($lab['id'], $restored['id']);
        self::assertSame('Trash Me', $restored['name']);
        self::assertSame([], $service->trash());
        self::assertFileExists($this->config->labsDir . '/' . $restored['path']);
    }

    public function testNicSerialAndTemplateRoundTrip(): void
    {
        $node = $this->node('1', 'R1', 'qemu', 'router.qcow2', [0]);
        $node['nic'] = 'virtio-net-pci';
        $node['serial'] = 3;
        $node['template'] = 'linux';
        $this->registerImage('router.qcow2');
        $service = $this->service();
        $lab = $service->create(['name' => 'NIC Lab', 'networks' => [['id' => '0']], 'nodes' => [$node]]);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('virtio-net-pci', $parsed['node_list'][0]['nic']);
        self::assertSame(3, $parsed['node_list'][0]['serial']);

        $service->start((string) $lab['id']);
        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertSame('virtio', $starts[0]['payload']['nic'], 'legacy NIC aliases are canonicalised');
        self::assertSame(3, $starts[0]['payload']['serial']);
    }

    public function testLegacyLabRoundTrip(): void
    {
        $nodes = '';
        $networks = '';
        for ($index = 1; $index <= 5; $index++) {
            $networks .= '<network id="' . $index . '" type="bridge" name="Net-' . $index . '"/>';
            $nodes .= '<node id="' . $index . '" name="R' . $index . '" type="iol" template="iol"'
                . ' image="/var/lib/teralab/images/iol/' . $index . '/l3.bin" ethernet="1">'
                . '<interface id="0" name="Ethernet0/0" type="ethernet" network_id="' . $index . '"/>'
                . '<config>hostname R' . $index . '</config>'
                . '</node>';
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><lab name="Legacy Round Trip" id="legacy-rt" version="1">'
            . '<topology><nodes>' . $nodes . '</nodes><networks>' . $networks . '</networks></topology></lab>';

        $lab = $this->parser->parseXml($xml);
        self::assertSame('legacy', $lab['format']);
        self::assertCount(5, $lab['node_list']);
        self::assertCount(5, $lab['network_list']);
        self::assertArrayHasKey('interfaces', $lab['node_list'][0]);
        self::assertSame('hostname R1', $lab['node_list'][0]['config']);

        $round = $this->parser->parseXml($this->writer->write($lab));
        self::assertCount(count($lab['node_list']), $round['node_list']);
        self::assertSame('R1', $round['node_list'][0]['name']);
        self::assertSame('1', $round['node_list'][0]['interfaces'][0]['network_id']);
        self::assertSame('hostname R1', $round['node_list'][0]['config']);
        self::assertStringNotContainsString('/var/lib/teralab', $this->writer->write($lab));
    }

    public function testFiftyNodeLabParsesWithinBudget(): void
    {
        $nodes = [];
        $networks = [];
        for ($index = 0; $index < 50; $index++) {
            $networks[] = ['id' => (string) $index, 'name' => 'Net-' . $index];
            $nodes[] = $this->node((string) ($index + 1), 'N' . $index, 'qemu', 'image.qcow2', [$index]);
        }
        $service = $this->service();
        $lab = $service->create(['name' => 'Perf 50', 'nodes' => $nodes, 'networks' => $networks]);

        $start = microtime(true);
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        $elapsed = microtime(true) - $start;

        self::assertCount(50, $parsed['node_list']);
        self::assertLessThan(1.5, $elapsed, '50-node lab parse must stay under 1.5s');
    }

    public function testTemplateQemuOptionsReachTheEngineSpec(): void
    {
        $this->template('c8000v', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/c8000v.yaml'));
        $service = $this->service();
        $node = $this->node('1', 'C8K', 'qemu', '', []);
        $node['template'] = 'c8000v';
        $lab = $service->create(['name' => 'C8000V Lab', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);

        $payload = $this->startPayload();
        self::assertSame('vmxnet3', $payload['nic']);
        self::assertSame('pc', $payload['machine']);
        self::assertSame('x86_64', $payload['arch']);
        self::assertSame('host', $payload['cpu_model']);
        self::assertSame('kvm', $payload['accel']);
        self::assertArrayNotHasKey('extra_options', $payload);
    }

    public function testNodeNicOverridesTheTemplate(): void
    {
        $this->template('c8000v', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/c8000v.yaml'));
        $service = $this->service();
        $node = $this->node('1', 'C8K', 'qemu', '', []);
        $node['template'] = 'c8000v';
        $node['nic'] = 'e1000';
        $lab = $service->create(['name' => 'C8000V Override', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);

        $payload = $this->startPayload();
        self::assertSame('e1000', $payload['nic'], 'the node attribute wins over the template');
        self::assertSame('pc', $payload['machine'], 'other template values still apply');
    }

    public function testRawQemuOptionsBecomeExtraOptions(): void
    {
        $this->template(
            'legacy-qemu',
            "schema: 1\nid: legacy-qemu\nname: Legacy\nkind: qemu\noptions:\n  qemu_nic: virtio\n  qemu_options: '-no-acpi'\n",
        );
        $service = $this->service();
        $node = $this->node('1', 'LEG', 'qemu', '', []);
        $node['template'] = 'legacy-qemu';
        $lab = $service->create(['name' => 'Legacy QEMU', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);

        $payload = $this->startPayload();
        self::assertSame('virtio', $payload['nic']);
        self::assertSame('-no-acpi', $payload['extra_options']);
    }

    public function testNodeQemuOverridesArePersistedAndReachTheSpec(): void
    {
        $service = $this->service();
        $node = $this->node('1', 'R1', 'qemu', '', []);
        $node['arch'] = 'x86_64';
        $node['cpu_model'] = 'qemu64,+ssse3';
        $node['accel'] = 'tcg';
        $node['disk_interface'] = 'scsi';
        $lab = $service->create(['name' => 'Node QEMU Overrides', 'nodes' => [$node]]);

        // A save must keep the overrides through the existing attribute mechanism.
        $lab = $service->save((string) $lab['id'], ['nodes' => [$node]], null);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        $attributes = $parsed['node_list'][0]['attributes'];
        self::assertSame('x86_64', $attributes['qemu_arch']);
        self::assertSame('qemu64,+ssse3', $attributes['qemu_cpu']);
        self::assertSame('tcg', $attributes['qemu_accel']);
        self::assertSame('scsi', $attributes['qemu_disk_interface']);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();
        self::assertSame('x86_64', $payload['arch']);
        self::assertSame('qemu64,+ssse3', $payload['cpu_model']);
        self::assertSame('tcg', $payload['accel']);
        self::assertSame('scsi', $payload['disk_interface']);
    }

    public function testInvalidNodeQemuOverrideIsRejected(): void
    {
        $node = $this->node('1', 'R1', 'qemu', '', []);
        $node['accel'] = 'hax';

        try {
            $this->service()->create(['name' => 'Bad Override', 'nodes' => [$node]]);
            self::fail('an invalid node override must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('qemu_accel', $exception->getMessage());
        }
    }

    public function testNodeNicIsCanonicalisedForTheEngine(): void
    {
        $service = $this->service();
        $node = $this->node('1', 'R1', 'qemu', '', []);
        $node['nic'] = 'i82559er';
        $lab = $service->create(['name' => 'Legacy NIC', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);

        self::assertSame('e1000', $this->startPayload()['nic']);
    }

    public function testCpuModelFeatureListReachesTheEngineSpec(): void
    {
        $this->template(
            'features',
            "schema: 1\nid: features\nname: Features\nkind: qemu\noptions:\n  qemu_cpu: 'qemu64,+ssse3'\n",
        );
        $service = $this->service();
        $node = $this->node('1', 'FEAT', 'qemu', '', []);
        $node['template'] = 'features';
        $lab = $service->create(['name' => 'CPU Features', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);

        $payload = $this->startPayload();
        self::assertSame('qemu64,+ssse3', $payload['cpu_model']);
    }

    public function testTemplateQemuDisksReachTheEngineSpec(): void
    {
        $this->registerImage('catmanager-20.16.1-virtiob.qcow2');
        $this->registerImage('catmanager-20.16.1-virtiod.qcow2');
        $this->template('catmanager-disks', $this->qemuDisksTemplateYaml('catmanager-disks', [
            ['slot' => 'virtiob', 'image' => 'catmanager-20.16.1-virtiob.qcow2'],
            ['slot' => 'virtioc', 'size_gb' => 40],
            ['slot' => 'virtiod', 'image' => 'catmanager-20.16.1-virtiod.qcow2'],
        ]));
        $service = $this->service();
        $node = $this->node('1', 'C8K', 'qemu', '', []);
        $node['template'] = 'catmanager-disks';
        $lab = $service->create(['name' => 'Disks Lab', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame('qemu', $payload['engine']);
        self::assertSame([
            [
                'slot' => 'virtiob',
                'image' => $this->config->imagesDir . '/qemu/catmanager-20.16.1-virtiob.qcow2',
            ],
            ['slot' => 'virtioc', 'size_gb' => 40],
            [
                'slot' => 'virtiod',
                'image' => $this->config->imagesDir . '/qemu/catmanager-20.16.1-virtiod.qcow2',
            ],
        ], $payload['disks'], 'the template disk layout reaches the engine with resolved image paths');
    }

    public function testUnresolvedTemplateDiskImageFailsTheNodeStart(): void
    {
        $this->template('missing-disk', $this->qemuDisksTemplateYaml('missing-disk', [
            ['slot' => 'virtiob', 'image' => 'absent-virtiob.qcow2'],
        ]));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'qemu', '', []);
        $node['template'] = 'missing-disk';
        $lab = $service->create(['name' => 'Missing Disk Image', 'nodes' => [$node]]);

        try {
            $service->start((string) $lab['id']);
            self::fail('an unresolved template disk image must fail the node start');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'Node R1: template "missing-disk" disk virtiob references image "absent-virtiob.qcow2",'
                    . ' which is not available in the image store.',
                $exception->getMessage(),
                'the disk error names the node once and the template, slot and reference',
            );
        }

        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertSame([], $starts, 'the node must not reach the agent without its disks');
    }

    public function testDeletedTemplateDiskImageFileFailsTheNodeStart(): void
    {
        $this->registerImage('pruned-virtiob.qcow2');
        $path = $this->config->imagesDir . '/qemu/pruned-virtiob.qcow2';
        self::assertFileExists($path);
        unlink($path);
        $this->template('pruned-disk', $this->qemuDisksTemplateYaml('pruned-disk', [
            ['slot' => 'virtioc', 'image' => 'pruned-virtiob.qcow2'],
        ]));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'qemu', '', []);
        $node['template'] = 'pruned-disk';
        $lab = $service->create(['name' => 'Pruned Disk Image', 'nodes' => [$node]]);

        try {
            $service->start((string) $lab['id']);
            self::fail('a stored reference whose backing file is gone must fail the node start');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(
                'Node R1: template "pruned-disk" disk virtioc references image "pruned-virtiob.qcow2",'
                    . ' which is not available in the image store.',
                $exception->getMessage(),
                'a stale image-store row is rejected like an unknown reference',
            );
        }

        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertSame([], $starts, 'the node must not reach the agent without its disks');
    }

    public function testTemplateWithoutQemuDisksEmitsNoDisksKey(): void
    {
        $this->template(
            'plain-qemu',
            "schema: 1\nid: plain-qemu\nname: Plain\nkind: qemu\noptions:\n  qemu_nic: virtio\n",
        );
        $service = $this->service();
        $node = $this->node('1', 'PLAIN', 'qemu', '', []);
        $node['template'] = 'plain-qemu';
        $lab = $service->create(['name' => 'No Disks', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame('virtio', $payload['nic']);
        self::assertArrayNotHasKey('disks', $payload, 'a template without qemu_disks keeps the payload unchanged');
    }

    public function testNonQemuNodesIgnoreTemplateDisks(): void
    {
        $this->template('vpcs-disks', $this->qemuDisksTemplateYaml('vpcs-disks', [
            ['slot' => 'virtiob', 'size_gb' => 5],
        ], 'vpcs'));
        $service = $this->service();
        $node = $this->node('1', 'PC1', 'vpcs', '', []);
        $node['template'] = 'vpcs-disks';
        $lab = $service->create(['name' => 'VPCS Disks', 'nodes' => [$node]]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame('vpcs', $payload['engine']);
        self::assertArrayNotHasKey('disks', $payload, 'only qemu specs carry the disk layout');
    }

    public function testSavingARemovedRunningNodeCleansOnlyThatRuntimeAndKeepsNetworks(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Removed Runtime',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', [1]),
                $this->node('2', 'R2', 'vpcs', '', [1]),
            ],
        ]);
        $service->start((string) $lab['id']);
        $removed = $this->agentID($lab, '2');
        $survivor = $this->agentID($lab, '1');
        $this->calls = [];

        $saved = $service->save((string) $lab['id'], [
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [1])],
        ], null);
        self::assertSame(2, $saved['revision']);
        self::assertSame([$removed, $removed], $this->stopWipeIDs());
        self::assertArrayNotHasKey($removed, $this->running, 'the removed process stopped');
        self::assertArrayHasKey($survivor, $this->running, 'the surviving node was not touched');

        // Declared networks survive; only the removed node's attachment is gone.
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['network_list'][0]['id']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
    }

    public function testRemovedNodeAgent404IsToleratedAndWipeIsStillAttempted(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Missing Runtime',
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ]);
        $removed = $this->agentID($lab, '2');
        $this->missingStops[] = '2';
        $this->missingWipes[] = '2';

        $saved = $service->save((string) $lab['id'], [
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [])],
        ], null);
        self::assertSame(2, $saved['revision']);
        self::assertSame([$removed, $removed], $this->stopWipeIDs());
    }

    public function testSaveNeverTouchesSurvivingRunningOrRenamedNodes(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Survivors',
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ]);
        $service->start((string) $lab['id']);
        $this->calls = [];

        $service->save((string) $lab['id'], [
            'nodes' => [
                $this->node('1', 'R1 renamed', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ], null);

        self::assertSame([], $this->stopWipeIDs());
        self::assertArrayHasKey($this->agentID($lab, '1'), $this->running);
        self::assertArrayHasKey($this->agentID($lab, '2'), $this->running);
    }

    public function testEngineToTextConversionCleansTheRemovedRuntime(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Engine To Text',
            'nodes' => [$this->node('2', 'R2', 'vpcs', '', [])],
        ]);
        $service->start((string) $lab['id']);
        $removed = $this->agentID($lab, '2');
        $this->calls = [];

        $text = [
            'id' => '2',
            'name' => 'Notes',
            'type' => 'text',
            'image' => '',
            'console' => 'telnet',
            'cpu' => 1,
            'ram' => 64,
            'interfaces' => [],
        ];
        $service->save((string) $lab['id'], ['nodes' => [$text]], null);

        self::assertSame([$removed, $removed], $this->stopWipeIDs());
        self::assertArrayNotHasKey($removed, $this->running);
    }

    public function testMetadataOnlySaveCleansNoRuntime(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Metadata Only',
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [])],
        ]);
        $service->start((string) $lab['id']);
        $this->calls = [];

        $saved = $service->save((string) $lab['id'], ['name' => 'Metadata Only 2'], null);
        self::assertSame(2, $saved['revision']);
        self::assertSame([], $this->stopWipeIDs());
        self::assertArrayHasKey($this->agentID($lab, '1'), $this->running);
    }

    public function testCleanupFailureReportsTheSavedRevisionHonestly(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Partial Cleanup',
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [])],
        ]);
        $service->start((string) $lab['id']);
        $this->failingStops[] = 'R1';

        try {
            $service->save((string) $lab['id'], ['nodes' => []], null);
            self::fail('a failed cleanup must not be reported as a successful save');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
            self::assertStringContainsString('R1', $exception->getMessage());
            self::assertStringContainsString('was saved', $exception->getMessage());
            self::assertStringContainsString('runtime cleanup failed', $exception->getMessage());
            self::assertTrue($exception->details['saved']);
            self::assertSame(2, $exception->details['revision']);
            self::assertSame('1', $exception->details['node']);
            self::assertSame('R1', $exception->details['node_name']);
        }

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(2, $parsed['revision'], 'the durable write was not rolled back');
        self::assertSame([], $parsed['node_list']);
    }

    public function testFailedDurableWriteDoesNotCleanUpRuntime(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Write Guard',
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ]);
        $service->start((string) $lab['id']);
        $path = $this->config->labsDir . '/' . (string) $lab['path'];
        $before = (string) file_get_contents($path);

        // A compiled lab over the 1 MiB demo budget makes write() fail before
        // any temporary file is created, while the submitted topology still
        // drops a running engine node (cleanup would run on a successful write).
        $guest = $this->insertUser('guest-write', 'editor', 1, time() + 600);
        (new SettingsService($this->pdo))->update(['demo_max_lab_bytes_per_guest' => 1048576]);
        $this->template('vpcs', "schema: 1\nid: vpcs\nname: Vpcs\nkind: vpcs\n");
        $guarded = $this->service($this->demoGuard());
        $survivor = $this->node('1', 'R1', 'vpcs', '', []);
        $survivor['template'] = 'vpcs';
        $survivor['extra_xml'] = array_fill(0, 18, '<x>' . str_repeat('f', 65520) . '</x>');
        self::assertSame([], $this->calls);

        try {
            $guarded->save((string) $lab['id'], ['nodes' => [$survivor]], null, $guest, false);
            self::fail('the guarded write must fail before any cleanup');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('bytes of lab data', $exception->getMessage());
        }

        self::assertSame([], $this->stopWipeIDs(), 'no agent stop/wipe after a failed write');
        self::assertSame($before, (string) file_get_contents($path));
        $parsed = $this->parser->parse($path);
        self::assertSame(1, $parsed['revision']);
        self::assertCount(2, $parsed['node_list'], 'the stored lab still references the running nodes');
    }

    public function testDirectNodeRamUsesSharedBoundsDefaultAndIntegerStrings(): void
    {
        $service = $this->service();
        $omitted = $this->node('1', 'R1', 'vpcs', '', []);
        unset($omitted['ram']);
        $lab = $service->create(['name' => 'Default RAM', 'nodes' => [$omitted]]);
        self::assertSame(512, $lab['node_list'][0]['ram']);

        foreach ([64 => 64, 131072 => 131072, '512' => 512, ' 64 ' => 64] as $value => $expected) {
            $node = $this->node('1', 'R1', 'vpcs', '', []);
            $node['ram'] = $value;
            $accepted = $service->create(['name' => 'RAM ' . md5((string) $value), 'nodes' => [$node]]);
            self::assertSame($expected, $accepted['node_list'][0]['ram']);
        }

        foreach ([0, '0', 63, -1, 1.5, '512.5', 'abc', true, false, 131073, 1048576] as $value) {
            $node = $this->node('1', 'R1', 'vpcs', '', []);
            $node['ram'] = $value;
            try {
                $service->create(['name' => 'Bad RAM ' . md5(var_export($value, true)), 'nodes' => [$node]]);
                self::fail('expected a 422 for RAM ' . var_export($value, true));
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
                self::assertSame('ram', $exception->details['field']);
                self::assertSame('1', $exception->details['node']);
            }
        }

        $stored = $service->create([
            'name' => 'Stored RAM',
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [])],
        ]);
        $bad = $this->node('1', 'R1', 'vpcs', '', []);
        $bad['ram'] = 0;
        try {
            $service->save((string) $stored['id'], ['nodes' => [$bad]], null);
            self::fail('invalid RAM must not be saved');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $stored['path']);
        self::assertSame(512, $parsed['node_list'][0]['ram'], 'the previous valid value survives');
    }

    public function testDynamipsRamMaximumIs8192WhileGenericMaximumIs131072(): void
    {
        $service = $this->service();
        $valid = $this->node('1', 'D1', 'dynamips', '', []);
        $valid['ram'] = 8192;
        $created = $service->create(['name' => 'Dynamips RAM', 'nodes' => [$valid]]);
        self::assertSame(8192, $created['node_list'][0]['ram']);

        $invalid = $this->node('1', 'D1', 'dynamips', '', []);
        $invalid['ram'] = 8193;
        try {
            $service->create(['name' => 'Dynamips over', 'nodes' => [$invalid]]);
            self::fail('Dynamips 8193 MiB must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame(8192, $exception->details['max']);
        }

        $generic = $this->node('1', 'Q1', 'qemu', '', []);
        $generic['ram'] = 8193;
        $accepted = $service->create(['name' => 'Qemu 8193', 'nodes' => [$generic]]);
        self::assertSame(8193, $accepted['node_list'][0]['ram']);
    }

    public function testUnlImportValidatesRamBeforeWritingAndKeepsValidLegacyValues(): void
    {
        $service = $this->service();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Huge RAM" id="huge-ram" version="1"><topology><nodes>'
            . '<node id="1" name="R1" type="vpcs" ram="1048576" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';
        try {
            $service->import($this->upload($xml, 'huge.unl'), 'tester');
            self::fail('an oversized imported RAM must be rejected before a file is created');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Node "1" ram', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);

        $legacy = $service->import(
            $this->upload((string) file_get_contents(__DIR__ . '/fixtures/eve-ng-lab.unl'), 'legacy.unl'),
            'tester',
        );
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $legacy['path']);
        self::assertSame(1024, $parsed['node_list'][0]['ram'], 'a valid legacy value is retained');
    }

    public function testExportRejectsMalformedStoredRamAndCanonicalizesIntegerForms(): void
    {
        $service = $this->service();
        foreach (['64.5', 'abc', '0', '-1', '1048576'] as $raw) {
            $id = 'export-bad-' . md5($raw);
            $this->writeRawLab($id, 'Bad Export RAM', $raw);
            try {
                $service->export($id);
                self::fail('export must not truncate malformed RAM ' . $raw);
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
                self::assertStringContainsString('Node "1" ram', $exception->getMessage());
            }
        }

        $this->writeRawLab('export-good', 'Good Export RAM', ' 64 ');
        $export = $service->export('export-good');
        self::assertStringContainsString('ram="64"', $export['xml']);
        self::assertStringNotContainsString('ram=" 64 "', $export['xml']);
        $parsed = $this->parser->parseXml($export['xml']);
        self::assertSame(64, $parsed['node_list'][0]['ram']);
    }

    public function testMetadataOnlySaveRejectsMalformedStoredRamWithoutReplacingTheFile(): void
    {
        $service = $this->service();
        foreach (['64.5', '1048576'] as $raw) {
            $id = 'bad-' . md5($raw);
            $path = $this->writeRawLab($id, 'Bad Stored RAM', $raw);
            $before = (string) file_get_contents($path);

            try {
                $service->save($id, ['name' => 'Renamed'], null);
                self::fail('metadata-only save must not canonicalize malformed RAM ' . $raw);
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
                self::assertStringContainsString('Node "1" ram', $exception->getMessage());
            }
            self::assertSame($before, (string) file_get_contents($path));
            $parsed = $this->parser->parse($path);
            self::assertSame(1, $parsed['revision']);
            self::assertSame('Bad Stored RAM', $parsed['name']);
        }
        self::assertSame([], $this->calls);
    }

    public function testStoredIntegerFormRamIsCanonicalizedOnWriteAndStart(): void
    {
        $service = $this->service();
        $path = $this->writeRawLab('string-ram', 'String RAM', ' 64 ');

        $saved = $service->save('string-ram', ['name' => 'String RAM 2'], null);
        self::assertSame(2, $saved['revision']);
        $written = (string) file_get_contents($path);
        self::assertStringContainsString('ram="64"', $written);
        $parsed = $this->parser->parse($path);
        self::assertSame(64, $parsed['node_list'][0]['ram']);

        $started = $service->start('string-ram');
        self::assertCount(1, $started['nodes']);
        $starts = $this->nodeCalls('/v1/node.start');
        self::assertCount(1, $starts);
        self::assertSame(64, $starts[0]['payload']['ram']);
    }

    public function testStartRejectsMalformedStoredRamBeforeAnyAgentCall(): void
    {
        $service = $this->service();
        $this->writeRawLab('bad-start', 'Bad Start RAM', '64.5');

        try {
            $service->start('bad-start');
            self::fail('start must reject malformed stored RAM');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Node "1" ram', $exception->getMessage());
        }
        self::assertSame([], $this->calls, 'no locks, bridges or agent calls before validation');

        try {
            $service->startNode('bad-start', '1');
            self::fail('single-node start must reject malformed stored RAM');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Node "1" ram', $exception->getMessage());
        }
        self::assertSame([], $this->calls);
    }

    public function testDuplicateRejectsMalformedStoredRamWithoutWriting(): void
    {
        $service = $this->service();
        $this->writeRawLab('bad-copy', 'Bad Copy RAM', '64.5');

        try {
            $service->duplicate('bad-copy');
            self::fail('duplicate must not bypass the central RAM validation');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Node "1" ram', $exception->getMessage());
        }
        self::assertCount(1, glob($this->config->labsDir . '/*.unl') ?: []);
    }

    public function testUnlImportRejectsFractionalAndNonNumericRamBeforeWriting(): void
    {
        $service = $this->service();
        foreach (['64.5', '64abc'] as $raw) {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<lab name="Bad RAM" id="bad-ram-' . md5($raw) . '" version="1"><topology><nodes>'
                . '<node id="1" name="R1" type="vpcs" ram="' . $raw . '" ethernet="0"/>'
                . '</nodes><networks/></topology></lab>';
            try {
                $service->import($this->upload($xml, 'bad.unl'), 'tester');
                self::fail('expected a 422 for .unl RAM "' . $raw . '"');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
                self::assertStringContainsString('Node "1" ram', $exception->getMessage());
            }
            self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: [], 'no file for RAM ' . $raw);
        }

        // Integer-form strings remain valid and are stored canonically.
        $valid = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="String RAM" id="string-ram" version="1"><topology><nodes>'
            . '<node id="1" name="R1" type="vpcs" ram="64" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';
        $lab = $service->import($this->upload($valid, 'string.unl'), 'tester');
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(64, $parsed['node_list'][0]['ram']);
    }

    public function testRepeatedImportSuffixesTheDisplayNameAlongsideThePath(): void
    {
        $service = $this->service();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Collision" id="collision-source" version="1">'
            . '<topology><nodes/><networks/></topology></lab>';

        $first = $service->import($this->upload($xml, 'collision.unl'), 'tester');
        $second = $service->import($this->upload($xml, 'collision.unl'), 'tester');

        self::assertSame('Collision', $first['name']);
        self::assertSame('Collision.unl', $first['path']);
        self::assertSame('Collision-2', $second['name']);
        self::assertSame('Collision-2.unl', $second['path']);
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame(1, $first['revision']);
        self::assertSame(1, $second['revision']);
    }

    public function testImportSuffixKeepsLongUtf8NamesByteBounded(): void
    {
        $service = $this->service();
        $name = str_repeat("\xC3\xA9", 64); // 128 bytes, all valid UTF-8
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="' . $name . '" id="utf8-source" version="1">'
            . '<topology><nodes/><networks/></topology></lab>';

        $first = $service->import($this->upload($xml, 'utf8.unl'), 'tester');
        $second = $service->import($this->upload($xml, 'utf8.unl'), 'tester');

        self::assertSame($name, $first['name'], 'the unsuffixed import is unchanged');
        self::assertLessThanOrEqual(128, strlen($second['name']));
        self::assertSame(1, preg_match('//u', $second['name']));
        self::assertStringEndsWith('-2', $second['name']);
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $second['path']);
        self::assertSame($second['name'], $parsed['name']);
    }

    public function testCreateMayStillReuseADisplayName(): void
    {
        $service = $this->service();
        $first = $service->create(['name' => 'Twin']);
        $second = $service->create(['name' => 'Twin']);

        self::assertSame('Twin', $first['name']);
        self::assertSame('Twin', $second['name']);
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame('Twin.unl', $first['path']);
        self::assertSame('Twin-2.unl', $second['path']);
    }

    public function testDeletingANodeKeepsTheNetworkAndThePeerAttachment(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Delete Node',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('2', 'R2', 'qemu', '', [1]),
            ],
        ]);

        // R2 is deleted: only R1 is saved and the network is no longer sent.
        $service->save((string) $lab['id'], ['nodes' => [$this->node('1', 'R1', 'qemu', '', [1])]], null);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['node_list']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['network_list'][0]['id']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
    }

    public function testDeletingADeviceDetachesThePeerInterfaceAndKeepsTheNetwork(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Delete Device',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('2', 'R2', 'qemu', '', [1]),
            ],
        ]);

        // The deletion payload drops R2 and leaves R1's peer interface
        // unconnected, so the network has no attachments at all.
        $peer = $this->node('1', 'R1', 'qemu', '', [1]);
        $peer['interfaces'][0]['network_id'] = '';
        $service->save((string) $lab['id'], ['nodes' => [$peer]], null);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['node_list']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['network_list'][0]['id']);
        self::assertCount(1, $parsed['node_list'][0]['interfaces']);
        self::assertSame('', $parsed['node_list'][0]['interfaces'][0]['network_id']);
    }

    public function testSharedSegmentSurvivesANodeDeletion(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Shared Segment',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('2', 'R2', 'qemu', '', [1]),
                $this->node('3', 'R3', 'qemu', '', [1]),
            ],
        ]);

        $service->save((string) $lab['id'], [
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('2', 'R2', 'qemu', '', [1]),
            ],
        ], null);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
        self::assertSame('1', $parsed['node_list'][1]['interfaces'][0]['network_id']);
    }

    public function testDanglingNetworkReferenceIsDetached(): void
    {
        $service = $this->service();
        $node = $this->node('1', 'R1', 'qemu', '', [1]);
        $node['interfaces'][] = ['id' => 1, 'name' => 'eth1', 'type' => 'ethernet', 'network_id' => '9'];
        $lab = $service->create([
            'name' => 'Dangling Link',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [$node, $this->node('2', 'R2', 'qemu', '', [1])],
        ]);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
        self::assertSame('', $parsed['node_list'][0]['interfaces'][1]['network_id']);
    }

    public function testTwoInterfacesOnOneNetworkCountAsTwo(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Two Ports',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [$this->node('1', 'R1', 'qemu', '', [1, 1])],
        ]);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][1]['network_id']);
    }

    public function testPartialSaveKeepsStoredNetworks(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Partial Save',
            'networks' => [['id' => '1', 'name' => 'Net-1'], ['id' => '2', 'name' => 'Net-2']],
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('2', 'R2', 'qemu', '', [1]),
                $this->node('3', 'R3', 'qemu', '', [2]),
                $this->node('4', 'R4', 'qemu', '', [2]),
            ],
        ]);

        // Only "nodes" is sent: the stored network list must survive the save,
        // including Net-1, which keeps just one attachment.
        $service->save((string) $lab['id'], [
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('3', 'R3', 'qemu', '', [2]),
                $this->node('4', 'R4', 'qemu', '', [2]),
            ],
        ], null);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(['1', '2'], array_column($parsed['network_list'], 'id'));
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
        self::assertSame('2', $parsed['node_list'][1]['interfaces'][0]['network_id']);
    }

    public function testImportKeepsASingleEndedNetwork(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><lab name="Single End" id="single-end" version="1">'
            . '<topology><nodes><node id="1" name="R1" type="iol" template="iol" image="l3.bin" ethernet="1">'
            . '<interface id="0" name="e0/0" type="ethernet" network_id="1"/>'
            . '</node></nodes><networks><network id="1" type="bridge" name="Net-1"/></networks></topology></lab>';

        $service = $this->service();
        $lab = $service->import($this->upload($xml, 'single.unl'), 'tester');

        self::assertSame(1, $lab['networks']);
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertCount(1, $parsed['network_list']);
        self::assertSame('1', $parsed['network_list'][0]['id']);
        self::assertSame('1', $parsed['node_list'][0]['interfaces'][0]['network_id']);
    }

    public function testZeroAttachmentNetworkSurvivesCreateSaveAndImport(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Empty Network',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [],
        ]);
        self::assertSame(1, $lab['networks']);
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(['1'], array_column($parsed['network_list'], 'id'));

        $service->save((string) $lab['id'], ['name' => 'Empty Network 2'], null);
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(['1'], array_column($parsed['network_list'], 'id'));

        $xml = '<?xml version="1.0" encoding="UTF-8"?><lab name="Empty Import" id="empty" version="1">'
            . '<topology><nodes/><networks><network id="1" type="bridge" name="Net-1" icon="lan.png"/>'
            . '</networks></topology></lab>';
        $imported = $service->import($this->upload($xml, 'empty.unl'), 'tester');
        self::assertSame(1, $imported['networks']);
        $parsed = $this->parser->parse($this->config->labsDir . '/' . $imported['path']);
        self::assertSame(['1'], array_column($parsed['network_list'], 'id'));
    }

    public function testStartWithASingleAttachmentNetworkBuildsTheBridgeMapAndStartsTheNode(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Single Attachment Start',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [1])],
        ]);

        $result = $service->start((string) $lab['id']);

        self::assertCount(1, $result['nodes']);
        self::assertSame('/v1/lab.ensure', $this->calls[0]['path']);
        self::assertSame(
            [['id' => '1', 'name' => 'Net-1', 'type' => 'bridge']],
            array_map(
                static fn (array $network): array => [
                    'id' => $network['id'],
                    'name' => $network['name'],
                    'type' => $network['type'],
                ],
                $this->calls[0]['payload']['networks'],
            ),
        );
        $starts = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        ));
        self::assertCount(1, $starts);
        self::assertSame('vpcs', $starts[0]['payload']['engine']);
        self::assertSame(['tl-test-bridge-1'], $starts[0]['payload']['networks']);
    }

    public function testNetworkIconSurvivesSaveAfterReparsingTheUnl(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Network Icon',
            'networks' => [['id' => '1', 'name' => 'lan-a']],
            'nodes' => [
                $this->node('1', 'R1', 'qemu', '', [1]),
                $this->node('2', 'R2', 'qemu', '', [1]),
            ],
        ]);

        $parsed = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('lan.png', $parsed['network_list'][0]['attributes']['icon'] ?? null);

        // The editor saves the parsed topology back unchanged, icon included.
        $saved = $service->save((string) $lab['id'], [
            'nodes' => $parsed['node_list'],
            'networks' => $parsed['network_list'],
        ], null);

        self::assertSame(2, $saved['revision']);
        $again = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('lan.png', $again['network_list'][0]['attributes']['icon'] ?? null);
    }

    public function testDockerNodeStartPayloadUsesTheRawContainerReference(): void
    {
        $this->template('frr', $this->dockerTemplateYaml('frr', 'frrouting/frr:10.0.1'));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'docker', '', [0, 0, 0]);
        $node['template'] = 'frr';
        $node['ram'] = 256;
        $lab = $service->create([
            'name' => 'Docker Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [$node],
        ]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame('docker', $payload['engine']);
        self::assertSame('frrouting/frr:10.0.1', $payload['image'], 'the container reference is never resolved through the image store');
        self::assertSame(1, $payload['cpu']);
        self::assertSame(256, $payload['ram']);
        self::assertSame(3, $payload['ethernet']);
        self::assertSame(['tl-test-bridge-0', 'tl-test-bridge-0', 'tl-test-bridge-0'], $payload['networks']);
        self::assertSame([
            'console_command' => '/usr/bin/vtysh',
            'cap_add' => ['NET_ADMIN'],
            'pull' => true,
        ], $payload['docker']);
        foreach (['iso', 'kernel', 'initrd', 'append', 'nvram', 'platform', 'serial'] as $key) {
            self::assertArrayNotHasKey($key, $payload, 'docker specs must not carry ' . $key);
        }
    }

    public function testDockerFrrNodeEmitsTheDaemonBlockAndTheNodeConfig(): void
    {
        $this->template('frr', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/frr.yaml'));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'docker', '', [0, 0, 0]);
        $node['template'] = 'frr';
        $node['config'] = "frr version 10.7.1\nhostname R1\nrouter ospf\n network 10.0.0.0/8 area 0\n!\n";
        $lab = $service->create([
            'name' => 'FRR Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [$node],
        ]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame('docker', $payload['engine']);
        self::assertSame('quay.io/frrouting/frr:10.7.1', $payload['image']);
        self::assertSame([
            'console_command' => '/usr/bin/vtysh',
            'cap_add' => ['NET_ADMIN', 'SYS_ADMIN'],
            'daemons' => ['zebra', 'ospfd', 'bgpd'],
            'config_path' => '/etc/frr/frr.conf',
            'pull' => true,
            'ready_command' => ['/usr/bin/vtysh', '-c', 'show daemons'],
            'ready_timeout_seconds' => 10,
        ], $payload['docker'], 'the FRR readiness probe reaches the agent next to the daemon selection');
        self::assertSame($node['config'], $payload['config'], 'the node startup config reaches the engine verbatim');
        foreach (['iso', 'kernel', 'initrd', 'append', 'nvram', 'platform', 'serial'] as $key) {
            self::assertArrayNotHasKey($key, $payload, 'docker specs must not carry ' . $key);
        }
    }

    public function testDockerNodeWithoutAConfigOmitsTheConfigField(): void
    {
        $this->template('frr-ospf', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/frr-ospf.yaml'));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'docker', '', [0]);
        $node['template'] = 'frr-ospf';
        $lab = $service->create([
            'name' => 'FRR OSPF Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [$node],
        ]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame(['zebra', 'ospfd'], $payload['docker']['daemons']);
        self::assertSame('/etc/frr/frr.conf', $payload['docker']['config_path']);
        self::assertArrayNotHasKey('config', $payload, 'an empty node config must not be emitted');
    }

    public function testGenericDockerNodeSpecGrantsNetAdminForInterfaces(): void
    {
        $this->template('docker', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/docker.yaml'));
        $service = $this->service();
        $node = $this->node('1', 'D1', 'docker', '', [0]);
        $node['template'] = 'docker';
        $lab = $service->create([
            'name' => 'Generic Docker Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [$node],
        ]);

        $service->start((string) $lab['id']);
        $payload = $this->startPayload();

        self::assertSame('docker', $payload['engine']);
        self::assertSame('alpine:3.20', $payload['image']);
        self::assertContains('NET_ADMIN', $payload['docker']['cap_add']);
        self::assertNotContains('SYS_ADMIN', $payload['docker']['cap_add']);
        self::assertArrayNotHasKey('ready_command', $payload['docker']);
    }

    public function testDockerNodeStartsWithATelnetConsoleWhateverTheStoredMode(): void
    {
        $this->template('docker', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/docker.yaml'));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'docker', 'frrouting/frr:10.0.1', []);
        $node['template'] = 'docker';
        $node['console'] = 'vnc';
        $lab = $service->create(['name' => 'Docker Console', 'nodes' => [$node]], isAdmin: true);

        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('vnc', $stored['node_list'][0]['console'], 'the lab file keeps the stored mode');

        $service->start((string) $lab['id'], isAdmin: true);

        self::assertSame('telnet', $this->startPayload()['console'], 'a docker console is always a telnet PTY');
    }

    public function testAdminDockerNodeImageOverridesTheTemplateAndSurvivesSave(): void
    {
        $this->template('frr', $this->dockerTemplateYaml('frr', 'frrouting/frr:10.0.1'));
        $service = $this->service();
        $node = $this->node('1', 'R1', 'docker', 'frrouting/frr:9.1.0', []);
        $node['template'] = 'frr';
        $lab = $service->create(['name' => 'Docker Override', 'nodes' => [$node]], isAdmin: true);

        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('frrouting/frr:9.1.0', $stored['node_list'][0]['image'], 'the container reference is stored verbatim');

        $service->start((string) $lab['id'], isAdmin: true);
        $payload = $this->startPayload();
        self::assertSame('frrouting/frr:9.1.0', $payload['image'], 'the node image wins over the template default');
        self::assertSame('frrouting/frr:10.0.1', $payload['template_image']);
        self::assertSame(true, $payload['allow_image_override']);
        self::assertSame([
            'console_command' => '/usr/bin/vtysh',
            'cap_add' => ['NET_ADMIN'],
            'pull' => true,
        ], $payload['docker'], 'the template still contributes the docker block');
    }

    public function testDockerNodeWithoutAReferenceIsRejectedAtStart(): void
    {
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Docker Without Image',
            'nodes' => [$this->node('1', 'R1', 'docker', '', [])],
        ]);

        try {
            $service->start((string) $lab['id']);
            self::fail('a docker node without a container reference must not start');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('no container image reference', $exception->getMessage());
        }
        self::assertSame([], array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/node.start',
        )));
    }

    public function testImportedDockerNodeKeepsItsContainerReference(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><lab name="Docker Import" id="docker-import" version="1">'
            . '<topology><nodes><node id="1" name="R1" type="docker" template="docker"'
            . ' image="frrouting/frr:10.0.1" console="telnet" cpu="1" ram="256" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';

        $lab = $this->service()->import($this->upload($xml, 'docker.unl'), 'tester', isAdmin: true);
        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);

        self::assertSame(
            'frrouting/frr:10.0.1',
            $stored['node_list'][0]['image'],
            'an EVE-NG docker reference must survive the portable-reference normalisation',
        );
        $types = array_column($lab['warnings'], 'type');
        self::assertNotContains('image_unmapped', $types);
        self::assertNotContains('node_unsupported', $types);
    }

    public function testDockerWarningsUseImageMissingAndNotTheImageStore(): void
    {
        $this->template('frr', $this->dockerTemplateYaml('frr', 'frrouting/frr:10.0.1'));
        $service = $this->service();

        $withTemplate = $this->node('1', 'R1', 'docker', '', []);
        $withTemplate['template'] = 'frr';
        $withImage = $this->node('2', 'R2', 'docker', 'frrouting/frr:10.0.1', []);
        $withoutImage = $this->node('3', 'R3', 'docker', '', []);
        $qemu = $this->node('4', 'Q1', 'qemu', 'missing.qcow2', []);
        $switch = $this->node('5', 'SW1', 'eth-switch', '', []);

        $lab = $service->create([
            'name' => 'Docker Warnings',
            'nodes' => [$withTemplate, $withImage, $withoutImage, $qemu, $switch],
        ], isAdmin: true);

        $byNode = [];
        foreach ($lab['warnings'] as $warning) {
            if (is_array($warning) && isset($warning['node'])) {
                $byNode[(string) $warning['node']][] = (string) $warning['type'];
            }
        }

        self::assertArrayNotHasKey('R1', $byNode, 'the template default satisfies the docker reference');
        self::assertArrayNotHasKey('R2', $byNode, 'a container reference is not an image-store lookup');
        self::assertSame(['image_missing'], $byNode['R3'] ?? []);
        self::assertSame(['image_unmapped'], $byNode['Q1'] ?? []);
        self::assertSame(['node_unsupported'], $byNode['SW1'] ?? []);
    }

    public function testSnapshotNamesAreBoundedAndControlFree(): void
    {
        $service = $this->service(null, new SnapshotRepository($this->pdo));
        $lab = $service->create(['name' => 'Snapshot Names', 'nodes' => []]);
        $max = str_repeat('s', LabService::MAX_NAME_BYTES);
        $snapshot = $service->createSnapshot((string) $lab['id'], $max, null);
        self::assertSame($max, $snapshot['name']);

        foreach ([str_repeat('s', LabService::MAX_NAME_BYTES + 1), "bad\nname", "bad\x7fname"] as $name) {
            try {
                $service->createSnapshot((string) $lab['id'], $name, null);
                self::fail('expected rejection for a snapshot name');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
            }
        }

        try {
            $service->deleteSnapshot((string) $lab['id'], 'not-a-snapshot');
            self::fail('expected rejection for a malformed snapshot id');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
    }

    public function testGuestLabByteCapRejectsBeforeWritingForCreateImportAndApply(): void
    {
        $settings = new SettingsService($this->pdo);
        $settings->update(['demo_max_lab_bytes_per_guest' => 1048576]);
        $this->template('vpcs', "schema: 1\nid: vpcs\nname: Vpcs\nkind: vpcs\n");
        $guest = $this->insertUser('guest-bytes', 'editor', 1, time() + 600);
        $service = $this->service($this->demoGuard(), new SnapshotRepository($this->pdo));
        $fragment = str_repeat('f', 65520);
        $node = $this->node('1', 'PC1', 'vpcs', '', []);
        $node['template'] = 'vpcs';
        $node['extra_xml'] = array_fill(0, 20, '<x>' . $fragment . '</x>');

        try {
            $service->create(['name' => 'Too Big', 'nodes' => [$node]], 'guest', $guest);
            self::fail('an over-cap create must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('bytes of lab data', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);

        $padding = str_repeat("# padding padding padding padding\n", 40000);
        $yaml = "schema: 1\nname: Too Big YAML\nnodes:\n  PC1:\n    template: vpcs\n" . $padding;
        try {
            $service->importYaml($yaml, 'too-big.yaml', null, $guest);
            self::fail('an over-cap YAML import must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('bytes of lab data', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);

        $lab = $service->create(['name' => 'Apply Target', 'nodes' => []], 'guest', $guest);
        $path = $this->config->labsDir . '/' . (string) $lab['path'];
        $before = (string) file_get_contents($path);
        try {
            $service->applyYaml(
                (string) $lab['id'],
                "schema: 1\nname: Apply Target\nnodes:\n  PC1:\n    template: vpcs\n" . $padding,
                null,
                null,
                $guest,
                false,
            );
            self::fail('an over-cap YAML apply must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('bytes of lab data', $exception->getMessage());
        }
        self::assertSame($before, (string) file_get_contents($path));
    }

    public function testSnapshotCountAndByteCaps(): void
    {
        $settings = new SettingsService($this->pdo);
        $settings->update(['demo_max_snapshots_per_lab' => 2]);
        $service = $this->service(null, new SnapshotRepository($this->pdo));
        $lab = $service->create(['name' => 'Snapshot Caps', 'nodes' => []]);

        $service->createSnapshot((string) $lab['id'], 'one', null);
        $service->createSnapshot((string) $lab['id'], 'two', null);
        try {
            $service->createSnapshot((string) $lab['id'], 'three', null);
            self::fail('the third snapshot must exceed the cap of two');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('At most 2 snapshots', $exception->getMessage());
        }

        $settings->update([
            'demo_max_snapshots_per_lab' => 10,
            'demo_max_lab_bytes_per_guest' => 1048576,
        ]);
        foreach ($service->snapshots((string) $lab['id']) as $snapshot) {
            $service->deleteSnapshot((string) $lab['id'], (string) $snapshot['id']);
        }
        $nodes = [];
        for ($index = 1; $index <= 12; $index++) {
            $node = $this->node((string) $index, 'N' . $index, 'vpcs', '', []);
            $node['config'] = str_repeat('c', 60000);
            $nodes[] = $node;
        }
        $fat = $service->create(['name' => 'Fat Lab', 'nodes' => $nodes], 'guest', null);
        $service->createSnapshot((string) $fat['id'], 'first', null);
        try {
            $service->createSnapshot((string) $fat['id'], 'second', null);
            self::fail('the second snapshot must exceed the byte budget');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('byte demo limit', $exception->getMessage());
        }
    }

    public function testComposeApplyPreservesStableNodeIdsAcrossReorderInsertionAndRename(): void
    {
        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $service = $this->service();
        $first = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: flat-lab}
        devices:
          - {id: A, name: Alpha, template: vpcs}
          - {id: B, name: Beta, template: vpcs}
          - {id: C, name: Gamma, template: vpcs}
        YAML;
        $imported = $service->importYaml($first, 'first.yaml', 'editor', 'editor-id', false);
        $labID = (string) $imported['id'];
        $path = $this->config->labsDir . '/' . $imported['path'];
        $stored = $this->parser->parse($path);
        self::assertSame(['A' => '1', 'B' => '2', 'C' => '3'], $stored['extensions']['compose']['node_ids']);
        self::assertSame('Topology', $stored['extensions']['compose']['kind']);
        self::assertSame(1, $stored['extensions']['compose']['applied_revision']);
        self::assertArrayNotHasKey('source', $stored['extensions']);

        // Reorder, insert D, and rename B's display name. Surviving logical
        // devices keep their stored IDs and no run state is wiped.
        $this->calls = [];
        $second = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: flat-lab}
        devices:
          - {id: C, name: Gamma, template: vpcs}
          - {id: A, name: Alpha, template: vpcs}
          - {id: D, name: Delta, template: vpcs}
          - {id: B, name: Beta Renamed, template: vpcs}
        YAML;
        $applied = $service->applyYaml($labID, $second, 'second.yaml', 1, 'editor-id', false);
        self::assertSame(2, $applied['revision']);
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['C' => '3', 'A' => '1', 'D' => '4', 'B' => '2'],
            $stored['extensions']['compose']['node_ids'],
        );
        self::assertSame(['3', '1', '4', '2'], array_column($stored['node_list'], 'id'));
        self::assertSame(
            ['Gamma', 'Alpha', 'Delta', 'Beta Renamed'],
            array_column($stored['node_list'], 'name'),
        );
        self::assertSame([], array_values(array_unique($this->stopWipeIDs())));
        self::assertNotContains('run_state_reset', array_column($applied['warnings'], 'type'));

        // Removing A wipes only its old stored id; the new device E receives
        // an unused id that does not immediately reuse the removed id 1.
        $this->calls = [];
        $third = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: flat-lab}
        devices:
          - {id: C, name: Gamma, template: vpcs}
          - {id: E, name: Echo, template: vpcs}
          - {id: D, name: Delta, template: vpcs}
          - {id: B, name: Beta Renamed, template: vpcs}
        YAML;
        $service->applyYaml($labID, $third, 'third.yaml', 2, 'editor-id', false);
        $stored = $this->parser->parse($path);
        self::assertSame(
            ['C' => '3', 'E' => '5', 'D' => '4', 'B' => '2'],
            $stored['extensions']['compose']['node_ids'],
        );
        self::assertSame(
            [$this->agentID(['id' => $labID], '1')],
            array_values(array_unique($this->stopWipeIDs())),
        );
    }

    public function testStaleCanvasFallsBackToConservativeNodeIdHandling(): void
    {
        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $service = $this->service();
        $yaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: stale}
        devices:
          - {id: R1, name: Router 1, template: vpcs}
          - {id: R2, name: Router 2, template: vpcs}
        YAML;
        $imported = $service->importYaml($yaml, 'stale.yaml', 'editor', 'editor-id', false);
        $labID = (string) $imported['id'];
        $path = $this->config->labsDir . '/' . $imported['path'];

        // A canvas save swaps the stored id -> name mapping and bumps the
        // revision; the previous compose mapping is no longer trustworthy.
        $service->save($labID, [
            'revision' => 1,
            'nodes' => [
                $this->node('1', 'Router 2', 'vpcs', '', []),
                $this->node('2', 'Router 1', 'vpcs', '', []),
            ],
        ], 1, 'editor-id', false);

        $this->calls = [];
        $applied = $service->applyYaml($labID, $yaml, 'stale.yaml', 2, 'editor-id', false);
        self::assertSame(3, $applied['revision']);
        self::assertContains('run_state_reset', array_column($applied['warnings'], 'type'));
        self::assertSame(
            [
                $this->agentID(['id' => $labID], '1'),
                $this->agentID(['id' => $labID], '2'),
            ],
            array_values(array_unique($this->stopWipeIDs())),
        );
        $stored = $this->parser->parse($path);
        self::assertSame(['R1' => '1', 'R2' => '2'], $stored['extensions']['compose']['node_ids']);
        self::assertSame(3, $stored['extensions']['compose']['applied_revision']);
    }

    public function testSchemaOneAndV2ApplyTransitionsManageComposeMetadata(): void
    {
        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $service = $this->service();
        $v1 = <<<'YAML'
        schema: 1
        name: Transition
        defaults: {template: vpcs}
        nodes:
          A: {}
          B: {}
        YAML;
        $v2 = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: transition, name: Transition}
        devices:
          - {id: A, name: A, template: vpcs}
          - {id: B, name: B, template: vpcs}
        YAML;
        $lab = $service->importYaml($v1, 'one.yaml', 'editor', 'editor-id', false);
        $labID = (string) $lab['id'];
        $path = $this->config->labsDir . '/' . $lab['path'];
        $stored = $this->parser->parse($path);
        self::assertArrayHasKey('source', $stored['extensions']);
        self::assertArrayNotHasKey('compose', $stored['extensions']);

        // v1 -> v2 creates composition metadata and removes the schema 1
        // source marker; same-order nodes keep their stored ids.
        $service->applyYaml($labID, $v2, 'two.yaml', 1, 'editor-id', false);
        $stored = $this->parser->parse($path);
        self::assertArrayHasKey('compose', $stored['extensions']);
        self::assertArrayNotHasKey('source', $stored['extensions']);
        self::assertSame(['A' => '1', 'B' => '2'], $stored['extensions']['compose']['node_ids']);
        self::assertSame(['1', '2'], array_column($stored['node_list'], 'id'));

        // v2 -> v1 clears composition metadata with a warning and restores the
        // schema 1 source marker.
        $applied = $service->applyYaml($labID, $v1, 'three.yaml', 2, 'editor-id', false);
        self::assertContains('compose_metadata_cleared', array_column($applied['warnings'], 'type'));
        $stored = $this->parser->parse($path);
        self::assertArrayNotHasKey('compose', $stored['extensions']);
        self::assertSame('three.yaml', $stored['extensions']['source']['name']);
        self::assertSame(3, $stored['extensions']['source']['revision']);
    }

    public function testComposeExtensionsSurviveExportSnapshotRestoreAndDuplicate(): void
    {
        $this->insertUser('editor-id', 'editor', 0, time() + 3600);
        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $service = $this->service(null, new SnapshotRepository($this->pdo));
        $yaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: survive, name: Survive}
        devices:
          - {id: A, template: vpcs}
          - {id: B, template: vpcs}
        networks: {lan: {}}
        links:
          - endpoints:
              - {device: A, interface: eth0}
              - {network: lan}
        YAML;
        $lab = $service->importYaml($yaml, 'survive.yaml', 'editor', 'editor-id', false);
        $labID = (string) $lab['id'];

        $export = $service->export($labID);
        self::assertStringContainsString('<extensions format="2">', $export['xml']);
        $reimported = $this->parser->parseXml($export['xml']);
        self::assertSame(['A' => '1', 'B' => '2'], $reimported['extensions']['compose']['node_ids']);
        self::assertSame('survive', $reimported['extensions']['compose']['definition_id']);

        $snapshot = $service->createSnapshot($labID, 'composed', 'editor-id');
        $restored = $service->restoreSnapshot($labID, (string) $snapshot['id'], 'editor-id', false);
        self::assertSame(2, $restored['revision']);
        $stored = $this->parser->parse($this->config->labsDir . '/' . $restored['path']);
        self::assertSame(['A' => '1', 'B' => '2'], $stored['extensions']['compose']['node_ids']);

        $copy = $service->duplicate($labID, 'editor-id', false);
        self::assertNotSame($labID, $copy['id']);
        $copied = $this->parser->parse($this->config->labsDir . '/' . $copy['path']);
        self::assertSame(['A' => '1', 'B' => '2'], $copied['extensions']['compose']['node_ids']);
        self::assertSame(1, $copied['extensions']['compose']['applied_revision']);
    }

    public function testValidateYamlSupportsV2EnvelopeWithoutWriting(): void
    {
        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $service = $this->service();
        $before = glob($this->config->labsDir . '/*.unl') ?: [];
        $yaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: dry, name: Dry}
        devices:
          - {id: A, template: vpcs, image: absent.bin}
        YAML;
        $result = $service->validateYaml($yaml, 'dry.yaml');
        self::assertTrue($result['valid']);
        self::assertSame([], $result['errors']);
        self::assertSame(['nodes' => 1, 'networks' => 0, 'links' => 0], $result['counts']);
        self::assertContains('image_unmapped', array_column($result['warnings'], 'type'));
        self::assertSame($before, glob($this->config->labsDir . '/*.unl') ?: []);

        $invalid = $service->validateYaml(
            "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: bad}\ndevices:\n  - {id: A, template: nope}\n",
            'bad.yaml',
        );
        self::assertFalse($invalid['valid']);
        self::assertNotEmpty($invalid['errors']);
        self::assertStringContainsString('nope', (string) $invalid['errors'][0]);
        self::assertSame(['nodes' => 0, 'networks' => 0, 'links' => 0], $invalid['counts']);
    }

    private function demoGuard(): DemoGuard
    {
        return new DemoGuard(
            $this->pdo,
            new SettingsService($this->pdo),
            new DemoPolicy(),
            new TemplateRepository($this->config),
            new LabRepository($this->config->labsDir, new UnlParser()),
        );
    }

    private function insertUser(string $id, string $role, int $guest, int $expiration): string
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, guest, created_at, updated_at) '
            . 'VALUES (:id, :username, :password_hash, :role, :expiration, :guest, :created_at, :updated_at)'
        );
        $statement->execute([
            ':id' => $id,
            ':username' => $id,
            ':password_hash' => 'unused',
            ':role' => $role,
            ':expiration' => $expiration,
            ':guest' => $guest,
            ':created_at' => time(),
            ':updated_at' => time(),
        ]);

        return $id;
    }

    private function template(string $id, string $yaml): void
    {
        $directory = $this->config->templatesDir;
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            self::fail('cannot create the templates directory');
        }
        file_put_contents($directory . '/' . $id . '.yaml', $yaml);
    }

    /**
     * @param list<array<string, mixed>> $disks
     */
    private function qemuDisksTemplateYaml(string $id, array $disks, string $kind = 'qemu'): string
    {
        return Yaml::dump([
            'schema' => 1,
            'id' => $id,
            'name' => 'QEMU disks',
            'kind' => $kind,
            'options' => ['qemu_disks' => $disks],
        ], 8, 2);
    }

    private function dockerTemplateYaml(string $id, string $image): string
    {
        return "schema: 1\nid: " . $id . "\nname: Docker\nkind: docker\noptions:\n  docker:\n"
            . "    image: " . $image . "\n    console_command: /usr/bin/vtysh\n"
            . "    cap_add: [NET_ADMIN]\n    pull: true\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function startPayload(): array
    {
        foreach ($this->calls as $call) {
            if ($call['path'] === '/v1/node.start') {
                return $call['payload'];
            }
        }

        throw new \RuntimeException('the agent did not receive a node start');
    }

    private function registerImage(string $reference): void
    {
        $path = $this->config->imagesDir . '/qemu/' . $reference;
        $statement = $this->pdo->prepare(
            'INSERT INTO images (id, kind, name, reference, path, sha256, size, virtual_size, format, created_at) '
            . 'VALUES (:id, :kind, :name, :reference, :path, :sha256, :size, :virtual_size, :format, :created_at)'
        );
        $statement->execute([
            ':id' => 'img-' . substr(hash('sha256', $reference), 0, 16),
            ':kind' => 'qemu',
            ':name' => $reference,
            ':reference' => $reference,
            ':path' => $path,
            ':sha256' => hash('sha256', $reference),
            ':size' => 1,
            ':virtual_size' => 1,
            ':format' => 'qcow2',
            ':created_at' => time(),
        ]);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            self::fail('cannot create the image directory');
        }
        file_put_contents($path, "QFI\xfb" . str_repeat("\0", 32));
    }

    /**
     * Picture policy: unsafe writes are rejected; legacy external URLs remain
     * readable with a warning and are rejected only on save.
     */
    public function testPictureNodesUseThePicturePolicyAndLegacyValuesStayReadable(): void
    {
        $service = $this->service();
        $picture = static fn (string $image): array => [
            'id' => '1',
            'name' => 'Diagram',
            'type' => 'picture',
            'image' => $image,
            'interfaces' => [],
        ];

        foreach ([
            'javascript:alert(1)',
            '//evil.example/topology.png',
            '/api/v2/labs',
            'http://example.test/topology.png',
            'https://example.test/topology.png',
            'file:///etc/passwd',
            '/images/does-not-exist.png',
        ] as $image) {
            try {
                $service->create(['name' => 'Bad picture', 'nodes' => [$picture($image)]]);
                self::fail('expected rejection: ' . $image);
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $image);
            }
        }

        $static = $service->create([
            'name' => 'Static picture',
            'nodes' => [$picture('/images/lan-segment.png')],
        ]);
        self::assertSame('Static picture', $static['name']);

        $dataUri = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n");
        $service->create(['name' => 'Data picture', 'nodes' => [$picture($dataUri)]]);

        // A legacy lab with an external picture remains readable, is preserved,
        // and is reported as blocked until it is edited.
        $legacy = [
            'id' => 'legacy-picture',
            'name' => 'Legacy picture',
            'revision' => 1,
            'node_list' => [[
                'id' => '1',
                'name' => 'Diagram',
                'type' => 'picture',
                'image' => 'https://example.test/topology.png',
                'interfaces' => [],
            ]],
            'network_list' => [],
        ];
        $path = $this->config->labsDir . '/legacy-picture.unl';
        file_put_contents($path, $this->writer->write($legacy));
        $presented = $service->present($this->parser->parse($path));
        self::assertSame('https://example.test/topology.png', $presented['node_list'][0]['image']);
        self::assertContains('picture_blocked', array_column($presented['warnings'], 'type'));

        try {
            $service->save('legacy-picture', ['nodes' => [$picture('https://example.test/topology.png')]], null);
            self::fail('saving an unsafe picture must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame('https://example.test/topology.png', $this->parser->parse($path)['node_list'][0]['image']);
    }

    /**
     * Write a lab directly so the stored RAM attribute can be malformed or an
     * integer-form string that the normal writer would not emit.
     */
    private function writeRawLab(string $id, string $name, string $ram): string
    {
        $path = $this->config->labsDir . '/' . $id . '.unl';
        file_put_contents(
            $path,
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="' . $name . '" id="' . $id . '" version="1" revision="1">'
            . '<topology><nodes><node id="1" name="R1" type="vpcs" template="vpcs"'
            . ' ram="' . $ram . '" ethernet="0"/></nodes><networks/></topology></lab>',
        );

        return $path;
    }

    public function testAdminHostBindingIsStoredPreservedByEditorSaveAndUsedAtEnsureAndStart(): void
    {
        $this->insertUser('admin-id', 'admin', 0, time() + 3600);
        $this->insertUser('editor-id', 'editor', 0, time() + 3600);
        $this->hostUplinks = ['br0', 'br2'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Uplink Lab',
            'networks' => [['id' => '3', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [3])],
        ], 'admin', 'admin-id', null, true);
        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame('host', $stored['network_list'][0]['type']);
        self::assertSame('br0', $stored['network_list'][0]['uplink']);
        self::assertSame('br0', $lab['network_list'][0]['uplink']);

        // The editor renames/moves the same binding without sending type/uplink.
        $saved = $service->save((string) $lab['id'], [
            'revision' => 1,
            'networks' => [['id' => '3', 'name' => 'WAN', 'left' => 500]],
        ], 1, 'editor-id', false);
        self::assertSame('WAN', $saved['network_list'][0]['name']);
        self::assertSame('host', $saved['network_list'][0]['type']);
        self::assertSame('br0', $saved['network_list'][0]['uplink']);
        self::assertSame(500, $saved['network_list'][0]['left']);

        // A metadata-only save keeps the binding too.
        $metadataOnly = $service->save((string) $lab['id'], ['name' => 'Uplink Lab 2'], 2, 'editor-id', false);
        self::assertSame('br0', $metadataOnly['network_list'][0]['uplink']);

        $statusesBefore = count($this->nodeCalls('/v1/system/status'));
        foreach ([
            'rebind' => [['id' => '3', 'name' => 'WAN', 'type' => 'host', 'uplink' => 'br2']],
            'retype' => [['id' => '3', 'name' => 'WAN', 'type' => 'bridge']],
            'delete' => [],
        ] as $operation => $networks) {
            try {
                $service->save((string) $lab['id'], ['revision' => 3, 'networks' => $networks], 3, 'editor-id', false);
                self::fail('editor must not ' . $operation . ' a host network');
            } catch (HttpException $exception) {
                self::assertSame(403, $exception->status);
                self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
            }
        }
        self::assertCount($statusesBefore, $this->nodeCalls('/v1/system/status'));

        // An editor may start the admin-provided binding; the agent payload is
        // built from the stored definition, not from the request.
        $result = $service->start((string) $lab['id'], 'editor-id', false);
        self::assertCount(1, $result['nodes']);
        $ensure = $this->nodeCalls('/v1/lab.ensure');
        $network = $ensure[0]['payload']['networks'][0];
        self::assertSame(['id' => '3', 'name' => 'WAN', 'type' => 'host', 'uplink' => 'br0'], [
            'id' => $network['id'],
            'name' => $network['name'],
            'type' => $network['type'],
            'uplink' => $network['uplink'],
        ]);

        // An admin rebind is accepted and the new binding is what starts.
        $rebound = $service->save((string) $lab['id'], [
            'revision' => 3,
            'networks' => [['id' => '3', 'name' => 'WAN', 'type' => 'host', 'uplink' => 'br2']],
        ], 3, 'admin-id', true);
        self::assertSame('br2', $rebound['network_list'][0]['uplink']);
        $service->stop((string) $lab['id'], 'editor-id', false);
        $service->start((string) $lab['id'], 'editor-id', false);
        $ensures = $this->nodeCalls('/v1/lab.ensure');
        self::assertSame('br2', $ensures[array_key_last($ensures)]['payload']['networks'][0]['uplink']);
    }

    public function testInvalidUplinkShapesStaleBindingAndOfflineSaveErrors(): void
    {
        $service = $this->service();
        try {
            $service->create([
                'name' => 'No uplink',
                'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host']],
            ], 'admin', 'admin-id', null, true);
            self::fail('host without uplink must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('Network "Uplink" of type "host" requires an uplink.', $exception->getMessage());
        }

        try {
            $service->create([
                'name' => 'Stray uplink',
                'networks' => [['id' => '1', 'name' => 'Net-1', 'type' => 'bridge', 'uplink' => 'br0']],
            ], 'editor');
            self::fail('uplink on a bridge must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('Network "Net-1" may not set an uplink unless its type is "host".', $exception->getMessage());
        }

        foreach (['br 0', 'lo', 'tl-uplink', str_repeat('a', 16), '-br0', "br\n0"] as $uplink) {
            try {
                $service->create([
                    'name' => 'Bad uplink',
                    'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host', 'uplink' => $uplink]],
                ], 'admin', 'admin-id', null, true);
                self::fail('expected rejection for ' . var_export($uplink, true));
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status);
                self::assertSame('Network "Uplink" has an invalid host uplink.', $exception->getMessage());
            }
        }

        try {
            $service->create([
                'name' => 'Stale binding',
                'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br9']],
            ], 'admin', 'admin-id', null, true);
            self::fail('a binding outside the agent allowlist must be rejected on admin save');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertSame('Host uplink "br9" is not configured on the agent.', $exception->getMessage());
        }

        $this->insertUser('editor-id', 'editor', 0, time() + 3600);
        $this->hostUplinks = ['br0'];
        $lab = $service->create([
            'name' => 'Offline Save',
            'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [1])],
        ], 'admin', 'admin-id', null, true);
        $this->failingStatusUplinks[] = 'br0';
        $saved = $service->save((string) $lab['id'], [
            'revision' => 1,
            'networks' => [['id' => '1', 'name' => 'Renamed offline']],
        ], 1, 'editor-id', false);
        self::assertSame('br0', $saved['network_list'][0]['uplink']);

        $this->failingStatusUplinks = [];
        $this->failingEnsureUplinks[] = 'br0';
        try {
            $service->start((string) $lab['id'], 'editor-id', false);
            self::fail('a stale/unavailable binding must fail at start');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('uplink "br0"', $exception->getMessage());
            self::assertStringContainsString('Ask an administrator', $exception->getMessage());
        }
    }

    public function testAdminSaveFailsClosedWhenAgentStatusIsUnavailable(): void
    {
        $this->failingStatusUplinks[] = 'br0';
        $service = $this->service();
        try {
            $service->create([
                'name' => 'Agent down',
                'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0']],
            ], 'admin', 'admin-id', null, true);
            self::fail('an unreachable agent must fail closed');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->status);
            self::assertSame('The TeraLab agent is unavailable; the host uplink cannot be validated.', $exception->getMessage());
        }
    }

    public function testImportApplyDuplicateAndSnapshotRestoreRequireAdminForHostNetworks(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><lab name="Host Import" id="host-import" version="1">'
            . '<topology><nodes><node id="1" name="PC1" type="vpcs" ram="256" ethernet="1">'
            . '<interface id="0" name="eth0" type="ethernet" network_id="1"/></node></nodes>'
            . '<networks><network id="1" type="host" name="Uplink" uplink="br0"/></networks></topology></lab>';
        $service = $this->service();

        try {
            $service->import($this->upload($xml, 'host.unl'), 'editor', 'editor-id', false);
            self::fail('editor must not import a host network');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
        }
        // A stale binding imports cleanly: no allowlist check on import.
        $imported = $service->import($this->upload($xml, 'host.unl'), 'admin', 'admin-id', true);
        self::assertSame('host', $imported['network_list'][0]['type']);
        self::assertSame('br0', $imported['network_list'][0]['uplink']);

        $id = (string) $imported['id'];
        try {
            $service->duplicate($id, 'editor-id', false);
            self::fail('editor must not duplicate a lab with a host network');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        $copy = $service->duplicate($id, 'admin-id', true);
        self::assertSame('br0', $copy['network_list'][0]['uplink']);

        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $yaml = <<<'YAML'
        schema: 1
        name: YAML Uplink
        defaults: {template: vpcs}
        networks:
          wan:
            type: host
            uplink: br0
        nodes:
          A:
            links: {e0: wan}
          B:
            links: {e0: wan}
        YAML;
        try {
            $service->importYaml($yaml, 'host.yaml', 'editor', 'editor-id', false);
            self::fail('editor must not import host YAML');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        $yamlLab = $service->importYaml($yaml, 'host.yaml', 'admin', 'admin-id', true);
        self::assertSame('br0', $yamlLab['network_list'][0]['uplink']);

        try {
            $service->applyYaml($id, $yaml, 'host.yaml', 1, 'editor-id', false);
            self::fail('editor must not apply host YAML');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        $applied = $service->applyYaml($id, $yaml, 'host.yaml', 1, 'admin-id', true);
        self::assertSame('host', $applied['network_list'][0]['type']);

        $this->insertUser('admin-id', 'admin', 0, time() + 3600);
        $withSnapshots = $this->service(null, new SnapshotRepository($this->pdo));
        $snapshot = $withSnapshots->createSnapshot($id, 'uplink snapshot', 'admin-id');
        try {
            $withSnapshots->restoreSnapshot($id, (string) $snapshot['id'], 'editor-id', false);
            self::fail('editor must not restore a snapshot with a host network');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        $restored = $withSnapshots->restoreSnapshot($id, (string) $snapshot['id'], 'admin-id', true);
        self::assertSame('br0', $restored['network_list'][0]['uplink']);
    }

    public function testExportMapsHostNetworksToPnetAndRejectsMoreThanTen(): void
    {
        $this->hostUplinks = ['br0', 'br1'];
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Export Uplink',
            'networks' => [
                ['id' => '1', 'name' => 'Uplink A', 'type' => 'host', 'uplink' => 'br0'],
                ['id' => '2', 'name' => 'Uplink B', 'type' => 'host', 'uplink' => 'br1'],
            ],
        ], 'admin', 'admin-id', null, true);
        $export = $service->export((string) $lab['id']);
        self::assertStringContainsString('type="pnet0" name="Uplink A" uplink="br0"', $export['xml']);
        self::assertStringContainsString('type="pnet1" name="Uplink B" uplink="br1"', $export['xml']);
        self::assertStringContainsString('not active in EVE-NG', $export['xml']);
        $again = $this->parser->parseXml($export['xml']);
        self::assertSame('host', $again['network_list'][0]['type']);
        self::assertSame('br0', $again['network_list'][0]['uplink']);

        $networks = [];
        $uplinks = [];
        for ($index = 0; $index < 11; $index++) {
            $uplinks[] = 'uplink' . $index;
            $networks[] = [
                'id' => (string) ($index + 1),
                'name' => 'Uplink ' . $index,
                'type' => 'host',
                'uplink' => 'uplink' . $index,
            ];
        }
        $this->hostUplinks = $uplinks;
        $tooMany = $service->create(['name' => 'Too many uplinks', 'networks' => $networks], 'admin', 'admin-id', null, true);
        try {
            $service->export((string) $tooMany['id']);
            self::fail('more than ten host networks must not be exported');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('At most 10 host networks', $exception->getMessage());
        }
    }

    public function testPnetImportStaysIsolatedAndAdminCanRebind(): void
    {
        $xml = static fn (string $extra): string => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Cloud Import" id="cloud-import" version="1"><topology><nodes/>'
            . '<networks><network id="1" type="pnet0" name="Cloud"' . $extra . '/></networks>'
            . '</topology></lab>';
        $service = $this->service();
        $isolated = $service->import($this->upload($xml(''), 'pnet.unl'), 'editor', 'editor-id', false);
        self::assertSame('pnet0', $isolated['network_list'][0]['type']);
        self::assertArrayNotHasKey('uplink', $isolated['network_list'][0]);
        self::assertContains('network_unsupported', array_column($isolated['warnings'], 'type'));

        try {
            $service->import($this->upload($xml(' uplink="br0"'), 'bound.unl'), 'editor', 'editor-id', false);
            self::fail('editor must not import an uplink binding');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        $this->hostUplinks = ['br0', 'br1'];
        $bound = $service->import($this->upload($xml(' uplink="br0"'), 'bound.unl'), 'admin', 'admin-id', true);
        self::assertSame('host', $bound['network_list'][0]['type']);
        self::assertSame('br0', $bound['network_list'][0]['uplink']);

        $rebound = $service->save((string) $bound['id'], [
            'revision' => 1,
            'networks' => [['id' => '1', 'name' => 'Cloud', 'type' => 'host', 'uplink' => 'br1']],
        ], 1, 'admin-id', true);
        self::assertSame('br1', $rebound['network_list'][0]['uplink']);
    }

    public function testEditorCannotDeleteHostBindingViaSnapshotRestoreOrHostFreeYamlApply(): void
    {
        $this->insertUser('admin-id', 'admin', 0, time() + 3600);
        $this->insertUser('editor-id', 'editor', 0, time() + 3600);
        $this->hostUplinks = ['br0'];
        $this->template('vpcs', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'));
        $service = $this->service(null, new SnapshotRepository($this->pdo));
        $lab = $service->create([
            'name' => 'Binding Deletion Lab',
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [1])],
        ], 'admin', 'admin-id', null, true);
        $labID = (string) $lab['id'];
        $snapshot = $service->createSnapshot($labID, 'before-host', 'admin-id');
        $snapshotID = (string) $snapshot['id'];

        $addHost = static fn (int $revision): array => [
            'revision' => $revision,
            'networks' => [['id' => '1', 'name' => 'Net-1', 'type' => 'host', 'uplink' => 'br0']],
        ];
        $expectHost = function () use ($lab): void {
            $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
            self::assertSame('host', $stored['network_list'][0]['type']);
            self::assertSame('br0', $stored['network_list'][0]['uplink']);
        };

        $service->save($labID, $addHost(1), 1, 'admin-id', true);
        $expectHost();

        // A snapshot authored before the binding deletes it on restore.
        try {
            $service->restoreSnapshot($labID, $snapshotID, 'editor-id', false);
            self::fail('an editor must not delete a host binding by restoring a pre-host snapshot');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
        }
        $expectHost();
        self::assertSame(2, $this->parser->parse($this->config->labsDir . '/' . $lab['path'])['revision']);

        $restored = $service->restoreSnapshot($labID, $snapshotID, 'admin-id', true);
        self::assertSame('bridge', $restored['network_list'][0]['type']);
        $service->save($labID, $addHost(3), 3, 'admin-id', true);
        $expectHost();

        $hostFreeYaml = <<<'YAML'
        schema: 1
        name: No Host
        defaults: {template: vpcs}
        networks:
          lan: {}
        nodes:
          A:
            links: {e0: lan}
          B:
            links: {e0: lan}
        YAML;
        try {
            $service->applyYaml($labID, $hostFreeYaml, 'nohost.yaml', 4, 'editor-id', false);
            self::fail('an editor must not delete a host binding with a host-free YAML apply');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
        }
        $expectHost();
        self::assertSame(4, $this->parser->parse($this->config->labsDir . '/' . $lab['path'])['revision']);

        $applied = $service->applyYaml($labID, $hostFreeYaml, 'nohost.yaml', 4, 'admin-id', true);
        self::assertSame('bridge', $applied['network_list'][0]['type']);
        self::assertArrayNotHasKey('uplink', $applied['network_list'][0]);
    }

    public function testGuestCannotStartALabWithAHostNetworkEvenWithAnEditGrant(): void
    {
        $guest = $this->insertUser('guest-host-start', 'editor', 1, time() + 600);
        $admin = $this->insertUser('admin-host-start', 'admin', 0, -1);
        $this->hostUplinks = ['br0'];
        $service = $this->service($this->demoGuard());
        $lab = $service->create([
            'name' => 'Guest Start Host',
            'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [1])],
        ], 'admin', 'admin', null, true);
        $labID = (string) $lab['id'];

        foreach (['start' => fn () => $service->start($labID, $guest, false), 'node start' => fn () => $service->startNode($labID, '1', $guest, false)] as $operation => $call) {
            try {
                $call();
                self::fail('a guest must not ' . $operation . ' a lab with a host network');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $operation);
                self::assertSame('The demo does not allow host networks.', $exception->getMessage());
            }
        }
        self::assertSame([], $this->nodeCalls('/v1/lab.ensure'), 'the rejected start must not reach the agent');

        $result = $service->start($labID, $admin, false);
        self::assertCount(1, $result['nodes']);
        $ensures = $this->nodeCalls('/v1/lab.ensure');
        self::assertSame('br0', $ensures[0]['payload']['networks'][0]['uplink']);
    }

    public function testUnlImportRejectsDuplicateNodeIds(): void
    {
        $service = $this->service();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Duplicate IDs" id="duplicate-ids" version="1"><topology><nodes>'
            . '<node id="1" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '<node id="1" name="R2" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';

        try {
            $service->import($this->upload($xml, 'duplicate-ids.unl'), 'tester');
            self::fail('duplicate engine node ids must be rejected on import');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Duplicate node id', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
        self::assertSame([], $this->calls);
    }

    public function testUnlImportRejectsBlankNodeId(): void
    {
        $service = $this->service();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Blank ID" id="blank-id" version="1"><topology><nodes>'
            . '<node id="" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';

        try {
            $service->import($this->upload($xml, 'blank-id.unl'), 'tester');
            self::fail('a blank engine node id must be rejected on import');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('Node id is required', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
        self::assertSame([], $this->calls);
    }

    public function testUnlImportRejectsDerivedTruncatedAgentIdCollision(): void
    {
        $service = $this->service();
        $prefix = str_repeat('a', 27);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Truncated Collision" id="truncated-collision" version="1"><topology><nodes>'
            . '<node id="' . $prefix . 'b" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '<node id="' . $prefix . 'c" name="R2" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';

        try {
            $service->import($this->upload($xml, 'truncated-collision.unl'), 'tester');
            self::fail('node ids that truncate to one agent id must be rejected on import');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('agent node id', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
        self::assertSame([], $this->calls);
    }

    public function testUnlImportRejectsDerivedSanitizedAgentIdCollision(): void
    {
        $service = $this->service();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Sanitized Collision" id="sanitized-collision" version="1"><topology><nodes>'
            . '<node id="node/id" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '<node id="node-id" name="R2" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';

        try {
            $service->import($this->upload($xml, 'sanitized-collision.unl'), 'tester');
            self::fail('node ids that sanitize to one agent id must be rejected on import');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('agent node id', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
        self::assertSame([], $this->calls);
    }

    public function testNodeIdentityRejectsDerivedAgentIdCollisionOnCreateAndSave(): void
    {
        $service = $this->service();
        $prefix = str_repeat('b', 27);
        $colliding = [
            $this->node($prefix . 'x', 'R1', 'vpcs', '', []),
            $this->node($prefix . 'y', 'R2', 'vpcs', '', []),
        ];

        try {
            $service->create(['name' => 'Collision Create', 'nodes' => $colliding]);
            self::fail('a create with colliding derived agent ids must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('agent node id', $exception->getMessage());
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);

        $lab = $service->create([
            'name' => 'Collision Save',
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [])],
        ]);
        $path = $this->config->labsDir . '/' . (string) $lab['path'];
        $before = (string) file_get_contents($path);

        try {
            $service->save((string) $lab['id'], ['nodes' => $colliding], 1);
            self::fail('a save with colliding derived agent ids must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
            self::assertStringContainsString('agent node id', $exception->getMessage());
        }
        self::assertSame($before, (string) file_get_contents($path));
        self::assertSame([], $this->calls);
    }

    public function testUnlImportPreservesLegacyUnambiguousNodeIdsAndDisplayNamespaces(): void
    {
        $service = $this->service();
        $text = base64_encode('<div style="position:absolute;left:10px;top:10px;">note</div>');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Legacy IDs" id="legacy-ids" version="1"><topology><nodes>'
            . '<node id="node/id" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '<node id="2" name="R2" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology>'
            . '<objects><textobjects><textobject id="1" name="Note" type="text">'
            . '<data>' . $text . '</data></textobject></textobjects></objects></lab>';

        $lab = $service->import($this->upload($xml, 'legacy-ids.unl'), 'tester');
        $nodes = $lab['node_list'];
        self::assertSame('node/id', $nodes[0]['id']);
        self::assertSame('2', $nodes[1]['id']);
        self::assertSame('text', $nodes[2]['type']);
        self::assertNotSame('node/id', $nodes[2]['id']);
        self::assertNotSame('2', $nodes[2]['id']);

        $service->start((string) $lab['id']);
        $starts = $this->nodeCalls('/v1/node.start');
        self::assertCount(2, $starts);
        self::assertSame(
            [$this->agentID($lab, 'node/id'), $this->agentID($lab, '2')],
            array_column(array_column($starts, 'payload'), 'id'),
        );
    }

    public function testSnapshotRestoreRejectsAmbiguousNodeIdentitiesBeforeWriting(): void
    {
        $snapshots = new SnapshotRepository($this->pdo);
        $service = $this->service(null, $snapshots);
        $lab = $service->create([
            'name' => 'Snapshot Identities',
            'nodes' => [$this->node('1', 'R1', 'vpcs', '', [])],
        ]);
        $labID = (string) $lab['id'];
        $path = $this->config->labsDir . '/' . (string) $lab['path'];
        $before = (string) file_get_contents($path);

        $duplicate = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Snapshot Identities" id="' . $labID . '" version="1"><topology><nodes>'
            . '<node id="dup" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '<node id="dup" name="R2" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';
        $blank = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Snapshot Identities" id="' . $labID . '" version="1"><topology><nodes>'
            . '<node id="" name="R1" type="vpcs" image="" ethernet="0"/>'
            . '</nodes><networks/></topology></lab>';

        foreach (['duplicate' => $duplicate, 'blank' => $blank] as $label => $xml) {
            $snapshot = $snapshots->create($labID, 'bad ' . $label, 1, $xml, null);
            try {
                $service->restoreSnapshot($labID, (string) $snapshot['id'], null, false);
                self::fail('a snapshot with ' . $label . ' node ids must be rejected');
            } catch (HttpException $exception) {
                self::assertSame(422, $exception->status, $label);
            }
            self::assertSame($before, (string) file_get_contents($path), $label);
        }
        self::assertSame([], $this->calls);
    }

    public function testRuntimeActionsRefuseAmbiguousStoredNodeIdentitiesWithoutAgentCalls(): void
    {
        $path = $this->config->labsDir . '/ambiguous-unl.unl';
        file_put_contents(
            $path,
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Ambiguous UNL" id="ambiguous-unl" version="1" revision="1" author="TeraLab">'
            . '<topology><nodes>'
            . '<node id="node/id" name="R1" type="vpcs" image="" ethernet="1">'
            . '<interface id="0" name="eth0" type="ethernet" network_id="0"/></node>'
            . '<node id="node-id" name="R2" type="vpcs" image="" ethernet="1">'
            . '<interface id="0" name="eth0" type="ethernet" network_id="0"/></node>'
            . '</nodes><networks><network id="0" type="bridge" name="Net-0"/></networks>'
            . '</topology></lab>',
        );
        $service = $this->service();
        $labID = 'ambiguous-unl';
        $options = [
            'capture_filter' => '',
            'snaplen' => 0,
            'max_packets' => 0,
            'max_bytes' => 0,
            'max_seconds' => 0,
        ];
        $actions = [
            'lab start' => static fn () => $service->start($labID),
            'lab status' => static fn () => $service->nodes($labID),
            'lab stop' => static fn () => $service->stop($labID),
            'lab wipe' => static fn () => $service->wipe($labID),
            'node start' => static fn () => $service->startNode($labID, 'node/id'),
            'node status' => static fn () => $service->nodeStatus($labID, 'node/id'),
            'node stop' => static fn () => $service->stopNode($labID, 'node/id'),
            'node wipe' => static fn () => $service->wipeNode($labID, 'node/id'),
            'node console' => static fn () => $service->openConsole($labID, 'node/id', 'user-1'),
            'node capture' => static fn () => $service->openCapture($labID, 'node/id', 0, 'user-1', $options),
            'stop capture' => static fn () => $service->stopCapture($labID, 'node/id', 0, 'capture-1', 'user-1'),
            'delete' => static fn () => $service->delete($labID, 'user-1'),
        ];

        foreach ($actions as $label => $action) {
            try {
                $action();
                self::fail($label . ' must refuse a lab with ambiguous node identity');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->status, $label);
                self::assertStringContainsString('ambiguous', strtolower($exception->getMessage()), $label);
            }
            self::assertSame([], $this->calls, $label . ' must not call the agent');
        }
        self::assertFileExists($path);
    }

    public function testNodeResolutionPrefersExactIdThenUniqueNameAndRejectsAmbiguity(): void
    {
        $service = $this->service();
        $shadow = $service->create([
            'name' => 'Name Shadow',
            'nodes' => [
                $this->node('1', '2', 'vpcs', '', []),
                $this->node('2', 'B', 'vpcs', '', []),
            ],
        ]);
        $service->stopNode((string) $shadow['id'], '2');
        $stops = $this->nodeCalls('/v1/node.stop');
        self::assertCount(1, $stops);
        self::assertSame($this->agentID($shadow, '2'), $stops[0]['payload']['id']);
        self::assertNotSame($this->agentID($shadow, '1'), $stops[0]['payload']['id']);

        $unique = $service->create([
            'name' => 'Unique Name',
            'nodes' => [$this->node('1', 'Router', 'vpcs', '', [])],
        ]);
        $this->calls = [];
        $service->stopNode((string) $unique['id'], 'Router');
        $stops = $this->nodeCalls('/v1/node.stop');
        self::assertSame($this->agentID($unique, '1'), $stops[0]['payload']['id']);

        $duplicates = $service->create([
            'name' => 'Duplicate Names',
            'nodes' => [
                $this->node('1', 'Same', 'vpcs', '', []),
                $this->node('2', 'Same', 'vpcs', '', []),
            ],
        ]);
        $this->calls = [];
        try {
            $service->stopNode((string) $duplicates['id'], 'Same');
            self::fail('an ambiguous duplicate node name must be rejected');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
            self::assertStringContainsString('ambiguous', strtolower($exception->getMessage()));
        }
        self::assertSame([], $this->calls);

        $service->stopNode((string) $duplicates['id'], '2');
        $stops = $this->nodeCalls('/v1/node.stop');
        self::assertCount(1, $stops);
        self::assertSame($this->agentID($duplicates, '2'), $stops[0]['payload']['id']);
    }

    public function testTrashResolutionRejectsAmbiguousNameAcrossOwners(): void
    {
        $service = $this->service();
        $first = $service->create(['name' => 'Same Trash', 'nodes' => []], 'a', 'user-a');
        $second = $service->create(['name' => 'Same Trash', 'nodes' => []], 'b', 'user-b');
        $service->delete((string) $first['id'], 'user-a');
        $service->delete((string) $second['id'], 'user-b');

        try {
            $service->restore('Same Trash');
            self::fail('an ambiguous trash name must not restore an arbitrary lab');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
            self::assertStringContainsString('id', strtolower($exception->getMessage()));
        }
        self::assertCount(2, $service->trash());

        $restored = $service->restore((string) $first['id']);
        self::assertSame($first['id'], $restored['id']);
        $remaining = $service->trash();
        self::assertCount(1, $remaining);
        self::assertSame($second['id'], $remaining[0]['id']);
    }

    public function testTrashRestorePrefersCanonicalIdOverAnotherEntryName(): void
    {
        $service = $this->service();
        $first = $service->create(['name' => 'Canonical Target', 'nodes' => []], 'a', 'user-a');
        $second = $service->create(['name' => (string) $first['id'], 'nodes' => []], 'b', 'user-b');
        $service->delete((string) $first['id'], 'user-a');
        $service->delete((string) $second['id'], 'user-b');
        foreach ($service->trash() as $entry) {
            if ((string) $entry['id'] !== (string) $second['id']) {
                continue;
            }
            $metadataPath = $this->config->labsDir . '/.trash/' . (string) $entry['trash_token'] . '.json';
            $metadata = json_decode((string) file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
            $metadata['deleted_at'] = (int) $metadata['deleted_at'] + 10;
            file_put_contents($metadataPath, json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        }

        $restored = $service->restore((string) $first['id']);
        self::assertSame($first['id'], $restored['id']);
        self::assertSame('Canonical Target', $restored['name']);
        $remaining = $service->trash();
        self::assertCount(1, $remaining);
        self::assertSame($second['id'], $remaining[0]['id']);
    }

    public function testStartEnsureFailureReleasesNewLeaseAndAllowsAnotherEditor(): void
    {
        $owner = $this->insertUser('lease-owner', 'editor', 0, -1);
        $other = $this->insertUser('lease-other', 'editor', 0, -1);
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Lease Ensure Failure',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [0])],
        ]);
        $labID = (string) $lab['id'];
        $this->failingEnsure = true;
        try {
            $service->start($labID, $owner, false);
            self::fail('the failed network setup must propagate');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->status);
        }
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM lab_locks WHERE lab_id = " . $this->pdo->quote($labID))->fetchColumn(),
            'a network-setup failure before any node start must not leak the lease',
        );

        $this->failingEnsure = false;
        $saved = $service->save($labID, ['name' => 'Other Editor Can Save'], null, $other, false);
        self::assertSame('Other Editor Can Save', $saved['name']);
    }

    public function testStartEnsurePolicyFailureReleasesNewLease(): void
    {
        $owner = $this->insertUser('policy-owner', 'admin', 0, -1);
        $service = $this->service();
        $this->hostUplinks = ['br0'];
        $this->failingEnsureUplinks = ['br0'];
        $lab = $service->create([
            'name' => 'Lease Policy Failure',
            'networks' => [['id' => '1', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [1])],
        ], 'admin', $owner, null, true);
        $labID = (string) $lab['id'];
        try {
            $service->start($labID, $owner, true);
            self::fail('the rejected host uplink must fail start');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM lab_locks WHERE lab_id = " . $this->pdo->quote($labID))->fetchColumn(),
            'a policy failure during network setup must not leak the lease',
        );
    }

    public function testStartNodeEnsureFailureReleasesNewLeaseAndAllowsAnotherEditor(): void
    {
        $owner = $this->insertUser('node-lease-owner', 'editor', 0, -1);
        $other = $this->insertUser('node-lease-other', 'editor', 0, -1);
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Node Lease Failure',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [$this->node('1', 'PC1', 'vpcs', '', [0])],
        ]);
        $labID = (string) $lab['id'];
        $this->failingEnsure = true;
        try {
            $service->startNode($labID, '1', $owner, false);
            self::fail('the failed node network setup must propagate');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->status);
        }
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM lab_locks WHERE lab_id = " . $this->pdo->quote($labID))->fetchColumn(),
            'a node network-setup failure must not leak a newly acquired lease',
        );

        $this->failingEnsure = false;
        $saved = $service->save($labID, ['name' => 'Node Lease Save'], null, $other, false);
        self::assertSame('Node Lease Save', $saved['name']);
    }

    public function testSnapshotRestoreRefusesRunningAndUnknownStatesWithoutWriting(): void
    {
        $snapshots = new SnapshotRepository($this->pdo);
        $service = $this->service(null, $snapshots);
        $lab = $service->create([
            'name' => 'Snapshot State Guard',
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];
        $snapshot = $service->createSnapshot($labID, 'before', null);
        $path = $this->config->labsDir . '/' . (string) $lab['path'];
        $before = (string) file_get_contents($path);
        $service->start($labID);

        try {
            $service->restoreSnapshot($labID, (string) $snapshot['id'], null, false);
            self::fail('a running lab must refuse snapshot replacement');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
        self::assertSame($before, (string) file_get_contents($path));

        $service->stop($labID);
        $this->calls = [];
        $this->unknownStatuses = ['1'];
        try {
            $service->restoreSnapshot($labID, (string) $snapshot['id'], null, false);
            self::fail('an unknown node state must refuse snapshot replacement');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }
        self::assertSame($before, (string) file_get_contents($path));
        self::assertSame([], $this->stopWipeIDs());
    }

    public function testSnapshotRestoreCleansRemovedStoppedRuntimeOnly(): void
    {
        $snapshots = new SnapshotRepository($this->pdo);
        $service = $this->service(null, $snapshots);
        $node1 = $this->node('1', 'R1', 'vpcs', '', []);
        $node2 = $this->node('2', 'R2', 'vpcs', '', []);
        $lab = $service->create(['name' => 'Snapshot Cleanup', 'nodes' => [$node1]]);
        $labID = (string) $lab['id'];
        $snapshot = $service->createSnapshot($labID, 'one node', null);
        $service->save($labID, ['nodes' => [$node1, $node2]], 1);
        $service->start($labID);
        $service->stop($labID);
        $this->calls = [];

        $restored = $service->restoreSnapshot($labID, (string) $snapshot['id'], null, false);

        self::assertSame(3, $restored['revision']);
        self::assertSame(['1'], array_column($restored['node_list'], 'id'));
        self::assertSame(
            [$this->agentID($lab, '2'), $this->agentID($lab, '2')],
            $this->stopWipeIDs(),
            'the removed stopped node is stopped and wiped while the survivor is untouched',
        );
        self::assertNotContains($this->agentID($lab, '1'), $this->stopWipeIDs());
    }

    public function testSnapshotRestoreCleanupFailureReportsSavedRevision(): void
    {
        $snapshots = new SnapshotRepository($this->pdo);
        $service = $this->service(null, $snapshots);
        $node1 = $this->node('1', 'R1', 'vpcs', '', []);
        $node2 = $this->node('2', 'R2', 'vpcs', '', []);
        $lab = $service->create(['name' => 'Snapshot Cleanup Failure', 'nodes' => [$node1]]);
        $labID = (string) $lab['id'];
        $snapshot = $service->createSnapshot($labID, 'one node', null);
        $service->save($labID, ['nodes' => [$node1, $node2]], 1);
        $service->start($labID);
        $service->stop($labID);
        $this->failingWipes = ['2'];

        try {
            $service->restoreSnapshot($labID, (string) $snapshot['id'], null, false);
            self::fail('a failed post-write cleanup must be reported honestly');
        } catch (HttpException $exception) {
            self::assertSame(500, $exception->status);
            self::assertStringContainsString('was saved', $exception->getMessage());
            self::assertStringContainsString('runtime cleanup failed', $exception->getMessage());
            self::assertSame(true, $exception->details['saved']);
            self::assertSame(3, $exception->details['revision']);
            self::assertSame('2', $exception->details['node']);
            self::assertSame('R2', $exception->details['node_name']);
        }
        $stored = $this->parser->parse($this->config->labsDir . '/' . $lab['path']);
        self::assertSame(3, $stored['revision']);
        self::assertSame(['1'], array_column($stored['node_list'], 'id'));
    }

    public function testStoppingOneRunningSiblingKeepsLabLockUntilLastStop(): void
    {
        $owner = $this->insertUser('sibling-stop-owner', 'editor', 0, -1);
        $other = $this->insertUser('sibling-stop-other', 'editor', 0, -1);
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Sibling Stop',
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];
        $service->start($labID, $owner, false);

        $service->stopNode($labID, '1', $owner, false);
        try {
            $service->save($labID, ['name' => 'Blocked While Sibling Runs'], null, $other, false);
            self::fail('the lab lock must remain while a sibling node still runs');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }

        $service->stopNode($labID, '2', $owner, false);
        $saved = $service->save($labID, ['name' => 'Allowed After Last Stop'], null, $other, false);
        self::assertSame('Allowed After Last Stop', $saved['name']);
    }

    public function testWipingOneRunningSiblingKeepsLabLockUntilLastWipe(): void
    {
        $owner = $this->insertUser('sibling-wipe-owner', 'editor', 0, -1);
        $other = $this->insertUser('sibling-wipe-other', 'editor', 0, -1);
        $service = $this->service();
        $lab = $service->create([
            'name' => 'Sibling Wipe',
            'nodes' => [
                $this->node('1', 'R1', 'vpcs', '', []),
                $this->node('2', 'R2', 'vpcs', '', []),
            ],
        ]);
        $labID = (string) $lab['id'];
        $service->start($labID, $owner, false);

        $service->wipeNode($labID, '1', $owner, false);
        try {
            $service->save($labID, ['name' => 'Blocked While Sibling Runs'], null, $other, false);
            self::fail('the lab lock must remain while a sibling node still runs after a wipe');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->status);
        }

        $service->wipeNode($labID, '2', $owner, false);
        $saved = $service->save($labID, ['name' => 'Allowed After Last Wipe'], null, $other, false);
        self::assertSame('Allowed After Last Wipe', $saved['name']);
    }

    public function testImportYamlV2ComposeValidationFailureIsAStructured422(): void
    {
        $service = $this->service();
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: badv2, name: Bad}\ndevices: []\n";
        try {
            $service->importYaml($yaml, 'archive.zip');
            self::fail('a v2 snapshot failing project validation must reject with 422');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);
        }
        self::assertSame([], glob($this->config->labsDir . '/*.unl') ?: []);
    }

    /**
     * @param list<int> $networks
     * @return array<string, mixed>
     */
    private function node(string $id, string $name, string $type, string $image, array $networks): array
    {
        $interfaces = [];
        foreach ($networks as $index => $network) {
            $interfaces[] = [
                'id' => $index,
                'name' => 'eth' . $index,
                'type' => 'ethernet',
                'network_id' => (string) $network,
            ];
        }

        return [
            'id' => $id,
            'name' => $name,
            'type' => $type,
            'image' => $image,
            'console' => 'telnet',
            'cpu' => 1,
            'ram' => 512,
            'interfaces' => $interfaces,
        ];
    }

    private function service(
        ?DemoGuard $demoGuard = null,
        ?SnapshotRepository $snapshots = null,
    ): LabService
    {
        $this->calls = [];
        $this->running = [];
        $agent = new AgentClient($this->config, function (string $method, string $path, array $payload): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];
            if ($path === '/v1/system/status') {
                if ($this->failingStatusUplinks !== []) {
                    return [503, '{"ok":false,"error":{"code":"unavailable","message":"the agent is unavailable"}}'];
                }

                return [200, json_encode([
                    'ok' => true,
                    'result' => ['nodes' => [], 'host_uplinks' => $this->hostUplinks],
                ], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/v1/lab.ensure') {
                if ($this->failingEnsure) {
                    return [503, '{"ok":false,"error":{"code":"unavailable","message":"the agent is unavailable"}}'];
                }
                foreach ($payload['networks'] ?? [] as $network) {
                    if (is_array($network)
                        && in_array((string) ($network['uplink'] ?? ''), $this->failingEnsureUplinks, true)
                    ) {
                        // The agent returns a typed 422 for a host uplink that
                        // is missing, not a bridge, or not allowlisted.
                        return [422, '{"ok":false,"error":{"code":"host_uplink_unavailable","message":"host uplink is not configured on the agent"}}'];
                    }
                }

                return [200, '{"ok":true,"result":{"lab_id":"lab","bridges":{"0":"tl-test-bridge-0","1":"tl-test-bridge-1"}}}'];
            }
            if ($path === '/v1/node.start') {
                $id = (string) ($payload['id'] ?? '');
                $name = (string) ($payload['name'] ?? '');
                if (in_array($name, $this->unconfirmedAlreadyRunning, true)) {
                    return [400, '{"ok":false,"error":{"code":"start_failed","message":"node is already running"}}'];
                }
                if (in_array($name, $this->racesToRunning, true)) {
                    $this->running[$id] = $name;
                    unset($this->stopped[$id]);

                    return [400, '{"ok":false,"error":{"code":"start_failed","message":"node is already running"}}'];
                }
                if (in_array($name, $this->failingStarts, true)) {
                    return [400, '{"ok":false,"error":{"code":"start_failed","message":"the engine failed to launch"}}'];
                }
                if (isset($this->running[$id])) {
                    return [400, '{"ok":false,"error":{"code":"start_failed","message":"node is already running"}}'];
                }
                $this->running[$id] = $name;
                unset($this->stopped[$id]);

                return [200, json_encode([
                    'ok' => true,
                    'result' => [
                        'id' => $id,
                        'name' => $name,
                        'engine' => $payload['engine'] ?? '',
                        'state' => 'running',
                    ],
                ], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/v1/node.stop') {
                $id = (string) ($payload['id'] ?? '');
                foreach ($this->missingStops as $suffix) {
                    if (str_ends_with($id, '-' . $suffix)) {
                        return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
                    }
                }
                if (in_array($this->running[$id] ?? '', $this->failingStops, true)) {
                    return [500, '{"ok":false,"error":{"code":"stop_failed","message":"the node cannot be stopped"}}'];
                }
                if (isset($this->running[$id])) {
                    $this->stopped[$id] = $this->running[$id];
                }
                unset($this->running[$id]);

                return [200, '{"ok":true,"result":{"state":"ok"}}'];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
                $id = (string) ($query['id'] ?? '');
                foreach ($this->failingStatuses as $suffix) {
                    if (str_ends_with($id, '-' . $suffix)) {
                        return [500, '{"ok":false,"error":{"code":"status_failed","message":"agent error"}}'];
                    }
                }
                if (isset($this->running[$id])) {
                    $result = ['state' => 'running'];
                    if ($this->nodeLastActivity !== null) {
                        $result['last_activity'] = $this->nodeLastActivity;
                    }

                    return [200, json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR)];
                }
                foreach ($this->unknownStatuses as $suffix) {
                    if (str_ends_with($id, '-' . $suffix)) {
                        return [200, '{"ok":true,"result":{"state":"unknown"}}'];
                    }
                }
                foreach ($this->stoppingStatuses as $suffix) {
                    if (str_ends_with($id, '-' . $suffix)) {
                        return [200, '{"ok":true,"result":{"state":"stopping"}}'];
                    }
                }
                foreach ($this->failingStatusesAfterStop as $suffix) {
                    if (str_ends_with($id, '-' . $suffix) && isset($this->stopped[$id])) {
                        return [500, '{"ok":false,"error":{"code":"status_failed","message":"agent error"}}'];
                    }
                }
                if (isset($this->stopped[$id])) {
                    return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
                }

                return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
            }
            if ($path === '/v1/node.wipe') {
                $wipeID = (string) ($payload['id'] ?? '');
                foreach ($this->missingWipes as $suffix) {
                    if (str_ends_with($wipeID, '-' . $suffix)) {
                        return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
                    }
                }
                foreach ($this->failingWipes as $suffix) {
                    if (str_ends_with($wipeID, '-' . $suffix)) {
                        return [500, '{"ok":false,"error":{"code":"wipe_failed","message":"agent busy"}}'];
                    }
                }

                return [200, '{"ok":true,"result":{"state":"ok"}}'];
            }
            if ($path === '/v1/cleanup.stale') {
                return [200, '{"ok":true,"result":[]}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });

        return new LabService(
            $this->config,
            $this->parser,
            $this->writer,
            $agent,
            new LabLocks($this->pdo),
            new ImageReferences($this->pdo, $this->config),
            snapshots: $snapshots,
            demoGuard: $demoGuard,
            settings: new SettingsService($this->pdo),
        );
    }

    /**
     * @return list<array{method: string, path: string, payload: array<string, mixed>}>
     */
    private function nodeCalls(string $path): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === $path,
        ));
    }

    /**
     * Agent ids passed to node.stop / node.wipe in call order.
     *
     * @return list<string>
     */
    private function stopWipeIDs(): array
    {
        $ids = [];
        foreach ($this->calls as $call) {
            if ($call['path'] === '/v1/node.stop' || $call['path'] === '/v1/node.wipe') {
                $ids[] = (string) ($call['payload']['id'] ?? '');
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function agentID(array $lab, string $nodeID): string
    {
        $value = (string) preg_replace('/[^A-Za-z0-9_.-]/', '-', (string) $lab['id'] . '-' . $nodeID);

        return substr(ltrim($value, '.-'), 0, 64);
    }

    /**
     * @return list<array{method: string, path: string, payload: array<string, mixed>}>
     */
    private function cleanupCalls(): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/lab.cleanup',
        ));
    }

    private function upload(string $content, string $name): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($content),
            $name,
            'application/xml',
            strlen($content),
            UPLOAD_ERR_OK,
        );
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
