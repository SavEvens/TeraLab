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
use TeraLab\Api\Ai\AiProviderPolicy;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\SetupToken;

final class AiProviderHttpLanTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const PUBLIC_IP = '93.184.216.34';

    private string $root;
    private string $configFile;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private string $cookie = '';
    private string $csrf = '';
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    /** @var \Closure(string, string, array<string, string>, string, int, int): array{status: int, body: string} */
    private \Closure $httpHandler;
    /** @var array<string, mixed> */
    private array $dns = [];
    private int $resolverCalls = 0;
    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-ai-http-lan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->configFile = $this->root . '/config.php';
        $this->clearTeralabEnvironment();
        putenv('TERALAB_CONFIG=' . $this->configFile);

        $this->httpRequests = [];
        $this->dns = [];
        $this->resolverCalls = 0;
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
            if ($method === 'GET') {
                return [
                    'status' => 200,
                    'body' => json_encode([
                        'data' => [
                            ['id' => 'http-model-one'],
                            ['id' => 'http-model-two'],
                            ['id' => 'http-model-one'],
                        ],
                    ], JSON_THROW_ON_ERROR),
                ];
            }
            $payload = json_decode($body, true);

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-http-lan',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'unknown') : 'unknown',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => 'OK'],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        };

        $this->writeConfigFile([], $this->defaultProviders());
        $this->config = Config::fromEnvironment();
        $this->installSetupToken($this->config);
        $this->buildApp($this->config);
        $setup = $this->request('POST', '/api/v2/setup', [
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
        foreach ($this->originalEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        $this->remove($this->root);
    }

    public function testAdminCanSelfApprovePrivateLanProviderWithEmptyAllowlist(): void
    {
        $this->rebootConfig([]);
        $url = 'http://192.168.1.29:14444/v1';
        $origin = 'http://192.168.1.29:14444';
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => $url,
            'label' => 'Local LAN self-approved',
            'confirm_lan_origin' => $origin,
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $provider = $this->json($created)['data']['provider'];
        self::assertSame($url, $provider['url']);
        self::assertSame('database', $provider['source']);
        self::assertFalse($provider['read_only']);
        self::assertNoOutbound();

        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $provider['id'],
            'api_key' => 'sk-self-approved-lan-key',
        ]);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        $request = $this->recordedRequest(0);
        self::assertSame('GET', $request['method']);
        self::assertSame($url . '/models', $request['url']);
        self::assertSame('Bearer sk-self-approved-lan-key', $request['headers']['Authorization'] ?? null);
        self::assertSame(0, $this->resolverCalls);

        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $provider['id'],
            'endpoint' => $url,
            'model' => 'http-model-one',
            'provider_api_key' => 'sk-self-approved-lan-key',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $completion = $this->recordedRequest(0);
        self::assertSame('POST', $completion['method']);
        self::assertSame($url . '/chat/completions', $completion['url']);
        self::assertSame('Bearer sk-self-approved-lan-key', $completion['headers']['Authorization'] ?? null);
        self::assertSame(0, $this->resolverCalls);

        $removed = $this->adminRequest('DELETE', '/api/v2/ai/providers/' . $provider['id']);
        self::assertSame(200, $removed->getStatusCode(), (string) $removed->getBody());
        $this->httpRequests = [];
        $after = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $provider['id']]);
        self::assertSame(422, $after->getStatusCode(), (string) $after->getBody());
        self::assertSame([], $this->httpRequests);

        // Re-adding the same endpoint creates a new ID and requires confirmation again.
        $pdo = (new Database($this->config))->pdo();
        $without = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => $url,
            'label' => 'Re-added without confirmation',
        ]);
        self::assertSame(422, $without->getStatusCode(), (string) $without->getBody());
        $readded = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => $url,
            'label' => 'Re-added LAN',
            'confirm_lan_origin' => $origin,
        ]);
        self::assertSame(201, $readded->getStatusCode(), (string) $readded->getBody());
        $readdedProvider = $this->json($readded)['data']['provider'];
        self::assertNotSame($provider['id'], $readdedProvider['id']);
        self::assertSame($url, $readdedProvider['url']);
        self::assertSame(
            1,
            (int) $pdo->query(
                "SELECT COUNT(*) FROM ai_provider_lan_approvals WHERE provider_id = '"
                . $readdedProvider['id'] . "' AND origin = '" . $origin . "'"
            )->fetchColumn(),
        );
        self::assertSame(
            0,
            (int) $pdo->query(
                "SELECT COUNT(*) FROM ai_provider_lan_approvals WHERE provider_id = '"
                . $provider['id'] . "'"
            )->fetchColumn(),
        );
    }

    public function testManagedHttpCanonicalizationAndLanAllowlistPolicy(): void
    {
        self::assertSame('http://api.example/v1', AiProviderPolicy::normalizeManagedBaseUrl('http://api.example'));
        self::assertSame('http://api.example/v1', AiProviderPolicy::normalizeManagedBaseUrl('http://api.example/v1/'));
        self::assertSame('http://api.example/v1', AiProviderPolicy::normalizeManagedBaseUrl('http://api.example:80/v1'));
        self::assertSame('https://api.example/v1', AiProviderPolicy::normalizeManagedBaseUrl('https://api.example:443/v1'));
        self::assertSame(
            'http://api.example/openai/v1',
            AiProviderPolicy::normalizeManagedBaseUrl('http://api.example/openai/v1/'),
        );
        self::assertSame(
            'http://api.example/v1',
            AiProviderPolicy::normalizeManagedBaseUrl('http://api.example/v1/chat/completions'),
        );
        self::assertSame(
            'http://api.example',
            AiProviderPolicy::normalizeManagedBaseUrl('http://api.example/chat/completions'),
        );
        self::assertSame(
            'http://192.168.10.5:8000/v1',
            AiProviderPolicy::normalizeManagedBaseUrl(
                'http://192.168.10.5:8000',
                [],
                'http://192.168.10.5:8000',
            ),
        );
        self::assertSame(
            'https://[fd12:3456::10]:8443/v1',
            AiProviderPolicy::normalizeManagedBaseUrl(
                'https://[fd12:3456:0:0:0:0:0:10]:8443/v1',
                [],
                'https://[fd12:3456::10]:8443',
            ),
        );
        self::assertNull(AiProviderPolicy::managedLanApprovalOrigin('https://api.example/v1'));
        self::assertNull(AiProviderPolicy::managedLanApprovalOrigin('http://127.0.0.1:11434/v1'));
        self::assertSame(
            'http://192.168.10.5:8000',
            AiProviderPolicy::managedLanApprovalOrigin('http://192.168.10.5:8000/v1'),
        );
        self::assertSame(
            ['http://192.168.10.5:8000', 'https://[fd12:3456::10]:8443', 'http://127.0.0.1:80'],
            AiProviderPolicy::normalizeLanOrigins([
                'http://192.168.10.5:8000/',
                'HTTP://192.168.10.5:8000',
                'https://[fd12:3456:0:0:0:0:0:10]:8443',
                'http://127.0.0.1',
                'http://169.254.169.254:80',
                'http://224.0.0.1:8000',
                'http://100.64.0.1:8000',
                'http://10.0.0.0/8',
                'http://*.lan:8000',
                'http://model.lan:8000',
                'http://192.168.10.5:8000/path',
                'http://user:pass@192.168.10.5:8000',
                'ftp://192.168.10.5:8000',
                'https://[fe80::1]:8000',
                'https://[::ffff:192.168.10.5]:8000',
                'https://[2001:db8::1]:8000',
                'not-an-origin',
            ]),
        );
        self::assertSame('http://192.168.10.5:8000', AiProviderPolicy::normalizeLanOrigin(
            'http://192.168.10.5:8000',
        ));
        self::assertNull(AiProviderPolicy::normalizeLanOrigin('http://192.168.10.5:8000/extra'));
        self::assertNull(AiProviderPolicy::normalizeLanOrigin('http://10.0.0.0/8'));
        self::assertNull(AiProviderPolicy::normalizeLanOrigin('http://model.lan:8000'));
        self::assertNull(AiProviderPolicy::normalizeLanOrigin('http://169.254.169.254:80'));

        foreach ([
            'ftp://api.example/v1',
            'ws://api.example/v1',
            'http://user:pass@api.example/v1',
            'https://user:pass@api.example/v1',
            'http://api.example/v1?token=secret',
            'http://api.example/v1#fragment',
            'http://api.example/v1?x=1',
            'http://api.local/v1',
            'http://localhost/v1',
            'http://model.lan/v1',
            'http://2130706433/v1',
            'http://127.1/v1',
            'http://0x7f000001/v1',
            'http://169.254.169.254/latest',
            'http://224.0.0.1:8000/v1',
            'http://100.64.0.1:8000/v1',
            'http://[fe80::1]:8000/v1',
            'http://[::ffff:192.168.10.5]:8000/v1',
            'http://api.example/../v1',
        ] as $invalid) {
            try {
                AiProviderPolicy::normalizeManagedBaseUrl($invalid, [
                    'http://192.168.10.5:8000',
                    'http://169.254.169.254:80',
                    'http://10.0.0.1:8000',
                    'http://[fe80::1]:8000',
                ]);
                self::fail('managed URL must be rejected: ' . $invalid);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        // Ineligible address classes are never LAN-eligible even as exact literals.
        foreach ([
            '169.254.169.254', '169.254.1.1', '100.64.0.1', '0.0.0.0', '224.0.0.1',
            '255.255.255.255', '192.0.2.1', '198.51.100.1', '203.0.113.1', '198.18.0.1',
            'fe80::1', 'ff02::1', '2001:db8::1', '::ffff:192.168.1.5', '::',
        ] as $blocked) {
            self::assertFalse(AiProviderPolicy::isLanEligibleAddress($blocked), $blocked . ' must not be LAN eligible');
        }
        foreach (['10.0.0.1', '172.16.0.1', '172.31.255.254', '192.168.1.5', '127.0.0.1', 'fc00::1', 'fd12:3456::10', '::1'] as $allowed) {
            self::assertTrue(AiProviderPolicy::isLanEligibleAddress($allowed), $allowed . ' must be LAN eligible');
        }
        foreach (['10.0.0.1', '172.16.0.1', '192.168.1.5', 'fc00::1', 'fd12:3456::10'] as $selfApprovable) {
            self::assertTrue(AiProviderPolicy::isGuiApprovableLanAddress($selfApprovable), $selfApprovable . ' must be self-approvable');
        }
        foreach (['127.0.0.1', '::1', '169.254.169.254', '100.64.0.1', '224.0.0.1', 'fe80::1'] as $notSelfApprovable) {
            self::assertFalse(AiProviderPolicy::isGuiApprovableLanAddress($notSelfApprovable), $notSelfApprovable . ' must not be self-approvable');
        }
    }

    public function testStrictManagedTransportPinsPublicDnsAndHandlesHttpHttpsAndLanLiterals(): void
    {
        $resolverCalls = [];
        $executed = [];
        $client = new AiHttpClient(
            null,
            function (string $host) use (&$resolverCalls): array {
                $resolverCalls[] = $host;

                return ['93.184.216.34'];
            },
            true,
            function (
                string $method,
                string $url,
                array $headers,
                string $body,
                int $timeout,
                int $maxBytes,
                array $target,
                array $addresses,
            ) use (&$executed): array {
                $executed[] = [
                    'method' => $method,
                    'url' => $url,
                    'target' => $target,
                    'addresses' => $addresses,
                    'maxBytes' => $maxBytes,
                ];

                return ['status' => 200, 'body' => '{"data":[]}'];
            },
        );

        $https = $client->request(
            'POST',
            'https://api.example/v1/chat/completions',
            ['Accept' => 'application/json'],
            '{}',
            5,
            4096,
            true,
            [],
        );
        self::assertSame(200, $https['status']);
        $http = $client->request(
            'GET',
            'http://api.example/v1/models',
            ['Accept' => 'application/json'],
            '',
            5,
            4096,
            true,
            [],
        );
        self::assertSame(200, $http['status']);
        self::assertSame(['api.example', 'api.example'], $resolverCalls);
        self::assertSame([
            'host' => 'api.example',
            'port' => 443,
            'is_ip' => false,
            'is_lan' => false,
            'scheme' => 'https',
        ], $executed[0]['target']);
        self::assertSame([
            'host' => 'api.example',
            'port' => 80,
            'is_ip' => false,
            'is_lan' => false,
            'scheme' => 'http',
        ], $executed[1]['target']);
        self::assertSame(['93.184.216.34'], $executed[0]['addresses']);
        self::assertSame(
            ['api.example:443:93.184.216.34'],
            AiHttpClient::curlResolveEntries($executed[0]['target'], $executed[0]['addresses']),
        );
        self::assertSame(
            ['api.example:80:93.184.216.34'],
            AiHttpClient::curlResolveEntries($executed[1]['target'], $executed[1]['addresses']),
        );

        $lanHttp = $client->request(
            'GET',
            'http://192.168.10.5:8000/v1/models',
            [],
            '',
            5,
            4096,
            true,
            ['http://192.168.10.5:8000'],
        );
        self::assertSame(200, $lanHttp['status']);
        $lanHttps = $client->request(
            'GET',
            'https://[fd12:3456::10]:8443/v1/models',
            [],
            '',
            5,
            4096,
            true,
            ['https://[fd12:3456::10]:8443'],
        );
        self::assertSame(200, $lanHttps['status']);
        self::assertCount(2, $resolverCalls, 'literal destinations must not perform DNS lookup');
        self::assertSame([
            'host' => '192.168.10.5',
            'port' => 8000,
            'is_ip' => true,
            'is_lan' => true,
            'scheme' => 'http',
        ], $executed[2]['target']);
        self::assertSame([
            'host' => 'fd12:3456::10',
            'port' => 8443,
            'is_ip' => true,
            'is_lan' => true,
            'scheme' => 'https',
        ], $executed[3]['target']);
        self::assertSame(['192.168.10.5'], $executed[2]['addresses']);
        self::assertSame(['fd12:3456::10'], $executed[3]['addresses']);
        self::assertSame([], AiHttpClient::curlResolveEntries($executed[2]['target'], $executed[2]['addresses']));

        // Exact scheme/port allowlist is rechecked at transport.
        foreach ([
            ['https://192.168.10.5:8000/v1/models', ['http://192.168.10.5:8000']],
            ['http://192.168.10.5:8001/v1/models', ['http://192.168.10.5:8000']],
            ['http://192.168.10.5:8000/v1/models', []],
            ['http://192.168.10.5:8000/v1/models', ['http://169.254.169.254:80']],
        ] as [$url, $origins]) {
            try {
                $client->request('GET', $url, [], '', 5, 4096, true, $origins);
                self::fail('unapproved LAN origin must be rejected: ' . $url);
            } catch (\RuntimeException $exception) {
                self::assertSame('egress_blocked', $exception->getMessage());
            }
        }
        self::assertCount(4, $executed);

        // Strict cURL settings disable proxy/redirects and retain TLS checks.
        $strictOptions = AiHttpClient::strictTransportOptions();
        if (defined('CURLOPT_PROXY')) {
            self::assertSame('', $strictOptions[CURLOPT_PROXY] ?? null);
        }
        if (defined('CURLOPT_NOPROXY')) {
            self::assertSame('*', $strictOptions[CURLOPT_NOPROXY] ?? null);
        }
        self::assertFalse($strictOptions[CURLOPT_FOLLOWLOCATION] ?? null);
        self::assertTrue($strictOptions[CURLOPT_SSL_VERIFYPEER] ?? null);
        self::assertSame(2, $strictOptions[CURLOPT_SSL_VERIFYHOST] ?? null);

        // Credentials/query/fragment are blocked before transport too.
        foreach ([
            'https://user:pass@api.example/v1/models',
            'http://api.example/v1/models?x=1',
            'http://api.example/v1/models#frag',
        ] as $url) {
            try {
                $client->request('GET', $url, [], '', 5, 4096, true, []);
                self::fail('unsafe URL must be rejected: ' . $url);
            } catch (\RuntimeException $exception) {
                self::assertSame('egress_blocked', $exception->getMessage());
            }
        }
        self::assertCount(4, $executed);
    }

    public function testLanAllowlistConfigNormalizationAndHttpConfigCompatibility(): void
    {
        $this->writeConfigFile([
            'http://192.168.10.5:8000',
            'HTTP://192.168.10.5:8000/',
            'https://[fd12:3456:0:0:0:0:0:10]:8443',
            'http://127.0.0.1',
            'http://169.254.169.254:80',
            'http://10.0.0.0/8',
            'http://*.lan:8000',
            'http://model.lan:8000',
            'ftp://192.168.10.5:8000',
            'not-an-origin',
        ], $this->defaultProviders());
        $config = Config::fromEnvironment();
        self::assertSame([
            'http://192.168.10.5:8000',
            'https://[fd12:3456::10]:8443',
            'http://127.0.0.1:80',
        ], $config->aiProviderLanOrigins);

        // The environment variable form is comma-separated and overrides the file.
        putenv('TERALAB_AI_PROVIDER_LAN_ORIGINS=http://192.168.20.7:11434, https://[fd00::7]:8443, http://10.0.0.0/8');
        $envConfig = Config::fromEnvironment();
        self::assertSame([
            'http://192.168.20.7:11434',
            'https://[fd00::7]:8443',
        ], $envConfig->aiProviderLanOrigins);
        putenv('TERALAB_AI_PROVIDER_LAN_ORIGINS');

        // Default is empty and denies private literals.
        putenv('TERALAB_CONFIG=/nonexistent/teralab-config.php');
        self::assertSame([], Config::fromEnvironment()->aiProviderLanOrigins);
    }

    public function testCredentialsDoNotCrossSchemeChange(): void
    {
        $this->rebootConfig([], [
            [
                'id' => 'secure-scheme',
                'label' => 'Secure scheme provider',
                'url' => 'https://scheme.example/v1',
                'models' => ['scheme-model'],
            ],
            [
                'id' => 'plain-scheme',
                'label' => 'Plain scheme provider',
                'url' => 'http://scheme.example/v1',
                'models' => ['scheme-model'],
            ],
        ], []);

        $key = 'sk-scheme-bound-secret';
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'secure-scheme',
            'endpoint' => 'https://scheme.example/v1',
            'model' => 'scheme-model',
            'provider_api_key' => $key,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertTrue($this->json($save)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $secure = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'secure-scheme']);
        self::assertSame(200, $secure->getStatusCode(), (string) $secure->getBody());
        self::assertSame('Bearer ' . $key, $this->recordedRequest(0)['headers']['Authorization'] ?? null);

        // Switching scheme/target clears the stored key instead of reusing it.
        $switch = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'plain-scheme',
            'endpoint' => 'http://scheme.example/v1',
            'model' => 'scheme-model',
        ]);
        self::assertSame(200, $switch->getStatusCode(), (string) $switch->getBody());
        self::assertFalse($this->json($switch)['data']['configured']['provider_api_key']);
        $this->httpRequests = [];
        $plain = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'plain-scheme']);
        self::assertSame(200, $plain->getStatusCode(), (string) $plain->getBody());
        self::assertSame('http://scheme.example/v1/models', $this->recordedRequest(0)['url']);
        self::assertArrayNotHasKey('Authorization', $this->recordedRequest(0)['headers']);
        $this->httpRequests = [];
        $plainTest = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $plainTest->getStatusCode(), (string) $plainTest->getBody());
        self::assertSame('http://scheme.example/v1/chat/completions', $this->recordedRequest(0)['url']);
        self::assertArrayNotHasKey('Authorization', $this->recordedRequest(0)['headers']);
        self::assertStringNotContainsString($key, json_encode($this->recordedRequest(0), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function testHttpPublicProviderStillRequiresPublicDnsAndRejectsRedirects(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://redirect.example/v1',
            'label' => 'HTTP redirect guard',
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $providerId = (string) $this->json($created)['data']['provider']['id'];

        $this->dns['redirect.example'] = ['93.184.216.34', '10.0.0.5'];
        $this->httpRequests = [];
        $mixed = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(502, $mixed->getStatusCode(), (string) $mixed->getBody());
        self::assertStringContainsString('blocked by the outbound security policy', (string) $mixed->getBody());
        self::assertSame([], $this->httpRequests);

        $this->dns['redirect.example'] = ['10.0.0.5'];
        $private = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(502, $private->getStatusCode());
        self::assertSame([], $this->httpRequests);

        $this->dns['redirect.example'] = ['93.184.216.34'];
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

            return ['status' => 302, 'body' => ''];
        };
        $this->httpRequests = [];
        $redirect = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $providerId]);
        self::assertSame(502, $redirect->getStatusCode(), (string) $redirect->getBody());
        self::assertStringContainsString('HTTP 302', (string) $redirect->getBody());
        self::assertCount(1, $this->httpRequests, 'redirects must not be followed');
    }

    public function testHttpPublicManagedProviderCanBeAddedDiscoveredAndProbed(): void
    {
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://http-public.example',
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $provider = $this->json($created)['data']['provider'];
        self::assertSame('http://http-public.example/v1', $provider['url']);
        self::assertSame([], $this->httpRequests);
        self::assertSame(0, $this->resolverCalls);

        $transientKey = 'sk-http-transient-test-key';
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $provider['id'],
            'api_key' => $transientKey,
        ]);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        $request = $this->recordedRequest(0);
        self::assertSame('GET', $request['method']);
        self::assertSame('http://http-public.example/v1/models', $request['url']);
        self::assertSame('Bearer ' . $transientKey, $request['headers']['Authorization'] ?? null);
        self::assertSame(1, $this->resolverCalls);

        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $provider['id'],
            'endpoint' => $provider['url'],
            'model' => 'http-model-one',
            'provider_api_key' => $transientKey,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $completion = $this->recordedRequest(0);
        self::assertSame('POST', $completion['method']);
        self::assertSame('http://http-public.example/v1/chat/completions', $completion['url']);
        self::assertSame('Bearer ' . $transientKey, $completion['headers']['Authorization'] ?? null);

        // HTTP explicitly supports keyless providers too.
        $keyless = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://http-keyless.example/v1',
            'label' => 'HTTP keyless',
        ]);
        self::assertSame(201, $keyless->getStatusCode(), (string) $keyless->getBody());
        $keylessId = (string) $this->json($keyless)['data']['provider']['id'];
        $this->httpRequests = [];
        $keylessDiscovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $keylessId]);
        self::assertSame(200, $keylessDiscovery->getStatusCode(), (string) $keylessDiscovery->getBody());
        $keylessRequest = $this->recordedRequest(0);
        self::assertSame('http://http-keyless.example/v1/models', $keylessRequest['url']);
        self::assertArrayNotHasKey('Authorization', $keylessRequest['headers']);
    }

    public function testSelfApprovedLanLiteralOriginsWorkWithExactConfirmationScope(): void
    {
        $this->rebootConfig([]);
        $lan = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://192.168.10.5:8000',
            'label' => 'Self-approved LAN',
            'confirm_lan_origin' => 'http://192.168.10.5:8000',
        ]);
        self::assertSame(201, $lan->getStatusCode(), (string) $lan->getBody());
        $lanProvider = $this->json($lan)['data']['provider'];
        self::assertSame('http://192.168.10.5:8000/v1', $lanProvider['url']);
        $this->assertNoOutbound();
        $pdo = (new Database($this->config))->pdo();
        $approval = $pdo->query(
            "SELECT origin, approved_by FROM ai_provider_lan_approvals WHERE provider_id = '"
            . $lanProvider['id'] . "'"
        )->fetch();
        self::assertIsArray($approval);
        self::assertSame('http://192.168.10.5:8000', $approval['origin']);

        $ula = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'https://[fd12:3456:0:0:0:0:0:10]:8443/v1',
            'label' => 'Self-approved ULA LAN',
            'confirm_lan_origin' => 'https://[fd12:3456::10]:8443',
        ]);
        self::assertSame(201, $ula->getStatusCode(), (string) $ula->getBody());
        self::assertSame(
            'https://[fd12:3456::10]:8443/v1',
            $this->json($ula)['data']['provider']['url'],
        );
        $this->assertNoOutbound();

        foreach ([
            ['url' => 'http://192.168.10.6:8000/v1', 'label' => 'Missing confirmation'],
            ['url' => 'https://192.168.10.7:8000/v1', 'label' => 'Wrong scheme', 'confirm_lan_origin' => 'http://192.168.10.7:8000'],
            ['url' => 'http://192.168.10.8:8001/v1', 'label' => 'Wrong port', 'confirm_lan_origin' => 'http://192.168.10.8:8000'],
            ['url' => 'http://192.168.10.9:8000/v1', 'label' => 'Wrong host', 'confirm_lan_origin' => 'http://192.168.10.10:8000'],
            ['url' => 'https://[fd12:3456::11]:8443/v1', 'label' => 'Non-canonical ULA confirmation', 'confirm_lan_origin' => 'https://[fd12:3456:0:0::11]:8443'],
            ['url' => 'https://169.254.169.254:80/v1', 'label' => 'Metadata even confirmed', 'confirm_lan_origin' => 'https://169.254.169.254:80'],
            ['url' => 'http://224.0.0.1:8000/v1', 'label' => 'Multicast even confirmed', 'confirm_lan_origin' => 'http://224.0.0.1:8000'],
            ['url' => 'http://100.64.0.1:8000/v1', 'label' => 'CGNAT even confirmed', 'confirm_lan_origin' => 'http://100.64.0.1:8000'],
            ['url' => 'http://[fe80::1]:8000/v1', 'label' => 'Link-local even confirmed', 'confirm_lan_origin' => 'http://[fe80::1]:8000'],
            ['url' => 'http://model.lan:8000/v1', 'label' => 'Private hostname denied', 'confirm_lan_origin' => 'http://model.lan:8000'],
        ] as $invalid) {
            $response = $this->adminRequest('POST', '/api/v2/ai/providers', $invalid);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        }
        $this->assertNoOutbound();

        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $lanProvider['id'],
            'api_key' => 'sk-lan-transient-key',
        ]);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        $request = $this->recordedRequest(0);
        self::assertSame('GET', $request['method']);
        self::assertSame('http://192.168.10.5:8000/v1/models', $request['url']);
        self::assertSame('Bearer sk-lan-transient-key', $request['headers']['Authorization'] ?? null);
        self::assertSame(0, $this->resolverCalls, 'literal LAN origin must not perform DNS lookup');

        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $lanProvider['id'],
            'endpoint' => $lanProvider['url'],
            'model' => 'http-model-one',
            'provider_api_key' => 'sk-lan-transient-key',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(200, $test->getStatusCode(), (string) $test->getBody());
        $completion = $this->recordedRequest(0);
        self::assertSame('POST', $completion['method']);
        self::assertSame('http://192.168.10.5:8000/v1/chat/completions', $completion['url']);
        self::assertSame(0, $this->resolverCalls);

        // Removing the managed endpoint atomically removes its approval and blocks calls.
        $removed = $this->adminRequest('DELETE', '/api/v2/ai/providers/' . $lanProvider['id']);
        self::assertSame(200, $removed->getStatusCode(), (string) $removed->getBody());
        self::assertSame(
            0,
            (int) $pdo->query(
                "SELECT COUNT(*) FROM ai_provider_lan_approvals WHERE provider_id = '"
                . $lanProvider['id'] . "'"
            )->fetchColumn(),
        );
        $this->httpRequests = [];
        $revokedDiscovery = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => $lanProvider['id'],
        ]);
        self::assertSame(422, $revokedDiscovery->getStatusCode(), (string) $revokedDiscovery->getBody());
        $revokedCompletion = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(409, $revokedCompletion->getStatusCode(), (string) $revokedCompletion->getBody());
        self::assertSame([], $this->httpRequests, 'removed approval must block before transport');
    }

    public function testOperatorAllowlistLoopbackAndLegacyRecordCompatibility(): void
    {
        $this->rebootConfig(['http://127.0.0.1:11435']);
        $loop = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://127.0.0.1:11435/v1',
            'label' => 'Operator-approved loopback',
        ]);
        self::assertSame(201, $loop->getStatusCode(), (string) $loop->getBody());
        $loopProvider = $this->json($loop)['data']['provider'];
        $this->assertNoOutbound();
        $this->httpRequests = [];
        $loopDiscovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $loopProvider['id']]);
        self::assertSame(200, $loopDiscovery->getStatusCode(), (string) $loopDiscovery->getBody());
        self::assertSame('http://127.0.0.1:11435/v1/models', $this->recordedRequest(0)['url']);

        $loopConfirm = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://127.0.0.1:11436/v1',
            'label' => 'Loopback self-approval denied',
            'confirm_lan_origin' => 'http://127.0.0.1:11436',
        ]);
        self::assertSame(422, $loopConfirm->getStatusCode(), (string) $loopConfirm->getBody());
        $loopNotAllowed = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://127.0.0.1:11437/v1',
            'label' => 'Loopback not allowlisted',
        ]);
        self::assertSame(422, $loopNotAllowed->getStatusCode(), (string) $loopNotAllowed->getBody());

        $this->rebootConfig([]);
        $this->httpRequests = [];
        $loopBlocked = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $loopProvider['id']]);
        self::assertSame(502, $loopBlocked->getStatusCode(), (string) $loopBlocked->getBody());
        self::assertSame([], $this->httpRequests);

        // A pre-existing GUI row has no DB approval and is not grandfathered;
        // it keeps old operator-allowlist compatibility only.
        $pdo = (new Database($this->config))->pdo();
        $now = time();
        $pdo->prepare(
            'INSERT INTO ai_providers (id, label, url, created_at, created_by) '
            . 'VALUES (:id, :label, :url, :created_at, :created_by)'
        )->execute([
            ':id' => 'legacy-db-lan',
            ':label' => 'Legacy DB LAN row',
            ':url' => 'http://192.168.77.7:8000/v1',
            ':created_at' => $now,
            ':created_by' => null,
        ]);
        self::assertSame(
            0,
            (int) $pdo->query("SELECT COUNT(*) FROM ai_provider_lan_approvals WHERE provider_id = 'legacy-db-lan'")->fetchColumn(),
        );
        $this->rebootConfig(['http://192.168.77.7:8000']);
        $legacyAllowed = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'legacy-db-lan']);
        self::assertSame(200, $legacyAllowed->getStatusCode(), (string) $legacyAllowed->getBody());
        $this->rebootConfig([]);
        $this->httpRequests = [];
        $legacyBlocked = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'legacy-db-lan']);
        self::assertSame(502, $legacyBlocked->getStatusCode(), (string) $legacyBlocked->getBody());
        self::assertSame([], $this->httpRequests);
    }

    public function testSelfApprovedLanProviderWorksForAssistantChatAndRemovalBlocksIt(): void
    {
        $this->rebootConfig([]);
        $created = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://192.168.30.5:8000/v1',
            'label' => 'Self-approved LAN assistant',
            'confirm_lan_origin' => 'http://192.168.30.5:8000',
        ]);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $provider = $this->json($created)['data']['provider'];
        $lab = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => 'LAN Assistant Lab',
            'networks' => [],
            'nodes' => [],
        ]);
        self::assertSame(201, $lab->getStatusCode(), (string) $lab->getBody());
        $labId = (string) $this->json($lab)['data']['id'];
        $revision = (int) $this->json($lab)['data']['revision'];
        $tokenResponse = $this->adminRequest('POST', '/api/v2/system/tokens', [
            'name' => 'lan-assistant-read',
            'scopes' => ['read'],
        ]);
        self::assertSame(201, $tokenResponse->getStatusCode(), (string) $tokenResponse->getBody());
        $readToken = (string) $this->json($tokenResponse)['data']['token'];
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => $provider['id'],
            'endpoint' => $provider['url'],
            'model' => 'lan-assistant-model',
            'mcp_token' => $readToken,
            'provider_api_key' => 'sk-lan-assistant-key',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $chat = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(200, $chat->getStatusCode(), (string) $chat->getBody());
        $request = $this->recordedRequest(0);
        self::assertSame('POST', $request['method']);
        self::assertSame('http://192.168.30.5:8000/v1/chat/completions', $request['url']);
        self::assertSame('Bearer sk-lan-assistant-key', $request['headers']['Authorization'] ?? null);
        self::assertSame(0, $this->resolverCalls);

        $removed = $this->adminRequest('DELETE', '/api/v2/ai/providers/' . $provider['id']);
        self::assertSame(200, $removed->getStatusCode(), (string) $removed->getBody());
        $this->httpRequests = [];
        $blocked = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/assistant', [
            'action' => 'explain_topology',
            'revision' => $revision,
        ]);
        self::assertSame(409, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame([], $this->httpRequests);
    }

    public function testApprovalIsTiedToExactManagedProviderIdAndOrigin(): void
    {
        $this->rebootConfig([]);
        $approved = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://192.168.40.5:8000/v1',
            'label' => 'Approved row',
            'confirm_lan_origin' => 'http://192.168.40.5:8000',
        ]);
        self::assertSame(201, $approved->getStatusCode(), (string) $approved->getBody());
        $approvedProvider = $this->json($approved)['data']['provider'];
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $approvedProvider['id']]);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());

        // A separate row on the same scheme/IP/port (different path) has no
        // approval of its own and must not inherit another row's approval.
        $pdo = (new Database($this->config))->pdo();
        $pdo->prepare(
            'INSERT INTO ai_providers (id, label, url, created_at, created_by) '
            . 'VALUES (:id, :label, :url, :created_at, :created_by)'
        )->execute([
            ':id' => 'unapproved-peer-row',
            ':label' => 'Unapproved peer row',
            ':url' => 'http://192.168.40.5:8000/other/v1',
            ':created_at' => time(),
            ':created_by' => null,
        ]);
        $this->httpRequests = [];
        $blocked = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'unapproved-peer-row']);
        self::assertSame(502, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertStringContainsString('blocked by the outbound security policy', (string) $blocked->getBody());
        self::assertSame([], $this->httpRequests);

        // The exact approved row still works after the peer row is denied.
        $stillOk = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => $approvedProvider['id']]);
        self::assertSame(200, $stillOk->getStatusCode(), (string) $stillOk->getBody());
    }

    public function testProtectedAwsIpv6UlaMetadataBlockRejectedByPolicyAndConfig(): void
    {
        foreach ([
            'fd00:ec2::1',
            'fd00:ec2::254',
            'fd00:0ec2::1',
            'fd00:ec2:1::10',
            'fd00:ec2:ffff:ffff:ffff:ffff:ffff:ffff',
        ] as $protected) {
            self::assertFalse(
                AiProviderPolicy::isGuiApprovableLanAddress($protected),
                $protected . ' must not be GUI-approvable',
            );
            self::assertFalse(
                AiProviderPolicy::isLanEligibleAddress($protected),
                $protected . ' must not be operator-allowlist eligible',
            );
            self::assertNull(AiProviderPolicy::normalizeLanOrigin('http://[' . $protected . ']:8000'));
            try {
                AiProviderPolicy::normalizeManagedBaseUrl(
                    'http://[' . $protected . ']:8000/v1',
                    [],
                    'http://[' . $protected . ']:8000',
                );
                self::fail($protected . ' managed URL must be rejected with confirmation');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        // Nearby legitimate ULA literals remain unaffected.
        foreach (['fd12:3456::10', 'fd00:ec3::1', 'fd00:ec1::1', 'fc00::1'] as $allowed) {
            self::assertTrue(AiProviderPolicy::isGuiApprovableLanAddress($allowed), $allowed . ' must remain app-approvable');
            self::assertTrue(AiProviderPolicy::isLanEligibleAddress($allowed), $allowed . ' must remain LAN eligible');
        }
        $config = Config::forTests(
            $this->root,
            $this->root . '/data',
            aiProviderLanOrigins: [
                'http://[fd00:ec2::1]:8000',
                'http://[fd00:ec2::254]:80',
                'https://[fd00:ec2:1::5]:8443',
                'https://[fd00:ec3::1]:8443',
            ],
        );
        self::assertSame(['https://[fd00:ec3::1]:8443'], $config->aiProviderLanOrigins);
    }

    public function testProtectedAwsIpv6UlaMetadataBlockRejectedForGuiConfirmation(): void
    {
        $this->rebootConfig([]);
        foreach ([
            ['url' => 'http://[fd00:ec2::1]:8000/v1', 'label' => 'Protected block', 'confirm_lan_origin' => 'http://[fd00:ec2::1]:8000'],
            ['url' => 'https://[fd00:ec2::254]:8443/v1', 'label' => 'Protected metadata', 'confirm_lan_origin' => 'https://[fd00:ec2::254]:8443'],
            ['url' => 'http://[fd00:0ec2:1::1]:8000/v1', 'label' => 'Protected canonical', 'confirm_lan_origin' => 'http://[fd00:ec2:1::1]:8000'],
        ] as $body) {
            $response = $this->adminRequest('POST', '/api/v2/ai/providers', $body);
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        }
        $this->assertNoOutbound();
    }

    public function testProtectedAwsIpv6UlaMetadataBlockRejectedForTamperedApprovalAndOperatorAllowlist(): void
    {
        $this->rebootConfig(['http://[fd00:ec2::1]:8000']);
        $pdo = (new Database($this->config))->pdo();
        $now = time();
        $pdo->prepare(
            'INSERT INTO ai_providers (id, label, url, created_at, created_by) '
            . 'VALUES (:id, :label, :url, :created_at, :created_by)'
        )->execute([
            ':id' => 'protected-tampered',
            ':label' => 'Protected tampered row',
            ':url' => 'http://[fd00:ec2::1]:8000/v1',
            ':created_at' => $now,
            ':created_by' => null,
        ]);
        $pdo->prepare(
            'INSERT INTO ai_provider_lan_approvals (provider_id, origin, approved_by, approved_at) '
            . 'VALUES (:provider_id, :origin, :approved_by, :approved_at)'
        )->execute([
            ':provider_id' => 'protected-tampered',
            ':origin' => 'http://[fd00:ec2::1]:8000',
            ':approved_by' => null,
            ':approved_at' => $now,
        ]);
        self::assertNull(
            (new \TeraLab\Api\Ai\AiProviderRegistry($this->config, $pdo))
                ->approvedLanOrigin('protected-tampered'),
        );
        $this->httpRequests = [];
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', [
            'provider' => 'protected-tampered',
            'api_key' => 'sk-protected-never-sent',
        ]);
        self::assertSame(502, $discovery->getStatusCode(), (string) $discovery->getBody());
        self::assertStringContainsString('blocked by the outbound security policy', (string) $discovery->getBody());
        self::assertStringNotContainsString('sk-protected-never-sent', (string) $discovery->getBody());

        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'provider' => 'protected-tampered',
            'endpoint' => 'http://[fd00:ec2::1]:8000/v1',
            'model' => 'protected-model',
            'provider_api_key' => 'sk-protected-never-sent',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $this->httpRequests = [];
        $test = $this->adminRequest('POST', '/api/v2/ai/test', ['target' => 'model']);
        self::assertSame(502, $test->getStatusCode(), (string) $test->getBody());
        self::assertSame([], $this->httpRequests, 'protected metadata must never reach transport');
        self::assertSame(0, $this->resolverCalls);
    }

    public function testProtectedAwsIpv6UlaMetadataBlockRejectedForTrustedConfigAndNonStrictTransport(): void
    {
        $this->rebootConfig([], [
            [
                'id' => 'protected-config-provider',
                'label' => 'Protected config provider',
                'url' => 'http://[fd00:ec2::1]:8000/v1',
                'models' => ['protected-model'],
            ],
        ]);
        $this->httpRequests = [];
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'protected-config-provider']);
        self::assertSame(502, $discovery->getStatusCode(), (string) $discovery->getBody());
        self::assertSame([], $this->httpRequests, 'trusted config must not contact protected metadata');

        $calls = 0;
        $http = new AiHttpClient(function () use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => '{"data":[]}'];
        });
        try {
            $http->request('GET', 'http://[fd00:ec2::254]:8000/v1/models', [], '', 5, 4096);
            self::fail('non-strict transport must also reject protected metadata');
        } catch (\RuntimeException $exception) {
            self::assertSame('egress_blocked', $exception->getMessage());
        }
        self::assertSame(0, $calls);
    }

    public function testTrustedConfigEnvAllowsHttpModelProvidersAndKeepsMcpHttpsPolicy(): void
    {
        $this->rebootConfig([], [
            ['id' => 'http-public', 'label' => 'HTTP public', 'url' => 'http://insecure.example/v1'],
            ['id' => 'https-private', 'label' => 'Private HTTPS', 'url' => 'https://10.1.2.3:8443/v1'],
            ['id' => 'http-private', 'label' => 'Private HTTP', 'url' => 'http://192.168.5.5:8000/v1'],
            ['id' => 'http-loopback', 'label' => 'Loopback HTTP', 'url' => 'http://127.0.0.1:11434/v1'],
        ], [
            ['id' => 'mcp-https', 'url' => 'https://peer.example/mcp'],
            ['id' => 'mcp-http-public', 'url' => 'http://peer.example/mcp'],
            ['id' => 'mcp-http-loop', 'url' => 'http://127.0.0.1:9000/mcp'],
        ]);
        $state = $this->json($this->adminRequest('GET', '/api/v2/ai/settings'))['data'];
        $providerIds = array_column($state['providers'], 'id');
        self::assertSame(['http-public', 'https-private', 'http-private', 'http-loopback'], $providerIds);
        self::assertSame(
            'http://insecure.example/v1',
            $state['providers'][0]['url'],
        );
        self::assertSame(
            'http://192.168.5.5:8000/v1',
            $state['providers'][2]['url'],
        );

        $mcpUrls = array_column($state['mcp_servers'], 'url');
        self::assertContains('https://peer.example/mcp', $mcpUrls);
        self::assertContains('http://127.0.0.1:9000/mcp', $mcpUrls);
        self::assertNotContains('http://peer.example/mcp', $mcpUrls, 'MCP must keep its HTTPS policy');

        $this->httpRequests = [];
        $discovery = $this->adminRequest('POST', '/api/v2/ai/models', ['provider' => 'http-public']);
        self::assertSame(200, $discovery->getStatusCode(), (string) $discovery->getBody());
        $request = $this->recordedRequest(0);
        self::assertSame('http://insecure.example/v1/models', $request['url']);
        self::assertSame(0, $this->resolverCalls, 'trusted config/env provider keeps bounded legacy transport');
    }

    public function testProviderRequestsCannotSupplyAllowlistAndDefaultDeniesPrivate(): void
    {
        $private = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://192.168.1.5:8000/v1',
            'label' => 'Unconfirmed private',
        ]);
        self::assertSame(422, $private->getStatusCode(), (string) $private->getBody());
        $privateWide = $this->adminRequest('POST', '/api/v2/ai/providers', [
            'url' => 'http://192.168.1.5:8000/v1',
            'label' => 'Wildcard confirmation',
            'confirm_lan_origin' => 'http://192.168.1.0/24',
        ]);
        self::assertSame(422, $privateWide->getStatusCode(), (string) $privateWide->getBody());

        foreach ([
            ['url' => 'https://public.example/v1', 'ai_provider_lan_origins' => ['http://192.168.1.5:8000']],
            ['url' => 'https://public.example/v1', 'lan_origins' => ['http://192.168.1.5:8000']],
        ] as $body) {
            $attempt = $this->adminRequest('POST', '/api/v2/ai/providers', $body);
            self::assertSame(422, $attempt->getStatusCode());
        }
        $settingsAttempt = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'ai_provider_lan_origins' => ['http://192.168.1.5:8000'],
        ]);
        self::assertSame(422, $settingsAttempt->getStatusCode());
        $this->assertNoOutbound();
    }

    private function assertNoOutbound(): void
    {
        self::assertSame([], $this->httpRequests, 'admission/validation must not perform HTTP');
        self::assertSame(0, $this->resolverCalls, 'admission/validation must not perform DNS lookup');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultProviders(): array
    {
        return [
            [
                'id' => 'local',
                'label' => 'Local test model',
                'url' => 'https://model.example/v1',
                'models' => ['test-model'],
            ],
            [
                'id' => 'loopback',
                'label' => 'Loopback self-hosted',
                'url' => 'http://127.0.0.1:11434/v1',
                'models' => [],
            ],
        ];
    }

    /**
     * @param list<string> $lanOrigins
     * @param list<array<string, mixed>> $providers
     * @param list<array<string, mixed>> $mcpServers
     */
    private function writeConfigFile(array $lanOrigins, array $providers, array $mcpServers = []): void
    {
        $config = [
            'root' => $this->root,
            'data_dir' => $this->root . '/data',
            'db_path' => $this->root . '/data/database.sdb',
            'labs_dir' => $this->root . '/labs',
            'templates_dir' => $this->root . '/data/templates',
            'images_dir' => $this->root . '/data/images',
            'agent_socket' => $this->root . '/data/agent.sock',
            'agent_secret_file' => $this->root . '/data/agent.secret',
            'setup_token_file' => $this->root . '/data/setup.token',
            'cookie_secure' => false,
            'environment' => 'test',
            'ai_enabled' => true,
            'ai_providers' => $providers,
            'ai_provider_lan_origins' => $lanOrigins,
            'ai_mcp_servers' => $mcpServers,
            'mcp_enabled' => true,
            'mcp_allowed_hosts' => ['localhost'],
            'ai_request_timeout_seconds' => 5,
            'ai_max_message_bytes' => 1024,
            'ai_max_output_tokens' => 256,
        ];
        file_put_contents($this->configFile, "<?php\nreturn " . var_export($config, true) . ";\n");
    }

    /**
     * @param list<string> $lanOrigins
     * @param list<array<string, mixed>>|null $providers
     * @param list<array<string, mixed>>|null $mcpServers
     */
    private function rebootConfig(array $lanOrigins, ?array $providers = null, ?array $mcpServers = null): void
    {
        $this->writeConfigFile($lanOrigins, $providers ?? $this->defaultProviders(), $mcpServers ?? []);
        $this->config = Config::fromEnvironment();
        $this->buildApp($this->config);
    }

    private function buildApp(Config $config): void
    {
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

    private function clearTeralabEnvironment(): void
    {
        foreach ([
            'TERALAB_CONFIG', 'TERALAB_ROOT', 'TERALAB_DATA_DIR', 'TERALAB_DB', 'TERALAB_LABS',
            'TERALAB_COOKIE_SECURE', 'TERALAB_SESSION_TTL', 'TERALAB_ENV', 'TERALAB_TRUSTED_PROXIES',
            'TERALAB_SETUP_TOKEN_FILE', 'TERALAB_TEMPLATES_DIR', 'TERALAB_IMAGES_DIR',
            'TERALAB_AGENT_SOCKET', 'TERALAB_AGENT_SECRET_FILE',
            'TERALAB_MCP_ENABLED', 'TERALAB_MCP_ALLOWED_ORIGINS', 'TERALAB_MCP_ALLOWED_HOSTS',
            'TERALAB_MCP_DISABLED_TOOLS', 'TERALAB_MCP_DISABLED_GROUPS', 'TERALAB_MCP_MAX_BODY_BYTES',
            'TERALAB_MCP_MAX_FILE_BYTES', 'TERALAB_MCP_RATE_LIMIT_MAX', 'TERALAB_MCP_RATE_LIMIT_WINDOW',
            'TERALAB_AI_ENABLED', 'TERALAB_AI_PROVIDERS', 'TERALAB_AI_MCP_SERVERS',
            'TERALAB_AI_PROVIDER_LAN_ORIGINS',
            'TERALAB_AI_REQUEST_TIMEOUT', 'TERALAB_AI_MAX_CONTEXT_BYTES',
            'TERALAB_AI_MAX_MESSAGE_BYTES', 'TERALAB_AI_MAX_OUTPUT_TOKENS',
            'TERALAB_AI_GENERATE_MAX_FILES', 'TERALAB_AI_GENERATE_MAX_FILE_BYTES',
            'TERALAB_AI_GENERATE_MAX_TOTAL_BYTES', 'TERALAB_AI_GENERATE_MAX_PROMPT_BYTES',
            'TERALAB_AI_GENERATE_MAX_OUTPUT_TOKENS', 'TERALAB_AI_GENERATE_MAX_REVISIONS',
        ] as $key) {
            $this->originalEnv[$key] = getenv($key);
            putenv($key);
        }
    }

    /**
     * @return array{method: string, url: string, headers: array<string, string>, body: string}
     */
    private function recordedRequest(int $index): array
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
