<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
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
use TeraLab\Api\Http\V1Session;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Tests\Support\PasswordHash;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

/**
 * Cross-role regressions for the S1/S4/S5 remediation: the template policy,
 * empty token scopes and operational metadata. Every assertion here is made
 * through the real Slim routes with a recording agent transport, so "no agent
 * call" means the HTTP path was never reached.
 */
final class SecurityRemediationApiTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const USER_PASSWORD = 'Teralab-Role-2026!';
    private const TEMPLATE_IMAGE = 'quay.io/frrouting/frr:10.7.1';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private PDO $pdo;
    /** @var list<array{method: string, path: string, payload: array<string, mixed>}> */
    private array $calls = [];
    private string $adminCookie = '';
    private string $adminCsrf = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-secremed-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->installSetupToken($this->config);
        $this->writeTemplate('frr-test', $this->dockerTemplateYaml('frr-test', self::TEMPLATE_IMAGE));
        $this->writeTemplate('vpcs', "schema: 1\nid: vpcs\nname: VPCS\nkind: vpcs\noptions: {}\n");

        $agent = new AgentClient($this->config, function (string $method, string $path, array $payload): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];
            if ($path === '/v1/lab.ensure') {
                return [200, '{"ok":true,"result":{"bridges":{"0":"tl-test-bridge-0"}}}'];
            }
            if ($path === '/v1/node.start') {
                return [200, json_encode([
                    'ok' => true,
                    'result' => [
                        'id' => (string) ($payload['id'] ?? ''),
                        'name' => (string) ($payload['name'] ?? ''),
                        'state' => 'running',
                    ],
                ], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/v1/engines') {
                return [200, json_encode(['ok' => true, 'result' => [
                    ['name' => 'qemu', 'binary' => '/usr/bin/qemu-system-x86_64', 'available' => true, 'version' => '10.0.0'],
                    ['name' => 'docker', 'binary' => '/usr/bin/docker', 'available' => false],
                ]], JSON_THROW_ON_ERROR)];
            }

            return match (true) {
                str_starts_with($path, '/v1/node.status') => [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'],
                $path === '/v1/node.stop', $path === '/v1/node.wipe', $path === '/v1/lab.cleanup' =>
                    [200, '{"ok":true,"result":{"state":"ok"}}'],
                default => [200, '{"ok":true,"result":{}}'],
            };
        });

        $this->app = (new App($this->config, $agent))->create();
        $this->pdo = (new Database($this->config))->pdo();
        $setup = $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->adminCookie = $this->cookie($setup);
        $this->adminCsrf = (string) $this->json($setup)['csrf_token'];
        $this->insertUser('editor', 'editor', 'false');
        $this->insertUser('reader', 'user', 'false');
        $this->insertUser('guest', 'editor', 'true');
        $this->setSetting('demo_allowed_templates', 'frr-test');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testEditorOverrideOnSaveIs403AndReachesNoAgent(): void
    {
        $lab = $this->createLab($this->payload(''), true);
        [$cookie, $csrf] = $this->login('editor');
        $this->grant((string) $lab['id'], 'editor', 'editor');
        $before = count($this->agentCalls('/v1/node.start', '/v1/lab.ensure'));

        $response = $this->request(
            'PUT',
            '/api/v2/labs/' . $lab['id'],
            ['revision' => 1] + $this->payload('busybox:1.36'),
            [],
            $cookie,
            null,
            $csrf,
        );
        self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('Only an administrator', (string) $this->json($response)['message']);
        self::assertSame($before, count($this->agentCalls('/v1/node.start', '/v1/lab.ensure')));
        $stored = $this->storedLab((string) $lab['path']);
        self::assertNotSame('busybox:1.36', $stored['node_list'][0]['image']);
    }

    public function testEditorOverrideIsRejectedAcrossCreateImportApplyDuplicateAndRestore(): void
    {
        [$cookie, $csrf] = $this->login('editor');
        $override = $this->payload('busybox:1.36');

        $create = $this->request('POST', '/api/v2/labs', $override, [], $cookie, null, $csrf);
        self::assertSame(403, $create->getStatusCode(), (string) $create->getBody());

        $xml = '<?xml version="1.0" encoding="UTF-8"?><lab name="Override Import" id="ovr-import" version="1">'
            . '<topology><nodes><node id="1" name="R1" type="docker" template="frr-test"'
            . ' image="busybox:1.36" ram="256" ethernet="0"/></nodes><networks/></topology></lab>';
        $import = $this->request(
            'POST',
            '/api/v2/labs/import',
            [],
            [],
            $cookie,
            $this->upload($xml, 'override.unl'),
            $csrf,
        );
        self::assertSame(403, $import->getStatusCode(), (string) $import->getBody());

        $yaml = "schema: 1\nname: Override YAML\ndefaults: {template: frr-test, image: busybox:1.36}\nnodes:\n  R1: {}\n";
        $yamlImport = $this->request(
            'POST',
            '/api/v2/labs/import',
            [],
            [],
            $cookie,
            $this->upload($yaml, 'override.yaml'),
            $csrf,
        );
        self::assertSame(403, $yamlImport->getStatusCode(), (string) $yamlImport->getBody());

        $owned = $this->createLab($this->payload(''), false, $cookie, $csrf);
        $apply = $this->request(
            'POST',
            '/api/v2/labs/' . $owned['id'] . '/apply',
            ['yaml' => $yaml, 'revision' => 1],
            [],
            $cookie,
            null,
            $csrf,
        );
        self::assertSame(403, $apply->getStatusCode(), (string) $apply->getBody());
        self::assertSame(1, $this->storedLab((string) $owned['path'])['revision']);

        $adminLab = $this->createLab($this->payload('busybox:1.36'), true);
        $this->grant((string) $adminLab['id'], 'editor', 'editor');
        $duplicate = $this->request(
            'POST',
            '/api/v2/labs/' . $adminLab['id'] . '/duplicate',
            [],
            [],
            $cookie,
            null,
            $csrf,
        );
        self::assertSame(403, $duplicate->getStatusCode(), (string) $duplicate->getBody());

        $snapshot = $this->request(
            'POST',
            '/api/v2/labs/' . $adminLab['id'] . '/snapshots',
            ['name' => 'override'],
        );
        self::assertSame(201, $snapshot->getStatusCode(), (string) $snapshot->getBody());
        $restore = $this->request(
            'POST',
            '/api/v2/labs/' . $adminLab['id'] . '/snapshots/' . $this->json($snapshot)['data']['id'] . '/restore',
            [],
            [],
            $cookie,
            null,
            $csrf,
        );
        self::assertSame(403, $restore->getStatusCode(), (string) $restore->getBody());
        self::assertSame(1, $this->storedLab((string) $adminLab['path'])['revision']);

        self::assertSame([], $this->agentCalls('/v1/node.start', '/v1/lab.ensure'));
    }

    public function testLegacyOverrideStaysReadableButEditorStartFailsBeforeAnyAgentCall(): void
    {
        $lab = $this->createLab($this->payload('busybox:1.36'), true);
        [$editorCookie, $editorCsrf] = $this->login('editor');
        $this->grant((string) $lab['id'], 'editor', 'editor');

        $show = $this->request('GET', '/api/v2/labs/' . $lab['id'], [], [], $editorCookie);
        self::assertSame(200, $show->getStatusCode());
        self::assertSame('busybox:1.36', $this->json($show)['data']['node_list'][0]['image']);
        $export = $this->request('GET', '/api/v2/labs/' . $lab['id'] . '/export', [], [], $editorCookie);
        self::assertSame(200, $export->getStatusCode());

        $before = count($this->agentCalls('/v1/node.start', '/v1/lab.ensure'));
        $full = $this->request(
            'POST',
            '/api/v2/labs/' . $lab['id'] . '/start',
            [],
            [],
            $editorCookie,
            null,
            $editorCsrf,
        );
        self::assertSame(403, $full->getStatusCode(), (string) $full->getBody());
        $single = $this->request(
            'POST',
            '/api/v2/labs/' . $lab['id'] . '/nodes/1/start',
            [],
            [],
            $editorCookie,
            null,
            $editorCsrf,
        );
        self::assertSame(403, $single->getStatusCode(), (string) $single->getBody());
        self::assertSame($before, count($this->agentCalls('/v1/node.start', '/v1/lab.ensure')));

        $admin = $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/start');
        self::assertSame(202, $admin->getStatusCode(), (string) $admin->getBody());
        $payload = $this->lastPayload('/v1/node.start');
        self::assertSame('busybox:1.36', $payload['image']);
        self::assertSame(self::TEMPLATE_IMAGE, $payload['template_image']);
        self::assertSame(true, $payload['allow_image_override']);
    }

    public function testAdminCustomOverrideAndNonAdminExactOrEmptyInheritance(): void
    {
        $adminLab = $this->createLab($this->payload('busybox:1.36'), true);
        self::assertSame(202, $this->request('POST', '/api/v2/labs/' . $adminLab['id'] . '/start')->getStatusCode());
        $adminPayload = $this->lastPayload('/v1/node.start');
        self::assertSame(['NET_ADMIN', 'SYS_ADMIN'], $adminPayload['docker']['cap_add']);
        self::assertSame(true, $adminPayload['allow_image_override']);

        [$cookie, $csrf] = $this->login('editor');
        foreach ([[self::TEMPLATE_IMAGE, 'exact'], ['', 'empty']] as [$image, $label]) {
            $lab = $this->createLab($this->payload($image), false, $cookie, $csrf);
            self::assertSame(
                202,
                $this->request(
                    'POST',
                    '/api/v2/labs/' . $lab['id'] . '/start',
                    [],
                    [],
                    $cookie,
                    null,
                    $csrf,
                )->getStatusCode(),
                $label . ' image must be startable',
            );
            $payload = $this->lastPayload('/v1/node.start');
            self::assertSame(self::TEMPLATE_IMAGE, $payload['image']);
            self::assertSame(self::TEMPLATE_IMAGE, $payload['template_image']);
            self::assertSame(false, $payload['allow_image_override']);
        }
    }

    public function testKindMismatchIs422ForEveryRoleAndRefusesStartAfterTemplateDrift(): void
    {
        $mismatch = $this->payload('');
        $mismatch['nodes'][0]['template'] = 'vpcs';
        foreach ([[null, null], [$this->login('editor'), 'editor']] as [$session, $label]) {
            $cookie = $session === null ? null : $session[0];
            $csrf = $session === null ? null : $session[1];
            $response = $this->request('POST', '/api/v2/labs', $mismatch, [], $cookie, null, $csrf);
            self::assertSame(422, $response->getStatusCode(), $label . ': ' . (string) $response->getBody());
            self::assertStringContainsString('does not match the node type', (string) $this->json($response)['message']);
        }

        $lab = $this->createLab($this->payload(''), true);
        $this->writeTemplate('frr-test', "schema: 1\nid: frr-test\nname: drifted\nkind: vpcs\noptions: {}\n");
        [$editorCookie, $editorCsrf] = $this->login('editor');
        $this->grant((string) $lab['id'], 'editor', 'editor');
        foreach ([
            ['/api/v2/labs/' . $lab['id'] . '/start', $editorCookie, $editorCsrf],
            ['/api/v2/labs/' . $lab['id'] . '/start', null, null],
        ] as [$path, $cookie, $csrf]) {
            $before = count($this->agentCalls('/v1/node.start', '/v1/lab.ensure'));
            $response = $this->request('POST', $path, [], [], $cookie, null, $csrf);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame($before, count($this->agentCalls('/v1/node.start', '/v1/lab.ensure')));
        }
    }

    public function testDockerNodeWithoutTemplateImageIsRefusedBeforeTheAgent(): void
    {
        $payload = $this->payload('busybox:1.36');
        $payload['nodes'][0]['template'] = '';
        $lab = $this->createLab($payload, true);
        $before = count($this->agentCalls('/v1/node.start', '/v1/lab.ensure'));

        $response = $this->request('POST', '/api/v2/labs/' . $lab['id'] . '/start');
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('no administrator-authored template image', (string) $this->json($response)['message']);
        self::assertSame($before, count($this->agentCalls('/v1/node.start', '/v1/lab.ensure')));
    }

    public function testMalformedImageIsRejectedAtAuthoring(): void
    {
        [$cookie, $csrf] = $this->login('editor');
        $payload = $this->payload('busybox:1.36 with space');
        $response = $this->request('POST', '/api/v2/labs', $payload, [], $cookie, null, $csrf);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('valid container image reference', (string) $this->json($response)['message']);
        self::assertSame([], $this->agentCalls('/v1/node.start', '/v1/lab.ensure'));
    }

    public function testGuestDemoMessageStillWinsForCustomImage(): void
    {
        [$cookie, $csrf] = $this->login('guest');
        $response = $this->request('POST', '/api/v2/labs', $this->payload('busybox:1.36'), [], $cookie, null, $csrf);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(
            'The demo does not allow custom container images; use template "frr-test".',
            (string) $this->json($response)['message'],
        );
    }

    public function testHealthHasNoPhpAndStatusIsAdminOnly(): void
    {
        $health = $this->json($this->request('GET', '/api/v2/health', [], [], ''));
        self::assertSame(200, $this->request('GET', '/api/v2/health', [], [], '')->getStatusCode());
        self::assertArrayNotHasKey('php', $health);
        foreach (['status', 'version', 'time', 'setup', 'demo', 'turnstile'] as $key) {
            self::assertArrayHasKey($key, $health);
        }
        self::assertSame(401, $this->request('GET', '/api/v2/system/status', [], [], '')->getStatusCode());

        $admin = $this->request('GET', '/api/v2/system/status');
        self::assertSame(200, $admin->getStatusCode());
        self::assertSame('ok', $this->json($admin)['status']);
        foreach (['editor', 'reader', 'guest'] as $username) {
            [$cookie] = $this->login($username);
            $response = $this->request('GET', '/api/v2/system/status', [], [], $cookie);
            self::assertSame(403, $response->getStatusCode(), $username . ' must not see status');
        }
    }

    public function testEngineIndexNeverIncludesBinaryOrAbsolutePath(): void
    {
        $admin = $this->json($this->request('GET', '/api/v2/engines'))['data'];
        [$editorCookie] = $this->login('editor');
        $editorBody = (string) $this->request('GET', '/api/v2/engines', [], [], $editorCookie)->getBody();
        $editor = json_decode($editorBody, true, 512, JSON_THROW_ON_ERROR)['data'];

        foreach ([$admin, $editor] as $rows) {
            self::assertSame('qemu', $rows[0]['name']);
            self::assertSame(true, $rows[0]['available']);
            self::assertSame('10.0.0', $rows[0]['version']);
            foreach ($rows as $row) {
                self::assertArrayNotHasKey('binary', $row);
            }
            self::assertStringNotContainsString('binary', json_encode($rows, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('/usr/bin/', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        self::assertSame($admin, $editor, 'role must not change the engine shape');
    }

    public function testImagePathsAreAdminOnlyInListAndShow(): void
    {
        $this->insertImage();
        $adminList = $this->json($this->request('GET', '/api/v2/images'))['data'];
        $adminShow = $this->json($this->request('GET', '/api/v2/images/img-secremed'))['data'];
        self::assertArrayHasKey('path', $adminList[0]);
        self::assertArrayHasKey('backing_file', $adminList[0]);
        self::assertArrayHasKey('path', $adminShow);
        self::assertArrayHasKey('backing_file', $adminShow);

        [$cookie] = $this->login('editor');
        $editorList = $this->json($this->request('GET', '/api/v2/images', [], [], $cookie))['data'];
        $editorShow = $this->json($this->request('GET', '/api/v2/images/img-secremed', [], [], $cookie))['data'];
        foreach ([$editorList[0], $editorShow] as $row) {
            self::assertArrayNotHasKey('path', $row);
            self::assertArrayNotHasKey('backing_file', $row);
            self::assertSame('secremed.qcow2', $row['reference']);
            self::assertSame(hash('sha256', 'secremed'), $row['sha256']);
            self::assertSame('qcow2', $row['format']);
            self::assertSame(1, $row['size']);
            self::assertArrayHasKey('template', $row);
            self::assertArrayHasKey('external', $row);
        }
        self::assertStringNotContainsString($this->root, json_encode([$editorList, $editorShow], JSON_THROW_ON_ERROR));
        self::assertSame(200, $this->request('GET', '/api/v2/images', [], [], $cookie)->getStatusCode());
    }

    public function testExplicitEmptyScopesAreRejectedWithoutMinting(): void
    {
        $count = $this->tokenCount();
        foreach ([['scopes' => []], ['scopes' => ['admin']], ['scopes' => ['read' => 'write']]] as $case) {
            $response = $this->request('POST', '/api/v2/system/tokens', ['name' => 'bad'] + $case);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('At least one scope is required.', (string) $this->json($response)['message']);
        }
        self::assertSame($count, $this->tokenCount(), 'no rejected request may create a token row');

        $default = $this->request('POST', '/api/v2/system/tokens', ['name' => 'default']);
        self::assertSame(201, $default->getStatusCode(), (string) $default->getBody());
        self::assertSame(['read', 'write'], $this->json($default)['data']['scopes']);

        $read = $this->request('POST', '/api/v2/system/tokens', ['name' => 'read', 'scopes' => ['read']]);
        self::assertSame(['read'], $this->json($read)['data']['scopes']);
        $write = $this->request('POST', '/api/v2/system/tokens', ['name' => 'write', 'scopes' => ['write']]);
        self::assertSame(['write'], $this->json($write)['data']['scopes']);
        self::assertSame($count + 3, $this->tokenCount());
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function createLab(
        array $payload,
        bool $asAdmin,
        ?string $cookie = null,
        ?string $csrf = null,
    ): array {
        if ($asAdmin) {
            $cookie = null;
            $csrf = null;
        }
        $response = $this->request('POST', '/api/v2/labs', $payload, [], $cookie, null, $csrf);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data'];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $image): array
    {
        return [
            'name' => 'Policy Lab ' . bin2hex(random_bytes(3)),
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [[
                'id' => '1',
                'name' => 'R1',
                'type' => 'docker',
                'template' => 'frr-test',
                'image' => $image,
                'ram' => 256,
                'interfaces' => [[
                    'id' => 0,
                    'name' => 'eth0',
                    'type' => 'ethernet',
                    'network_id' => '0',
                ]],
            ]],
        ];
    }

    private function dockerTemplateYaml(string $id, string $image): string
    {
        return "schema: 1\nid: " . $id . "\nname: FRR test\nkind: docker\noptions:\n  docker:\n"
            . '    image: ' . $image . "\n    console_command: /usr/bin/vtysh\n"
            . "    cap_add: [NET_ADMIN, SYS_ADMIN]\n    pull: true\n";
    }

    private function writeTemplate(string $id, string $yaml): void
    {
        file_put_contents($this->config->templatesDir . '/' . $id . '.yaml', $yaml);
    }

    /**
     * @return array<string, mixed>
     */
    private function storedLab(string $path): array
    {
        $path = $this->config->labsDir . '/' . $path;
        self::assertFileExists($path);

        return (new UnlParser())->parse($path);
    }

    private function grant(string $labID, string $username, string $role): void
    {
        $response = $this->request('POST', '/api/v2/labs/' . $labID . '/permissions', [
            'username' => $username,
            'role' => $role,
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username): array
    {
        $response = $this->request('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => self::USER_PASSWORD,
        ], [], '');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return [$this->cookie($response), (string) $this->json($response)['csrf_token']];
    }

    private function insertUser(string $username, string $role, string $guest): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, guest, created_at, updated_at) '
            . 'VALUES (:id, :username, :hash, :role, -1, :guest, :now, :now)'
        );
        $statement->execute([
            ':id' => bin2hex(random_bytes(16)),
            ':username' => $username,
            ':hash' => PasswordHash::forFixture(self::USER_PASSWORD),
            ':role' => $role,
            ':guest' => $guest,
            ':now' => time(),
        ]);
    }

    private function setSetting(string $key, string $value): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :now) '
            . 'ON CONFLICT(key) DO UPDATE SET value = :value, updated_at = :now'
        );
        $statement->execute([':key' => $key, ':value' => $value, ':now' => time()]);
    }

    private function insertImage(): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO images (id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, created_at) '
            . 'VALUES (:id, :kind, :name, :reference, :path, :sha256, :size, :virtual_size, :format, :backing_file, :now)'
        );
        $statement->execute([
            ':id' => 'img-secremed',
            ':kind' => 'qemu',
            ':name' => 'secremed',
            ':reference' => 'secremed.qcow2',
            ':path' => $this->root . '/data/images/qemu/secremed.qcow2',
            ':sha256' => hash('sha256', 'secremed'),
            ':size' => 1,
            ':virtual_size' => 1,
            ':format' => 'qcow2',
            ':backing_file' => $this->root . '/data/images/qemu/base.qcow2',
            ':now' => time(),
        ]);
    }

    private function tokenCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM api_tokens')->fetchColumn();
    }

    /**
     * @param string ...$paths
     * @return list<array{method: string, path: string, payload: array<string, mixed>}>
     */
    private function agentCalls(string ...$paths): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => in_array($call['path'], $paths, true),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function lastPayload(string $path): array
    {
        foreach (array_reverse($this->calls) as $call) {
            if ($call['path'] === $path) {
                return $call['payload'];
            }
        }
        self::fail('no agent call to ' . $path);
    }

    private function upload(string $content, string $name): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($content),
            $name,
            'application/octet-stream',
            strlen($content),
            UPLOAD_ERR_OK,
        );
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
        $effectiveCookie = $cookie ?? $this->adminCookie;
        $effectiveCsrf = $csrf ?? $this->adminCsrf;
        if ($effectiveCookie !== '') {
            $request = $request->withCookieParams([
                Config::COOKIE_NAME => $effectiveCookie,
                V1Session::LEGACY_COOKIE => $effectiveCookie,
            ]);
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
            $request = $request->withUploadedFiles(['file' => $file]);
        }

        return $this->app->handle($request);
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
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
