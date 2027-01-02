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

final class AiRuntimeApiTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const OTHER_PASSWORD = 'Teralab-Other-2026!';
    private const PROVIDER_URL = 'https://model.example/v1';
    private const METADATA_IP = '169.254.169.254';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private AgentClient $agent;
    private string $cookie = '';
    private string $csrf = '';
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    private int $resolverCalls = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-ai-runtime-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        file_put_contents(
            $this->root . '/data/templates/vpcs.yaml',
            (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'),
        );
        $this->httpRequests = [];
        $this->resolverCalls = 0;
        $this->config = $this->testConfig(aiEnabled: false);
        $this->installSetupToken($this->config);
        $this->agent = new AgentClient($this->config, static function (): array {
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
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    private function testConfig(bool $aiEnabled): Config
    {
        return Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: true,
            mcpAllowedHosts: ['localhost'],
            aiEnabled: $aiEnabled,
            aiProviders: [
                ['id' => 'local', 'label' => 'Local test model', 'url' => self::PROVIDER_URL, 'models' => ['test-model']],
            ],
            aiRequestTimeout: 5,
            aiMaxMessageBytes: 1024,
            aiMaxOutputTokens: 256,
        );
    }

    /** @return SlimApp<\DI\Container> */
    private function makeApp(Config $config): SlimApp
    {
        $http = new AiHttpClient(
            function (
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
                if ($method === 'GET') {
                    return [
                        'status' => 200,
                        'body' => json_encode([
                            'object' => 'list',
                            'data' => [['id' => 'test-model']],
                        ], JSON_THROW_ON_ERROR),
                    ];
                }
                $payload = json_decode($body, true);

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'id' => 'chatcmpl-runtime',
                        'model' => is_array($payload) ? ($payload['model'] ?? 'test-model') : 'test-model',
                        'choices' => [[
                            'index' => 0,
                            'message' => ['role' => 'assistant', 'content' => 'OK'],
                            'finish_reason' => 'stop',
                        ]],
                    ], JSON_THROW_ON_ERROR),
                ];
            },
            function (string $host): array {
                $this->resolverCalls++;

                return ['93.184.216.34'];
            },
        );

        return (new App($config, $this->agent, null, null, $http))->create();
    }

    private function switchApp(bool $aiEnabled): void
    {
        $this->config = $this->testConfig($aiEnabled);
        $this->app = $this->makeApp($this->config);
    }

    public function testAdminEnablesRuntimeFromFalseConfigAndPersistsAcrossAppsSessionsAndWorkers(): void
    {
        $initial = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $initial->getStatusCode(), (string) $initial->getBody());
        self::assertFalse($this->json($initial)['data']['ai_enabled']);

        $this->httpRequests = [];
        $this->resolverCalls = 0;
        $enabled = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => true]);
        self::assertSame(200, $enabled->getStatusCode(), (string) $enabled->getBody());
        $enabledData = $this->json($enabled)['data'];
        self::assertTrue($enabledData['ai_enabled']);
        self::assertFalse($enabledData['ai_enabled_default']);
        self::assertTrue($enabledData['ai_enabled_override']);
        self::assertSame([], $this->httpRequests, 'enabling AI must not make an outbound call');
        self::assertSame(0, $this->resolverCalls, 'enabling AI must not resolve DNS');

        $current = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertTrue($this->json($current)['data']['ai_enabled']);
        self::assertFalse($this->json($current)['data']['ai_enabled_default']);
        self::assertTrue($this->json($current)['data']['ai_enabled_override']);

        $pdo = (new Database($this->config))->pdo();
        $audit = $pdo->query(
            "SELECT action, target, result, details_json FROM audit_log WHERE action = 'ai.runtime.update'"
        )->fetchAll();
        self::assertCount(1, $audit);
        self::assertSame('success', (string) $audit[0]['result']);
        self::assertNull($audit[0]['target']);
        $details = json_decode((string) $audit[0]['details_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($details['ai_enabled']);

        // A fresh application boot with the same false config must read the
        // persisted override and use it across request/role paths.
        $this->switchApp(false);
        $afterBoot = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertTrue($this->json($afterBoot)['data']['ai_enabled']);
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'provider_api_key' => 'sk-runtime-test-key',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $this->resolverCalls = 0;
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $this->httpRequest(0)['url']);

        // A new browser session and a non-admin role observe the same
        // effective runtime state without reading config directly.
        $viewer = $this->adminRequest('POST', '/api/v2/users', [
            'username' => 'runtime-viewer',
            'role' => 'user',
            'password' => self::OTHER_PASSWORD,
        ]);
        self::assertSame(201, $viewer->getStatusCode(), (string) $viewer->getBody());
        $login = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'runtime-viewer',
            'password' => self::OTHER_PASSWORD,
        ], '', '');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $viewerCookie = $this->cookie($login);
        $viewerState = $this->requestWithSession(
            'GET',
            '/api/v2/ai/settings',
            [],
            $viewerCookie,
            (string) $this->json($login)['csrf_token'],
        );
        self::assertSame(200, $viewerState->getStatusCode(), (string) $viewerState->getBody());
        self::assertTrue($this->json($viewerState)['data']['ai_enabled']);
    }

    public function testStoredFalseOverridesTrueConfigAndUnsetFallsBackToConfig(): void
    {
        $this->switchApp(true);
        $unset = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $unset->getStatusCode(), (string) $unset->getBody());
        $unsetData = $this->json($unset)['data'];
        self::assertTrue($unsetData['ai_enabled']);
        self::assertTrue($unsetData['ai_enabled_default']);
        self::assertNull($unsetData['ai_enabled_override']);

        $this->httpRequests = [];
        $this->resolverCalls = 0;
        $disabled = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => false]);
        self::assertSame(200, $disabled->getStatusCode(), (string) $disabled->getBody());
        $disabledData = $this->json($disabled)['data'];
        self::assertFalse($disabledData['ai_enabled']);
        self::assertTrue($disabledData['ai_enabled_default']);
        self::assertFalse($disabledData['ai_enabled_override']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, $this->resolverCalls);

        $state = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertFalse($this->json($state)['data']['ai_enabled']);
        self::assertTrue($this->json($state)['data']['mcp_enabled']);

        // Re-boot with the true config: the stored false override still wins.
        $this->switchApp(true);
        $afterBoot = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertFalse($this->json($afterBoot)['data']['ai_enabled']);
        $this->httpRequests = [];
        $this->resolverCalls = 0;
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(409, $test->getStatusCode(), (string) $test->getBody());
        self::assertStringContainsString('disabled', (string) $this->json($test)['message']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, $this->resolverCalls);
    }

    public function testRuntimeToggleRequiresAdminSessionCsrfStrictBooleanAndSafeAudit(): void
    {
        $this->switchApp(true);
        $viewer = $this->adminRequest('POST', '/api/v2/users', [
            'username' => 'runtime-user',
            'role' => 'user',
            'password' => self::OTHER_PASSWORD,
        ]);
        self::assertSame(201, $viewer->getStatusCode(), (string) $viewer->getBody());
        $editor = $this->adminRequest('POST', '/api/v2/users', [
            'username' => 'runtime-editor',
            'role' => 'editor',
            'password' => self::OTHER_PASSWORD,
        ]);
        self::assertSame(201, $editor->getStatusCode(), (string) $editor->getBody());
        $viewerLogin = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'runtime-user',
            'password' => self::OTHER_PASSWORD,
        ], '', '');
        $viewerCookie = $this->cookie($viewerLogin);
        $viewerCsrf = (string) $this->json($viewerLogin)['csrf_token'];
        $editorLogin = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'runtime-editor',
            'password' => self::OTHER_PASSWORD,
        ], '', '');
        $editorCookie = $this->cookie($editorLogin);
        $editorCsrf = (string) $this->json($editorLogin)['csrf_token'];

        // Browser session + CSRF are mandatory; viewers/editors are forbidden.
        $noCsrf = $this->requestWithSession('PUT', '/api/v2/ai/enabled', ['enabled' => false], $this->cookie, '');
        self::assertSame(403, $noCsrf->getStatusCode(), (string) $noCsrf->getBody());
        $wrongCsrf = $this->requestWithSession(
            'PUT',
            '/api/v2/ai/enabled',
            ['enabled' => false],
            $this->cookie,
            $this->csrf . '-wrong',
        );
        self::assertSame(403, $wrongCsrf->getStatusCode(), (string) $wrongCsrf->getBody());
        $viewerAttempt = $this->requestWithSession(
            'PUT',
            '/api/v2/ai/enabled',
            ['enabled' => false],
            $viewerCookie,
            $viewerCsrf,
        );
        self::assertSame(403, $viewerAttempt->getStatusCode(), (string) $viewerAttempt->getBody());
        $editorAttempt = $this->requestWithSession(
            'PUT',
            '/api/v2/ai/enabled',
            ['enabled' => false],
            $editorCookie,
            $editorCsrf,
        );
        self::assertSame(403, $editorAttempt->getStatusCode(), (string) $editorAttempt->getBody());
        $demo = $this->adminRequest('PUT', '/api/v2/system/settings', ['demo_enabled' => 1]);
        self::assertSame(200, $demo->getStatusCode(), (string) $demo->getBody());
        $guestLogin = $this->requestWithSession('POST', '/api/v2/auth/guest', [], '', '');
        self::assertSame(200, $guestLogin->getStatusCode(), (string) $guestLogin->getBody());
        $guestAttempt = $this->requestWithSession(
            'PUT',
            '/api/v2/ai/enabled',
            ['enabled' => false],
            $this->cookie($guestLogin),
            (string) $this->json($guestLogin)['csrf_token'],
        );
        self::assertSame(403, $guestAttempt->getStatusCode(), (string) $guestAttempt->getBody());
        $anonymous = (new ServerRequestFactory())->createServerRequest(
            'PUT',
            '/api/v2/ai/enabled',
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on'],
        )->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{"enabled":false}'));
        self::assertSame(401, $this->app->handle($anonymous)->getStatusCode());

        // A bearer token, even an admin write token, is not a browser session.
        $tokenResponse = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'runtime-bearer',
            'scopes' => ['read', 'write'],
        ]);
        self::assertSame(201, $tokenResponse->getStatusCode(), (string) $tokenResponse->getBody());
        $token = (string) $this->json($tokenResponse)['data']['token'];
        $bearer = (new ServerRequestFactory())->createServerRequest(
            'PUT',
            '/api/v2/ai/enabled',
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on'],
        )->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{"enabled":false}'));
        self::assertSame(401, $this->app->handle($bearer)->getStatusCode());

        // Strict boolean payload only; no generic settings bypass.
        foreach ([
            [],
            ['enabled' => 'true'],
            ['enabled' => 'false'],
            ['enabled' => 1],
            ['enabled' => 0],
            ['enabled' => null],
            ['enabled' => []],
            ['enabled' => true, 'extra' => true],
        ] as $body) {
            $invalid = $this->adminRequest('PUT', '/api/v2/ai/enabled', $body);
            self::assertSame(422, $invalid->getStatusCode(), json_encode($body, JSON_THROW_ON_ERROR) . ': ' . (string) $invalid->getBody());
        }
        $generic = $this->adminRequest('PUT', '/api/v2/system/settings', ['ai_enabled' => false]);
        self::assertSame(422, $generic->getStatusCode(), (string) $generic->getBody());
        $perUser = $this->adminRequest('PUT', '/api/v2/ai/settings', ['ai_enabled' => false]);
        self::assertSame(422, $perUser->getStatusCode(), (string) $perUser->getBody());
        $pdo = (new Database($this->config))->pdo();
        self::assertSame(0, (int) $pdo->query(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'ai.runtime.update'"
        )->fetchColumn());
        $unchanged = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertTrue($this->json($unchanged)['data']['ai_enabled']);

        $updated = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => false]);
        self::assertSame(200, $updated->getStatusCode(), (string) $updated->getBody());
        $rows = $pdo->query(
            "SELECT action, result, details_json FROM audit_log WHERE action = 'ai.runtime.update'"
        )->fetchAll();
        self::assertCount(1, $rows);
        self::assertSame('success', (string) $rows[0]['result']);
        $encoded = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString($token, $encoded);
        $details = json_decode((string) $rows[0]['details_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($details['ai_enabled']);
        self::assertArrayNotHasKey('secret', $details);
    }

    public function testDisabledRuntimeFailsClosedAcrossAllAiRoutesWithZeroTransportAndPreservesSettingsAndMcp(): void
    {
        $this->switchApp(true);
        $tokenResponse = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'runtime-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $tokenResponse->getStatusCode(), (string) $tokenResponse->getBody());
        $readToken = (string) $this->json($tokenResponse)['data']['token'];
        $providerKey = 'sk-runtime-preserved-secret';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
            'provider_api_key' => $providerKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $saved = $this->json($save)['data'];
        self::assertTrue($saved['configured']['mcp_token']);
        self::assertTrue($saved['configured']['provider_api_key']);

        $managed = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://managed.example/v1',
            'label' => 'Managed runtime provider',
        ]);
        self::assertSame(201, $managed->getStatusCode(), (string) $managed->getBody());

        $this->httpRequests = [];
        $this->resolverCalls = 0;
        $disabled = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => false]);
        self::assertSame(200, $disabled->getStatusCode(), (string) $disabled->getBody());
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, $this->resolverCalls);

        $state = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $state->getStatusCode(), (string) $state->getBody());
        $stateData = $this->json($state)['data'];
        self::assertFalse($stateData['ai_enabled']);
        self::assertTrue($stateData['mcp_enabled'], 'AI runtime toggle must not change MCP enablement');
        self::assertSame('local', $stateData['settings']['provider']);
        self::assertSame(self::PROVIDER_URL, $stateData['settings']['endpoint']);
        self::assertSame('test-model', $stateData['settings']['model']);
        self::assertTrue($stateData['configured']['mcp_token']);
        self::assertTrue($stateData['configured']['provider_api_key']);
        self::assertNotEmpty(array_filter(
            $stateData['providers'],
            static fn (array $provider): bool => $provider['label'] === 'Managed runtime provider',
        ));

        $proposalId = '0123456789abcdef0123456789abcdef';
        $requests = [
            ['POST', '/api/v2/ai/models', ['provider' => 'local', 'api_key' => 'sk-runtime-disabled-key']],
            ['POST', '/api/v2/ai/providers/local/models', []],
            ['POST', '/api/v2/ai/test', ['target' => 'mcp']],
            ['POST', '/api/v2/ai/test', ['target' => 'model']],
            ['POST', '/api/v2/labs/lab1/ai/assistant', ['action' => 'explain_topology', 'revision' => 1]],
            ['POST', '/api/v2/labs/lab1/ai/context', ['action' => 'explain_topology', 'revision' => 1]],
            ['POST', '/api/v2/ai/generate/chat', ['messages' => [['role' => 'user', 'content' => 'hello']]]],
            ['POST', '/api/v2/ai/generate/proposals/' . $proposalId . '/revise', ['message' => 'fix it']],
            ['POST', '/api/v2/ai/generate/proposals/' . $proposalId . '/import', [
                'proposal_hash' => str_repeat('a', 64),
                'manifest_hash' => str_repeat('b', 64),
            ]],
            ['GET', '/api/v2/labs/lab1/ai/faults/options', []],
            ['POST', '/api/v2/labs/lab1/ai/faults/preview', [
                'category' => 'config',
                'difficulty' => 'beginner',
                'mode' => 'review',
            ]],
        ];
        foreach ($requests as [$method, $path, $body]) {
            $response = $this->adminRequest($method, $path, $body);
            self::assertSame(409, $response->getStatusCode(), $method . ' ' . $path . ': ' . (string) $response->getBody());
            self::assertStringContainsString('disabled', (string) $this->json($response)['message']);
            self::assertStringNotContainsString($providerKey, (string) $response->getBody());
            self::assertStringNotContainsString($readToken, (string) $response->getBody());
        }
        self::assertSame([], $this->httpRequests, 'disabled AI routes must make zero transport calls');
        self::assertSame(0, $this->resolverCalls, 'disabled AI routes must make zero DNS calls');

        // Re-enabling keeps saved settings/credentials and target checks.
        $enabled = $this->adminRequest('PUT', '/api/v2/ai/enabled', ['enabled' => true]);
        self::assertSame(200, $enabled->getStatusCode(), (string) $enabled->getBody());
        self::assertSame([], $this->httpRequests, 're-enabling AI must not make an outbound call');
        $afterEnable = $this->adminRequest('GET', '/api/v2/ai/settings');
        $afterData = $this->json($afterEnable)['data'];
        self::assertTrue($afterData['ai_enabled']);
        self::assertTrue($afterData['configured']['mcp_token']);
        self::assertTrue($afterData['configured']['provider_api_key']);
        $modelTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $modelTest->getStatusCode(), (string) $modelTest->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame(self::PROVIDER_URL . '/chat/completions', $this->httpRequest(0)['url']);
        self::assertSame('Bearer ' . $providerKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        // The runtime switch does not relax protected-metadata egress checks.
        $metadataProvider = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://[' . self::METADATA_IP . ']:8443/v1',
        ]);
        self::assertSame(422, $metadataProvider->getStatusCode(), (string) $metadataProvider->getBody());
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
        if ($body !== [] || !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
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
