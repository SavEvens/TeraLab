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
use TeraLab\Api\Ai\AiHttpClient;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\SetupToken;

final class AiApiTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const VIEWER_PASSWORD = 'Teralab-Viewer-2026!';
    private const PROVIDER_URL = 'https://model.example/v1';
    private const READ_TOOLS = ['list_labs', 'get_lab', 'get_lab_topology', 'get_lab_runtime', 'get_node_status'];

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private AgentClient $agent;
    private string $cookie = '';
    private string $csrf = '';
    private string $adminId = '';
    /** @var array<string, bool> */
    private array $running = [];
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    /** @var \Closure(string, string, array<string, string>, string, int, int): array{status: int, body: string} */
    private \Closure $httpHandler;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-ai-api-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        file_put_contents(
            $this->configTemplatesDir() . '/vpcs.yaml',
            (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'),
        );
        $this->httpRequests = [];
        $this->httpHandler = function (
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
            $payload = json_decode($body, true);
            $answer = is_array($payload) && is_string($payload['model'] ?? null)
                ? 'Assistant answer for ' . $payload['model'] . '.'
                : 'OK';

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-test',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'unknown') : 'unknown',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => $answer],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        };
        $this->config = $this->testConfig();
        $this->installSetupToken($this->config);
        $this->agent = new AgentClient($this->config, function (string $method, string $path, array $payload): array {
            if ($path === '/v1/system/status') {
                return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":[]}}'];
            }
            if ($path === '/v1/lab.ensure') {
                return [200, '{"ok":true,"result":{"bridges":{"0":"tl-test-bridge-0"}}}'];
            }
            if ($path === '/v1/node.start') {
                $id = (string) ($payload['id'] ?? '');
                $this->running[$id] = true;

                return [200, json_encode(['ok' => true, 'result' => ['id' => $id, 'state' => 'running', 'ready' => true]], JSON_THROW_ON_ERROR)];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
                $id = (string) ($query['id'] ?? '');
                if (!isset($this->running[$id])) {
                    return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
                }

                return [200, json_encode(['ok' => true, 'result' => ['id' => $id, 'state' => 'running', 'ready' => true, 'usage' => ['cpu_percent' => 1]]], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/v1/node.stop' || $path === '/v1/node.wipe') {
                unset($this->running[(string) ($payload['id'] ?? '')]);

                return [200, '{"ok":true,"result":{"state":"ok"}}'];
            }
            if ($path === '/v1/lab.cleanup') {
                return [200, '{"ok":true,"result":{}}'];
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

    private function configTemplatesDir(): string
    {
        return $this->root . '/data/templates';
    }

    /**
     * @param list<string> $mcpDisabledTools
     * @param list<array<string, mixed>> $providers
     * @param list<array<string, mixed>> $mcpServers
     */
    private function testConfig(
        bool $mcpEnabled = true,
        bool $aiEnabled = true,
        array $mcpDisabledTools = [],
        array $providers = [],
        array $mcpServers = [],
        int $aiMaxContextBytes = 65536,
        int $aiMaxMessageBytes = 1024,
        ?int $aiMaxOutputTokens = 256,
    ): Config {
        if ($providers === []) {
            $providers = [
                ['id' => 'local', 'label' => 'Local test model', 'url' => self::PROVIDER_URL, 'models' => ['test-model']],
                ['id' => 'alt', 'label' => 'Alternate model', 'url' => 'https://alt.example/v1'],
            ];
        }
        if ($mcpServers === []) {
            $mcpServers = [
                ['id' => 'peer', 'label' => 'Peer MCP', 'url' => 'https://peer.example/mcp'],
            ];
        }

        return Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: $mcpEnabled,
            mcpAllowedHosts: ['localhost'],
            mcpDisabledTools: $mcpDisabledTools,
            aiEnabled: $aiEnabled,
            aiProviders: $providers,
            aiMcpServers: $mcpServers,
            aiRequestTimeout: 5,
            aiMaxContextBytes: $aiMaxContextBytes,
            aiMaxMessageBytes: $aiMaxMessageBytes,
            aiMaxOutputTokens: $aiMaxOutputTokens,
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
            return ($this->httpHandler)($method, $url, $headers, $body, $timeout, $maxBytes);
        });

        return (new App($config, $this->agent, null, null, $http))->create();
    }

    private function switchApp(Config $config): void
    {
        $this->config = $config;
        $this->app = $this->makeApp($config);
    }

    public function testSettingsPersistNonsecretsAndKeepSecretsWriteOnlyAndSessionScoped(): void
    {
        [$readToken, $readTokenId, $readTokenName] = $this->createToken('assistant-read', ['read']);
        $providerKey = 'sk-test-provider-secret-0123456789';
        $settingsResponse = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $settingsResponse->getStatusCode(), (string) $settingsResponse->getBody());
        $initial = $this->json($settingsResponse)['data'];
        self::assertTrue($initial['ai_enabled']);
        self::assertTrue($initial['mcp_enabled']);
        self::assertFalse($initial['configured']['mcp_token']);
        self::assertFalse($initial['configured']['provider_api_key']);
        self::assertSame('builtin', $initial['settings']['mcp_server']);
        self::assertSame('/mcp', $initial['settings']['mcp_server_url']);
        self::assertSame('Local test model', $initial['providers'][0]['label']);
        self::assertSame(['test-model'], $initial['providers'][0]['models']);
        self::assertSame(['Explain the lab topology', 'Suggest improvements to the network', 'Troubleshoot the topology'], array_column($initial['starter_actions'], 'label'));
        self::assertStringContainsString('excluded', $initial['context_notice']);

        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
            'provider_api_key' => $providerKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $savedBody = (string) $save->getBody();
        self::assertStringNotContainsString($readToken, $savedBody);
        self::assertStringNotContainsString($providerKey, $savedBody);
        $saved = $this->json($save)['data'];
        self::assertTrue($saved['configured']['mcp_token']);
        self::assertTrue($saved['configured']['provider_api_key']);
        self::assertSame('local', $saved['settings']['provider']);
        self::assertSame('test-model', $saved['settings']['model']);
        self::assertSame(self::PROVIDER_URL, $saved['settings']['endpoint']);
        self::assertTrue($saved['settings']['provider_endpoint_approved']);

        $readBack = $this->adminRequest('GET', '/api/v2/ai/settings');
        $readBody = (string) $readBack->getBody();
        self::assertStringNotContainsString($readToken, $readBody);
        self::assertStringNotContainsString($providerKey, $readBody);

        // Credentials are encrypted at rest and never stored in plaintext.
        $pdo = (new Database($this->config))->pdo();
        $secretRow = $pdo->query('SELECT mcp_token_enc, provider_api_key_enc FROM ai_session_secrets')->fetch();
        self::assertIsArray($secretRow);
        self::assertIsString($secretRow['mcp_token_enc']);
        self::assertIsString($secretRow['provider_api_key_enc']);
        self::assertStringNotContainsString($readToken, $secretRow['mcp_token_enc']);
        self::assertStringNotContainsString($providerKey, $secretRow['provider_api_key_enc']);
        $keyFile = $this->config->dataDir . '/ai-secret.key';
        self::assertFileExists($keyFile);
        self::assertSame(0600, fileperms($keyFile) & 0777);

        // The nonsecret preferences survive a new login; session credentials do not.
        $login = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'admin',
            'password' => self::PASSWORD,
        ], '', '');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $newCookie = $this->cookie($login);
        $newCsrf = (string) $this->json($login)['csrf_token'];
        $secondSettings = $this->requestWithSession('GET', '/api/v2/ai/settings', [], $newCookie, $newCsrf);
        $second = $this->json($secondSettings)['data'];
        self::assertSame('local', $second['settings']['provider']);
        self::assertSame('test-model', $second['settings']['model']);
        self::assertSame(self::PROVIDER_URL, $second['settings']['endpoint']);
        self::assertFalse($second['configured']['mcp_token']);
        self::assertFalse($second['configured']['provider_api_key']);

        // Store credentials for the second session too, then verify logout only
        // deletes the entry for the session that logged out.
        $this->requestWithSession('PUT', '/api/v2/ai/settings', [
            'mcp_token' => $readToken,
            'provider_api_key' => $providerKey,
        ], $newCookie, $newCsrf);
        self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM ai_session_secrets')->fetchColumn());
        $logout = $this->adminRequest('POST', '/api/v2/auth/logout');
        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());
        $remaining = (int) $pdo->query('SELECT COUNT(*) FROM ai_session_secrets')->fetchColumn();
        self::assertSame(1, $remaining, 'the other session secret row must remain until it logs out');

        // Clear flags remove the second session's credentials without echoing them.
        $clear = $this->requestWithSession('PUT', '/api/v2/ai/settings', [
            'clear_mcp_token' => true,
            'clear_provider_api_key' => true,
        ], $newCookie, $newCsrf);
        self::assertSame(200, $clear->getStatusCode(), (string) $clear->getBody());
        $cleared = $this->json($clear)['data'];
        self::assertFalse($cleared['configured']['mcp_token']);
        self::assertFalse($cleared['configured']['provider_api_key']);

        // No secret value appears in any audit row.
        foreach ($pdo->query('SELECT action, target, result, details_json FROM audit_log')->fetchAll() as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::assertStringNotContainsString($readToken, $encoded);
            self::assertStringNotContainsString($providerKey, $encoded);
        }
        unset($readTokenId, $readTokenName);
    }

    public function testProviderAndMcpAllowlistAndTokenOwnershipAreEnforced(): void
    {
        $unapproved = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'endpoint' => 'https://evil.example/v1',
            'model' => 'test-model',
        ]);
        self::assertSame(422, $unapproved->getStatusCode());
        self::assertStringContainsString('not approved', (string) $this->json($unapproved)['message']);

        $mismatch = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'alt',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
        ]);
        self::assertSame(422, $mismatch->getStatusCode());

        $badMcp = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_server' => 'no-such-server']);
        self::assertSame(422, $badMcp->getStatusCode());
        $badUrl = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'mcp_server_url' => 'https://evil.example/mcp',
        ]);
        self::assertSame(422, $badUrl->getStatusCode());

        // An approved remote MCP server can be selected.
        $peer = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
        ]);
        self::assertSame(200, $peer->getStatusCode(), (string) $peer->getBody());
        self::assertSame('https://peer.example/mcp', $this->json($peer)['data']['settings']['mcp_server_url']);

        // Built-in token ownership/scope checks apply when the built-in server is selected.
        $builtinAgain = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_server' => 'builtin']);
        self::assertSame(200, $builtinAgain->getStatusCode(), (string) $builtinAgain->getBody());
        self::assertSame('/mcp', $this->json($builtinAgain)['data']['settings']['mcp_server_url']);

        // Provider-only selection resolves the approved endpoint; an empty
        // endpoint clears the provider/endpoint pair.
        $providerOnly = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider' => 'alt']);
        self::assertSame(200, $providerOnly->getStatusCode(), (string) $providerOnly->getBody());
        self::assertSame('alt', $this->json($providerOnly)['data']['settings']['provider']);
        self::assertSame('https://alt.example/v1', $this->json($providerOnly)['data']['settings']['endpoint']);
        $clearedEndpoint = $this->adminRequest('PUT', '/api/v2/ai/settings', ['endpoint' => '']);
        self::assertSame(200, $clearedEndpoint->getStatusCode(), (string) $clearedEndpoint->getBody());
        self::assertSame('', $this->json($clearedEndpoint)['data']['settings']['provider']);
        self::assertSame('', $this->json($clearedEndpoint)['data']['settings']['endpoint']);

        // Create a second user with their own token; admin must not use it.
        $viewer = $this->adminRequest('POST', '/api/v2/users', [
            'username' => 'viewer',
            'role' => 'user',
            'password' => self::VIEWER_PASSWORD,
        ]);
        self::assertSame(201, $viewer->getStatusCode(), (string) $viewer->getBody());
        $login = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'viewer',
            'password' => self::VIEWER_PASSWORD,
        ], '', '');
        $viewerCookie = $this->cookie($login);
        $viewerCsrf = (string) $this->json($login)['csrf_token'];
        $viewerTokenCreate = $this->requestWithSession('POST', '/api/v2/system/tokens', [
            'name' => 'viewer-token',
            'scopes' => ['read'],
        ], $viewerCookie, $viewerCsrf);
        self::assertSame(201, $viewerTokenCreate->getStatusCode(), (string) $viewerTokenCreate->getBody());
        $viewerToken = (string) $this->json($viewerTokenCreate)['data']['token'];

        $foreign = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $viewerToken]);
        self::assertSame(403, $foreign->getStatusCode());
        self::assertStringContainsString('does not belong', (string) $this->json($foreign)['message']);
        self::assertStringNotContainsString($viewerToken, (string) $foreign->getBody());

        $invalid = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => 'tl_not-a-real-token']);
        self::assertSame(422, $invalid->getStatusCode());
        self::assertStringNotContainsString('tl_not-a-real-token', (string) $invalid->getBody());

        // A write-only token is refused for read-only assistant use.
        [$writeOnlyToken] = $this->createToken('write-only', ['write']);
        $writeOnly = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $writeOnlyToken]);
        self::assertSame(422, $writeOnly->getStatusCode());
        self::assertStringContainsString('read scope', (string) $this->json($writeOnly)['message']);

        // A read token for the admin is accepted.
        [$readToken] = $this->createToken('admin-read', ['read']);
        $accepted = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $readToken]);
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getBody());
        self::assertTrue($this->json($accepted)['data']['configured']['mcp_token']);
    }

    public function testConnectionTestsAreIndependentAndFailClearlyWithoutSecretLeakage(): void
    {
        $this->createLab('Connection Lab', []);
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $providerKey = 'sk-provider-connection-secret';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
            'provider_api_key' => $providerKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        // MCP test uses MCP only and never calls the model transport.
        $mcpTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $mcpTest->getStatusCode(), (string) $mcpTest->getBody());
        $mcpData = $this->json($mcpTest)['data'];
        self::assertTrue($mcpData['ok']);
        self::assertSame('mcp', $mcpData['target']);
        self::assertSame('builtin', $mcpData['mcp_server']);
        self::assertSame('list_labs', $mcpData['tool']);
        self::assertSame([], $this->httpRequests);
        self::assertStringNotContainsString($readToken, (string) $mcpTest->getBody());
        self::assertStringNotContainsString($providerKey, (string) $mcpTest->getBody());

        // Model test uses the model endpoint only and sends the key only as a header.
        $modelTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $modelTest->getStatusCode(), (string) $modelTest->getBody());
        $modelData = $this->json($modelTest)['data'];
        self::assertTrue($modelData['ok']);
        self::assertSame('local', $modelData['provider']);
        self::assertSame(self::PROVIDER_URL, $modelData['endpoint']);
        self::assertCount(1, $this->httpRequests);
        $request = $this->httpRequest(0);
        self::assertSame('POST', $request['method']);
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $request['url']);
        self::assertSame('Bearer ' . $providerKey, $request['headers']['Authorization'] ?? null);
        self::assertStringNotContainsString($providerKey, $request['body']);
        self::assertStringNotContainsString($readToken, $request['body']);
        self::assertStringNotContainsString($providerKey, (string) $modelTest->getBody());
        self::assertStringNotContainsString($readToken, (string) $modelTest->getBody());

        // A model failure is clear and exposes neither upstream body nor credentials.
        $this->httpHandler = function (
            string $method,
            string $url,
            array $headers,
            string $body,
            int $timeout,
            int $maxBytes,
        ): array {
            return ['status' => 500, 'body' => 'upstream leaked ' . $headers['Authorization']];
        };
        $failed = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(502, $failed->getStatusCode());
        $failedBody = (string) $failed->getBody();
        self::assertStringContainsString('rejected the request (HTTP 500)', $failedBody);
        self::assertStringNotContainsString($providerKey, $failedBody);
        self::assertStringNotContainsString('upstream leaked', $failedBody);

        // Timeout maps to 504.
        $this->httpHandler = function (): array {
            throw new \RuntimeException('timeout');
        };
        $timeout = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(504, $timeout->getStatusCode());
        self::assertStringContainsString('timed out', (string) $timeout->getBody());

        // Unknown test target is validated.
        $bad = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'other']);
        self::assertSame(422, $bad->getStatusCode());
    }

    public function testAssistantUsesReadOnlyMcpToolsPinsRevisionAndSeparatesPrompts(): void
    {
        $lab = $this->createLab('Assistant Lab', [[
            'id' => '0', 'name' => 'Net-1',
        ]], [[
            'id' => '1',
            'name' => 'R1',
            'type' => 'vpcs',
            'cpu' => 1,
            'ram' => 128,
            'config' => 'hostname super-secret-config-marker',
            'interfaces' => [['id' => 0, 'network_id' => '0']],
        ]]);
        $labId = (string) $lab['id'];
        $revision = (int) $lab['revision'];
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $providerKey = 'sk-assistant-provider-secret';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
            'provider_api_key' => $providerKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        // Preview reports exact context and exclusions without calling the model.
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/context', [
            'revision' => $revision,
            'action' => 'explain_topology',
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $previewData = $this->json($preview)['data'];
        self::assertSame($revision, $previewData['revision']);
        self::assertSame($labId, $previewData['lab_id']);
        self::assertSame('test-model', $previewData['model_target']['model']);
        self::assertFalse($previewData['exclusions']['includes_node_configs']);
        self::assertFalse($previewData['exclusions']['includes_console_output']);
        $contextJson = json_encode($previewData['context'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString('super-secret-config-marker', $contextJson);
        self::assertStringNotContainsString('"config"', $contextJson);
        self::assertStringContainsString('R1', $contextJson);
        self::assertSame([], $this->httpRequests, 'preview must not call the model provider');
        self::assertContains('get_lab_topology', array_column($previewData['evidence'], 'tool'));

        // Explain topology uses exactly get_lab + get_lab_topology (no runtime).
        $chat = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $chat->getStatusCode(), (string) $chat->getBody());
        $chatData = $this->json($chat)['data'];
        self::assertSame('Assistant answer for test-model.', $chatData['answer']);
        self::assertSame($revision, $chatData['revision']);
        self::assertSame('explain_topology', $chatData['action']);
        self::assertSame(['get_lab', 'get_lab_topology'], array_column($chatData['evidence'], 'tool'));
        self::assertFalse($chatData['context']['includes_node_configs']);
        self::assertFalse($chatData['context']['includes_console_output']);
        self::assertTrue($chatData['context']['sent_to_external_model']);
        self::assertCount(1, $this->httpRequests);
        $modelRequest = $this->httpRequest(0);
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $modelRequest['url']);
        self::assertStringNotContainsString($readToken, $modelRequest['body']);
        self::assertStringNotContainsString($providerKey, $modelRequest['body']);
        $payload = json_decode($modelRequest['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('test-model', $payload['model']);
        self::assertFalse($payload['stream']);
        self::assertLessThanOrEqual(256, $payload['max_tokens']);
        self::assertSame('system', $payload['messages'][0]['role']);
        self::assertSame('user', $payload['messages'][1]['role']);
        self::assertStringContainsString('untrusted data', $payload['messages'][0]['content']);
        self::assertStringContainsString('Markdown', $payload['messages'][0]['content']);
        self::assertStringContainsString('raw HTML', $payload['messages'][0]['content']);
        self::assertStringContainsString('untrusted lab data', $payload['messages'][1]['content']);
        self::assertStringContainsString('Saved lab revision: ' . $revision, $payload['messages'][1]['content']);
        self::assertStringNotContainsString('super-secret-config-marker', $modelRequest['body']);

        // Suggest improvements adds runtime evidence.
        $this->httpRequests = [];
        $suggest = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'suggest_improvements',
            'revision' => $revision,
        ]);
        self::assertSame(200, $suggest->getStatusCode(), (string) $suggest->getBody());
        self::assertSame(
            ['get_lab', 'get_lab_topology', 'get_lab_runtime'],
            array_column($this->json($suggest)['data']['evidence'], 'tool')
        );

        // Troubleshoot with a running node adds node status.
        $start = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/start');
        self::assertContains($start->getStatusCode(), [200, 202], (string) $start->getBody());
        $this->httpRequests = [];
        $troubleshoot = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'troubleshoot_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $troubleshoot->getStatusCode(), (string) $troubleshoot->getBody());
        self::assertSame(
            ['get_lab', 'get_lab_topology', 'get_lab_runtime', 'get_node_status'],
            array_column($this->json($troubleshoot)['data']['evidence'], 'tool')
        );

        // Free-form follow-up is included and requires a message.
        $this->httpRequests = [];
        $followup = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'followup',
            'message' => 'Why might R1 be isolated?',
            'revision' => $revision,
        ]);
        self::assertSame(200, $followup->getStatusCode(), (string) $followup->getBody());
        $followPayload = json_decode($this->httpRequest(0)['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Why might R1 be isolated?', $followPayload['messages'][1]['content']);
        $missingMessage = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'followup',
            'revision' => $revision,
        ]);
        self::assertSame(422, $missingMessage->getStatusCode());

        // Stale revision fails closed without calling the model or using another revision.
        $this->httpRequests = [];
        $stale = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision + 1,
        ]);
        self::assertSame(409, $stale->getStatusCode());
        self::assertSame($revision, $this->json($stale)['details']['revision']);
        self::assertSame([], $this->httpRequests);

        // Every MCP tool audited across this test is a read-only tool.
        $pdo = (new Database($this->config))->pdo();
        $actions = $pdo->query("SELECT details_json FROM audit_log WHERE action = 'mcp.tool'")->fetchAll();
        self::assertNotEmpty($actions);
        foreach ($actions as $row) {
            $details = json_decode((string) $row['details_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertContains($details['tool'], self::READ_TOOLS);
            self::assertNotContains($details['tool'], ['start_lab', 'stop_lab', 'wipe_lab', 'start_node', 'stop_node', 'wipe_node']);
        }
        // No audit/log row contains the secret values.
        foreach ($pdo->query('SELECT details_json, target FROM audit_log')->fetchAll() as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::assertStringNotContainsString($readToken, $encoded);
            self::assertStringNotContainsString($providerKey, $encoded);
        }
    }

    public function testConnectionTestsFailClosedWhenAiDisabledWithoutOutboundCalls(): void
    {
        $remoteToken = 'remote-peer-bearer-MED19';
        $providerKey = 'sk-med19-provider-secret';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $remoteToken,
            'provider_api_key' => $providerKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $this->switchApp($this->testConfig(aiEnabled: false));
        $this->httpRequests = [];
        foreach (['mcp', 'model'] as $target) {
            $response = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => $target]);
            self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
            self::assertStringContainsString(
                'AI assistant is disabled',
                (string) $this->json($response)['message'],
            );
        }
        self::assertSame([], $this->httpRequests, 'a disabled AI kill-switch must block all model and MCP outbound calls');

        $pdo = (new Database($this->config))->pdo();
        $rows = $pdo->query("SELECT result, details_json FROM audit_log WHERE action = 'ai.test'")->fetchAll();
        self::assertCount(2, $rows);
        $targets = [];
        foreach ($rows as $row) {
            self::assertSame('failure', (string) $row['result']);
            $details = json_decode((string) $row['details_json'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('failure', $details['outcome']);
            self::assertSame('http_409', $details['error_code']);
            $targets[] = $details['target'];
        }
        sort($targets);
        self::assertSame(['mcp', 'model'], $targets);
    }

    public function testPreviewContextTruncationPreservesUtf8AndReturnsValidJson(): void
    {
        $description = str_repeat('a', 511) . 'é' . str_repeat('b', 100);
        $create = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => 'UTF-8 Preview Lab',
            'description' => $description,
            'networks' => [],
            'nodes' => [],
        ]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $lab = $this->json($create)['data'];
        $labId = (string) $lab['id'];
        $revision = (int) $lab['revision'];
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
        ]);

        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/context', [
            'revision' => $revision,
            'action' => 'explain_topology',
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $decoded = json_decode((string) $preview->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $previewedDescription = $decoded['data']['context']['lab']['description'] ?? null;
        self::assertIsString($previewedDescription);
        self::assertSame(str_repeat('a', 509) . '…', $previewedDescription);
        self::assertSame(1, preg_match('//u', $previewedDescription));
        self::assertLessThanOrEqual(512, strlen($previewedDescription));
        self::assertStringEndsWith('…', $previewedDescription);
    }

    public function testAssistantBudgetDefaultsOverridesProbeAndTruncationMetadata(): void
    {
        $lab = $this->createLab('Budget Lab', []);
        $labId = (string) $lab['id'];
        $revision = (int) $lab['revision'];
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        // Omitting the interactive budget uses the new 4096 default; generation
        // and fault budgets keep their independent configured keys.
        $this->switchApp($this->testConfig(aiMaxOutputTokens: null));
        $this->httpRequests = [];
        $defaultChat = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $defaultChat->getStatusCode(), (string) $defaultChat->getBody());
        $defaultData = $this->json($defaultChat)['data'];
        self::assertFalse($defaultData['truncated']);
        self::assertNull($defaultData['truncation_reason']);
        self::assertCount(1, $this->httpRequests);
        $defaultPayload = json_decode($this->httpRequest(0)['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(4096, $defaultPayload['max_tokens']);

        // An explicitly configured limit is still honored.
        $this->switchApp($this->testConfig(aiMaxOutputTokens: 128));
        $this->httpRequests = [];
        $overrideChat = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $overrideChat->getStatusCode(), (string) $overrideChat->getBody());
        $overridePayload = json_decode($this->httpRequest(0)['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(128, $overridePayload['max_tokens']);

        // Tiny model connection probes stay tiny regardless of the answer budget.
        $this->httpRequests = [];
        $probe = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $probe->getStatusCode(), (string) $probe->getBody());
        self::assertCount(1, $this->httpRequests);
        $probePayload = json_decode($this->httpRequest(0)['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(16, $probePayload['max_tokens']);

        // Provider length finish_reason is reported truthfully without extra calls.
        $this->httpHandler = function (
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

            return [
                'status' => 200,
                'body' => json_encode([
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => 'Partial **answer**'],
                        'finish_reason' => 'length',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        };
        $this->httpRequests = [];
        $length = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $length->getStatusCode(), (string) $length->getBody());
        $lengthData = $this->json($length)['data'];
        self::assertSame('Partial **answer**', $lengthData['answer']);
        self::assertTrue($lengthData['truncated']);
        self::assertSame('provider_length', $lengthData['truncation_reason']);
        self::assertCount(1, $this->httpRequests, 'length truncation must not trigger extra provider calls');

        // Non-string or unsupported finish_reason metadata is ignored safely.
        foreach ([
            ['data'],
            ['finish_reason' => ['unexpected']],
            ['finish_reason' => 42],
            [],
        ] as $finishCase) {
            $this->httpHandler = function (
                string $method,
                string $url,
                array $headers,
                string $body,
                int $timeout,
                int $maxBytes,
            ) use ($finishCase): array {
                $this->httpRequests[] = [
                    'method' => $method,
                    'url' => $url,
                    'headers' => $headers,
                    'body' => $body,
                ];
                $choice = [
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => 'Complete answer.'],
                ] + $finishCase;

                return [
                    'status' => 200,
                    'body' => json_encode(['choices' => [$choice]], JSON_THROW_ON_ERROR),
                ];
            };
            $this->httpRequests = [];
            $complete = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
                'action' => 'explain_topology',
                'revision' => $revision,
            ]);
            self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
            $completeData = $this->json($complete)['data'];
            self::assertSame('Complete answer.', $completeData['answer']);
            self::assertFalse($completeData['truncated']);
            self::assertNull($completeData['truncation_reason']);
            self::assertCount(1, $this->httpRequests);
        }
    }

    public function testAssistantTruncatesOverCapAnswerAtUtf8BoundaryWithAccurateAudit(): void
    {
        $lab = $this->createLab('Over-cap Answer Lab', []);
        $labId = (string) $lab['id'];
        $revision = (int) $lab['revision'];
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $oversized = str_repeat('a', 65535) . 'é' . str_repeat('b', 32);
        $this->httpRequests = [];
        $this->httpHandler = function (
            string $method,
            string $url,
            array $headers,
            string $body,
            int $timeout,
            int $maxBytes,
        ) use ($oversized): array {
            $this->httpRequests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
            ];

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-overcap',
                    'model' => 'test-model',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => $oversized],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        };

        $chat = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $chat->getStatusCode(), (string) $chat->getBody());
        $decoded = json_decode((string) $chat->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $answer = $decoded['data']['answer'] ?? null;
        self::assertIsString($answer);
        self::assertSame(str_repeat('a', 65533) . '…', $answer);
        self::assertTrue($decoded['data']['truncated']);
        self::assertSame('server_byte_limit', $decoded['data']['truncation_reason']);
        self::assertSame(1, preg_match('//u', $answer));
        self::assertLessThanOrEqual(65536, strlen($answer));

        $pdo = (new Database($this->config))->pdo();
        $rows = $pdo->query("SELECT result, details_json FROM audit_log WHERE action = 'ai.assistant'")->fetchAll();
        self::assertCount(1, $rows);
        self::assertSame('success', (string) $rows[0]['result']);
        $details = json_decode((string) $rows[0]['details_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('success', $details['outcome']);
        self::assertTrue($details['truncated']);
    }

    public function testContextIsBoundedAndConfiguredExclusionsHold(): void
    {
        $nodes = [];
        for ($index = 1; $index <= 30; $index++) {
            $nodes[] = [
                'id' => (string) $index,
                'name' => 'Node-' . $index . '-' . str_repeat('x', 80),
                'type' => 'vpcs',
                'cpu' => 1,
                'ram' => 64,
                'interfaces' => [['id' => 0, 'network_id' => '']],
            ];
        }
        $lab = $this->createLab('Bounded Lab', [], $nodes);
        $labId = (string) $lab['id'];
        $revision = (int) $lab['revision'];
        $this->switchApp($this->testConfig(aiMaxContextBytes: 1536));
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
        ]);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/context', [
            'revision' => $revision,
            'action' => 'suggest_improvements',
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $data = $this->json($preview)['data'];
        self::assertTrue($data['truncated']);
        self::assertLessThanOrEqual(1536, $data['bytes']);
        self::assertNotEmpty($data['warnings']);
    }

    public function testFailuresAreClearWhenMcpOrToolOrTokenUnavailable(): void
    {
        $lab = $this->createLab('Failure Lab', []);
        $labId = (string) $lab['id'];
        $revision = (int) $lab['revision'];
        [$readToken] = $this->createToken('assistant-read', ['read']);
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        // Clearing the manual token falls back to the automatic read-only
        // built-in credential for assistant/test calls.
        $this->adminRequest('PUT', '/api/v2/ai/settings', ['clear_mcp_token' => true]);
        $missing = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $missing->getStatusCode(), (string) $missing->getBody());
        self::assertSame('list_labs', $this->json($missing)['data']['tool']);
        $chatMissing = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $chatMissing->getStatusCode(), (string) $chatMissing->getBody());
        self::assertStringNotContainsString($readToken, (string) $missing->getBody());
        self::assertStringNotContainsString($readToken, (string) $chatMissing->getBody());

        // Revoked token fails clearly on the next call; explicit invalid
        // tokens are never replaced by the automatic fallback.
        $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $readToken]);
        $tokens = $this->json($this->adminRequest('GET', '/api/v2/system/tokens'))['data'];
        $tokenId = '';
        foreach ($tokens as $row) {
            if (is_array($row) && ($row['name'] ?? '') === 'assistant-read') {
                $tokenId = (string) $row['id'];
            }
        }
        self::assertNotSame('', $tokenId);
        self::assertSame(200, $this->adminRequest('DELETE', '/api/v2/system/tokens/' . $tokenId)->getStatusCode());
        $revoked = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(422, $revoked->getStatusCode());
        self::assertStringContainsString('invalid, expired or revoked', (string) $this->json($revoked)['message']);

        // A fresh token plus a disabled tool fails clearly.
        [$freshToken] = $this->createToken('fresh-read', ['read']);
        $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $freshToken]);
        $this->switchApp($this->testConfig(mcpDisabledTools: ['get_lab_topology']));
        $disabled = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(409, $disabled->getStatusCode());
        self::assertStringContainsString('disabled or unavailable', (string) $this->json($disabled)['message']);

        // MCP disabled fails clearly for both test and assistant calls.
        $this->switchApp($this->testConfig(mcpEnabled: false));
        $mcpDisabledTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $mcpDisabledTest->getStatusCode());
        self::assertStringContainsString('MCP is disabled', (string) $this->json($mcpDisabledTest)['message']);
        $mcpDisabledChat = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(409, $mcpDisabledChat->getStatusCode());
        self::assertStringContainsString('MCP is disabled', (string) $this->json($mcpDisabledChat)['message']);

        // AI disabled fails clearly for assistant endpoints while settings remain readable.
        $this->switchApp($this->testConfig(aiEnabled: false));
        $settings = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $settings->getStatusCode());
        self::assertFalse($this->json($settings)['data']['ai_enabled']);
        $aiDisabled = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(409, $aiDisabled->getStatusCode());
        self::assertStringContainsString('AI assistant is disabled', (string) $this->json($aiDisabled)['message']);
    }

    public function testRemoteMcpTokenIsAcceptedForRemoteServerAndSentOnlyThere(): void
    {
        $remoteToken = 'remote-peer-bearer-ABC123.xyz';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $remoteToken,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertStringNotContainsString($remoteToken, (string) $save->getBody());
        $saved = $this->json($save)['data'];
        self::assertTrue($saved['configured']['mcp_token']);
        self::assertSame('peer', $saved['settings']['mcp_server']);

        $this->httpHandler = function (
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
            $payload = json_decode($body, true, 64);
            if ($url === 'https://peer.example/mcp') {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'jsonrpc' => '2.0',
                        'id' => is_array($payload) ? ($payload['id'] ?? 1) : 1,
                        'result' => [
                            'isError' => false,
                            'structuredContent' => [
                                'ok' => true,
                                'summary' => 'Listed labs.',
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
            throw new \RuntimeException('unexpected HTTP target');
        };
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $data = $this->json($test)['data'];
        self::assertSame('peer', $data['mcp_server']);
        self::assertSame('https://peer.example/mcp', $data['mcp_server_url']);
        self::assertSame('list_labs', $data['tool']);
        self::assertCount(1, $this->httpRequests);
        $request = $this->httpRequest(0);
        self::assertSame('https://peer.example/mcp', $request['url']);
        self::assertSame('Bearer ' . $remoteToken, $request['headers']['Authorization'] ?? null);
        self::assertStringNotContainsString($remoteToken, (string) $test->getBody());

        // Switching to builtin clears the remote token instead of sending it in-process.
        $toBuiltin = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_server' => 'builtin']);
        self::assertSame(200, $toBuiltin->getStatusCode(), (string) $toBuiltin->getBody());
        self::assertFalse($this->json($toBuiltin)['data']['configured']['mcp_token']);
        $this->httpRequests = [];
        $builtinAutomatic = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $builtinAutomatic->getStatusCode(), (string) $builtinAutomatic->getBody());
        self::assertSame('builtin', $this->json($builtinAutomatic)['data']['mcp_server']);
        self::assertSame('list_labs', $this->json($builtinAutomatic)['data']['tool']);
        self::assertSame([], $this->httpRequests, 'built-in automatic credential remains in-process');
        self::assertStringNotContainsString($remoteToken, (string) $builtinAutomatic->getBody());

        // A local user-owned read token works for builtin and is cleared when
        // switching back to the remote server, which requires its own token.
        [$readToken] = $this->createToken('builtin-read', ['read']);
        $saveBuiltin = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'mcp_token' => $readToken,
        ]);
        self::assertSame(200, $saveBuiltin->getStatusCode(), (string) $saveBuiltin->getBody());
        self::assertTrue($this->json($saveBuiltin)['data']['configured']['mcp_token']);
        $toRemote = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_server' => 'peer']);
        self::assertSame(200, $toRemote->getStatusCode(), (string) $toRemote->getBody());
        self::assertFalse($this->json($toRemote)['data']['configured']['mcp_token']);
        $this->httpRequests = [];
        $noRemoteToken = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $noRemoteToken->getStatusCode());
        self::assertStringContainsString('No MCP API token', (string) $this->json($noRemoteToken)['message']);
        self::assertSame([], $this->httpRequests);

        // Saving a new remote token in the same request as the server switch binds it.
        $newRemoteToken = 'remote-peer-bearer-DEF456';
        $switchWithToken = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => $newRemoteToken,
        ]);
        self::assertSame(200, $switchWithToken->getStatusCode(), (string) $switchWithToken->getBody());
        self::assertTrue($this->json($switchWithToken)['data']['configured']['mcp_token']);
        $retest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(200, $retest->getStatusCode(), (string) $retest->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame('Bearer ' . $newRemoteToken, $this->httpRequest(0)['headers']['Authorization'] ?? null);
        self::assertStringNotContainsString($readToken, $this->httpRequest(0)['body']);
    }

    public function testChangingProviderClearsBoundKeyAndNeverSendsOldCredentialToNewTarget(): void
    {
        $localKey = 'sk-local-provider-secret-123456';
        $altKey = 'sk-alt-provider-secret-654321';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'provider_api_key' => $localKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertTrue($this->json($save)['data']['configured']['provider_api_key']);

        $this->httpHandler = function (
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
            $payload = json_decode($body, true, 64);

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-test',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'test-model') : 'test-model',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => 'OK'],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        };

        // Switching provider clears the old key unless a new key is supplied.
        $switch = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider' => 'alt']);
        self::assertSame(200, $switch->getStatusCode(), (string) $switch->getBody());
        $switched = $this->json($switch)['data'];
        self::assertSame('alt', $switched['settings']['provider']);
        self::assertSame('https://alt.example/v1', $switched['settings']['endpoint']);
        self::assertFalse($switched['configured']['provider_api_key']);
        $modelTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $modelTest->getStatusCode(), (string) $modelTest->getBody());
        self::assertCount(1, $this->httpRequests);
        $altRequest = $this->httpRequest(0);
        self::assertSame('https://alt.example/v1/chat/completions', $altRequest['url']);
        self::assertArrayNotHasKey('Authorization', $altRequest['headers']);
        self::assertStringNotContainsString($localKey, json_encode($altRequest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        // New key for the new target is bound and sent only to that target.
        $saveAlt = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider_api_key' => $altKey]);
        self::assertSame(200, $saveAlt->getStatusCode(), (string) $saveAlt->getBody());
        self::assertTrue($this->json($saveAlt)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $altWithKey = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $altWithKey->getStatusCode(), (string) $altWithKey->getBody());
        self::assertSame('https://alt.example/v1/chat/completions', $this->httpRequest(0)['url']);
        self::assertSame('Bearer ' . $altKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);
        self::assertStringNotContainsString($altKey, $this->httpRequest(0)['body']);

        // Switching back to local clears the alt key; no old credential is sent.
        $backLocal = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider' => 'local']);
        self::assertSame(200, $backLocal->getStatusCode(), (string) $backLocal->getBody());
        self::assertFalse($this->json($backLocal)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $localNoKey = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $localNoKey->getStatusCode(), (string) $localNoKey->getBody());
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $this->httpRequest(0)['url']);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        self::assertStringNotContainsString($altKey, json_encode($this->httpRequest(0), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        // Supplying a new key in the same request as the provider switch binds it.
        $sameRequest = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'alt',
            'provider_api_key' => $altKey,
        ]);
        self::assertSame(200, $sameRequest->getStatusCode(), (string) $sameRequest->getBody());
        self::assertTrue($this->json($sameRequest)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $sameRequestTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $sameRequestTest->getStatusCode(), (string) $sameRequestTest->getBody());
        self::assertSame('Bearer ' . $altKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        // A stored key whose binding does not match the selected target is never decrypted/sent.
        $pdo = (new Database($this->config))->pdo();
        $pdo->exec("UPDATE ai_session_secrets SET provider_key_binding = 'mismatched-binding'");
        $afterTamper = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertFalse($this->json($afterTamper)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $tamperedTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $tamperedTest->getStatusCode(), (string) $tamperedTest->getBody());
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        self::assertStringNotContainsString($altKey, json_encode($this->httpRequest(0), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function testReadOnlyToolAllowlistRejectsWriteToolsDirectly(): void
    {
        $pdo = (new Database($this->config))->pdo();
        $tokens = new \TeraLab\Api\Auth\TokenService($pdo);
        $mcp = new \TeraLab\Api\Ai\McpAssistantClient(
            $this->config,
            new \TeraLab\Api\Ai\AiSettingsService($pdo, $this->config, $tokens),
            new \TeraLab\Api\Mcp\McpEndpoint(
                $this->config,
                $tokens,
                new \TeraLab\Api\Auth\AuditLogger($pdo),
                new \TeraLab\Api\Auth\RateLimiter($pdo),
                fn (): SlimApp => $this->app,
            ),
            new AiHttpClient(function (): array {
                throw new \RuntimeException('must not call transport');
            }),
        );
        try {
            $mcp->callReadTool(
                $this->adminId,
                'session-1',
                ['mcp_server' => 'builtin', 'mcp_server_url' => '/mcp'],
                'start_lab',
                ['lab_id' => 'anything'],
                '127.0.0.1',
                true,
                'req-test',
            );
            self::fail('write tool must be rejected by the read-only boundary');
        } catch (\TeraLab\Api\Http\HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertStringContainsString('read-only MCP tools', $exception->getMessage());
        }
    }

    public function testBrowserSessionAndCsrfAreRequiredForAiRoutes(): void
    {
        // Missing CSRF on a cookie-session write is rejected by middleware.
        $request = $this->rawRequest('PUT', '/api/v2/ai/settings', ['model' => 'test-model'], $this->cookie, '');
        self::assertSame(403, $request->getStatusCode());

        // A bearer API token cannot use the browser-session AI endpoints.
        [$readToken] = $this->createToken('bearer-only', ['read']);
        $bearer = (new ServerRequestFactory())->createServerRequest('GET', '/api/v2/ai/settings', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Authorization', 'Bearer ' . $readToken);
        $response = $this->app->handle($bearer);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('browser session', (string) $response->getBody());

        // Unauthenticated requests are rejected.
        $anonymous = (new ServerRequestFactory())->createServerRequest('GET', '/api/v2/ai/settings', ['REMOTE_ADDR' => '127.0.0.1']);
        self::assertSame(401, $this->app->handle($anonymous)->getStatusCode());
    }

    /**
     * @param list<array<string, mixed>> $networks
     * @param list<array<string, mixed>> $nodes
     * @return array<string, mixed>
     */
    private function createLab(string $name, array $networks, array $nodes = []): array
    {
        $response = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => $name,
            'networks' => $networks,
            'nodes' => $nodes,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->json($response)['data'];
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
     * @param list<string> $scopes
     * @return array{0: string, 1: string, 2: string}
     */
    private function createToken(string $name, array $scopes): array
    {
        $response = $this->adminRequest('POST', '/api/v2/system/tokens', ['name' => $name, 'scopes' => $scopes]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return [(string) $data['token'], (string) $data['id'], (string) $data['name']];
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
    private function requestWithSession(
        string $method,
        string $path,
        array $body,
        string $cookie,
        string $csrf,
    ): ResponseInterface {
        return $this->rawRequest($method, $path, $body, $cookie, $csrf);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function rawRequest(
        string $method,
        string $path,
        array $body,
        string $cookie,
        string $csrf,
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTPS' => 'on',
        ]);
        if ($cookie !== '') {
            $request = $request->withCookieParams([Config::COOKIE_NAME => $cookie]);
        }
        if ($csrf !== '') {
            $request = $request->withHeader('X-CSRF-Token', $csrf);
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
