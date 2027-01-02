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
use TeraLab\Api\Ai\AiSecretBox;
use TeraLab\Api\Ai\AiProviderPolicy;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Tests\Support\SetupToken;

final class AiProviderDiscoveryApiTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const OTHER_PASSWORD = 'Teralab-Viewer-2026!';
    private const PUBLIC_IP = '93.184.216.34';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private string $cookie = '';
    private string $csrf = '';
    private string $adminId = '';
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    /** @var \Closure(string, string, array<string, string>, string, int, int): array{status: int, body: string} */
    private \Closure $httpHandler;
    /** @var array<string, mixed> */
    private array $dns = [];
    private int $resolverCalls = 0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-ai-provider-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        file_put_contents(
            $this->root . '/data/templates/vpcs.yaml',
            (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/vpcs.yaml'),
        );
        $this->httpRequests = [];
        $this->dns = [];
        $this->resolverCalls = 0;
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
            if ($method === 'GET') {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'object' => 'list',
                        'data' => [
                            ['id' => 'model-one'],
                            ['id' => 'model-two'],
                            ['id' => 'model-one'],
                        ],
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            $payload = json_decode($body, true);

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-test',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'unknown') : 'unknown',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => 'OK'],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        };
        $this->config = $this->testConfig();
        $this->installSetupToken($this->config);
        $agent = new AgentClient($this->config, static function (string $method, string $path): array {
            return [200, '{"ok":true,"result":{}}'];
        });
        $http = new AiHttpClient(
            function (
                string $method,
                string $url,
                array $headers,
                string $body,
                int $timeout,
                int $maxBytes,
            ): array {
                return ($this->httpHandler)($method, $url, $headers, $body, $timeout, $maxBytes);
            },
            function (string $host): array {
                $this->resolverCalls++;
                if (array_key_exists($host, $this->dns)) {
                    $value = $this->dns[$host];
                    if (is_callable($value)) {
                        /** @var list<string> $result */
                        $result = $value($host);

                        return $result;
                    }
                    if (is_string($value)) {
                        return [$value];
                    }
                    if (is_array($value)) {
                        /** @var list<string> $result */
                        $result = $value;

                        return $result;
                    }
                }

                return [self::PUBLIC_IP];
            },
        );
        $this->app = (new App($this->config, $agent, null, null, $http))->create();
        $setup = $this->request('POST', '/api/v2/setup', [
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
     * @param list<array<string, mixed>> $providers
     */
    private function testConfig(bool $aiEnabled = true, array $providers = []): Config
    {
        if ($providers === []) {
            $providers = [
                [
                    'id' => 'local',
                    'label' => 'Local test model',
                    'url' => 'https://model.example/v1',
                    'models' => ['test-model', 'static-alt'],
                ],
                [
                    'id' => 'loopback',
                    'label' => 'Loopback self-hosted',
                    'url' => 'http://127.0.0.1:11434/v1',
                    'models' => [],
                ],
                [
                    'id' => 'legacy',
                    'label' => 'Legacy chat endpoint',
                    'url' => 'https://legacy.example/v1/chat/completions',
                    'models' => ['legacy-model'],
                ],
                [
                    'url' => 'https://env.example/v1',
                    'models' => ['env-model'],
                ],
            ];
        }

        return Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: true,
            mcpAllowedHosts: ['localhost'],
            aiEnabled: $aiEnabled,
            aiProviders: $providers,
            aiMcpServers: [],
            aiRequestTimeout: 5,
            aiMaxMessageBytes: 1024,
            aiMaxOutputTokens: 256,
        );
    }

    private function switchApp(Config $config): void
    {
        $this->config = $config;
        $agent = new AgentClient($config, static function (): array {
            return [200, '{"ok":true,"result":{}}'];
        });
        $http = new AiHttpClient(
            function (
                string $method,
                string $url,
                array $headers,
                string $body,
                int $timeout,
                int $maxBytes,
            ): array {
                return ($this->httpHandler)($method, $url, $headers, $body, $timeout, $maxBytes);
            },
            function (string $host): array {
                $this->resolverCalls++;
                $value = $this->dns[$host] ?? [self::PUBLIC_IP];
                if (is_callable($value)) {
                    /** @var list<string> $result */
                    $result = $value($host);

                    return $result;
                }
                if (is_string($value)) {
                    return [$value];
                }
                if (is_array($value)) {
                    /** @var list<string> $result */
                    $result = $value;

                    return $result;
                }

                return [self::PUBLIC_IP];
            },
        );
        $this->app = (new App($config, $agent, null, null, $http))->create();
    }

    public function testManagedUrlCanonicalizationAndPublicAddressPolicy(): void
    {
        self::assertSame('https://api.example/v1', AiProviderPolicy::normalizeManagedBaseUrl('https://api.example'));
        self::assertSame('https://api.example/v1', AiProviderPolicy::normalizeManagedBaseUrl('https://api.example/v1/'));
        self::assertSame(
            'https://api.example/openai/v1',
            AiProviderPolicy::normalizeManagedBaseUrl('https://api.example/openai/v1/'),
        );
        self::assertSame(
            'https://api.example/v1',
            AiProviderPolicy::normalizeManagedBaseUrl('https://api.example/v1/chat/completions'),
        );
        self::assertSame(
            'https://api.example',
            AiProviderPolicy::normalizeManagedBaseUrl('https://api.example/chat/completions'),
        );
        self::assertSame('https://api.example/v1/models', AiProviderPolicy::modelsUrl('https://api.example/v1'));
        self::assertSame('https://api.example/models', AiProviderPolicy::modelsUrl('https://api.example'));
        self::assertSame(
            'https://api.example/v1/models',
            AiProviderPolicy::modelsUrl('https://api.example/v1/chat/completions'),
        );
        self::assertSame(
            'https://api.example/v1/chat/completions',
            AiProviderPolicy::chatCompletionsUrl('https://api.example/v1'),
        );
        self::assertSame(
            'https://api.example/chat/completions',
            AiProviderPolicy::chatCompletionsUrl('https://api.example'),
        );
        self::assertSame(
            'https://api.example/v1/chat/completions',
            AiProviderPolicy::chatCompletionsUrl('https://api.example/v1/chat/completions'),
        );

        foreach ([
            'https://127.0.0.1/v1', 'https://localhost/v1',
            'https://api.local/v1', 'https://metadata.google.internal/v1', 'https://169.254.169.254/v1',
            'https://10.0.0.1/v1', 'https://172.16.0.1/v1', 'https://192.168.1.10/v1',
            'https://2130706433/v1', 'https://127.1/v1', 'https://0x7f000001/v1',
            'https://api.example./v1', 'https://user:pass@api.example/v1',
            'https://api.example/v1?x=1', 'https://api.example/v1#frag',
            'https://api.example/../v1', 'https://api.example:0/v1',
            'http://127.0.0.1/v1', 'http://169.254.169.254/v1', 'http://10.0.0.1/v1',
            'http://user:pass@api.example/v1', 'http://api.example/v1?x=1', 'http://api.example/v1#frag',
            'ftp://api.example/v1',
        ] as $invalid) {
            try {
                AiProviderPolicy::normalizeManagedBaseUrl($invalid);
                self::fail('managed URL must be rejected: ' . $invalid);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        foreach ([
            '0.0.0.0', '10.0.0.1', '100.64.0.1', '127.0.0.1', '169.254.169.254', '172.16.0.1',
            '192.0.0.1', '192.0.2.1', '192.168.1.1', '198.18.0.1', '198.51.100.1',
            '203.0.113.1', '224.0.0.1', '240.0.0.1', '255.255.255.255',
            '::', '::1', '::ffff:127.0.0.1', 'fc00::1', 'fd00::1', 'fe80::1', 'ff02::1',
            '2001:db8::1', '2001::1', '2002:c000:0201::1',
        ] as $blocked) {
            self::assertFalse(AiProviderPolicy::isPublicAddress($blocked), $blocked . ' must be blocked');
        }
        foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34', '172.32.0.1', '100.128.0.1', '2606:2800:220:1:248:1893:25c8:1946'] as $public) {
            self::assertTrue(AiProviderPolicy::isPublicAddress($public), $public . ' must be public');
        }
        try {
            AiProviderPolicy::assertPublicAddresses(['93.184.216.34', '10.0.0.1']);
            self::fail('mixed DNS results must be rejected');
        } catch (\RuntimeException $exception) {
            self::assertSame('egress_blocked', $exception->getMessage());
        }
    }

    public function testAdminCreatesAndRemovesSharedProvidersWithoutOutboundOrSecretStorage(): void
    {
        $initial = $this->adminRequest('GET', '/api/v2/ai/settings');
        self::assertSame(200, $initial->getStatusCode(), (string) $initial->getBody());
        $providers = $this->json($initial)['data']['providers'];
        self::assertCount(4, $providers);
        self::assertSame('config', $providers[0]['source']);
        self::assertTrue($providers[0]['read_only']);
        self::assertSame('local', $providers[0]['id']);
        self::assertSame('https://model.example/v1', $providers[0]['url']);

        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://api.new.example',
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $provider = $this->json($created)['data']['provider'];
        self::assertSame('custom-1', $provider['id']);
        self::assertSame('api.new.example', $provider['label']);
        self::assertSame('https://api.new.example/v1', $provider['url']);
        self::assertSame([], $provider['models']);
        self::assertSame('database', $provider['source']);
        self::assertFalse($provider['read_only']);
        self::assertSame([], $this->httpRequests, 'provider creation must not perform outbound HTTP');
        self::assertSame(0, $this->resolverCalls, 'provider creation must not perform DNS lookup');

        $pdo = (new Database($this->config))->pdo();
        $columns = array_column($pdo->query('PRAGMA table_info(ai_providers)')->fetchAll(), 'name');
        self::assertSame(['id', 'label', 'url', 'created_at', 'created_by'], $columns);
        $row = $pdo->query('SELECT * FROM ai_providers')->fetch();
        self::assertIsArray($row);
        self::assertSame('custom-1', $row['id']);
        self::assertSame($this->adminId, $row['created_by']);

        // Deterministic URL, label and read-only config collision rejection.
        foreach ([
            ['url' => 'https://api.new.example/v1/'],
            ['url' => 'https://api.new.example/v1/chat/completions'],
            ['url' => 'https://other.example/v1', 'label' => 'API.NEW.EXAMPLE'],
            ['url' => 'https://model.example/v1'],
            ['url' => 'https://model.example/v1/'],
            ['url' => 'https://legacy.example/v1/chat/completions'],
        ] as $body) {
            $collision = $this->adminRequest('POST', '/api/v2/ai/providers', $body);
            self::assertSame(422, $collision->getStatusCode(), (string) $collision->getBody());
            self::assertStringNotContainsString('sk-', (string) $collision->getBody());
        }
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ai_providers')->fetchColumn());

        $prefix = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://gateway.example/openai/v1/',
            'label' => '  Gateway prefix  ',
        ]);
        self::assertSame(201, $prefix->getStatusCode(), (string) $prefix->getBody());
        $prefixProvider = $this->json($prefix)['data']['provider'];
        self::assertSame('custom-2', $prefixProvider['id']);
        self::assertSame('Gateway prefix', $prefixProvider['label']);
        self::assertSame('https://gateway.example/openai/v1', $prefixProvider['url']);

        $chat = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://chat.example/v1/chat/completions',
            'label' => 'Chat suffix provider',
        ]);
        self::assertSame(201, $chat->getStatusCode(), (string) $chat->getBody());
        self::assertSame(
            'https://chat.example/v1',
            $this->json($chat)['data']['provider']['url'],
        );
        $rootChat = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://rootchat.example/chat/completions',
            'label' => 'Root chat suffix provider',
        ]);
        self::assertSame(201, $rootChat->getStatusCode(), (string) $rootChat->getBody());
        self::assertSame(
            'https://rootchat.example',
            $this->json($rootChat)['data']['provider']['url'],
        );

        $invalidUrls = [
            'https://127.0.0.1/v1',
            'https://localhost/v1',
            'https://169.254.169.254/latest',
            'https://10.0.0.1/v1',
            'https://2130706433/v1',
            'https://user:pass@api.example/v1',
            'https://api.example/v1?token=secret',
            'https://api.example/v1#fragment',
        ];
        foreach ($invalidUrls as $url) {
            $invalid = $this->adminRequest('POST', '/api/v2/ai/providers', [
                'url' => $url,
                'label' => 'Invalid ' . md5($url),
            ]);
            self::assertSame(422, $invalid->getStatusCode(), $url . ' -> ' . (string) $invalid->getBody());
        }
        $unknownField = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://extra.example/v1',
            'api_key' => 'sk-must-not-persist',
        ]);
        self::assertSame(422, $unknownField->getStatusCode());
        self::assertStringNotContainsString('sk-must-not-persist', (string) $unknownField->getBody());

        $state = $this->json($this->adminRequest('GET', '/api/v2/ai/settings'))['data'];
        self::assertCount(8, $state['providers']);
        self::assertSame('Gateway prefix', $state['providers'][5]['label']);

        // Config/env entries are read-only.
        $readOnly = $this->adminRequest('DELETE', '/api/v2/ai/providers/local');
        self::assertSame(409, $readOnly->getStatusCode());
        $missing = $this->adminRequest('DELETE', '/api/v2/ai/providers/does-not-exist');
        self::assertSame(404, $missing->getStatusCode());

        $removed = $this->adminRequest('DELETE', '/api/v2/ai/providers/custom-1');
        self::assertSame(200, $removed->getStatusCode(), (string) $removed->getBody());
        self::assertSame('custom-1', $this->json($removed)['data']['removed']);
        self::assertSame(404, $this->adminRequest('DELETE', '/api/v2/ai/providers/custom-1')->getStatusCode());

        $recreated = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://api.new.example',
            'label' => 'Recreated provider',
        ]);
        self::assertSame(201, $recreated->getStatusCode(), (string) $recreated->getBody());
        $recreatedProvider = $this->json($recreated)['data']['provider'];
        self::assertNotSame('custom-1', $recreatedProvider['id']);
        self::assertSame('custom-5', $recreatedProvider['id']);

        $actions = $pdo->query('SELECT action, target, details_json FROM audit_log ORDER BY ts')->fetchAll();
        $encodedAudit = json_encode($actions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString('sk-must-not-persist', $encodedAudit);
        self::assertStringContainsString('ai.provider.create', $encodedAudit);
        self::assertStringContainsString('ai.provider.remove', $encodedAudit);
    }

    public function testProviderManagementRequiresAdminSessionAndCsrfAndRejectsGuests(): void
    {
        $body = ['url' => 'https://auth.example/v1', 'label' => 'Auth provider'];
        $missingCsrf = $this->request('POST', '/api/v2/ai/providers', $body, $this->cookie, '');
        self::assertSame(403, $missingCsrf->getStatusCode());
        $anonymous = $this->request('POST', '/api/v2/ai/providers', $body, '', '');
        self::assertSame(401, $anonymous->getStatusCode());

        foreach (['editor', 'user'] as $role) {
            [$cookie, $csrf] = $this->createUserSession($role . '-user', $role);
            $denied = $this->request('POST', '/api/v2/ai/providers', $body, $cookie, $csrf);
            self::assertSame(403, $denied->getStatusCode(), $role . ': ' . (string) $denied->getBody());
            $listed = $this->request('GET', '/api/v2/ai/settings', [], $cookie, $csrf);
            self::assertSame(200, $listed->getStatusCode());
        }

        // The shared user selector and model discovery work for non-admins.
        [$userCookie, $userCsrf] = $this->createUserSession('discovery-user', 'user');
        $discovery = $this->request('POST', '/api/v2/ai/models', ['provider' => 'local'], $userCookie, $userCsrf);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        self::assertSame(['model-one', 'model-two'], $this->json($discovery)['data']['models']);
        $missingCsrfDiscovery = $this->request('POST', '/api/v2/ai/models', ['provider' => 'local'], $userCookie, '');
        self::assertSame(403, $missingCsrfDiscovery->getStatusCode());

        // Guests are ephemeral editors and must never manage shared providers.
        $pdo = (new Database($this->config))->pdo();
        (new SettingsService($pdo, 'test'))->update(['demo_enabled' => 1]);
        $guestLogin = $this->request('POST', '/api/v2/auth/guest', [], '', '');
        self::assertSame(200, $guestLogin->getStatusCode(), (string) $guestLogin->getBody());
        $guestCookie = $this->cookie($guestLogin);
        $guestCsrf = (string) $this->json($guestLogin)['csrf_token'];
        $guestAttempt = $this->request('POST', '/api/v2/ai/providers', $body, $guestCookie, $guestCsrf);
        self::assertSame(403, $guestAttempt->getStatusCode(), (string) $guestAttempt->getBody());
        $guestSettings = $this->request('GET', '/api/v2/ai/settings', [], $guestCookie, $guestCsrf);
        self::assertSame(200, $guestSettings->getStatusCode());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM ai_providers')->fetchColumn());
    }

    public function testDiscoveryUsesCanonicalModelsRoutesConfigCompatibilityAndTransientOrBoundKeys(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://api.public.example',
            'label' => 'Public provider',
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $provider = $this->json($created)['data']['provider'];
        $providerId = (string) $provider['id'];
        self::assertSame('https://api.public.example/v1', $provider['url']);

        // Newly added provider can be discovered before any settings save.
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        $data = $this->json($discovery)['data'];
        self::assertSame($providerId, $data['provider']);
        self::assertSame(['model-one', 'model-two'], $data['models']);
        self::assertFalse($data['truncated']);
        self::assertCount(1, $this->httpRequests);
        $request = $this->httpRequest(0);
        self::assertSame('GET', $request['method']);
        self::assertSame('https://api.public.example/v1/models', $request['url']);
        self::assertSame('', $request['body']);
        self::assertArrayNotHasKey('Authorization', $request['headers']);
        self::assertSame(1, $this->resolverCalls);

        // Nothing is persisted by discovery: settings, provider models and audit
        // contain no discovered model list and no stream of secret data.
        $pdo = (new Database($this->config))->pdo();
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM user_ai_settings')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM ai_session_secrets')->fetchColumn());
        self::assertSame([], $this->json($this->adminRequest('GET', '/api/v2/ai/settings'))['data']['providers'][4]['models']);

        // Transient key overrides any stored key for this provider and is not persisted.
        $transientKey = 'sk-transient-discovery-secret-123';
        $this->httpRequests = [];
        $withTransient = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $providerId,
            'api_key' => $transientKey,
        ]);
        self::assertSame(200, $withTransient->getStatusCode(), (string) $withTransient->getBody());
        self::assertSame(
            'Bearer ' . $transientKey,
            $this->httpRequest(0)['headers']['Authorization'] ?? null,
        );
        self::assertStringNotContainsString($transientKey, (string) $withTransient->getBody());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM ai_session_secrets')->fetchColumn());

        // Save a target-bound session key for the provider; discovery reuses it
        // only for that exact provider identity.
        $storedKey = 'sk-stored-discovery-secret-456';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $providerId,
            'endpoint' => 'https://api.public.example/v1',
            'model' => 'model-one',
            'provider_api_key' => $storedKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $withStored = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(200, $withStored->getStatusCode(), (string) $withStored->getBody());
        self::assertSame(
            'Bearer ' . $storedKey,
            $this->httpRequest(0)['headers']['Authorization'] ?? null,
        );
        self::assertStringNotContainsString($storedKey, (string) $withStored->getBody());

        // Transient key overrides a stored key.
        $this->httpRequests = [];
        $override = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $providerId,
            'api_key' => $transientKey,
        ]);
        self::assertSame(200, $override->getStatusCode(), (string) $override->getBody());
        self::assertSame(
            'Bearer ' . $transientKey,
            $this->httpRequest(0)['headers']['Authorization'] ?? null,
        );

        // A different provider never receives the stored key.
        $this->httpRequests = [];
        $loopback = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'loopback']);
        self::assertSame(200, $loopback->getStatusCode(), (string) $loopback->getBody());
        self::assertSame('http://127.0.0.1:11434/v1/models', $this->httpRequest(0)['url']);
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);

        // Config/env provider IDs (including URL-shaped env IDs) and legacy
        // /chat/completions URL compatibility remain supported.
        $env = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'https://env.example/v1']);
        self::assertSame(200, $env->getStatusCode(), (string) $env->getBody());
        self::assertSame('https://env.example/v1/models', $this->httpRequest(1)['url']);
        $legacy = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'legacy']);
        self::assertSame(200, $legacy->getStatusCode(), (string) $legacy->getBody());
        self::assertSame('https://legacy.example/v1/models', $this->httpRequest(2)['url']);

        // A pre-existing config legacy provider still probes its original path.
        $modelTest = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'legacy',
            'endpoint' => 'https://legacy.example/v1/chat/completions',
            'model' => 'legacy-model',
        ]);
        self::assertSame(200, $modelTest->getStatusCode(), (string) $modelTest->getBody());
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $last = $this->httpRequest(count($this->httpRequests) - 1);
        self::assertSame('https://legacy.example/v1/chat/completions', $last['url']);
        self::assertSame('POST', $last['method']);

        // Discovery audit rows never contain keys.
        $audit = json_encode(
            $pdo->query('SELECT action, target, details_json FROM audit_log')->fetchAll(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        self::assertStringNotContainsString($transientKey, $audit);
        self::assertStringNotContainsString($storedKey, $audit);
    }

    public function testPathFormDiscoveryAliasAcceptsOnlyThePathProviderId(): void
    {
        $this->httpRequests = [];
        $alias = $this->adminRequest('POST', '/api/v2/ai/providers/local/models');
        self::assertSame(200, $alias->getStatusCode(), (string) $alias->getBody());
        self::assertSame('local', $this->json($alias)['data']['provider']);
        self::assertSame('https://model.example/v1/models', $this->httpRequest(0)['url']);

        $mismatch = $this->adminRequest('POST', '/api/v2/ai/providers/local/models', [
            'provider' => 'legacy',
        ]);
        self::assertSame(422, $mismatch->getStatusCode());
        $unknown = $this->adminRequest('POST', '/api/v2/ai/providers/not-a-provider/models');
        self::assertSame(422, $unknown->getStatusCode());
        self::assertCount(1, $this->httpRequests);
    }

    public function testDiscoveryValidatesCapsDeduplicatesAndReportsSanitizedFailures(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://caps.example/v1',
            'label' => 'Caps provider',
        ]);
        $providerId = (string) $this->json($created)['data']['provider']['id'];

        // Invalid/duplicate IDs are ignored and the list is capped at 200.
        $data = [];
        for ($i = 0; $i < 205; $i++) {
            $data[] = ['id' => 'model-' . $i];
        }
        $data[] = ['id' => 'model-0'];
        $data[] = ['id' => ''];
        $data[] = ['id' => 123];
        $data[] = ['id' => "bad\x01id"];
        $data[] = ['id' => str_repeat('m', 129)];
        $data = array_merge($data, [
            ['id' => ' model-trimmed '],
            ['id' => 'model-trimmed'],
        ]);
        $this->httpHandler = fn (): array => [
            'status' => 200,
            'body' => json_encode(['data' => $data], JSON_THROW_ON_ERROR),
        ];
        $capped = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $providerId,
            'api_key' => 'sk-caps-secret',
        ]);
        self::assertSame(200, $capped->getStatusCode(), (string) $capped->getBody());
        $payload = $this->json($capped)['data'];
        self::assertCount(200, $payload['models']);
        self::assertTrue($payload['truncated']);
        self::assertSame('model-0', $payload['models'][0]);
        self::assertNotContains('bad', $payload['models']);
        self::assertNotContains('', $payload['models']);

        // Empty valid list is allowed; input remains a manual-entry concern.
        $this->httpHandler = fn (): array => ['status' => 200, 'body' => '{"data":[]}'];
        $empty = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(200, $empty->getStatusCode(), (string) $empty->getBody());
        self::assertSame([], $this->json($empty)['data']['models']);

        // Invalid response shapes and provider failures are sanitized.
        foreach ([
            ['status' => 200, 'body' => 'not json'],
            ['status' => 200, 'body' => '{"models":[]}'],
            ['status' => 200, 'body' => '{"data":{"id":"not-a-list"}}'],
            ['status' => 500, 'body' => 'upstream leaked sk-caps-secret'],
            ['status' => 401, 'body' => 'upstream rejected'],
        ] as $case) {
            $this->httpHandler = fn (): array => $case;
            $failed = $this->adminRequest('POST', '/api/v2/ai/models', [
                'provider' => $providerId,
                'api_key' => 'sk-caps-secret',
            ]);
            self::assertSame(502, $failed->getStatusCode(), (string) $failed->getBody());
            $body = (string) $failed->getBody();
            self::assertStringNotContainsString('sk-caps-secret', $body);
            self::assertStringNotContainsString('upstream leaked', $body);
            self::assertStringNotContainsString('upstream rejected', $body);
        }
        $this->httpHandler = fn (): array => throw new \RuntimeException('timeout');
        $timeout = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(504, $timeout->getStatusCode());
        $this->httpHandler = fn (): array => throw new \RuntimeException('response_too_large');
        $tooLarge = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(502, $tooLarge->getStatusCode());
        self::assertStringContainsString('too large', (string) $tooLarge->getBody());

        // Validation failures do not call the transport.
        $this->httpRequests = [];
        self::assertSame(422, $this->adminRequest('POST', '/api/v2/ai/models', [])->getStatusCode());
        self::assertSame(422, $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'missing'])->getStatusCode());
        self::assertSame(422, $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $providerId,
            'api_key' => 42,
        ])->getStatusCode());
        self::assertSame(422, $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $providerId,
            'extra' => true,
        ])->getStatusCode());
        self::assertSame([], $this->httpRequests);

        $audit = json_encode(
            (new Database($this->config))->pdo()->query('SELECT action, target, details_json FROM audit_log')->fetchAll(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
        self::assertStringNotContainsString('sk-caps-secret', $audit);
        self::assertStringNotContainsString('upstream leaked', $audit);
    }

    public function testDiscoveryAndCompletionEnforceStrictEgressOnEveryRequest(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://egress.example/v1',
            'label' => 'Egress provider',
        ]);
        $providerId = (string) $this->json($created)['data']['provider']['id'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $providerId,
            'endpoint' => 'https://egress.example/v1',
            'model' => 'egress-model',
            'provider_api_key' => 'sk-egress-secret',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        foreach ([
            ['127.0.0.1'], ['10.0.0.5'], ['172.16.0.1'], ['192.168.1.5'], ['169.254.169.254'],
            ['100.64.1.1'], ['0.0.0.0'], ['198.18.0.1'], ['::1'], ['fc00::1'], ['fe80::1'],
            ['::ffff:127.0.0.1'], ['2001:db8::1'], ['93.184.216.34', '10.0.0.5'],
        ] as $addresses) {
            $this->dns['egress.example'] = $addresses;
            $this->httpRequests = [];
            $discovery = $this->adminRequest('POST', '/api/v2/ai/models', [
                'provider' => $providerId,
                'api_key' => 'sk-egress-secret',
            ]);
            self::assertSame(502, $discovery->getStatusCode(), json_encode($addresses) . ': ' . (string) $discovery->getBody());
            self::assertStringContainsString('blocked by the outbound security policy', (string) $discovery->getBody());
            $completion = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
            self::assertSame(502, $completion->getStatusCode(), json_encode($addresses) . ': ' . (string) $completion->getBody());
            self::assertStringContainsString('blocked by the outbound security policy', (string) $completion->getBody());
            self::assertSame([], $this->httpRequests, 'blocked destinations must make zero transport calls');
        }

        // DNS failures and resolver exceptions fail closed.
        foreach ([[], static function (): array {
            throw new \RuntimeException('resolver failure');
        }] as $dns) {
            $this->dns['egress.example'] = $dns;
            $this->httpRequests = [];
            $failed = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
            self::assertSame(502, $failed->getStatusCode());
            self::assertStringContainsString('could not be resolved securely', (string) $failed->getBody());
            self::assertSame([], $this->httpRequests);
        }

        // DNS rebinding: a public result works, then a later private answer is
        // rejected before any second transport call.
        $this->dns['egress.example'] = [self::PUBLIC_IP];
        $this->httpRequests = [];
        $publicDiscovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(200, $publicDiscovery->getStatusCode(), (string) $publicDiscovery->getBody());
        self::assertCount(1, $this->httpRequests);
        self::assertSame('https://egress.example/v1/models', $this->httpRequest(0)['url']);
        $this->dns['egress.example'] = ['127.0.0.1'];
        $rebound = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(502, $rebound->getStatusCode());
        self::assertCount(1, $this->httpRequests);

        // Completion uses the same strict policy and canonical chat path.
        $this->dns['egress.example'] = [self::PUBLIC_IP];
        $this->httpRequests = [];
        $completion = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $completion->getStatusCode(), (string) $completion->getBody());
        self::assertCount(1, $this->httpRequests);
        $request = $this->httpRequest(0);
        self::assertSame('POST', $request['method']);
        self::assertSame('https://egress.example/v1/chat/completions', $request['url']);
        self::assertSame('Bearer sk-egress-secret', $request['headers']['Authorization'] ?? null);
        $payload = json_decode($request['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('egress-model', $payload['model']);

        // Rebinding before completion also blocks the completion.
        $this->dns['egress.example'] = ['172.16.0.2'];
        $this->httpRequests = [];
        $blockedCompletion = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(502, $blockedCompletion->getStatusCode());
        self::assertSame([], $this->httpRequests);
    }

    public function testAiDisabledMakesZeroModelCallsForDiscoveryTestsAndCompletion(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://disabled.example/v1',
            'label' => 'Disabled provider',
        ]);
        $providerId = (string) $this->json($created)['data']['provider']['id'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $providerId,
            'endpoint' => 'https://disabled.example/v1',
            'model' => 'disabled-model',
            'provider_api_key' => 'sk-disabled-secret',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $this->switchApp($this->testConfig(aiEnabled: false));
        $this->httpRequests = [];
        $beforeResolver = $this->resolverCalls;
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $providerId,
            'api_key' => 'sk-disabled-secret',
        ]);
        self::assertSame(409, $discovery->getStatusCode());
        self::assertStringContainsString('disabled', (string) $discovery->getBody());
        $modelTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(409, $modelTest->getStatusCode());
        $mcpTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'mcp']);
        self::assertSame(409, $mcpTest->getStatusCode());
        self::assertSame([], $this->httpRequests);
        self::assertSame($beforeResolver, $this->resolverCalls);
        self::assertStringNotContainsString('sk-disabled-secret', (string) $discovery->getBody());
    }

    public function testLegacyConfigSessionKeyBindingRemainsCompatible(): void
    {
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'local',
            'endpoint' => 'https://model.example/v1',
            'model' => 'test-model',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertFalse($this->json($save)['data']['configured']['provider_api_key']);

        $legacyKey = 'sk-legacy-config-session-key-123';
        $box = new AiSecretBox($this->root . '/data/ai-secret.key');
        $encrypted = $box->encrypt($legacyKey);
        self::assertIsString($encrypted);
        $legacyBinding = hash('sha256', json_encode([
            'kind' => 'provider',
            'provider' => 'local',
            'endpoint' => 'https://model.example/v1',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $pdo = (new Database($this->config))->pdo();
        $statement = $pdo->prepare(
            'INSERT INTO ai_session_secrets '
            . '(session_id_hash, provider_api_key_enc, provider_key_binding, updated_at) '
            . 'VALUES (:hash, :enc, :binding, :updated_at)'
        );
        $statement->execute([
            ':hash' => hash('sha256', $this->cookie),
            ':enc' => $encrypted,
            ':binding' => $legacyBinding,
            ':updated_at' => time(),
        ]);

        $state = $this->json($this->adminRequest('GET', '/api/v2/ai/settings'))['data'];
        self::assertTrue($state['configured']['provider_api_key']);

        $this->httpRequests = [];
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        self::assertSame('Bearer ' . $legacyKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        $this->httpRequests = [];
        $discover = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'local']);
        self::assertSame(200, $discover->getStatusCode(), (string) $discover->getBody());
        self::assertSame('Bearer ' . $legacyKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        // Saving another setting keeps the legacy-bound credential usable.
        $update = $this->adminRequest('PUT', '/api/v2/ai/settings', ['model' => 'test-model-2']);
        self::assertSame(200, $update->getStatusCode(), (string) $update->getBody());
        self::assertTrue($this->json($update)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $afterUpdate = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $afterUpdate->getStatusCode(), (string) $afterUpdate->getBody());
        self::assertSame('Bearer ' . $legacyKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        // The legacy binding is never accepted for a database-created provider.
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://legacy-bind.example/v1',
            'label' => 'Legacy binding provider',
        ]);
        $createdId = (string) $this->json($created)['data']['provider']['id'];
        $select = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $createdId,
            'endpoint' => 'https://legacy-bind.example/v1',
        ]);
        self::assertSame(200, $select->getStatusCode(), (string) $select->getBody());
        self::assertFalse($this->json($select)['data']['configured']['provider_api_key']);
    }

    public function testRemovalRevokesCallsAndOldKeysCannotCrossToRecreatedEndpoints(): void
    {
        $first = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://reuse.example/v1',
            'label' => 'Reusable provider one',
        ]);
        $firstId = (string) $this->json($first)['data']['provider']['id'];
        $oldKey = 'sk-old-provider-secret-789';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $firstId,
            'endpoint' => 'https://reuse.example/v1',
            'model' => 'reuse-model',
            'provider_api_key' => $oldKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertTrue($this->json($save)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $testBefore = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $testBefore->getStatusCode());
        self::assertSame('Bearer ' . $oldKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);

        $removed = $this->adminRequest('DELETE', '/api/v2/ai/providers/' . $firstId);
        self::assertSame(200, $removed->getStatusCode(), (string) $removed->getBody());
        $stateAfterRemove = $this->json($this->adminRequest('GET', '/api/v2/ai/settings'))['data'];
        self::assertFalse($stateAfterRemove['settings']['provider_endpoint_approved']);
        self::assertFalse($stateAfterRemove['configured']['provider_api_key']);

        // New calls are revoked before any outbound transport or resolver work.
        $this->httpRequests = [];
        $beforeResolver = $this->resolverCalls;
        $testAfter = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(409, $testAfter->getStatusCode());
        $discoverAfter = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $firstId]);
        self::assertSame(422, $discoverAfter->getStatusCode());
        $this->httpRequests = [];
        self::assertSame($beforeResolver, $this->resolverCalls);

        // Recreating the same URL gets a distinct stable ID; the old saved
        // selection/key cannot bind to it and discovery sends no old key.
        $second = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://reuse.example/v1',
            'label' => 'Reusable provider two',
        ]);
        self::assertSame(201, $second->getStatusCode(), (string) $second->getBody());
        $secondProvider = $this->json($second)['data']['provider'];
        $secondId = (string) $secondProvider['id'];
        self::assertNotSame($firstId, $secondId);
        $stateAfterRecreate = $this->json($this->adminRequest('GET', '/api/v2/ai/settings'))['data'];
        self::assertFalse($stateAfterRecreate['settings']['provider_endpoint_approved']);
        self::assertFalse($stateAfterRecreate['configured']['provider_api_key']);

        $this->httpRequests = [];
        $discoverNew = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $secondId]);
        self::assertSame(200, $discoverNew->getStatusCode(), (string) $discoverNew->getBody());
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);

        // Explicitly selecting the new record clears the old stored key.
        $selectNew = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $secondId,
            'endpoint' => 'https://reuse.example/v1',
        ]);
        self::assertSame(200, $selectNew->getStatusCode(), (string) $selectNew->getBody());
        $selected = $this->json($selectNew)['data'];
        self::assertTrue($selected['settings']['provider_endpoint_approved']);
        self::assertFalse($selected['configured']['provider_api_key']);

        $this->httpRequests = [];
        $testNoKey = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $testNoKey->getStatusCode());
        self::assertArrayNotHasKey('Authorization', $this->httpRequest(0)['headers']);
        self::assertStringNotContainsString($oldKey, json_encode($this->httpRequest(0), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        // A new key for the new record works normally.
        $newKey = 'sk-new-provider-secret-901';
        $saveNew = $this->adminRequest('PUT', '/api/v2/ai/settings', ['provider_api_key' => $newKey]);
        self::assertSame(200, $saveNew->getStatusCode());
        self::assertTrue($this->json($saveNew)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $testNew = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $testNew->getStatusCode());
        self::assertSame('Bearer ' . $newKey, $this->httpRequest(0)['headers']['Authorization'] ?? null);
    }

    public function testStrictTransportFailsClosedWhenOnlyUnsafeStreamFallbackExists(): void
    {
        $resolverCalls = 0;
        $http = new AiHttpClient(
            null,
            static function (string $host) use (&$resolverCalls): array {
                $resolverCalls++;

                return ['93.184.216.34'];
            },
            false,
        );
        try {
            $http->request(
                'GET',
                'https://public.example/v1/models',
                ['Accept' => 'application/json'],
                '',
                5,
                4096,
                true,
            );
            self::fail('strict public egress must fail closed when cURL is unavailable');
        } catch (\RuntimeException $exception) {
            self::assertSame('egress_unsupported', $exception->getMessage());
        }
        self::assertSame(1, $resolverCalls);

        // Trusted config endpoints still use the existing bounded stream
        // fallback; no strict policy is applied to them.
        $http = new AiHttpClient(
            static function (): array {
                return ['status' => 200, 'body' => '{"data":[]}'];
            },
            static fn (string $host): array => ['127.0.0.1'],
        );
        $response = $http->request('GET', 'http://127.0.0.1:11434/v1/models', [], '', 5, 4096);
        self::assertSame(200, $response['status']);
    }

    public function testDatabaseProviderWorksInAssistantInferenceFlowWithStrictCompletion(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://assistant-provider.example/v1',
            'label' => 'Assistant provider',
        ]);
        $providerId = (string) $this->json($created)['data']['provider']['id'];
        $lab = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => 'Provider Assistant Lab',
            'networks' => [],
            'nodes' => [],
        ]);
        self::assertSame(201, $lab->getStatusCode(), (string) $lab->getBody());
        $labId = (string) $this->json($lab)['data']['id'];
        $revision = (int) $this->json($lab)['data']['revision'];
        $tokenResponse = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'provider-assistant-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $tokenResponse->getStatusCode());
        $readToken = (string) $this->json($tokenResponse)['data']['token'];

        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $providerId,
            'endpoint' => 'https://assistant-provider.example/v1',
            'model' => 'assistant-model',
            'mcp_token' => $readToken,
            'provider_api_key' => 'sk-assistant-provider-secret',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $this->httpHandler = function (
            string $method,
            string $url,
            array $headers,
            string $body,
        ): array {
            $this->httpRequests[] = [
                'method' => $method,
                'url' => $url,
                'headers' => $headers,
                'body' => $body,
            ];
            $payload = json_decode($body, true);

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-provider',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'unknown') : 'unknown',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => 'Assistant provider answer.'],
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
        $data = $this->json($chat)['data'];
        self::assertSame('Assistant provider answer.', $data['answer']);
        self::assertSame($providerId, $data['provider']);
        self::assertCount(1, $this->httpRequests);
        self::assertSame('https://assistant-provider.example/v1/chat/completions', $this->httpRequest(0)['url']);
        self::assertSame('Bearer sk-assistant-provider-secret', $this->httpRequest(0)['headers']['Authorization'] ?? null);
        self::assertGreaterThan(0, $this->resolverCalls);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function createUserSession(string $username, string $role): array
    {
        $created = $this->adminRequest('POST', '/api/v2/users', [
            'username' => $username,
            'role' => $role,
            'password' => self::OTHER_PASSWORD,
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $login = $this->request('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => self::OTHER_PASSWORD,
        ], '', '');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());

        return [$this->cookie($login), (string) $this->json($login)['csrf_token']];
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
        return $this->request($method, $path, $body, $this->cookie, $this->csrf);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(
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
