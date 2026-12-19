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
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\PasswordHash;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

final class NetworkControllerTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Network-2026!';

    private string $root;
    private Config $config;
    private PDO $pdo;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private string $adminCookie = '';
    private string $adminCsrf = '';
    private string $editorCookie = '';
    private string $editorCsrf = '';
    /** @var list<array{method: string, path: string, payload: array<string, mixed>}> */
    private array $calls = [];

    /** @var list<string> Uplinks the fake agent rejects at lab.ensure with 422. */
    private array $failingEnsureUplinks = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-network-ctrl-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        copy(
            dirname(__DIR__) . '/templates/builtin/vpcs.yaml',
            $this->root . '/data/templates/vpcs.yaml',
        );
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->installSetupToken($this->config);
        $agent = new AgentClient($this->config, function (string $method, string $path, array $payload): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];
            if ($path === '/v1/system/status') {
                return [200, json_encode([
                    'ok' => true,
                    'result' => ['nodes' => [], 'host_uplinks' => ['br0', 'br1']],
                ], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/v1/lab.ensure') {
                foreach ($payload['networks'] ?? [] as $network) {
                    if (is_array($network)
                        && in_array((string) ($network['uplink'] ?? ''), $this->failingEnsureUplinks, true)
                    ) {
                        return [422, '{"ok":false,"error":{"code":"host_uplink_unavailable","message":"host uplink is not configured on the agent"}}'];
                    }
                }
                $bridges = [];
                foreach ($payload['networks'] ?? [] as $network) {
                    if (is_array($network) && isset($network['id'])) {
                        $bridges[(string) $network['id']] = 'tl-test-' . (string) $network['id'];
                    }
                }

                return [200, json_encode(['ok' => true, 'result' => ['bridges' => $bridges]], JSON_THROW_ON_ERROR)];
            }

            return [200, '{"ok":true,"result":{}}'];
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
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, guest, created_at, updated_at) '
            . 'VALUES (:id, :username, :hash, :role, :expiration, 0, :now, :now)'
        );
        $statement->execute([
            ':id' => 'editor-1',
            ':username' => 'editor-1',
            ':hash' => PasswordHash::forFixture(self::PASSWORD),
            ':role' => 'editor',
            ':expiration' => time() + 3600,
            ':now' => time(),
        ]);
        [$this->editorCookie, $this->editorCsrf] = $this->login('editor-1');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testEnsureUsesStoredDefinitionsAndRejectsClientBindings(): void
    {
        $created = $this->request('POST', '/api/v2/labs', [
            'name' => 'Network Controller Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'template' => 'vpcs',
                'interfaces' => [['id' => 0, 'network_id' => '0']],
            ]],
        ], [], $this->editorCookie, $this->editorCsrf);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $labID = (string) $this->json($created)['data']['id'];

        $saved = $this->request('PUT', '/api/v2/labs/' . $labID, [
            'revision' => 1,
            'networks' => [['id' => '0', 'name' => 'Net-1', 'type' => 'host', 'uplink' => 'br0']],
        ]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());

        $before = count($this->calls);
        foreach ([
            ['id' => '0', 'type' => 'host', 'uplink' => 'br1'],
            ['id' => '0', 'uplink' => 'br1'],
            ['id' => '0', 'bridge' => 'docker0'],
        ] as $network) {
            $rejected = $this->request(
                'POST',
                '/api/v2/labs/' . $labID . '/networks',
                ['networks' => [$network]],
                [],
                $this->editorCookie,
                $this->editorCsrf,
            );
            self::assertSame(422, $rejected->getStatusCode(), (string) $rejected->getBody());
        }
        self::assertCount($before, $this->calls);

        $ensured = $this->request(
            'POST',
            '/api/v2/labs/' . $labID . '/networks',
            ['networks' => [['id' => '0', 'name' => 'Spoofed', 'type' => 'bridge'] + ['extra' => 1]]],
            [],
            $this->editorCookie,
            $this->editorCsrf,
        );
        self::assertSame(422, $ensured->getStatusCode(), (string) $ensured->getBody());

        $ensured = $this->request(
            'POST',
            '/api/v2/labs/' . $labID . '/networks',
            ['networks' => [['id' => '0', 'name' => 'Spoofed']]],
            [],
            $this->editorCookie,
            $this->editorCsrf,
        );
        self::assertSame(200, $ensured->getStatusCode(), (string) $ensured->getBody());
        $calls = array_slice($this->calls, $before);
        self::assertCount(1, $calls);
        self::assertSame('/v1/lab.ensure', $calls[0]['path']);
        $network = $calls[0]['payload']['networks'][0];
        self::assertSame(['id' => '0', 'name' => 'Net-1', 'type' => 'host', 'uplink' => 'br0'], [
            'id' => $network['id'],
            'name' => $network['name'],
            'type' => $network['type'],
            'uplink' => $network['uplink'],
        ]);
        $data = $this->json($ensured)['data'];
        self::assertSame([['id' => '0', 'bridge' => 'tl-test-0']], $data['bridges']);
    }

    public function testEnsureMapsImportedTypesToBridgeAndKeepsTheHostBinding(): void
    {
        $created = $this->request('POST', '/api/v2/labs', [
            'name' => 'Imported Types',
            'networks' => [
                ['id' => '0', 'name' => 'Cloud', 'type' => 'pnet0'],
                ['id' => '1', 'name' => 'NAT', 'type' => 'nat0'],
                ['id' => '2', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0'],
            ],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $labID = (string) $this->json($created)['data']['id'];
        $this->grantEdit($labID);

        $ensured = $this->request(
            'POST',
            '/api/v2/labs/' . $labID . '/networks',
            ['networks' => [['id' => '0'], ['id' => '1'], ['id' => '2', 'name' => 'Spoofed']]],
            [],
            $this->editorCookie,
            $this->editorCsrf,
        );
        self::assertSame(200, $ensured->getStatusCode(), (string) $ensured->getBody());
        $ensureCalls = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/lab.ensure',
        ));
        $specs = $ensureCalls[array_key_last($ensureCalls)]['payload']['networks'];
        self::assertSame([
            '0' => ['id' => '0', 'name' => 'Cloud', 'type' => 'bridge'],
            '1' => ['id' => '1', 'name' => 'NAT', 'type' => 'bridge'],
            '2' => ['id' => '2', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0'],
        ], array_combine(array_column($specs, 'id'), $specs));
    }

    public function testStaleHostUplinkFromAgentIsAnActionable422(): void
    {
        $created = $this->request('POST', '/api/v2/labs', [
            'name' => 'Stale Uplink',
            'networks' => [['id' => '0', 'name' => 'Uplink', 'type' => 'host', 'uplink' => 'br0']],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $labID = (string) $this->json($created)['data']['id'];
        $this->grantEdit($labID);
        $this->failingEnsureUplinks[] = 'br0';

        $ensured = $this->request(
            'POST',
            '/api/v2/labs/' . $labID . '/networks',
            ['networks' => [['id' => '0']]],
            [],
            $this->editorCookie,
            $this->editorCsrf,
        );
        self::assertSame(422, $ensured->getStatusCode(), (string) $ensured->getBody());
        $message = (string) $this->json($ensured)['message'];
        self::assertStringContainsString('uplink "br0"', $message);
        self::assertStringContainsString('host uplink is not configured on the agent', $message);
        self::assertStringContainsString('Ask an administrator to re-bind or remove it.', $message);
    }

    private function grantEdit(string $labID): void
    {
        $granted = $this->request('POST', '/api/v2/labs/' . $labID . '/permissions', [
            'username' => 'editor-1',
            'role' => 'editor',
        ]);
        self::assertSame(200, $granted->getStatusCode(), (string) $granted->getBody());
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function login(string $username): array
    {
        $response = $this->request('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => self::PASSWORD,
        ], [], '');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return [$this->cookie($response), (string) $this->json($response)['csrf_token']];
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
        ?string $csrf = null,
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1']);
        $effectiveCookie = $cookie ?? $this->adminCookie;
        $effectiveCsrf = $csrf ?? $this->adminCsrf;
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
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
