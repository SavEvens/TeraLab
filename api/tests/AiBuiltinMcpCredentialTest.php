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
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Ai\AiBuiltinMcpCredentialService;
use TeraLab\Api\Ai\AiHttpClient;
use TeraLab\Api\Ai\AiSecretBox;
use TeraLab\Api\App;
use TeraLab\Api\Auth\TokenService;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Mcp\InternalMcpInvocation;
use TeraLab\Api\Mcp\McpEndpoint;
use TeraLab\Api\Tests\Support\SetupToken;

final class AiBuiltinMcpCredentialTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const OTHER_PASSWORD = 'Teralab-Other-2026!';
    private const PROVIDER_URL = 'https://model.example/v1';
    private const REMOTE_MCP_URL = 'https://peer.example/mcp';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private AgentClient $agent;
    private string $cookie = '';
    private string $csrf = '';
    private string $adminId = '';
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    private ?string $modelContent = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-ai-builtin-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        file_put_contents(
            $this->root . '/data/templates/vpcs.yaml',
            (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'),
        );
        $this->httpRequests = [];
        $this->config = $this->testConfig();
        $this->installSetupToken($this->config);
        $this->agent = new AgentClient($this->config, static function (string $method, string $path): array {
            if ($path === '/v1/system/status') {
                return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":[]}}'];
            }
            if ($path === '/v1/lab.ensure') {
                return [200, '{"ok":true,"result":{"bridges":{"0":"tl-builtin-test-0"}}}'];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });
        $this->app = $this->makeApp($this->config);
        $setup = $this->requestWithSession('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ], '', '');
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->cookie = $this->cookie($setup);
        $this->csrf = (string) $this->json($setup)['csrf_token'];
        $this->adminId = (string) $this->json($setup)['user']['id'];
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    /**
     * @param list<string> $trustedProxies
     */
    private function testConfig(bool $aiEnabled = true, bool $mcpEnabled = true, array $trustedProxies = []): Config
    {
        return Config::forTests(
            $this->root,
            $this->root . '/data',
            trustedProxies: $trustedProxies,
            mcpEnabled: $mcpEnabled,
            mcpAllowedHosts: ['localhost'],
            aiEnabled: $aiEnabled,
            aiProviders: [
                ['id' => 'local', 'label' => 'Local test model', 'url' => self::PROVIDER_URL, 'models' => ['test-model']],
                ['id' => 'alt', 'label' => 'Alternate model', 'url' => 'https://alt.example/v1', 'models' => ['alt-model']],
            ],
            aiMcpServers: [
                ['id' => 'peer', 'label' => 'Peer MCP', 'url' => self::REMOTE_MCP_URL],
            ],
            aiRequestTimeout: 5,
            aiMaxMessageBytes: 1024,
            aiMaxOutputTokens: 256,
        );
    }

    /** @return SlimApp<\DI\Container> */
    private function makeApp(Config $config): SlimApp
    {
        $http = new AiHttpClient(function (
            string $method,
            string $url,
            array $headers,
            string $body,
            int $timeout,
            int $maxBytes,
        ): array {
            $this->httpRequests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
            ];
            if (str_ends_with($url, '/models')) {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'object' => 'list',
                        'data' => [['id' => 'test-model'], ['id' => 'alt-model']],
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            if ($url === self::REMOTE_MCP_URL) {
                $payload = json_decode($body, true, 64);
                $id = is_array($payload) ? ($payload['id'] ?? 1) : 1;

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'jsonrpc' => '2.0',
                        'id' => $id,
                        'result' => [
                            'isError' => false,
                            'structuredContent' => [
                                'ok' => true,
                                'summary' => 'Remote MCP listed labs.',
                                'data' => [],
                                'warnings' => [],
                                'pagination' => ['cursor' => null, 'hasMore' => false],
                                'actions' => [],
                                'operation' => null,
                            ],
                        ],
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                ];
            }
            $payload = json_decode($body, true);

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-builtin',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'test-model') : 'test-model',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => $this->modelContent ?? 'Automatic built-in test answer.'],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        });

        return (new App($config, $this->agent, null, null, $http))->create();
    }

    /**
     * @param list<string> $trustedProxies
     */
    private function switchApp(bool $aiEnabled = true, bool $mcpEnabled = true, array $trustedProxies = []): void
    {
        $this->config = $this->testConfig($aiEnabled, $mcpEnabled, $trustedProxies);
        $this->app = $this->makeApp($this->config);
    }

    private function pdo(): \PDO
    {
        return (new Database($this->config))->pdo();
    }

    /**
     * @return array{id: string, username: string, role: string, cookie: string, csrf: string}
     */
    private function createUserAndLogin(string $username, string $role): array
    {
        $created = $this->adminRequest('POST', '/api/v2/users', [
            'username' => $username,
            'role' => $role,
            'password' => self::OTHER_PASSWORD,
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $login = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => self::OTHER_PASSWORD,
        ], '', '');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $row = $this->pdo()->query(
            "SELECT id, username, role FROM users WHERE username = '" . $username . "'"
        )->fetch();

        return [
            'id' => (string) $row['id'],
            'username' => (string) $row['username'],
            'role' => (string) $row['role'],
            'cookie' => $this->cookie($login),
            'csrf' => (string) $this->json($login)['csrf_token'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createLab(string $name): array
    {
        $response = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => $name,
            'description' => '',
            'networks' => [],
            'nodes' => [],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data'];
    }

    private function grantLabRead(string $labId, string $userId): void
    {
        $statement = $this->pdo()->prepare(
            'INSERT INTO permissions (lab_id, user_id, role, created_at) VALUES (:lab, :user, :role, :created)'
        );
        $statement->execute([
            ':lab' => $labId,
            ':user' => $userId,
            ':role' => 'user',
            ':created' => time(),
        ]);
    }

    public function testSignedInNonAdminUsesBuiltinReadOnlyWithoutManualTokenAndStaysSameUserScoped(): void
    {
        $viewer = $this->createUserAndLogin('viewer-ai', 'user');
        $sharedLab = $this->createLab('Shared Read Lab');
        $privateLab = $this->createLab('Private Read Lab');
        $sharedLabId = (string) $sharedLab['id'];
        $sharedRevision = (int) $sharedLab['revision'];
        $privateLabId = (string) $privateLab['id'];
        $privateRevision = (int) $privateLab['revision'];
        $this->grantLabRead($sharedLabId, $viewer['id']);

        $save = $this->requestWithSession('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
        ], $viewer['cookie'], $viewer['csrf']);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertFalse($this->json($save)['data']['configured']['mcp_token']);

        // Settings advertise the known automatic mode before use without
        // issuing or returning any credential.
        $beforeUse = $this->requestWithSession('GET', '/api/v2/ai/settings', [], $viewer['cookie'], $viewer['csrf']);
        self::assertSame(200, $beforeUse->getStatusCode(), (string) $beforeUse->getBody());
        $beforeData = $this->json($beforeUse)['data'];
        self::assertTrue($beforeData['mcp_auth']['builtin_read_only_automatic']);
        self::assertTrue($beforeData['mcp_auth']['automatic_read_only_active']);
        self::assertFalse($beforeData['mcp_auth']['manual_token_configured']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertStringNotContainsString('tl_ai_', (string) $beforeUse->getBody());

        $this->httpRequests = [];
        $mcpTest = $this->requestWithSession('POST', '/api/v2/ai/test', ['target' => 'mcp'], $viewer['cookie'], $viewer['csrf']);
        self::assertSame(200, $mcpTest->getStatusCode(), 'signed-in user must use the automatic built-in read-only credential: ' . (string) $mcpTest->getBody());
        self::assertSame([], $this->httpRequests, 'built-in automatic MCP test must stay in-process');

        $stateResponse = $this->requestWithSession('GET', '/api/v2/ai/settings', [], $viewer['cookie'], $viewer['csrf']);
        $state = $this->json($stateResponse)['data'];
        self::assertTrue($state['mcp_auth']['builtin_read_only_automatic']);
        self::assertTrue($state['mcp_auth']['automatic_read_only_active']);
        self::assertFalse($state['configured']['mcp_token']);

        $tokens = $this->requestWithSession('GET', '/api/v2/system/tokens', [], $viewer['cookie'], $viewer['csrf']);
        self::assertSame(200, $tokens->getStatusCode(), (string) $tokens->getBody());
        self::assertSame([], $this->json($tokens)['data']);

        $pdo = $this->pdo();
        $rows = $pdo->query('SELECT id, user_id, session_id_hash, token_hash, scopes, expires_at FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $rows);
        $internalId = (string) $rows[0]['id'];
        self::assertSame($viewer['id'], (string) $rows[0]['user_id']);
        self::assertSame('read', (string) $rows[0]['scopes']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $rows[0]['token_hash']);
        self::assertStringNotContainsString('tl_', json_encode($rows, JSON_THROW_ON_ERROR));
        $savedBody = (string) $save->getBody() . (string) $mcpTest->getBody() . (string) $stateResponse->getBody();
        self::assertStringNotContainsString('tl_ai_', $savedBody);

        $this->httpRequests = [];
        $secondTest = $this->requestWithSession('POST', '/api/v2/ai/test', ['target' => 'mcp'], $viewer['cookie'], $viewer['csrf']);
        self::assertSame(200, $secondTest->getStatusCode(), (string) $secondTest->getBody());
        $afterSecond = $pdo->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $afterSecond, 'repeated use must reuse at most one automatic credential per session');
        self::assertSame($internalId, (string) $afterSecond[0]['id']);

        $this->httpRequests = [];
        $chat = $this->requestWithSession('POST', '/api/v2/labs/' . $sharedLabId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $sharedRevision,
        ], $viewer['cookie'], $viewer['csrf']);
        self::assertSame(200, $chat->getStatusCode(), (string) $chat->getBody());
        self::assertCount(1, $this->httpRequests, 'assistant chat should only make the keyless model HTTP request');
        $modelRequest = $this->httpRequest(0);
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $modelRequest['url']);
        self::assertArrayNotHasKey('Authorization', $modelRequest['headers']);
        $chatBody = (string) $chat->getBody();
        self::assertStringNotContainsString('tl_ai_', $chatBody);
        self::assertStringNotContainsString('tl_ai_', (string) $modelRequest['body']);

        $afterChat = $pdo->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $afterChat);
        self::assertSame($internalId, (string) $afterChat[0]['id']);
        $auditRows = $pdo->query("SELECT action, target, result, details_json FROM audit_log WHERE user_id = '" . $viewer['id'] . "'")->fetchAll();
        foreach ($auditRows as $row) {
            self::assertStringNotContainsString('tl_ai_', json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        // Inner REST RBAC still applies: the viewer cannot read an unshared lab.
        $this->httpRequests = [];
        $denied = $this->requestWithSession('POST', '/api/v2/labs/' . $privateLabId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $privateRevision,
        ], $viewer['cookie'], $viewer['csrf']);
        self::assertNotSame(200, $denied->getStatusCode());
        self::assertSame([], $this->httpRequests, 'denied lab evidence must not reach the model');
    }

    public function testManualTokenRetentionRevocationClearRemoteAndWritePathsDoNotUseAutomaticFallback(): void
    {
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $created = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'manual-builtin-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $manual = $this->json($created)['data'];
        $manualToken = (string) $manual['token'];
        $manualId = (string) $manual['id'];

        $saveManual = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $manualToken]);
        self::assertSame(200, $saveManual->getStatusCode(), (string) $saveManual->getBody());
        self::assertTrue($this->json($saveManual)['data']['configured']['mcp_token']);
        $manualTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $manualTest->getStatusCode(), (string) $manualTest->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Blank input keeps the stored manual key; no automatic credential is
        // issued while a manual token is used.
        $blank = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => '']);
        self::assertSame(200, $blank->getStatusCode(), (string) $blank->getBody());
        self::assertTrue($this->json($blank)['data']['configured']['mcp_token']);
        $blankTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $blankTest->getStatusCode(), (string) $blankTest->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Explicitly stored invalid/revoked token is rejected, never bypassed
        // by falling back to the automatic credential.
        self::assertSame(200, $this->adminRequest('DELETE', '/api/v2/system/tokens/' . $manualId)->getStatusCode());
        $this->httpRequests = [];
        $revoked = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(422, $revoked->getStatusCode(), (string) $revoked->getBody());
        self::assertStringContainsString('invalid, expired or revoked', (string) $this->json($revoked)['message']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Deliberate clear falls back to automatic read-only.
        $clear = $this->adminRequest('PUT', '/api/v2/ai/settings', ['clear_mcp_token' => true]);
        self::assertSame(200, $clear->getStatusCode(), (string) $clear->getBody());
        self::assertFalse($this->json($clear)['data']['configured']['mcp_token']);
        $autoTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $autoTest->getStatusCode(), (string) $autoTest->getBody());
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertSame([], $this->httpRequests);

        // Saving a new manual token clears the automatic session row.
        $manual2 = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'manual-builtin-read-2',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $manual2->getStatusCode(), (string) $manual2->getBody());
        $saveManual2 = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_token' => (string) $this->json($manual2)['data']['token'],
        ]);
        self::assertSame(200, $saveManual2->getStatusCode(), (string) $saveManual2->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Remote MCP never uses automatic credentials and still requires its
        // own manually supplied token.
        $toRemote = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_server' => 'peer']);
        self::assertSame(200, $toRemote->getStatusCode(), (string) $toRemote->getBody());
        self::assertFalse($this->json($toRemote)['data']['configured']['mcp_token']);
        $this->httpRequests = [];
        $remoteMissing = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $remoteMissing->getStatusCode(), (string) $remoteMissing->getBody());
        self::assertStringContainsString('No MCP API token', (string) $this->json($remoteMissing)['message']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        $remoteToken = 'remote-manual-bearer-secret';
        $saveRemote = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $remoteToken]);
        self::assertSame(200, $saveRemote->getStatusCode(), (string) $saveRemote->getBody());
        $this->httpRequests = [];
        $remoteTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $remoteTest->getStatusCode(), (string) $remoteTest->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame(self::REMOTE_MCP_URL, $this->httpRequest(0)['url']);
        self::assertSame('Bearer ' . $remoteToken, $this->httpRequest(0)['headers']['Authorization'] ?? null);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Write/generation/fault paths stay on the manual read+write token and
        // must not be authenticated by the automatic read-only fallback.
        $backBuiltin = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_server' => 'builtin']);
        self::assertSame(200, $backBuiltin->getStatusCode(), (string) $backBuiltin->getBody());
        $this->httpRequests = [];
        $generation = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Topic: test lab']],
        ]);
        self::assertSame(409, $generation->getStatusCode(), (string) $generation->getBody());
        self::assertStringContainsString('No MCP API token', (string) $this->json($generation)['message']);
        $faultOptions = $this->adminRequest('GET', '/api/v2/labs/lab1/ai/faults/options');
        self::assertSame(409, $faultOptions->getStatusCode(), (string) $faultOptions->getBody());
        self::assertStringContainsString('No MCP API token', (string) $this->json($faultOptions)['message']);
        $faultPreview = $this->adminRequest('POST', '/api/v2/labs/lab1/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
        ]);
        self::assertSame(409, $faultPreview->getStatusCode(), (string) $faultPreview->getBody());
        self::assertStringContainsString('No MCP API token', (string) $this->json($faultPreview)['message']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        $writeOnly = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'write-only-manual',
            'scopes' => ['write'],
        ]);
        self::assertSame(201, $writeOnly->getStatusCode(), (string) $writeOnly->getBody());
        $writeAttempt = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_token' => (string) $this->json($writeOnly)['data']['token'],
        ]);
        self::assertSame(422, $writeAttempt->getStatusCode(), (string) $writeAttempt->getBody());
        self::assertStringContainsString('read scope', (string) $this->json($writeAttempt)['message']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
    }

    public function testAutomaticCredentialSessionLifecycleAndExternalRejection(): void
    {
        $tokens = new TokenService($this->pdo(), $this->config);
        $secretPath = $this->root . '/data/ai-secret.key';
        $secrets = new AiSecretBox($secretPath);
        $credential = new AiBuiltinMcpCredentialService($this->pdo(), $this->config, $tokens, $secrets);

        $firstTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $firstTest->getStatusCode(), (string) $firstTest->getBody());
        $rows = $this->pdo()->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $rows);
        $firstId = (string) $rows[0]['id'];
        $firstRaw = $credential->tokenForSession($this->adminId, $this->cookie);
        self::assertNotSame('', $firstRaw);
        self::assertStringNotContainsString($firstRaw, (string) $firstTest->getBody());
        self::assertStringNotContainsString($firstRaw, (string) $this->adminRequest('GET', '/api/v2/ai/settings')->getBody());
        self::assertSame($firstId, (string) $this->pdo()->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertNull($tokens->authenticate($firstRaw), 'internal token must not authenticate as a public API token');
        $internal = $tokens->authenticate($firstRaw, true);
        self::assertIsArray($internal);
        self::assertSame($this->adminId, (string) $internal['user']['id']);
        self::assertSame(['read'], $internal['scopes']);

        // Partial unique database constraint and schema allow only one row per session.
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // The raw internal credential is rejected by public/network `/mcp` and
        // ordinary bearer REST routes.
        $mcpPublic = $this->rawRequestWithHeaders(
            'POST',
            '/mcp',
            '',
            [],
            ['Authorization' => 'Bearer ' . $firstRaw, 'Host' => 'localhost', 'Content-Type' => 'application/json'],
        );
        self::assertSame(401, $mcpPublic->getStatusCode(), (string) $mcpPublic->getBody());
        $restBearer = $this->rawRequestWithHeaders(
            'GET',
            '/api/v2/labs',
            '',
            [],
            ['Authorization' => 'Bearer ' . $firstRaw],
        );
        self::assertSame(401, $restBearer->getStatusCode(), (string) $restBearer->getBody());
        $meBearer = $this->rawRequestWithHeaders(
            'GET',
            '/api/v2/auth/me',
            '',
            [],
            ['Authorization' => 'Bearer ' . $firstRaw],
        );
        self::assertSame(401, $meBearer->getStatusCode(), (string) $meBearer->getBody());

        // Two sessions get at most one distinct automatic credential each.
        $secondLogin = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'admin',
            'password' => self::PASSWORD,
        ], '', '');
        self::assertSame(200, $secondLogin->getStatusCode(), (string) $secondLogin->getBody());
        $secondCookie = $this->cookie($secondLogin);
        $secondCsrf = (string) $this->json($secondLogin)['csrf_token'];
        $secondTest = $this->requestWithSession('POST', '/api/v2/ai/test', ['target' => 'mcp'], $secondCookie, $secondCsrf);
        self::assertSame(200, $secondTest->getStatusCode(), (string) $secondTest->getBody());
        self::assertSame(2, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        $secondRaw = $credential->tokenForSession($this->adminId, $secondCookie);
        self::assertNotSame($firstRaw, $secondRaw);
        $repeatFirst = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $repeatFirst->getStatusCode(), (string) $repeatFirst->getBody());
        self::assertSame(2, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Logout removes that session's automatic credential and invalidates it.
        $logoutSecond = $this->requestWithSession('POST', '/api/v2/auth/logout', [], $secondCookie, $secondCsrf);
        self::assertSame(200, $logoutSecond->getStatusCode(), (string) $logoutSecond->getBody());
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertNull($tokens->authenticate($secondRaw, true));
        self::assertNotNull($tokens->authenticate($firstRaw, true));

        // Password change purges internal credentials for the surviving
        // session; the old raw token cannot be reused and reissue rotates it.
        $newPassword = 'Teralab-Admin-2026-New!';
        $change = $this->adminRequest('POST', '/api/v2/auth/password', [
            'current_password' => self::PASSWORD,
            'new_password' => $newPassword,
        ]);
        self::assertSame(200, $change->getStatusCode(), (string) $change->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertNull($tokens->authenticate($firstRaw, true));
        $afterChangeTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $afterChangeTest->getStatusCode(), (string) $afterChangeTest->getBody());
        $afterChangeRows = $this->pdo()->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $afterChangeRows);
        self::assertNotSame($firstId, (string) $afterChangeRows[0]['id']);
        $rotatedRaw = $credential->tokenForSession($this->adminId, $this->cookie);
        self::assertNotSame($firstRaw, $rotatedRaw);
        self::assertNull($tokens->authenticate($firstRaw, true));

        // Inactive sessions stop both MCP auth and automatic reissue.
        $sessionHash = hash('sha256', $this->cookie);
        $statement = $this->pdo()->prepare('UPDATE sessions SET last_seen_at = :old WHERE id_hash = :hash');
        $statement->execute([':old' => time() - 200000, ':hash' => $sessionHash]);
        self::assertNull($tokens->authenticate($rotatedRaw, true));
        $inactiveAttempt = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(401, $inactiveAttempt->getStatusCode(), (string) $inactiveAttempt->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
    }

    public function testAdminSessionRevocationPasswordResetAndExpiryInvalidateAutomaticCredentials(): void
    {
        $tokens = new TokenService($this->pdo(), $this->config);
        $credential = new AiBuiltinMcpCredentialService(
            $this->pdo(),
            $this->config,
            $tokens,
            new AiSecretBox($this->root . '/data/ai-secret.key'),
        );

        $initial = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $initial->getStatusCode(), (string) $initial->getBody());
        $rows = $this->pdo()->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $rows);
        $initialId = (string) $rows[0]['id'];
        $initialRaw = $credential->tokenForSession($this->adminId, $this->cookie);
        self::assertNotNull($tokens->authenticate($initialRaw, true));

        // Expired rows cannot authenticate and are safely replaced with a
        // rotated credential on the next authorized use.
        $expire = $this->pdo()->prepare('UPDATE ai_builtin_mcp_tokens SET expires_at = :past WHERE id = :id');
        $expire->execute([':past' => time() - 5, ':id' => $initialId]);
        self::assertNull($tokens->authenticate($initialRaw, true));
        $reissued = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $reissued->getStatusCode(), (string) $reissued->getBody());
        $reissuedRows = $this->pdo()->query('SELECT id FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $reissuedRows);
        self::assertNotSame($initialId, (string) $reissuedRows[0]['id']);
        $reissuedRaw = $credential->tokenForSession($this->adminId, $this->cookie);
        self::assertNotSame($initialRaw, $reissuedRaw);
        self::assertNull($tokens->authenticate($initialRaw, true));
        self::assertNotNull($tokens->authenticate($reissuedRaw, true));

        // Administrator session revocation deletes the session and its
        // internal credential immediately, with no outbound retry.
        $revoked = $this->adminRequest('POST', '/api/v2/users/' . $this->adminId . '/sessions/revoke');
        self::assertSame(200, $revoked->getStatusCode(), (string) $revoked->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertNull($tokens->authenticate($reissuedRaw, true));
        $this->httpRequests = [];
        $afterRevoke = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(401, $afterRevoke->getStatusCode(), (string) $afterRevoke->getBody());
        self::assertSame([], $this->httpRequests);

        // Administrator password reset removes every session and credential.
        $relogin = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'admin',
            'password' => self::PASSWORD,
        ], '', '');
        self::assertSame(200, $relogin->getStatusCode(), (string) $relogin->getBody());
        $cookie = $this->cookie($relogin);
        $csrf = (string) $this->json($relogin)['csrf_token'];
        $issue = $this->requestWithSession('POST', '/api/v2/ai/test', ['target' => 'mcp'], $cookie, $csrf);
        self::assertSame(200, $issue->getStatusCode(), (string) $issue->getBody());
        $rawBeforeReset = $credential->tokenForSession($this->adminId, $cookie);
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        $reset = $this->requestWithSession(
            'POST',
            '/api/v2/users/' . $this->adminId . '/password',
            ['password' => 'Teralab-Reset-Password-2026!'],
            $cookie,
            $csrf,
        );
        self::assertSame(200, $reset->getStatusCode(), (string) $reset->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertNull($tokens->authenticate($rawBeforeReset, true));
        $this->httpRequests = [];
        $afterReset = $this->requestWithSession('POST', '/api/v2/ai/test', ['target' => 'mcp'], $cookie, $csrf);
        self::assertSame(401, $afterReset->getStatusCode(), (string) $afterReset->getBody());
        self::assertSame([], $this->httpRequests);
    }

    public function testAutomaticMetadataHonorsEffectiveAiAndMcpGatesWithoutIssuingCredentials(): void
    {
        $this->switchApp(aiEnabled: false, mcpEnabled: true);
        $aiOff = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $aiOff->getStatusCode(), (string) $aiOff->getBody());
        $aiOffMeta = $this->json($aiOff)['data']['mcp_auth'];
        self::assertTrue($aiOffMeta['builtin_read_only_eligible']);
        self::assertFalse($aiOffMeta['builtin_read_only_automatic']);
        self::assertFalse($aiOffMeta['automatic_read_only_active']);
        self::assertFalse($aiOffMeta['manual_token_configured']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        $disabledAttempt = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $disabledAttempt->getStatusCode(), (string) $disabledAttempt->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        $enabled = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => true]);
        self::assertSame(200, $enabled->getStatusCode(), (string) $enabled->getBody());
        $aiOn = $this->adminRequest('GET', '/api/v2/ai/settings');
        $aiOnMeta = $this->json($aiOn)['data']['mcp_auth'];
        self::assertTrue($aiOnMeta['builtin_read_only_eligible']);
        self::assertTrue($aiOnMeta['builtin_read_only_automatic']);
        self::assertTrue($aiOnMeta['automatic_read_only_active']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        $disabledAgain = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => false]);
        self::assertSame(200, $disabledAgain->getStatusCode(), (string) $disabledAgain->getBody());
        $aiOffAgain = $this->adminRequest('GET', '/api/v2/ai/settings');
        $aiOffAgainMeta = $this->json($aiOffAgain)['data']['mcp_auth'];
        self::assertTrue($aiOffAgainMeta['builtin_read_only_eligible']);
        self::assertFalse($aiOffAgainMeta['builtin_read_only_automatic']);
        self::assertFalse($aiOffAgainMeta['automatic_read_only_active']);

        // MCP disabled independently suppresses effective availability/active
        // while retaining stable built-in selection eligibility.
        $this->pdo()->exec("DELETE FROM settings WHERE key = 'ai_enabled'");
        $this->switchApp(aiEnabled: true, mcpEnabled: false);
        $mcpOff = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $mcpOff->getStatusCode(), (string) $mcpOff->getBody());
        $mcpOffMeta = $this->json($mcpOff)['data']['mcp_auth'];
        self::assertTrue($mcpOffMeta['builtin_read_only_eligible']);
        self::assertFalse($mcpOffMeta['builtin_read_only_automatic']);
        self::assertFalse($mcpOffMeta['automatic_read_only_active']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        $mcpDisabledAttempt = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $mcpDisabledAttempt->getStatusCode(), (string) $mcpDisabledAttempt->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
    }

    public function testGuestAnonymousBearerAndDisabledFeaturesNeverIssueAutomaticCredentials(): void
    {
        // Disabled MCP / AI gates return before issuance.
        $this->switchApp(aiEnabled: true, mcpEnabled: false);
        $mcpOff = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $mcpOff->getStatusCode(), (string) $mcpOff->getBody());
        self::assertStringContainsString('MCP is disabled', (string) $this->json($mcpOff)['message']);
        $this->switchApp(aiEnabled: false, mcpEnabled: true);
        $aiOff = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $aiOff->getStatusCode(), (string) $aiOff->getBody());
        self::assertStringContainsString('disabled', (string) $this->json($aiOff)['message']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        $this->switchApp(aiEnabled: true, mcpEnabled: true);

        // Guest sessions have no automatic credential and no token is created.
        $demo = $this->adminRequest('PUT', '/api/v2/system/settings', ['demo_enabled' => 1]);
        self::assertSame(200, $demo->getStatusCode(), (string) $demo->getBody());
        $guestLogin = $this->requestWithSession('POST', '/api/v2/auth/guest', [], '', '');
        self::assertSame(200, $guestLogin->getStatusCode(), (string) $guestLogin->getBody());
        $guestCookie = $this->cookie($guestLogin);
        $guestCsrf = (string) $this->json($guestLogin)['csrf_token'];
        $guestState = $this->requestWithSession('GET', '/api/v2/ai/settings', [], $guestCookie, $guestCsrf);
        self::assertSame(200, $guestState->getStatusCode(), (string) $guestState->getBody());
        self::assertFalse($this->json($guestState)['data']['mcp_auth']['builtin_read_only_automatic']);
        $guestAttempt = $this->requestWithSession('POST', '/api/v2/ai/test', ['target' => 'mcp'], $guestCookie, $guestCsrf);
        self::assertSame(409, $guestAttempt->getStatusCode(), (string) $guestAttempt->getBody());
        self::assertStringContainsString('guest', strtolower((string) $this->json($guestAttempt)['message']));
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());

        // Anonymous and bearer requests have no browser identity and issue nothing.
        $anonymous = $this->rawRequestWithHeaders('POST', '/api/v2/ai/test', '{"target":"mcp"}', [], []);
        self::assertSame(401, $anonymous->getStatusCode(), (string) $anonymous->getBody());
        $tokenResponse = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'bearer-no-browser',
            'scopes' => ['read', 'write'],
        ]);
        self::assertSame(201, $tokenResponse->getStatusCode(), (string) $tokenResponse->getBody());
        $bearer = (string) $this->json($tokenResponse)['data']['token'];
        $bearerAttempt = $this->rawRequestWithHeaders(
            'POST',
            '/api/v2/ai/test',
            '{"target":"mcp"}',
            [],
            ['Authorization' => 'Bearer ' . $bearer],
        );
        self::assertSame(401, $bearerAttempt->getStatusCode(), (string) $bearerAttempt->getBody());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
        self::assertSame([], $this->httpRequests);
    }

    public function testKeylessModelRequestsOmitAuthorizationAndManualKeyRetentionClearAndSwitchWork(): void
    {
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertFalse($this->json($save)['data']['configured']['provider_api_key']);

        $this->httpRequests = [];
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'local']);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame('GET', $this->httpRequest(0)['method']);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        self::assertStringNotContainsString('Bearer', json_encode($this->httpRequest(0)['headers'], JSON_THROW_ON_ERROR));

        $this->httpRequests = [];
        $modelTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $modelTest->getStatusCode(), (string) $modelTest->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame('POST', $this->httpRequest(0)['method']);
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $this->httpRequest(0)['url']);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        self::assertStringNotContainsString('Bearer', (string) $modelTest->getBody());

        // Assistant inference keyless, using manual read token only for MCP.
        $lab = $this->createLab('Keyless Provider Lab');
        $manual = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'keyless-manual-mcp',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $manual->getStatusCode(), (string) $manual->getBody());
        $saveToken = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_token' => (string) $this->json($manual)['data']['token'],
        ]);
        self::assertSame(200, $saveToken->getStatusCode(), (string) $saveToken->getBody());
        $this->httpRequests = [];
        $assistant = $this->adminRequest('POST', '/api/v2/labs/' . (string) $lab['id'] . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => (int) $lab['revision'],
        ]);
        self::assertSame(200, $assistant->getStatusCode(), (string) $assistant->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);

        // Store a key, keep it on blank input, then explicitly clear it.
        $firstKey = 'sk-keyless-test-key-123';
        $withKey = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider_api_key' => $firstKey]);
        self::assertSame(200, $withKey->getStatusCode(), (string) $withKey->getBody());
        self::assertTrue($this->json($withKey)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $keyedTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $keyedTest->getStatusCode(), (string) $keyedTest->getBody());
        self::assertSame('Bearer ' . $firstKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        $blankKey = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider_api_key' => '']);
        self::assertSame(200, $blankKey->getStatusCode(), (string) $blankKey->getBody());
        self::assertTrue($this->json($blankKey)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $retainedTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $retainedTest->getStatusCode(), (string) $retainedTest->getBody());
        self::assertSame('Bearer ' . $firstKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        $cleared = $this->adminRequest('PUT', '/api/v2/ai/settings', ['clear_provider_api_key' => true]);
        self::assertSame(200, $cleared->getStatusCode(), (string) $cleared->getBody());
        self::assertFalse($this->json($cleared)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $clearTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $clearTest->getStatusCode(), (string) $clearTest->getBody());
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        $this->httpRequests = [];
        $clearDiscovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'local', 'api_key' => '']);
        self::assertSame(200, $clearDiscovery->getStatusCode(), (string) $clearDiscovery->getBody());
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);

        // Switching targets still clears the old key and never sends it to the
        // new endpoint.
        $saveAgain = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider_api_key' => $firstKey]);
        self::assertSame(200, $saveAgain->getStatusCode(), (string) $saveAgain->getBody());
        $switch = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider' => 'alt']);
        self::assertSame(200, $switch->getStatusCode(), (string) $switch->getBody());
        self::assertFalse($this->json($switch)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $altTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $altTest->getStatusCode(), (string) $altTest->getBody());
        self::assertSame('https://alt.example/v1/chat/completions', $this->httpRequest(0)['url']);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        self::assertStringNotContainsString($firstKey, (string) $altTest->getBody());
        self::assertStringNotContainsString($firstKey, json_encode($this->httpRequest(0), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function testBuiltinManualTokenWorksForNonLoopbackPlainHttpAndAuditsBrowserIp(): void
    {
        $createdToken = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'plain-http-manual-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $createdToken->getStatusCode(), (string) $createdToken->getBody());
        $manualToken = (string) $this->json($createdToken)['data']['token'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $manualToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $lab = $this->createLab('Plain HTTP Manual Lab');
        $plainServer = ['REMOTE_ADDR' => '203.0.113.10'];

        $this->httpRequests = [];
        $test = $this->requestWithSession(
            'POST',
            '/api/v2/ai/test',
            ['target' => 'mcp'],
            $this->cookie,
            $this->csrf,
            $plainServer,
        );
        self::assertSame(200, $test->getStatusCode(), 'valid manual built-in MCP token must not be rejected by public transport checks from the in-process call: ' . (string) $test->getBody());
        self::assertSame([], $this->httpRequests);

        $chat = $this->requestWithSession(
            'POST',
            '/api/v2/labs/' . (string) $lab['id'] . '/ai/assistant',
            ['action' => 'explain_topology', 'revision' => (int) $lab['revision']],
            $this->cookie,
            $this->csrf,
            $plainServer,
        );
        self::assertSame(200, $chat->getStatusCode(), (string) $chat->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);

        $rows = $this->pdo()->query(
            "SELECT ip, details_json FROM audit_log WHERE action = 'mcp.tool' ORDER BY rowid"
        )->fetchAll();
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertSame('203.0.113.10', (string) $row['ip']);
            $details = json_decode((string) $row['details_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('success', $details['outcome']);
            self::assertContains($details['tool'], ['list_labs', 'get_lab', 'get_lab_topology']);
        }
        $aiTestAudit = $this->pdo()->query("SELECT ip FROM audit_log WHERE action = 'ai.test'")->fetchAll();
        self::assertNotEmpty($aiTestAudit);
        self::assertSame('203.0.113.10', (string) $aiTestAudit[0]['ip']);
        self::assertStringNotContainsString($manualToken, (string) $test->getBody() . (string) $chat->getBody());
    }

    public function testAutomaticBuiltinExplainTopologyWorksForNonLoopbackPlainHttpWithBrowserIp(): void
    {
        $lab = $this->createLab('Plain HTTP Auto Lab');
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertFalse($this->json($save)['data']['configured']['mcp_token']);

        $this->httpRequests = [];
        $chat = $this->requestWithSession(
            'POST',
            '/api/v2/labs/' . (string) $lab['id'] . '/ai/assistant',
            ['action' => 'explain_topology', 'revision' => (int) $lab['revision']],
            $this->cookie,
            $this->csrf,
            ['REMOTE_ADDR' => '203.0.113.20'],
        );
        self::assertSame(200, $chat->getStatusCode(), (string) $chat->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        $rows = $this->pdo()->query(
            "SELECT ip, details_json FROM audit_log WHERE action = 'mcp.tool' ORDER BY rowid"
        )->fetchAll();
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertSame('203.0.113.20', (string) $row['ip']);
        }
        $internal = $this->pdo()->query('SELECT scopes FROM ai_builtin_mcp_tokens')->fetchAll();
        self::assertCount(1, $internal);
        self::assertSame('read', (string) $internal[0]['scopes']);
        $assistantAudit = $this->pdo()->query("SELECT ip FROM audit_log WHERE action = 'ai.assistant'")->fetchAll();
        self::assertNotEmpty($assistantAudit);
        self::assertSame('203.0.113.20', (string) $assistantAudit[0]['ip']);
    }

    public function testUntrustedProxyHeadersDoNotBypassExternalMcpOrSpoofInternalClientIp(): void
    {
        $createdToken = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'untrusted-proxy-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $createdToken->getStatusCode(), (string) $createdToken->getBody());
        $manualToken = (string) $this->json($createdToken)['data']['token'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $manualToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $untrustedServer = [
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.30',
        ];
        $test = $this->requestWithSession(
            'POST',
            '/api/v2/ai/test',
            ['target' => 'mcp'],
            $this->cookie,
            $this->csrf,
            $untrustedServer,
            ['X-TeraLab-Internal-Mcp' => '1', 'X-Internal-Mcp' => '1'],
        );
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $rows = $this->pdo()->query("SELECT ip, details_json FROM audit_log WHERE action = 'mcp.tool'")->fetchAll();
        self::assertNotEmpty($rows);
        self::assertSame('198.51.100.7', (string) $rows[0]['ip'], 'untrusted forwarded headers must not spoof the client address');

        // The same spoofed headers and a legitimate bearer token still cannot
        // make public /mcp accept non-loopback plain HTTP.
        $publicBody = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ]],
        ], JSON_THROW_ON_ERROR);
        $public = $this->rawRequestWithHeaders(
            'POST',
            '/mcp',
            $publicBody,
            [],
            [
                'Host' => 'localhost',
                'Authorization' => 'Bearer ' . $manualToken,
                'Accept' => 'application/json, text/event-stream',
                'MCP-Protocol-Version' => '2026-07-28',
                'Mcp-Method' => 'tools/list',
                'X-Forwarded-Proto' => 'https',
                'X-TeraLab-Internal-Mcp' => '1',
            ],
            true,
            ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '203.0.113.30'],
        );
        self::assertSame(403, $public->getStatusCode(), (string) $public->getBody());
        self::assertStringContainsString('MCP requires HTTPS except on loopback development addresses.', (string) $public->getBody());
    }

    public function testTrustedProxyClientIpAndSecureStateCarryIntoInternalMcpAudit(): void
    {
        $this->switchApp(aiEnabled: true, mcpEnabled: true, trustedProxies: ['10.0.0.5/32']);
        $createdToken = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'trusted-proxy-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $createdToken->getStatusCode(), (string) $createdToken->getBody());
        $manualToken = (string) $this->json($createdToken)['data']['token'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $manualToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $test = $this->requestWithSession(
            'POST',
            '/api/v2/ai/test',
            ['target' => 'mcp'],
            $this->cookie,
            $this->csrf,
            [
                'REMOTE_ADDR' => '10.0.0.5',
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_X_FORWARDED_FOR' => '203.0.113.40',
            ],
        );
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $rows = $this->pdo()->query("SELECT ip, details_json FROM audit_log WHERE action = 'mcp.tool'")->fetchAll();
        self::assertNotEmpty($rows);
        self::assertSame('203.0.113.40', (string) $rows[0]['ip']);
    }

    public function testBuiltinProjectWorkflowInternalDispatchStillRequiresManualWriteTokenUnderPlainHttp(): void
    {
        $createdToken = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'plain-http-rw',
            'scopes' => ['read', 'write'],
        ]);
        self::assertSame(201, $createdToken->getStatusCode(), (string) $createdToken->getBody());
        $manualToken = (string) $this->json($createdToken)['data']['token'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $manualToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->modelContent = json_encode([
            'type' => 'question',
            'question' => 'Which protocol should the lab focus on?',
        ], JSON_THROW_ON_ERROR);
        $plainServer = ['REMOTE_ADDR' => '203.0.113.50'];
        $this->httpRequests = [];
        $generation = $this->requestWithSession(
            'POST',
            '/api/v2/ai/generate/chat',
            ['messages' => [['role' => 'user', 'content' => 'Topic: routed lab. Type: routers. Difficulty: beginner. Scale: small.']]],
            $this->cookie,
            $this->csrf,
            $plainServer,
        );
        self::assertSame(200, $generation->getStatusCode(), (string) $generation->getBody());
        self::assertSame('question', $this->json($generation)['data']['type']);
        self::assertCount(1, $this->httpRequests);
        $mcpRows = $this->pdo()->query("SELECT ip FROM audit_log WHERE action = 'mcp.tool'")->fetchAll();
        self::assertNotEmpty($mcpRows);
        foreach ($mcpRows as $row) {
            self::assertSame('203.0.113.50', (string) $row['ip']);
        }

        $clear = $this->adminRequest('PUT', '/api/v2/ai/settings', ['clear_mcp_token' => true]);
        self::assertSame(200, $clear->getStatusCode(), (string) $clear->getBody());
        $this->httpRequests = [];
        $denied = $this->requestWithSession(
            'POST',
            '/api/v2/ai/generate/chat',
            ['messages' => [['role' => 'user', 'content' => 'Topic: routed lab. Type: routers. Difficulty: beginner. Scale: small.']]],
            $this->cookie,
            $this->csrf,
            $plainServer,
        );
        self::assertSame(409, $denied->getStatusCode(), (string) $denied->getBody());
        self::assertStringContainsString('No MCP API token', (string) $this->json($denied)['message']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_builtin_mcp_tokens')->fetchColumn());
    }

    public function testInternalInvocationRetainsMcpProtocolAuthAndNoHeaderSpoof(): void
    {
        $createdToken = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'internal-protocol-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $createdToken->getStatusCode(), (string) $createdToken->getBody());
        $manualToken = (string) $this->json($createdToken)['data']['token'];
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ]],
        ], JSON_THROW_ON_ERROR);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', ['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeader('Authorization', 'Bearer ' . $manualToken)
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('MCP-Protocol-Version', '2026-07-28')
            ->withHeader('Mcp-Method', 'tools/list')
            ->withBody((new StreamFactory())->createStream($body));
        /** @var McpEndpoint $endpoint */
        $endpoint = $this->app->getContainer()->get(McpEndpoint::class);
        $invocation = InternalMcpInvocation::builtinReadWorkflow('203.0.113.60', 'req-internal');

        $missingAuth = $endpoint->handleInternal($request->withoutHeader('Authorization'), $invocation);
        self::assertSame(401, $missingAuth->getStatusCode(), (string) $missingAuth->getBody());

        $missingProtocol = $endpoint->handleInternal($request->withoutHeader('MCP-Protocol-Version'), $invocation);
        self::assertSame(400, $missingProtocol->getStatusCode(), (string) $missingProtocol->getBody());
        self::assertSame(-32020, $this->json($missingProtocol)['error']['code'] ?? null);

        $ok = $endpoint->handleInternal($request, $invocation);
        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getBody());
        self::assertArrayHasKey('result', $this->json($ok));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function adminRequest(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->requestWithSession($method, $path, $body, $this->cookie, $this->csrf);
    }

    /**
     * @param array<string, mixed> $body
     */
    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $server
     * @param array<string, string> $extraHeaders
     */
    private function requestWithSession(
        string $method,
        string $path,
        array $body,
        string $cookie,
        string $csrf,
        array $server = [],
        array $extraHeaders = [],
    ): ResponseInterface {
        $headers = $extraHeaders;
        if ($csrf !== '') {
            $headers['X-CSRF-Token'] = $csrf;
        }
        $encoded = $body === [] && in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            ? ''
            : json_encode($body, JSON_THROW_ON_ERROR);

        return $this->rawRequestWithHeaders(
            $method,
            $path,
            $encoded,
            $cookie === '' ? [] : [Config::COOKIE_NAME => $cookie],
            $headers,
            $body !== [] || !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true),
            $server,
        );
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     */
    private function rawRequestWithHeaders(
        string $method,
        string $path,
        string $encoded,
        array $cookies = [],
        array $headers = [],
        bool $withJsonContentType = true,
        array $server = [],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server === []
            ? ['REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on']
            : $server);
        if ($cookies !== []) {
            $request = $request->withCookieParams($cookies);
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($withJsonContentType) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream($encoded));
        } elseif ($encoded !== '') {
            $request = $request->withBody((new StreamFactory())->createStream($encoded));
        }

        return $this->app->handle($request);
    }

    /**
     * @return array{method: string, url: string, headers: array<string, string>, body: string}
     */
    private function httpRequest(int $index): array
    {
        $request = $this->httpRequests[$index] ?? null;
        self::assertIsArray($request);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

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
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
