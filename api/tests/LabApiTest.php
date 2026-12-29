<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\PasswordHash;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

final class LabApiTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Admin-2026!';

    private string $root;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private AgentClient $agent;
    private string $cookie = '';
    private string $csrf = '';
    private \PDO $pdo;

    /** @var list<array{path: string, payload: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<array<string, mixed>> */
    private array $runningNodes = [];

    /** @var array<string, bool> Agent node id => running. */
    private array $running = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-labapi-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->installStaticAssets($this->root);
        $config = Config::forTests($this->root, $this->root . '/data');
        $this->installSetupToken($config);
        $agent = new AgentClient($config, function (string $method, string $path, array $payload): array {
            $this->calls[] = ['path' => $path, 'payload' => $payload];
            if ($path === '/v1/lab.ensure') {
                return [200, '{"ok":true,"result":{"bridges":{"0":"tl-test-bridge-0"}}}'];
            }
            if ($path === '/v1/node.start') {
                $id = (string) ($payload['id'] ?? '');
                $this->running[$id] = true;

                return [200, json_encode([
                    'ok' => true,
                    'result' => ['id' => $id, 'state' => 'running', 'ready' => true],
                ], JSON_THROW_ON_ERROR)];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
                $id = (string) ($query['id'] ?? '');
                if (!isset($this->running[$id])) {
                    return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
                }

                return [200, '{"ok":true,"result":{"id":"node","state":"running","ready":true}}'];
            }
            if ($path === '/v1/node.stop' || $path === '/v1/node.wipe') {
                unset($this->running[(string) ($payload['id'] ?? '')]);

                return [200, '{"ok":true,"result":{"state":"ok"}}'];
            }
            if ($path === '/v1/system/status') {
                return [200, json_encode([
                    'ok' => true,
                    'result' => ['nodes' => $this->runningNodes],
                ], JSON_THROW_ON_ERROR)];
            }

            return [200, '{"ok":true,"result":{}}'];
        });

        $this->pdo = (new Database($config))->pdo();
        $this->agent = $agent;
        $this->app = (new App($config, $agent))->create();
        $this->registerImage('base.qcow2');
        $setup = $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        $this->cookie = $this->cookie($setup);
        $this->csrf = (string) $this->json($setup)['csrf_token'];
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCreateStartExportImportAndLabScopedNodeLifecycle(): void
    {
        $create = $this->request('POST', '/api/v2/labs', [
            'name' => 'API Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [[
                'id' => '1',
                'name' => 'R1',
                'type' => 'qemu',
                'image' => 'base.qcow2',
                'cpu' => 1,
                'ram' => 512,
                'interfaces' => [['id' => 0, 'network_id' => '0']],
            ]],
        ]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $lab = $this->json($create)['data'];
        self::assertSame(1, $lab['revision']);

        $start = $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/start');
        self::assertSame(202, $start->getStatusCode(), (string) $start->getBody());
        self::assertCount(1, $this->json($start)['data']['nodes']);
        self::assertNotSame([], $this->calls);

        $nodes = $this->request('GET', '/api/v2/labs/' . $lab['id'] . '/nodes');
        self::assertSame(200, $nodes->getStatusCode());
        self::assertSame('running', $this->json($nodes)['data']['nodes'][0]['state']);
        self::assertTrue($this->json($nodes)['data']['nodes'][0]['ready']);

        $export = $this->request('GET', '/api/v2/labs/' . $lab['id'] . '/export');
        self::assertSame(200, $export->getStatusCode());
        self::assertStringContainsString('<node id="1"', (string) $export->getBody());
        self::assertStringContainsString('network_id="0"', (string) $export->getBody());

        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload((string) $export->getBody(), 'import.unl'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        self::assertNotSame($lab['id'], $this->json($import)['data']['id']);

        // Lab-scoped node lifecycle replaces the removed raw agent routes.
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/stop')->getStatusCode());
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/nodes/1/start')->getStatusCode());
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/nodes/1/stop')->getStatusCode());
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/nodes/1/wipe')->getStatusCode());

        // Legacy v1 is opt-in and read-only when enabled.
        $this->enableLegacyV1();
        // Independent legacy client session: do not present the admin cookie.
        $login = $this->request('POST', '/api/auth/login', [
            'username' => 'admin',
            'password' => self::PASSWORD,
        ], [], '', null, '');
        self::assertSame(200, $login->getStatusCode());
        $v1Cookie = $this->cookie($login);

        $auth = $this->request('GET', '/api/auth', [], [], $v1Cookie);
        self::assertSame(200, $auth->getStatusCode());
        self::assertSame('admin', $this->json($auth)['data']['username']);

        $labs = $this->request('GET', '/api/labs', [], [], $v1Cookie);
        self::assertSame(200, $labs->getStatusCode());
        self::assertNotEmpty($this->json($labs)['data']);

        $path = (string) $lab['path'];
        self::assertSame(405, $this->request('GET', '/api/labs/' . $path . '/nodes/1/start', [], [], $v1Cookie)->getStatusCode());
        self::assertSame(405, $this->request('GET', '/api/labs/' . $path . '/nodes/1/stop', [], [], $v1Cookie)->getStatusCode());
        self::assertSame(405, $this->request('GET', '/api/labs/' . $path . '/nodes/1/wipe', [], [], $v1Cookie)->getStatusCode());
    }

    /**
     * B-15 at the route level: a mixed lab starts only the stopped node and an
     * all-running lab start keeps the existing 202 job response as a no-op.
     */
    public function testStartRouteRepairsAMixedLabAndIsIdempotentWhenAllRun(): void
    {
        $create = $this->request('POST', '/api/v2/labs', [
            'name' => 'Mixed API Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [
                [
                    'id' => '1',
                    'name' => 'PC1',
                    'type' => 'vpcs',
                    'interfaces' => [['id' => 0, 'network_id' => '0']],
                ],
                [
                    'id' => '2',
                    'name' => 'PC2',
                    'type' => 'vpcs',
                    'interfaces' => [['id' => 0, 'network_id' => '0']],
                ],
            ],
        ]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $labID = (string) $this->json($create)['data']['id'];

        // One healthy node already runs; the second has no agent record.
        self::assertSame(
            200,
            $this->request('POST', '/api/v2/labs/' . $labID . '/nodes/1/start')->getStatusCode(),
        );
        $this->calls = [];

        $start = $this->request('POST', '/api/v2/labs/' . $labID . '/start');
        self::assertSame(202, $start->getStatusCode(), (string) $start->getBody());
        $body = $this->json($start);
        self::assertSame('success', $body['status']);
        self::assertArrayHasKey('job_id', $body);
        self::assertCount(1, $body['data']['nodes'], 'only the stopped node is started');
        self::assertSame($labID . '-2', $body['data']['nodes'][0]['id']);

        $starts = $this->callsTo('/v1/node.start');
        self::assertCount(1, $starts);
        self::assertSame('PC2', $starts[0]['payload']['name']);
        self::assertSame(
            [],
            $this->callsTo('/v1/node.stop', '/v1/node.wipe'),
            'the healthy node is not stopped or wiped',
        );

        // Every node now runs: the same route is an idempotent success.
        $this->calls = [];
        $again = $this->request('POST', '/api/v2/labs/' . $labID . '/start');
        self::assertSame(202, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame([], $this->json($again)['data']['nodes']);
        self::assertSame(
            [],
            $this->callsTo('/v1/node.start', '/v1/node.stop', '/v1/node.wipe'),
            'an all-running lab start does not touch any node',
        );
    }

    public function testSaveIncrementsRevisionAndRejectsStaleWrites(): void
    {
        $create = $this->request('POST', '/api/v2/labs', ['name' => 'Revision Lab']);
        $lab = $this->json($create)['data'];

        $save = $this->request('PUT', '/api/v2/labs/' . $lab['id'], [
            'name' => 'Revision Lab 2',
            'revision' => 1,
        ]);
        self::assertSame(200, $save->getStatusCode());
        self::assertSame(2, $this->json($save)['data']['revision']);

        $stale = $this->request('PUT', '/api/v2/labs/' . $lab['id'], [
            'name' => 'Stale',
            'revision' => 1,
        ]);
        self::assertSame(409, $stale->getStatusCode());
    }

    public function testNodesResponseIncludesReadyFlag(): void
    {
        $create = $this->request('POST', '/api/v2/labs', [
            'name' => 'Ready Lab',
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'cpu' => 1,
                'ram' => 64,
                'interfaces' => [],
            ]],
        ]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $lab = $this->json($create)['data'];

        $nodes = $this->request('GET', '/api/v2/labs/' . $lab['id'] . '/nodes');
        self::assertSame(200, $nodes->getStatusCode());
        $node = $this->json($nodes)['data']['nodes'][0];
        self::assertArrayHasKey('ready', $node);
        self::assertFalse($node['ready']);
        self::assertSame('stopped', $node['state']);
    }

    public function testLabListResolvesTheCurrentOwnerUsernameWithoutChangingOwnerIds(): void
    {
        $adminID = (string) $this->pdo->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
        $lab = $this->createLab('Owner Lab');
        $row = $this->labRow($this->json($this->request('GET', '/api/v2/labs'))['data'], (string) $lab['id']);
        self::assertSame($adminID, $row['owner']);
        self::assertSame('admin', $row['owner_username']);
        self::assertArrayNotHasKey('attributes', $row);

        // A duplicate and an import keep the uploader as owner even when the
        // imported document asserts different authorship.
        $duplicate = $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/duplicate', []);
        self::assertSame(201, $duplicate->getStatusCode());
        $duplicateID = (string) $this->json($duplicate)['data']['id'];
        $row = $this->labRow($this->json($this->request('GET', '/api/v2/labs'))['data'], $duplicateID);
        self::assertSame($adminID, $row['owner']);
        self::assertSame('admin', $row['owner_username']);

        $this->writeBuiltinTemplate('vpcs');
        $yaml = "schema: 1\nname: Imported Author\nauthor: YAML Author\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'author.yaml'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $imported = $this->json($import)['data'];
        self::assertSame('YAML Author', $imported['author']);
        $row = $this->labRow($this->json($this->request('GET', '/api/v2/labs'))['data'], (string) $imported['id']);
        self::assertSame($adminID, $row['owner']);
        self::assertSame('admin', $row['owner_username']);
        self::assertNotSame('YAML Author', $row['owner_username']);

        // Another user's lab resolves to that user, then to null when the
        // account is deleted; the listing itself keeps working.
        $otherID = $this->createUser('owner-b', 'Teralab-User-B-2026!', 'editor');
        [$otherCookie, $otherCsrf] = $this->login('owner-b', 'Teralab-User-B-2026!');
        $otherCreate = $this->request('POST', '/api/v2/labs', ['name' => 'Other Owner Lab'], [], $otherCookie, null, $otherCsrf);
        self::assertSame(201, $otherCreate->getStatusCode(), (string) $otherCreate->getBody());
        $otherLab = $this->json($otherCreate)['data'];
        $row = $this->labRow($this->json($this->request('GET', '/api/v2/labs'))['data'], (string) $otherLab['id']);
        self::assertSame($otherID, $row['owner']);
        self::assertSame('owner-b', $row['owner_username']);

        $this->pdo->exec('DELETE FROM users WHERE id = ' . $this->pdo->quote($otherID));
        $list = $this->json($this->request('GET', '/api/v2/labs'))['data'];
        self::assertNotSame([], $list);
        $row = $this->labRow($list, (string) $otherLab['id']);
        self::assertSame($otherID, $row['owner']);
        self::assertNull($row['owner_username']);
    }

    public function testRamValidationIsConsistentAcrossCreateSaveImportAndRoutes(): void
    {
        foreach ([0, '0', 63, -1, 1.5, '512.5', 'abc', true, 131073, 1048576] as $value) {
            $response = $this->request('POST', '/api/v2/labs', [
                'name' => 'Bad RAM ' . md5(var_export($value, true)),
                'nodes' => [[
                    'id' => '1',
                    'name' => 'R1',
                    'type' => 'vpcs',
                    'ram' => $value,
                    'interfaces' => [],
                ]],
            ]);
            self::assertSame(422, $response->getStatusCode(), var_export($value, true) . ': ' . (string) $response->getBody());
            $body = $this->json($response);
            self::assertSame('ram', $body['details']['field']);
            self::assertSame('1', $body['details']['node']);
            self::assertStringContainsString('Node "1" ram', (string) $body['message']);
        }

        foreach ([64, 131072] as $valid) {
            $response = $this->request('POST', '/api/v2/labs', [
                'name' => 'RAM ' . $valid,
                'nodes' => [[
                    'id' => '1',
                    'name' => 'R1',
                    'type' => 'vpcs',
                    'ram' => $valid,
                    'interfaces' => [],
                ]],
            ]);
            self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame($valid, $this->json($response)['data']['node_list'][0]['ram']);
        }

        $default = $this->request('POST', '/api/v2/labs', [
            'name' => 'Default RAM',
            'nodes' => [['id' => '1', 'name' => 'R1', 'type' => 'vpcs', 'interfaces' => []]],
        ]);
        self::assertSame(201, $default->getStatusCode());
        self::assertSame(512, $this->json($default)['data']['node_list'][0]['ram']);

        $dynamips = $this->request('POST', '/api/v2/labs', [
            'name' => 'Dynamips RAM',
            'nodes' => [['id' => '1', 'name' => 'D1', 'type' => 'dynamips', 'ram' => 8192, 'interfaces' => []]],
        ]);
        self::assertSame(201, $dynamips->getStatusCode(), (string) $dynamips->getBody());
        $over = $this->request('POST', '/api/v2/labs', [
            'name' => 'Dynamips over',
            'nodes' => [['id' => '1', 'name' => 'D1', 'type' => 'dynamips', 'ram' => 8193, 'interfaces' => []]],
        ]);
        self::assertSame(422, $over->getStatusCode());
        self::assertSame(8192, $this->json($over)['details']['max']);

        $stored = $this->json($this->request('POST', '/api/v2/labs', [
            'name' => 'Stored RAM',
            'nodes' => [['id' => '1', 'name' => 'R1', 'type' => 'vpcs', 'ram' => 768, 'interfaces' => []]],
        ]))['data'];
        $rejected = $this->request('PUT', '/api/v2/labs/' . $stored['id'], [
            'revision' => 1,
            'nodes' => [['id' => '1', 'name' => 'R1', 'type' => 'vpcs', 'ram' => 0, 'interfaces' => []]],
        ]);
        self::assertSame(422, $rejected->getStatusCode());
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $stored['id']))['data'];
        self::assertSame(768, $show['node_list'][0]['ram'], 'the previous valid value survives');

        $this->writeBuiltinTemplate('vpcs');
        $before = count(glob($this->root . '/labs/*.unl') ?: []);
        $yaml = "schema: 1\nname: Bad YAML RAM\ndefaults: {template: vpcs}\nnodes:\n  PC1:\n    ram: 0\n";
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'bad-ram.yaml'));
        self::assertSame(422, $import->getStatusCode(), (string) $import->getBody());
        self::assertStringContainsString('Node "PC1" ram', (string) $this->json($import)['message']);
        self::assertSame($before, count(glob($this->root . '/labs/*.unl') ?: []));
    }

    public function testRepeatedApiImportSuffixesTheDisplayNameAndKeepsOwnerResolution(): void
    {
        // A `.unl` upload goes through the import pipeline that mirrors the
        // filename collision suffix in the display name.
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Imported Twice" id="twice-source" version="1">'
            . '<topology><nodes/><networks/></topology></lab>';
        $first = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($xml, 'twice.unl'));
        $second = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($xml, 'twice.unl'));
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame(201, $second->getStatusCode(), (string) $second->getBody());

        $firstLab = $this->json($first)['data'];
        $secondLab = $this->json($second)['data'];
        self::assertSame('Imported Twice', $firstLab['name']);
        self::assertSame('Imported Twice-2', $secondLab['name']);
        self::assertSame('Imported-Twice.unl', $firstLab['path']);
        self::assertSame('Imported-Twice-2.unl', $secondLab['path']);
        self::assertNotSame($firstLab['id'], $secondLab['id']);

        $rows = $this->json($this->request('GET', '/api/v2/labs'))['data'];
        $row = $this->labRow($rows, (string) $secondLab['id']);
        self::assertSame('admin', $row['owner_username']);
    }

    public function testLabListReportsRunningState(): void
    {
        $create = $this->request('POST', '/api/v2/labs', ['name' => 'State Lab']);
        $lab = $this->json($create)['data'];

        $list = $this->json($this->request('GET', '/api/v2/labs'))['data'];
        $row = $this->labRow($list, (string) $lab['id']);
        self::assertFalse($row['running']);
        self::assertSame(0, $row['running_nodes']);
        // The UI offers owner actions from this field; it must be the user id.
        $adminID = (string) $this->pdo->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
        self::assertSame($adminID, $row['owner']);
        self::assertArrayNotHasKey('attributes', $row);

        $this->runningNodes = [
            ['id' => 'a-1', 'lab_id' => $lab['id'], 'state' => 'running'],
            ['id' => 'a-2', 'lab_id' => $lab['id'], 'state' => 'stopped'],
            ['id' => 'b-1', 'lab_id' => 'another-lab', 'state' => 'running'],
        ];

        $list = $this->json($this->request('GET', '/api/v2/labs'))['data'];
        $row = $this->labRow($list, (string) $lab['id']);
        self::assertTrue($row['running']);
        self::assertSame(1, $row['running_nodes']);
    }

    public function testCrossUserLabIsolation(): void
    {
        $lab = $this->createLab('Private Lab');
        $labID = (string) $lab['id'];
        $this->createUser('user-b', 'Teralab-User-B-2026!', 'editor');
        [$bCookie, $bCsrf] = $this->login('user-b', 'Teralab-User-B-2026!');

        // B is an editor: role gates pass, so every 403 below comes from the
        // per-lab ownership check rather than the editor middleware.
        $requests = [
            ['GET', '/api/v2/labs/' . $labID, []],
            ['PUT', '/api/v2/labs/' . $labID, ['revision' => 1]],
            ['GET', '/api/v2/labs/' . $labID . '/export', []],
            ['GET', '/api/v2/labs/' . $labID . '/nodes', []],
            ['POST', '/api/v2/labs/' . $labID . '/start', []],
            ['POST', '/api/v2/labs/' . $labID . '/stop', []],
            ['POST', '/api/v2/labs/' . $labID . '/wipe', []],
            ['POST', '/api/v2/labs/' . $labID . '/move', ['folder' => 'elsewhere']],
            ['POST', '/api/v2/labs/' . $labID . '/duplicate', []],
            ['DELETE', '/api/v2/labs/' . $labID, []],
            ['GET', '/api/v2/labs/' . $labID . '/snapshots', []],
            ['POST', '/api/v2/labs/' . $labID . '/snapshots', ['name' => 'intruder']],
            ['POST', '/api/v2/labs/' . $labID . '/snapshots/whatever/restore', []],
            ['DELETE', '/api/v2/labs/' . $labID . '/snapshots/whatever', []],
            ['POST', '/api/v2/labs/' . $labID . '/nodes/1/start', []],
            ['POST', '/api/v2/labs/' . $labID . '/nodes/1/stop', []],
            ['POST', '/api/v2/labs/' . $labID . '/nodes/1/wipe', []],
        ];
        foreach ($requests as [$method, $path, $body]) {
            $response = $this->request($method, $path, $body, [], $bCookie, null, $bCsrf);
            self::assertSame(403, $response->getStatusCode(), $method . ' ' . $path . ': ' . (string) $response->getBody());
        }

        $bIndex = $this->json($this->request('GET', '/api/v2/labs', [], [], $bCookie))['data'];
        self::assertNotContains($labID, array_column($bIndex, 'id'));

        $adminIndex = $this->json($this->request('GET', '/api/v2/labs'))['data'];
        self::assertContains($labID, array_column($adminIndex, 'id'));
        self::assertSame(200, $this->request('GET', '/api/v2/labs/' . $labID)->getStatusCode());
    }

    public function testYamlImportCreatesLabWithProvenanceAndWarnings(): void
    {
        $this->writeBuiltinTemplate('iol');
        $yaml = <<<'YAML'
        schema: 1
        name: YAML Import
        author: YAML Author
        description: Imported description
        tags: [yaml, import]
        defaults:
          template: iol
          image: missing-image.bin
          ports: 2
        links:
          - [R1.e0/0, R2.e0/0]
        nodes:
          R1:
            ram: 768
            config: |
              hostname R1
          R2: {}
        YAML;

        $response = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'yml-lab.yaml'));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        $lab = $body['data'];
        self::assertSame('YAML Import', $lab['name']);
        self::assertSame('YAML Author', $lab['author']);
        self::assertSame(2, $lab['nodes']);
        self::assertSame(1, $lab['networks']);
        self::assertSame(['yaml', 'import'], $lab['tags']);
        self::assertSame(1, $lab['revision']);
        $types = array_column($body['meta']['warnings'], 'type');
        self::assertContains('image_unmapped', $types);

        $statement = $this->pdo->prepare('SELECT details_json FROM audit_log WHERE action = :action AND target = :target');
        $statement->execute([':action' => 'lab.import', ':target' => (string) $lab['id']]);
        $details = (string) $statement->fetchColumn();
        self::assertStringContainsString('"source":"yaml"', $details);

        $show = $this->json($this->request('GET', '/api/v2/labs/' . $lab['id']))['data'];
        $source = $show['extensions']['source'];
        self::assertSame('yaml', $source['kind']);
        self::assertSame('yml-lab.yaml', $source['name']);
        self::assertSame(1, $source['revision']);
        self::assertSame(hash('sha256', $yaml), $source['sha256']);
        self::assertSame($yaml, $source['text']);
        self::assertSame('hostname R1', trim((string) $show['node_list'][0]['config']));
    }

    public function testYamlImportDetectionUsesExtensionThenContent(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $yaml = "schema: 1\nname: Sniffed YAML\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";

        $byContent = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'lab.dat'));
        self::assertSame(201, $byContent->getStatusCode(), (string) $byContent->getBody());
        self::assertSame('Sniffed YAML', $this->json($byContent)['data']['name']);

        $xml = (string) file_get_contents(__DIR__ . '/fixtures/sample.unl');
        $byXmlContent = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($xml, 'lab.dat'));
        self::assertSame(201, $byXmlContent->getStatusCode(), (string) $byXmlContent->getBody());
        self::assertNotSame('Sniffed YAML', $this->json($byXmlContent)['data']['name']);
    }

    public function testImportFallsBackToYamlAndReportsBothErrors(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $yaml = "schema: 1\nname: Wrong Extension\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";

        $fallback = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'lab.unl'));
        self::assertSame(201, $fallback->getStatusCode(), (string) $fallback->getBody());
        self::assertSame('Wrong Extension', $this->json($fallback)['data']['name']);

        $broken = $this->request(
            'POST',
            '/api/v2/labs/import',
            [],
            [],
            null,
            $this->upload("schema: 1\nname: Broken\nnodes: [\n", 'broken.unl'),
        );
        self::assertSame(422, $broken->getStatusCode());
        $message = (string) $this->json($broken)['message'];
        self::assertStringContainsString('XML:', $message);
        self::assertStringContainsString('YAML:', $message);
    }

    public function testValidateEndpointCompilesWithoutWriting(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $before = count($this->json($this->request('GET', '/api/v2/labs'))['data']);

        $valid = $this->request('POST', '/api/v2/labs/validate', [
            'yaml' => "schema: 1\nname: Dry Run\ndefaults: {template: vpcs, image: absent.bin}\nnodes: {PC1: {}}\n",
            'filename' => 'dry-run.yaml',
        ]);
        self::assertSame(200, $valid->getStatusCode(), (string) $valid->getBody());
        $data = $this->json($valid)['data'];
        self::assertTrue($data['valid']);
        self::assertSame([], $data['errors']);
        self::assertSame(['nodes' => 1, 'networks' => 0, 'links' => 0], $data['counts']);
        self::assertContains('image_unmapped', array_column($data['warnings'], 'type'));

        $invalid = $this->request('POST', '/api/v2/labs/validate', [
            'yaml' => "schema: 1\nname: Bad\nnodes:\n  R1:\n    template: nope\n",
        ]);
        self::assertSame(200, $invalid->getStatusCode());
        $bad = $this->json($invalid)['data'];
        self::assertFalse($bad['valid']);
        self::assertNotEmpty($bad['errors']);
        self::assertStringContainsString('Node "R1"', (string) $bad['errors'][0]);
        self::assertSame([], $bad['warnings']);

        self::assertSame(422, $this->request('POST', '/api/v2/labs/validate', [])->getStatusCode());
        self::assertSame($before, count($this->json($this->request('GET', '/api/v2/labs'))['data']));
    }

    public function testApplyReplacesTopologyPreservesIdentityAndCleansOrphans(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $first = "schema: 1\nname: Applied Lab\ndescription: v1\ntags: [yaml]\ndefaults: {template: vpcs}\n"
            . "networks: {lan: {}}\nnodes:\n  R1:\n    links: {e0: lan}\n  R2:\n    links: {e0: lan}\n";
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($first, 'first.yaml'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $lab = $this->json($import)['data'];
        $labID = (string) $lab['id'];

        $moved = $this->request('POST', '/api/v2/labs/' . $labID . '/move', ['folder' => 'demo']);
        self::assertSame(200, $moved->getStatusCode(), (string) $moved->getBody());
        $movedLab = $this->json($moved)['data'];
        $createdAt = $movedLab['created_at'];
        $owner = $movedLab['owner'];
        $path = $movedLab['path'];
        self::assertStringStartsWith('demo/', $path);

        $second = "schema: 1\nname: Applied Lab v2\ndescription: v2\ntags: [yaml, v2]\n"
            . "defaults: {template: vpcs}\nnetworks: {lan: {}}\nnodes:\n  R1:\n    links: {e0: lan}\n";
        $apply = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
            'yaml' => $second,
            'filename' => 'second.yaml',
            'revision' => 1,
        ]);
        self::assertSame(200, $apply->getStatusCode(), (string) $apply->getBody());
        self::assertNotContains(
            'run_state_reset',
            array_column($this->json($apply)['meta']['warnings'], 'type'),
        );
        $applied = $this->json($apply)['data'];
        self::assertSame($labID, $applied['id']);
        self::assertSame($path, $applied['path']);
        self::assertSame($owner, $applied['owner']);
        self::assertSame($createdAt, $applied['created_at']);
        self::assertSame(2, $applied['revision']);
        self::assertSame('Applied Lab v2', $applied['name']);
        self::assertSame(['yaml', 'v2'], $applied['tags']);

        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labID))['data'];
        self::assertSame(['R1'], array_column($show['node_list'], 'name'));
        self::assertSame(['1'], array_column($show['node_list'], 'id'));
        self::assertSame('second.yaml', $show['extensions']['source']['name']);
        self::assertSame(2, $show['extensions']['source']['revision']);
        self::assertSame($second, $show['extensions']['source']['text']);

        $orphanID = substr((string) preg_replace('/[^A-Za-z0-9_.-]/', '-', $labID), 0, 60) . '-2';
        $wiped = [];
        foreach ($this->calls as $call) {
            if ($call['path'] === '/v1/node.wipe' || $call['path'] === '/v1/node.stop') {
                $wiped[] = (string) ($call['payload']['id'] ?? '');
            }
        }
        self::assertContains($orphanID, $wiped);
        self::assertNotContains($labID . '-1', $wiped);
    }

    public function testApplyRejectsRunningLabAndStaleRevision(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $yaml = "schema: 1\nname: Guarded Lab\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'guarded.yaml'));
        $lab = $this->json($import)['data'];
        $labID = (string) $lab['id'];

        self::assertSame(202, $this->request('POST', '/api/v2/labs/' . $labID . '/start')->getStatusCode());
        $running = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', ['yaml' => $yaml]);
        self::assertSame(409, $running->getStatusCode());
        self::assertSame(
            'Stop and wipe the lab before applying YAML.',
            (string) $this->json($running)['message'],
        );

        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $labID . '/stop')->getStatusCode());
        $save = $this->request('PUT', '/api/v2/labs/' . $labID, ['name' => 'Guarded Lab 2', 'revision' => 1]);
        self::assertSame(200, $save->getStatusCode());
        self::assertSame(2, $this->json($save)['data']['revision']);

        $stale = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
            'yaml' => $yaml,
            'revision' => 1,
        ]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame(2, $this->json($stale)['details']['revision'] ?? null);

        $fresh = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
            'yaml' => $yaml,
            'revision' => 2,
        ]);
        self::assertSame(200, $fresh->getStatusCode(), (string) $fresh->getBody());
        self::assertSame(3, $this->json($fresh)['data']['revision']);
    }

    public function testUnlImportAndSaveRemainUnchanged(): void
    {
        $xml = (string) file_get_contents(__DIR__ . '/fixtures/sample.unl');
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($xml, 'classic.unl'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $lab = $this->json($import)['data'];
        self::assertArrayNotHasKey('extensions', $lab);
        self::assertSame(1, $lab['revision']);

        $save = $this->request('PUT', '/api/v2/labs/' . $lab['id'], ['revision' => 1, 'description' => 'saved']);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $saved = $this->json($save)['data'];
        self::assertSame(2, $saved['revision']);
        self::assertSame('saved', $saved['description']);

        $export = $this->request('GET', '/api/v2/labs/' . $lab['id'] . '/export');
        self::assertSame(200, $export->getStatusCode());
        self::assertStringContainsString('<lab ', (string) $export->getBody());
    }

    public function testImportRejectsXmlUnsafeTextWithoutWriting(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $yaml = "schema: 1\nname: Unsafe import\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n"
            . "description: \"\\x01\"\n";

        $response = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'unsafe.yaml'));
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('description', (string) $this->json($response)['message']);

        $author = "schema: 1\nname: Unsafe author\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\nauthor: \"\\x01\"\n";
        $authorResponse = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($author, 'author.yaml'));
        self::assertSame(422, $authorResponse->getStatusCode());
        self::assertStringContainsString('author', (string) $this->json($authorResponse)['message']);

        $tag = "schema: 1\nname: Unsafe tag\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\ntags: [\"\\x01\"]\n";
        $tagResponse = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($tag, 'tag.yaml'));
        self::assertSame(422, $tagResponse->getStatusCode());
        self::assertStringContainsString('tags', (string) $this->json($tagResponse)['message']);

        $node = "schema: 1\nname: Unsafe node\ndefaults: {template: vpcs}\nnodes:\n  PC1:\n    image: \"\\x01\"\n";
        $nodeResponse = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($node, 'node.yaml'));
        self::assertSame(422, $nodeResponse->getStatusCode());
        self::assertStringContainsString('Node "PC1": image', (string) $this->json($nodeResponse)['message']);

        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
        self::assertSame([], glob($this->root . '/labs/.lab-*') ?: []);
        self::assertSame([], $this->json($this->request('GET', '/api/v2/labs'))['data']);
    }

    public function testOversizedDescriptionAndConfigAreRejectedBeforeWritingOrApplying(): void
    {
        $this->writeBuiltinTemplate('vpcs');

        $description = str_repeat('x', 65537);
        $oversized = "schema: 1\nname: Oversized\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n"
            . "description: |\n  " . $description . "\n";

        $response = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($oversized, 'oversized.yaml'));
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('Description is larger than 64 KiB', (string) $this->json($response)['message']);
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
        self::assertSame([], glob($this->root . '/labs/.lab-*') ?: []);

        $bigConfig = str_repeat('a', 65537);
        $configYaml = "schema: 1\nname: Big config\ndefaults: {template: vpcs}\nnodes:\n  PC1:\n"
            . "    config: \"" . $bigConfig . "\"\n";
        $configResponse = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($configYaml, 'config.yaml'));
        self::assertSame(422, $configResponse->getStatusCode(), (string) $configResponse->getBody());
        self::assertStringContainsString('larger than 64 KiB', (string) $this->json($configResponse)['message']);
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);

        // A YAML document under the 10 MB input cap can still compile to a
        // .unl over the 10 MB stored-format cap because the source text is
        // embedded for provenance.
        $bloated = "schema: 1\nname: Bloated\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n"
            . str_repeat("# padding padding padding padding\n", 300000);
        self::assertLessThanOrEqual(10485760, strlen($bloated));
        $bloatedResponse = $this->request(
            'POST',
            '/api/v2/labs/import',
            [],
            [],
            null,
            $this->upload($bloated, 'bloated.yaml'),
        );
        self::assertSame(422, $bloatedResponse->getStatusCode(), (string) $bloatedResponse->getBody());
        self::assertStringContainsString('10 MB .unl limit', (string) $this->json($bloatedResponse)['message']);
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);

        $normal = "schema: 1\nname: Apply Guard\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($normal, 'guard.yaml'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $lab = $this->json($import)['data'];
        $path = (string) $lab['path'];

        $apply = $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/apply', [
            'yaml' => $oversized,
            'filename' => 'oversized.yaml',
            'revision' => 1,
        ]);
        self::assertSame(422, $apply->getStatusCode(), (string) $apply->getBody());
        self::assertStringContainsString('Description is larger than 64 KiB', (string) $this->json($apply)['message']);

        $show = $this->json($this->request('GET', '/api/v2/labs/' . $lab['id']))['data'];
        self::assertSame(1, $show['revision']);
        self::assertSame('Apply Guard', $show['name']);
        self::assertSame($path, $show['path']);
    }

    public function testApplyReorderedTopologyWipesAllRunState(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $first = "schema: 1\nname: Reordered\ndefaults: {template: vpcs}\nnetworks: {lan: {}}\nnodes:\n"
            . "  A:\n    links: {e0: lan}\n  B:\n    links: {e0: lan}\n  C:\n    links: {e0: lan}\n";
        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($first, 'ordered.yaml'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $lab = $this->json($import)['data'];
        $labID = (string) $lab['id'];

        $second = "schema: 1\nname: Reordered\ndefaults: {template: vpcs}\nnetworks: {lan: {}}\nnodes:\n"
            . "  C:\n    links: {e0: lan}\n  A:\n    links: {e0: lan}\n  B:\n    links: {e0: lan}\n";
        $apply = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
            'yaml' => $second,
            'filename' => 'reordered.yaml',
            'revision' => 1,
        ]);
        self::assertSame(200, $apply->getStatusCode(), (string) $apply->getBody());
        $body = $this->json($apply);
        self::assertSame(['C', 'A', 'B'], array_column($this->json($this->request('GET', '/api/v2/labs/' . $labID))['data']['node_list'], 'name'));
        self::assertContains('run_state_reset', array_column($body['meta']['warnings'], 'type'));

        $wiped = [];
        foreach ($this->calls as $call) {
            if ($call['path'] === '/v1/node.wipe') {
                $wiped[] = (string) ($call['payload']['id'] ?? '');
            }
        }
        foreach (['1', '2', '3'] as $nodeID) {
            self::assertContains($labID . '-' . $nodeID, $wiped);
        }

        // Renaming a node in place must also invalidate every old run dir: id 2
        // now means A2, so inheriting A's directory would be wrong.
        $renamed = "schema: 1\nname: Reordered\ndefaults: {template: vpcs}\nnetworks: {lan: {}}\nnodes:\n"
            . "  C:\n    links: {e0: lan}\n  A2:\n    links: {e0: lan}\n  B:\n    links: {e0: lan}\n";
        $renameApply = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
            'yaml' => $renamed,
            'filename' => 'renamed.yaml',
            'revision' => 2,
        ]);
        self::assertSame(200, $renameApply->getStatusCode(), (string) $renameApply->getBody());
        self::assertContains('run_state_reset', array_column($this->json($renameApply)['meta']['warnings'], 'type'));
        self::assertSame(
            ['C', 'A2', 'B'],
            array_column($this->json($this->request('GET', '/api/v2/labs/' . $labID))['data']['node_list'], 'name'),
        );

        $wipedAfterRename = [];
        foreach ($this->calls as $call) {
            if ($call['path'] === '/v1/node.wipe') {
                $wipedAfterRename[] = (string) ($call['payload']['id'] ?? '');
            }
        }
        foreach (['1', '2', '3'] as $nodeID) {
            self::assertContains($labID . '-' . $nodeID, $wipedAfterRename);
        }
    }

    public function testTagTruncationKeepsUtf8Intact(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $tag = str_repeat("\xC3\xA9", 15) . 'a' . "\xC3\xA9"; // 33 bytes; byte 32 splits the last é
        self::assertSame(33, strlen($tag));
        $yaml = "schema: 1\nname: Multibyte tags\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n"
            . "tags: [\"" . $tag . "\"]\n";

        $import = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($yaml, 'tags.yaml'));
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $stored = (string) $this->json($import)['data']['tags'][0];
        self::assertSame(1, preg_match('//u', $stored));
        self::assertSame(str_repeat("\xC3\xA9", 15) . 'a', $stored);
        self::assertLessThanOrEqual(32, strlen($stored));
    }

    public function testUnlImportAcceptsLabWithMoreThan64Nodes(): void
    {
        $nodes = '';
        for ($index = 1; $index <= 100; $index++) {
            $nodes .= '<node id="' . $index . '" name="N' . $index . '" type="vpcs" />';
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<lab name="Many Nodes" id="many-nodes" version="1"><topology><nodes>'
            . $nodes
            . '</nodes><networks /></topology></lab>';

        $response = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($xml, 'many-nodes.unl'));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertCount(1, glob($this->root . '/labs/*.unl') ?: []);
    }

    public function testRouteIdsAndNodeReferencesAreShapeChecked(): void
    {
        $lab = $this->createLab('Route shape');
        $overlong = str_repeat('a', 65);

        self::assertSame(422, $this->request('GET', '/api/v2/labs/' . $overlong)->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/v2/labs/' . $overlong . '/start')->getStatusCode());
        self::assertSame(
            422,
            $this->request('GET', '/api/v2/labs/' . $lab['id'] . '/nodes/' . str_repeat('n', 129) . '/status')->getStatusCode(),
        );
        self::assertSame(422, $this->request('GET', '/api/v2/templates/' . $overlong)->getStatusCode());
        self::assertSame(422, $this->request('GET', '/api/v2/images/' . $overlong)->getStatusCode());
        self::assertSame(
            422,
            $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/snapshots/not-a-snapshot/restore', [])->getStatusCode(),
        );

        $huge = $this->request('POST', '/api/v2/labs', ['name' => str_repeat('x', 200000)]);
        self::assertSame(422, $huge->getStatusCode(), (string) $huge->getBody());
        self::assertLessThan(512, strlen((string) $this->json($huge)['message']));
    }

    public function testIconAndPicturePoliciesApplyOnCreateAndSave(): void
    {
        $badIcon = $this->request('POST', '/api/v2/labs', [
            'name' => 'Bad icon',
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'icon' => '../../../api/v2/labs',
                'interfaces' => [],
            ]],
        ]);
        self::assertSame(422, $badIcon->getStatusCode(), (string) $badIcon->getBody());

        $badPicture = $this->request('POST', '/api/v2/labs', [
            'name' => 'Bad picture',
            'nodes' => [[
                'id' => '1',
                'name' => 'Diagram',
                'type' => 'picture',
                'image' => '/api/v2/labs',
                'interfaces' => [],
            ]],
        ]);
        self::assertSame(422, $badPicture->getStatusCode(), (string) $badPicture->getBody());

        $lab = $this->createLab('Icon save');
        $save = $this->request('PUT', '/api/v2/labs/' . $lab['id'], [
            'revision' => 1,
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'icon' => '//evil.example/icon.png',
                'interfaces' => [['id' => 0, 'network_id' => '0']],
            ]],
        ]);
        self::assertSame(422, $save->getStatusCode(), (string) $save->getBody());
    }

    /**
     * @param list<array<string, mixed>> $labs
     * @return array<string, mixed>
     */
    private function labRow(array $labs, string $id): array
    {
        foreach ($labs as $lab) {
            if ((string) $lab['id'] === $id) {
                return $lab;
            }
        }
        self::fail('lab not found in listing: ' . $id);
    }

    /**
     * @return array<string, mixed>
     */
    private function createLab(string $name): array
    {
        $response = $this->request('POST', '/api/v2/labs', [
            'name' => $name,
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'interfaces' => [['id' => 0, 'network_id' => '0']],
            ]],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data'];
    }

    private function createUser(string $username, string $password, string $role): string
    {
        $id = bin2hex(random_bytes(16));
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, created_at, updated_at) '
            . 'VALUES (:id, :username, :password_hash, :role, -1, :now, :now)'
        );
        $statement->execute([
            ':id' => $id,
            ':username' => $username,
            ':password_hash' => PasswordHash::forFixture($password),
            ':role' => $role,
            ':now' => time(),
        ]);

        return $id;
    }

    private function enableLegacyV1(): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at) '
            . 'ON CONFLICT(key) DO UPDATE SET value = :value, updated_at = :updated_at'
        );
        $statement->execute([
            ':key' => 'legacy_v1_enabled',
            ':value' => '1',
            ':updated_at' => time(),
        ]);
        $config = Config::forTests($this->root, $this->root . '/data');
        $this->app = (new App($config, $this->agent))->create();
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username, string $password): array
    {
        // Independent client session: do not present the admin cookie.
        $response = $this->request('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => $password,
        ], [], '', null, '');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return [$this->cookie($response), (string) $this->json($response)['csrf_token']];
    }

    public function testProjectPlanRouteValidatesFlatV2AndWritesNothing(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $beforeLabs = count($this->json($this->request('GET', '/api/v2/labs'))['data']);
        $beforeFiles = glob($this->root . '/labs/*.unl') ?: [];
        $topology = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: plan-root}
        devices:
          - id: R1
            name: Router 1
            template: vpcs
          - id: PC1
            template: vpcs
        networks:
          lan: {}
        links:
          - endpoints:
              - {device: R1, interface: eth0}
              - {network: lan}
          - endpoints:
              - {device: PC1, interface: eth0}
              - {network: lan}
        YAML;
        $labYaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Lab
        metadata:
          id: plan-lab
          name: Plan Lab
          author: API test
        topology:
          source: ./topologies/root.yaml
        YAML;

        $plan = $this->request('POST', '/api/v2/projects/plan', [
            'files' => [
                'lab.yaml' => $labYaml,
                'topologies/root.yaml' => $topology,
            ],
        ]);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        $data = $this->json($plan)['data'];
        self::assertTrue($data['valid']);
        self::assertSame([], $data['diagnostics']);
        self::assertSame(['nodes' => 2, 'networks' => 1, 'links' => 2], $data['counts']);
        self::assertSame(['R1' => '1', 'PC1' => '2'], $data['composition']['node_ids']);
        self::assertArrayNotHasKey('resolved', $data);
        self::assertSame($beforeLabs, count($this->json($this->request('GET', '/api/v2/labs'))['data']));
        self::assertSame($beforeFiles, glob($this->root . '/labs/*.unl') ?: []);

        $singleTopology = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: flat-root, name: Flat Root}
        devices:
          - {id: R1, name: Router 1, template: vpcs}
          - {id: PC1, template: vpcs}
        networks:
          lan: {}
        links:
          - endpoints:
              - {device: R1, interface: eth0}
              - {network: lan}
          - endpoints:
              - {device: PC1, interface: eth0}
              - {network: lan}
        YAML;
        $withResolved = $this->request('POST', '/api/v2/projects/plan', [
            'yaml' => $singleTopology,
            'filename' => 'flat.yaml',
            'includeResolved' => true,
        ]);
        self::assertSame(200, $withResolved->getStatusCode(), (string) $withResolved->getBody());
        $resolved = $this->json($withResolved)['data'];
        self::assertSame('flat.yaml', $resolved['composition']['source']['path']);
        self::assertSame(['1', '2'], array_column($resolved['resolved']['nodes'], 'id'));
        self::assertSame(['R1' => '1', 'PC1' => '2'], $resolved['resolved']['node_ids']);

        $invalid = $this->request('POST', '/api/v2/projects/plan', [
            'yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: bad}\nspec: {}\n",
        ]);
        self::assertSame(200, $invalid->getStatusCode(), (string) $invalid->getBody());
        $bad = $this->json($invalid)['data'];
        self::assertFalse($bad['valid']);
        self::assertSame(['nodes' => 0, 'networks' => 0, 'links' => 0], $bad['counts']);
        self::assertSame('unsupported_wrapper', $bad['diagnostics'][0]['code']);
        self::assertSame('spec', $bad['diagnostics'][0]['fieldPath']);
        self::assertSame(
            ['severity', 'code', 'message', 'sourceFile', 'fieldPath', 'resourceId', 'line'],
            array_keys($bad['diagnostics'][0]),
        );

        self::assertSame(422, $this->request('POST', '/api/v2/projects/plan', [])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/v2/projects/plan', [
            'files' => ['../escape.yaml' => 'x'],
        ])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/v2/projects/plan', [
            'yaml' => $topology,
            'files' => ['topologies/root.yaml' => $topology],
        ])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/v2/projects/plan', [
            'yaml' => $topology,
            'includeResolved' => 'yes',
        ])->getStatusCode());
    }

    public function testV2ImportAndApplyDispatchPreservesStableNodeIds(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $first = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: api-compose, name: API Compose}
        devices:
          - {id: R1, name: Router 1, template: vpcs}
          - {id: PC1, name: PC 1, template: vpcs}
        YAML;
        $import = $this->request(
            'POST',
            '/api/v2/labs/import',
            [],
            [],
            null,
            $this->upload($first, 'flat.yaml'),
        );
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $lab = $this->json($import)['data'];
        $labID = (string) $lab['id'];
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labID))['data'];
        self::assertSame(['R1' => '1', 'PC1' => '2'], $show['extensions']['compose']['node_ids']);
        self::assertArrayNotHasKey('source', $show['extensions']);
        self::assertSame(['Router 1', 'PC 1'], array_column($show['node_list'], 'name'));

        $second = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: api-compose, name: API Compose}
        devices:
          - {id: R2, name: Router 2, template: vpcs}
          - {id: R1, name: Router 1, template: vpcs}
          - {id: PC1, name: PC 1, template: vpcs}
        YAML;
        $apply = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
            'yaml' => $second,
            'revision' => 1,
        ]);
        self::assertSame(200, $apply->getStatusCode(), (string) $apply->getBody());
        self::assertSame(2, $this->json($apply)['data']['revision']);
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labID))['data'];
        self::assertSame(
            ['R2' => '3', 'R1' => '1', 'PC1' => '2'],
            $show['extensions']['compose']['node_ids'],
        );
        self::assertSame(['3', '1', '2'], array_column($show['node_list'], 'id'));
        self::assertSame(['Router 2', 'Router 1', 'PC 1'], array_column($show['node_list'], 'name'));
    }

    public function testListExposesYamlProvenanceKindWithoutMislabelingNonYamlLabs(): void
    {
        $this->writeBuiltinTemplate('vpcs');
        $simpleYaml = "schema: 1\nname: Simple YAML List Lab\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";
        $simpleImport = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($simpleYaml, 'simple-list.yaml'));
        self::assertSame(201, $simpleImport->getStatusCode(), (string) $simpleImport->getBody());
        $simpleId = (string) $this->json($simpleImport)['data']['id'];

        $v2Yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: composed-list}\ndevices:\n  - {id: PC1, template: vpcs}\n";
        $composedImport = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($v2Yaml, 'flat.yml'));
        self::assertSame(201, $composedImport->getStatusCode(), (string) $composedImport->getBody());
        $composedId = (string) $this->json($composedImport)['data']['id'];

        $canvas = $this->createLab('Canvas List Lab');
        $canvasId = (string) $canvas['id'];

        $xml = (string) file_get_contents(__DIR__ . '/fixtures/sample.unl');
        $unlImport = $this->request('POST', '/api/v2/labs/import', [], [], null, $this->upload($xml, 'classic-list.unl'));
        self::assertSame(201, $unlImport->getStatusCode(), (string) $unlImport->getBody());
        $unlId = (string) $this->json($unlImport)['data']['id'];

        $rows = $this->json($this->request('GET', '/api/v2/labs'))['data'];
        foreach ([$simpleId, $composedId, $canvasId, $unlId] as $id) {
            $listed = $this->labRow($rows, $id);
            self::assertArrayHasKey('yaml_kind', $listed);
            self::assertArrayNotHasKey('extensions', $listed);
        }

        $simple = $this->labRow($rows, $simpleId);
        self::assertSame('simple', $simple['yaml_kind']);
        self::assertFalse($simple['composed']);
        self::assertSame('teralab-2', $simple['format']);

        $composed = $this->labRow($rows, $composedId);
        self::assertSame('composed', $composed['yaml_kind']);
        self::assertTrue($composed['composed']);
        self::assertSame('teralab-2', $composed['format']);

        $canvasRow = $this->labRow($rows, $canvasId);
        self::assertNull($canvasRow['yaml_kind']);
        self::assertFalse($canvasRow['composed']);
        self::assertSame('teralab-2', $canvasRow['format']);

        $unl = $this->labRow($rows, $unlId);
        self::assertNull($unl['yaml_kind']);
        self::assertFalse($unl['composed']);
    }

    public function testUnlImportRejectsAmbiguousNodeIdsWith422AndNoFile(): void
    {
        $cases = [
            'duplicate' => '<node id="1" name="R1" type="vpcs"/><node id="1" name="R2" type="vpcs"/>',
            'blank' => '<node id="" name="R1" type="vpcs"/>',
            'collision' => '<node id="node/id" name="R1" type="vpcs"/><node id="node-id" name="R2" type="vpcs"/>',
        ];
        foreach ($cases as $label => $nodes) {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>'
                . '<lab name="Bad IDs" id="bad-ids" version="1"><topology><nodes>'
                . $nodes
                . '</nodes><networks/></topology></lab>';
            $response = $this->request(
                'POST',
                '/api/v2/labs/import',
                [],
                [],
                null,
                $this->upload($xml, 'bad-ids.unl'),
            );
            self::assertSame(422, $response->getStatusCode(), $label . ': ' . (string) $response->getBody());
            self::assertSame([], glob($this->root . '/labs/*.unl') ?: [], $label);
        }
    }

    public function testTrashRestoreRequiresCanonicalIdAcrossSameNameOwners(): void
    {
        $this->createUser('trash-owner-a', 'Teralab-A-2026!', 'editor');
        $this->createUser('trash-owner-b', 'Teralab-B-2026!', 'editor');
        [$aCookie, $aCsrf] = $this->login('trash-owner-a', 'Teralab-A-2026!');
        [$bCookie, $bCsrf] = $this->login('trash-owner-b', 'Teralab-B-2026!');

        $payload = [
            'name' => 'SharedTrash',
            'nodes' => [['id' => '1', 'name' => 'PC1', 'type' => 'vpcs', 'interfaces' => []]],
        ];
        $aCreate = $this->request('POST', '/api/v2/labs', $payload, [], $aCookie, null, $aCsrf);
        self::assertSame(201, $aCreate->getStatusCode(), (string) $aCreate->getBody());
        $aLab = $this->json($aCreate)['data'];
        $bCreate = $this->request('POST', '/api/v2/labs', $payload, [], $bCookie, null, $bCsrf);
        self::assertSame(201, $bCreate->getStatusCode(), (string) $bCreate->getBody());
        $bLab = $this->json($bCreate)['data'];

        self::assertSame(200, $this->request('DELETE', '/api/v2/labs/' . $aLab['id'], [], [], $aCookie, null, $aCsrf)->getStatusCode());
        self::assertSame(200, $this->request('DELETE', '/api/v2/labs/' . $bLab['id'], [], [], $bCookie, null, $bCsrf)->getStatusCode());

        $trash = $this->json($this->request('GET', '/api/v2/labs/trash'))['data'];
        $byId = [];
        foreach ($trash as $entry) {
            $byId[(string) $entry['id']] = $entry;
        }
        self::assertArrayHasKey((string) $bLab['id'], $byId);

        // Make the other owner's same-name entry newest so a first-match
        // lookup would deny owner A before reaching A's own entry.
        $bToken = (string) $byId[(string) $bLab['id']]['trash_token'];
        $bMetaPath = $this->root . '/labs/.trash/' . $bToken . '.json';
        $bUnlPath = $this->root . '/labs/.trash/' . $bToken . '.unl';
        $meta = json_decode((string) file_get_contents($bMetaPath), true, 512, JSON_THROW_ON_ERROR);
        $meta['deleted_at'] = (int) $meta['deleted_at'] + 10;
        file_put_contents($bMetaPath, json_encode($meta, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        $bMetaBefore = (string) file_get_contents($bMetaPath);
        $bUnlBefore = (string) file_get_contents($bUnlPath);

        $ambiguous = $this->request(
            'POST',
            '/api/v2/labs/SharedTrash/restore',
            [],
            [],
            $aCookie,
            null,
            $aCsrf,
        );
        self::assertSame(409, $ambiguous->getStatusCode(), (string) $ambiguous->getBody());
        self::assertStringContainsString('ambiguous', strtolower((string) $this->json($ambiguous)['message']));
        self::assertSame($bMetaBefore, (string) file_get_contents($bMetaPath));
        self::assertSame($bUnlBefore, (string) file_get_contents($bUnlPath));

        $restore = $this->request(
            'POST',
            '/api/v2/labs/' . $aLab['id'] . '/restore',
            [],
            [],
            $aCookie,
            null,
            $aCsrf,
        );
        self::assertSame(200, $restore->getStatusCode(), (string) $restore->getBody());
        self::assertSame($aLab['id'], $this->json($restore)['data']['id']);
        self::assertSame($bMetaBefore, (string) file_get_contents($bMetaPath));
        self::assertSame($bUnlBefore, (string) file_get_contents($bUnlPath));
        self::assertFileDoesNotExist($this->root . '/labs/' . $bLab['path']);

        $remaining = $this->json($this->request('GET', '/api/v2/labs/trash'))['data'];
        self::assertSame([$bLab['id']], array_column($remaining, 'id'));

        $bRestore = $this->request(
            'POST',
            '/api/v2/labs/' . $bLab['id'] . '/restore',
            [],
            [],
            $bCookie,
            null,
            $bCsrf,
        );
        self::assertSame(200, $bRestore->getStatusCode(), (string) $bRestore->getBody());
        self::assertSame($bLab['id'], $this->json($bRestore)['data']['id']);
    }

    public function testSnapshotRestoreStaysScopedToCanonicalLabIdAcrossSameNameLabs(): void
    {
        $this->createUser('snap-owner-a', 'Teralab-SA-2026!', 'editor');
        $this->createUser('snap-owner-b', 'Teralab-SB-2026!', 'editor');
        [$aCookie, $aCsrf] = $this->login('snap-owner-a', 'Teralab-SA-2026!');
        [$bCookie, $bCsrf] = $this->login('snap-owner-b', 'Teralab-SB-2026!');

        $payload = [
            'name' => 'SharedSnap',
            'nodes' => [['id' => '1', 'name' => 'PC1', 'type' => 'vpcs', 'interfaces' => []]],
        ];
        $aCreate = $this->request('POST', '/api/v2/labs', $payload, [], $aCookie, null, $aCsrf);
        self::assertSame(201, $aCreate->getStatusCode(), (string) $aCreate->getBody());
        $aLab = $this->json($aCreate)['data'];
        $bCreate = $this->request('POST', '/api/v2/labs', $payload, [], $bCookie, null, $bCsrf);
        self::assertSame(201, $bCreate->getStatusCode(), (string) $bCreate->getBody());
        $bLab = $this->json($bCreate)['data'];

        $snapshot = $this->request(
            'POST',
            '/api/v2/labs/' . $aLab['id'] . '/snapshots',
            ['name' => 'first'],
            [],
            $aCookie,
            null,
            $aCsrf,
        );
        self::assertSame(201, $snapshot->getStatusCode(), (string) $snapshot->getBody());
        $snapshotID = (string) $this->json($snapshot)['data']['id'];

        $aPath = $this->root . '/labs/' . $aLab['path'];
        $bPath = $this->root . '/labs/' . $bLab['path'];
        $aBefore = (string) file_get_contents($aPath);
        $bBefore = (string) file_get_contents($bPath);

        $cross = $this->request(
            'POST',
            '/api/v2/labs/' . $bLab['id'] . '/snapshots/' . $snapshotID . '/restore',
            [],
            [],
            $bCookie,
            null,
            $bCsrf,
        );
        self::assertSame(404, $cross->getStatusCode(), (string) $cross->getBody());
        self::assertSame($bBefore, (string) file_get_contents($bPath));

        $forbidden = $this->request(
            'POST',
            '/api/v2/labs/' . $aLab['id'] . '/snapshots/' . $snapshotID . '/restore',
            [],
            [],
            $bCookie,
            null,
            $bCsrf,
        );
        self::assertSame(403, $forbidden->getStatusCode(), (string) $forbidden->getBody());
        self::assertSame($aBefore, (string) file_get_contents($aPath));

        $own = $this->request(
            'POST',
            '/api/v2/labs/' . $aLab['id'] . '/snapshots/' . $snapshotID . '/restore',
            [],
            [],
            $aCookie,
            null,
            $aCsrf,
        );
        self::assertSame(200, $own->getStatusCode(), (string) $own->getBody());
        self::assertSame($aLab['id'], $this->json($own)['data']['id']);
        self::assertSame($bBefore, (string) file_get_contents($bPath));
    }

    public function testPutRevisionMustBeIntegerWhenSuppliedAndOmissionStaysCompatible(): void
    {
        $lab = $this->createLab('Revision Validation');
        $labID = (string) $lab['id'];

        foreach (['1', 1.5, true, false, [], null] as $revision) {
            $response = $this->request('PUT', '/api/v2/labs/' . $labID, [
                'name' => 'Rejected Revision',
                'revision' => $revision,
            ]);
            self::assertSame(422, $response->getStatusCode(), var_export($revision, true) . ': ' . (string) $response->getBody());
            self::assertStringContainsString('revision', strtolower((string) $this->json($response)['message']));
        }
        $unchanged = $this->json($this->request('GET', '/api/v2/labs/' . $labID))['data'];
        self::assertSame(1, $unchanged['revision']);
        self::assertSame('Revision Validation', $unchanged['name']);

        // Omitting revision remains compatible.
        $omitted = $this->request('PUT', '/api/v2/labs/' . $labID, ['name' => 'Omitted Revision']);
        self::assertSame(200, $omitted->getStatusCode(), (string) $omitted->getBody());
        self::assertSame(2, $this->json($omitted)['data']['revision']);

        // A supplied stale revision still reports the current revision.
        $stale = $this->request('PUT', '/api/v2/labs/' . $labID, ['name' => 'Stale', 'revision' => 1]);
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        self::assertSame(2, $this->json($stale)['details']['revision']);

        // Apply keeps its optional semantics and rejects invalid supplied types.
        $this->writeBuiltinTemplate('vpcs');
        $yaml = "schema: 1\nname: Applied Revision\ndefaults: {template: vpcs}\nnodes: {PC1: {}}\n";
        foreach (['1', 1.5, true, []] as $bad) {
            $apply = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', [
                'yaml' => $yaml,
                'revision' => $bad,
            ]);
            self::assertSame(422, $apply->getStatusCode(), var_export($bad, true) . ': ' . (string) $apply->getBody());
        }
        $applied = $this->request('POST', '/api/v2/labs/' . $labID . '/apply', ['yaml' => $yaml]);
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        self::assertSame(3, $this->json($applied)['data']['revision']);
    }

    public function testImportYamlV2ValidationFailureReturnsStructured422(): void
    {
        $v2 = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: badv2, name: Bad V2}\ndevices: []\n";
        $cases = [
            'archive filename' => [$v2, 'v2.zip'],
            'invalid utf8' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: badutf, name: Bad UTF}\ndescription: \"\xFF\"\n",
                'bad-utf8.yaml',
            ],
        ];
        foreach ($cases as $label => [$contents, $filename]) {
            $response = $this->request(
                'POST',
                '/api/v2/labs/import',
                [],
                [],
                null,
                $this->upload($contents, $filename),
            );
            self::assertSame(422, $response->getStatusCode(), $label . ': ' . (string) $response->getBody());
            $body = $this->json($response);
            self::assertSame('error', $body['status'] ?? null, $label);
            self::assertNotSame('Internal server error.', $body['message'] ?? null, $label);
        }
        self::assertSame([], glob($this->root . '/labs/*.unl') ?: []);
    }

    private function writeBuiltinTemplate(string $id): void
    {
        $directory = $this->root . '/data/templates';
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        $path = dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml';
        self::assertFileExists($path);
        file_put_contents($directory . '/' . $id . '.yaml', (string) file_get_contents($path));
    }

    private function registerImage(string $reference): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO images (id, kind, name, reference, path, sha256, size, virtual_size, format, created_at) '
            . 'VALUES (:id, :kind, :name, :reference, :path, :sha256, :size, :virtual_size, :format, :created_at)'
        );
        $statement->execute([
            ':id' => 'img-' . substr(hash('sha256', $reference), 0, 16),
            ':kind' => 'qemu',
            ':name' => $reference,
            ':reference' => $reference,
            ':path' => $this->root . '/data/images/' . $reference,
            ':sha256' => hash('sha256', $reference),
            ':size' => 1,
            ':virtual_size' => 1,
            ':format' => 'qcow2',
            ':created_at' => time(),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        ?string $cookie = null,
        ?UploadedFile $file = null,
        ?string $csrf = null,
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1']);
        $effectiveCookie = $cookie ?? $this->cookie;
        $effectiveCsrf = $csrf ?? $this->csrf;
        if ($effectiveCookie !== '') {
            $request = $request->withCookieParams([Config::COOKIE_NAME => $effectiveCookie]);
        }
        if ($effectiveCsrf !== '') {
            $request = $request->withHeader('X-CSRF-Token', $effectiveCsrf);
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== []) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        }
        if ($file !== null) {
            $request = $request
                ->withHeader('Content-Type', 'multipart/form-data; boundary=test')
                ->withUploadedFiles(['file' => $file]);
        }

        return $this->app->handle($request);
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

    /**
     * @return list<array{path: string, payload: array<string, mixed>}>
     */
    private function callsTo(string ...$paths): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => in_array($call['path'], $paths, true),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function cookie(ResponseInterface $response): string
    {
        if (preg_match('/' . preg_quote(Config::COOKIE_NAME, '/') . '=([^;]+)/', $response->getHeaderLine('Set-Cookie'), $matches) !== 1) {
            return '';
        }

        return $matches[1];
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
