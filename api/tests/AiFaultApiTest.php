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
use Symfony\Component\Yaml\Yaml;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Ai\AiHttpClient;
use TeraLab\Api\Ai\GenerationProposalStore;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

final class AiFaultApiTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const EDITOR_PASSWORD = 'Editor-Password-2026!';
    private const PROVIDER_URL = 'https://model.example/v1';
    private const PEER_MCP_URL = 'https://peer.example/mcp';

    private const READ_WRITE_TOOLS = [
        'list_templates',
        'get_template',
        'list_labs',
        'get_lab',
        'project_get',
        'project_read_file',
        'project_validate',
        'project_upload_begin',
        'project_upload_file',
        'project_upload_complete',
        'project_upload_abort',
        'project_import',
    ];

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private AgentClient $agent;
    private string $cookie = '';
    private string $csrf = '';
    private string $configuredMcpToken = '';
    /** @var list<array<string, mixed>> */
    private array $agentRunningNodes = [];
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    /** @var \Closure(array<string, mixed>): (string|array{status: int, body: string}) */
    private \Closure $modelHandler;
    /** @var (\Closure(string, array<string, mixed>, array<string, string>): array{status: int, body: string})|null */
    private ?\Closure $remoteMcpHandler = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-fault-api-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        foreach (['vpcs', 'iol'] as $id) {
            file_put_contents(
                $this->root . '/data/templates/' . $id . '.yaml',
                (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'),
            );
        }
        $this->httpRequests = [];
        $this->remoteMcpHandler = null;
        $this->agentRunningNodes = [];
        $this->modelHandler = fn (array $payload): string => '{}';
        $this->config = $this->testConfig();
        $this->installSetupToken($this->config);
        $this->agent = new AgentClient($this->config, function (): array {
            return [200, json_encode([
                'ok' => true,
                'result' => [
                    'state' => 'stopped',
                    'ready' => false,
                    'nodes' => $this->agentRunningNodes,
                ],
            ], JSON_THROW_ON_ERROR)];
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

    /**
     * @param list<string> $mcpDisabledTools
     * @param list<array<string, mixed>> $providers
     */
    private function testConfig(
        bool $mcpEnabled = true,
        bool $aiEnabled = true,
        array $mcpDisabledTools = [],
        array $providers = [],
        int $maxFiles = 16,
        int $maxFileBytes = 16384,
        int $maxTotalBytes = 32768,
        int $maxPromptBytes = 65536,
        int $maxOutputTokens = 2048,
    ): Config {
        if ($providers === []) {
            $providers = [
                ['id' => 'local', 'label' => 'Local model', 'url' => self::PROVIDER_URL, 'models' => ['test-model']],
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
            aiMcpServers: [
                ['id' => 'peer', 'label' => 'Peer MCP', 'url' => self::PEER_MCP_URL],
            ],
            aiRequestTimeout: 5,
            aiMaxMessageBytes: 4096,
            aiGenerateMaxFiles: $maxFiles,
            aiGenerateMaxFileBytes: $maxFileBytes,
            aiGenerateMaxTotalBytes: $maxTotalBytes,
            aiGenerateMaxPromptBytes: $maxPromptBytes,
            aiGenerateMaxOutputTokens: $maxOutputTokens,
            aiGenerateMaxRevisions: 3,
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
            if ($url === self::PEER_MCP_URL) {
                $decoded = json_decode($body, true, 64);
                if (!is_array($decoded)) {
                    return ['status' => 400, 'body' => '{"error":{"code":-32700,"message":"bad json"}}'];
                }
                if ($this->remoteMcpHandler !== null) {
                    return ($this->remoteMcpHandler)($method, $decoded, $headers);
                }

                return ['status' => 502, 'body' => '{"error":"remote unavailable"}'];
            }
            $payload = json_decode($body, true, 64);
            $result = ($this->modelHandler)(is_array($payload) ? $payload : []);
            if (is_array($result)) {
                return ['status' => (int) $result['status'], 'body' => (string) $result['body']];
            }

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'chatcmpl-test',
                    'model' => is_array($payload) ? ($payload['model'] ?? 'test-model') : 'test-model',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => $result],
                        'finish_reason' => 'stop',
                    ]],
                ], JSON_THROW_ON_ERROR),
            ];
        });

        return (new App($config, $this->agent, null, null, $http))->create();
    }

    private function switchApp(Config $config): void
    {
        $this->config = $config;
        $this->app = $this->makeApp($config);
    }

    /**
     * @return array<string, string>
     */
    private function sourceProjectFiles(string $name = 'Branch Office Lab'): array
    {
        return [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: fault-source\n  name: " . json_encode($name, JSON_THROW_ON_ERROR) . "\n  description: Reference lab for the editor.\nlayout:\n  mode: grid\ntopology:\n  source: ./topologies/root.yaml\n",
            'topologies/root.yaml' => <<<'YAML'
apiVersion: teralab.io/v2
kind: Topology
metadata:
  id: fault-root
  name: Fault root
devices:
  - id: R1
    name: Router 1
    template: vpcs
    ports: 2
    config:
      startup:
        - inline: |
            hostname R1
            !
            ip default-gateway 10.0.12.1
            ip route 192.168.20.0 255.255.255.0 10.0.12.2
            interface Ethernet0/1
             encapsulation dot1Q 10
  - id: R2
    name: Router 2
    template: vpcs
    ports: 2
    config:
      startup:
        - source: ../configs/r2.cfg
networks:
  lan:
    name: Example LAN
# preserve this comment
links:
  - endpoints:
      - {device: R1, interface: eth0}
      - {device: R2, interface: eth0}
  - name: r1-lan
    endpoints:
      - {device: R1, interface: eth1}
      - {network: lan}
  - endpoints:
      - {device: R2, interface: eth1}
      - {network: lan}
YAML,
            'configs/r2.cfg' => <<<'CFG'
hostname R2
! keep this comment
ip default-gateway 10.0.12.1
ip route 192.168.30.0 255.255.255.0 10.0.12.2
interface Ethernet0/1
 switchport access vlan 10
CFG,
        ];
    }

    private function createSourceLab(string $name = 'Branch Office Lab'): string
    {
        return $this->createSourceLabFromFiles($this->sourceProjectFiles($name), $name);
    }

    /**
     * @param array<string, string> $files
     */
    private function createSourceLabFromFiles(array $files, string $name): string
    {
        $create = $this->adminRequest('POST', '/api/v2/project-uploads');
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $uploadId = (string) $this->json($create)['data']['id'];
        foreach ($files as $path => $contents) {
            $put = $this->putUploadFile($uploadId, $path, $contents);
            self::assertSame(200, $put->getStatusCode(), (string) $put->getBody());
        }
        $complete = $this->adminRequest('POST', '/api/v2/project-uploads/' . $uploadId . '/complete');
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        $import = $this->adminRequest('POST', '/api/v2/labs/import', [
            'uploadId' => $uploadId,
            'root' => 'lab.yaml',
        ]);
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $data = $this->json($import)['data'];
        self::assertSame($name, $data['name']);

        return (string) $data['id'];
    }

    private function putUploadFile(string $uploadId, string $path, string $contents): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'PUT',
            '/api/v2/project-uploads/' . $uploadId . '/files?path=' . rawurlencode($path),
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTPS' => 'on'],
        )->withCookieParams([Config::COOKIE_NAME => $this->cookie])
            ->withHeader('X-CSRF-Token', $this->csrf)
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', (string) strlen($contents))
            ->withHeader('X-Content-SHA256', hash('sha256', $contents))
            ->withBody((new StreamFactory())->createStream($contents));

        return $this->app->handle($request);
    }

    /**
     * @return array{
     *     lab_id: string,
     *     project_revision: int,
     *     project_hash: string,
     *     categories: list<array<string, mixed>>,
     *     difficulties: list<string>,
     *     modes: list<array<string, mixed>>,
     *     recipes: list<array<string, mixed>>,
     *     targets: list<array<string, mixed>>
     * }
     */
    private function faultOptions(string $labId): array
    {
        $response = $this->adminRequest('GET', '/api/v2/labs/' . $labId . '/ai/faults/options');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param list<string> $scopes
     * @return array{0: string, 1: string}
     */
    private function createToken(string $name, array $scopes): array
    {
        $response = $this->adminRequest('POST', '/api/v2/system/tokens', ['name' => $name, 'scopes' => $scopes]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];

        return [(string) $data['token'], (string) $data['id']];
    }

    private function configureSettings(): void
    {
        [$token] = $this->createToken('fault-rw', ['read', 'write']);
        $this->configuredMcpToken = $token;
        $response = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $token,
            'provider_api_key' => 'sk-provider-fault-secret',
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    private function modelFault(
        string $recipeId,
        string $targetId,
        string $narrative = 'Model narrative marker.',
        string $objective = 'Model objective marker.',
    ): void {
        $this->modelHandler = fn (array $payload): string => json_encode([
                'type' => 'fault',
                'recipe_id' => $recipeId,
                'target_id' => $targetId,
                'narrative' => $narrative,
                'teaching_objective' => $objective,
            ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string}
     */
    private function rpcResult(array $payload): array
    {
        return [
            'status' => 200,
            'body' => json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => $payload,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function labs(): array
    {
        $response = $this->adminRequest('GET', '/api/v2/labs');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function project(string $labId): array
    {
        $response = $this->adminRequest('GET', '/api/v2/labs/' . $labId . '/project');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return $data;
    }

    private function projectFile(string $labId, string $path): string
    {
        $response = $this->adminRequest('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode($path));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertIsArray($data);

        return (string) $data['content'];
    }

    /** @return list<string> */
    private function logs(): array
    {
        $path = $this->config->dataDir . '/logs/api.log';
        if (!is_file($path)) {
            return [];
        }

        return [(string) file_get_contents($path)];
    }

    private function pdo(): \PDO
    {
        return (new Database($this->config))->pdo();
    }

    private function proposalLockIsHeld(string $proposalId): bool
    {
        $path = GenerationProposalStore::lockPath($this->config, $proposalId);
        if (!is_file($path)) {
            return false;
        }
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            return false;
        }
        $acquired = flock($handle, LOCK_EX | LOCK_NB);
        if ($acquired) {
            flock($handle, LOCK_UN);
            fclose($handle);

            return false;
        }
        fclose($handle);

        return true;
    }

    /** @param array<string, mixed> $body */
    private function adminRequest(string $method, string $path, array $body = []): ResponseInterface
    {
        return $this->requestWithSession($method, $path, $body, $this->cookie, $this->csrf);
    }

    /** @param array<string, mixed> $body */
    private function requestWithSession(string $method, string $path, array $body, string $cookie, string $csrf): ResponseInterface
    {
        return $this->rawRequest($method, $path, $body, $cookie, $csrf);
    }

    /** @param array<string, mixed> $body */
    private function rawRequest(string $method, string $path, array $body, string $cookie, string $csrf): ResponseInterface
    {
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

    /** @return array<string, mixed> */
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
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }

    public function testOptionsReportsAllowlistedScenariosAndPreviewCreatesReviewProposalWithoutTouchingSource(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $optionData = $this->faultOptions($labId);
        self::assertSame($labId, $optionData['lab_id']);
        self::assertSame(['config', 'wiring'], array_column($optionData['categories'], 'id'));
        self::assertSame(['beginner', 'intermediate', 'advanced'], $optionData['difficulties']);
        self::assertSame(['review', 'surprise'], array_column($optionData['modes'], 'id'));
        $recipeIds = array_column($optionData['recipes'], 'id');
        foreach (['wrong_gateway', 'wrong_static_route', 'wrong_vlan', 'disconnect_link', 'swap_interfaces'] as $recipeId) {
            self::assertContains($recipeId, $recipeIds);
        }
        $configTarget = null;
        $linkTarget = null;
        $swapTarget = null;
        foreach ($optionData['targets'] as $target) {
            if (str_contains((string) $target['label'], 'Router 1 startup config')) {
                $configTarget = $target;
            }
            if ($target['category'] === 'wiring' && in_array('disconnect_link', $target['recipes'], true) && $linkTarget === null) {
                $linkTarget = $target;
            }
            if ($target['category'] === 'wiring' && in_array('swap_interfaces', $target['recipes'], true) && $swapTarget === null) {
                $swapTarget = $target;
            }
        }
        self::assertIsArray($configTarget);
        self::assertIsArray($linkTarget);
        self::assertIsArray($swapTarget);

        $sourceBefore = $this->project($labId);
        $labBefore = $this->json($this->adminRequest('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(1, (int) $sourceBefore['projectRevision']);
        $this->modelFault('wrong_gateway', (string) $configTarget['id'], 'Learn default gateway troubleshooting.');
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $configTarget['id'],
            'learning_goal' => 'Practice finding a wrong default gateway.',
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        self::assertSame('valid', $proposal['status']);
        self::assertTrue($proposal['commit_allowed']);
        self::assertSame('review', $proposal['mode']);
        self::assertSame('fault', $proposal['kind']);
        self::assertSame('config', $proposal['category']);
        self::assertSame('beginner', $proposal['difficulty']);
        self::assertStringContainsString('wrong next hop', (string) $proposal['expected_symptom']);
        self::assertSame($labId, $proposal['source']['lab_id']);
        self::assertSame($sourceBefore['projectRevision'], $proposal['source']['project_revision']);
        self::assertSame($sourceBefore['projectHash'], $proposal['source']['project_hash']);
        self::assertSame('wrong_gateway', $proposal['reveal']['recipe']['id']);
        self::assertSame($configTarget['id'], $proposal['reveal']['target']['id']);
        self::assertCount(1, $proposal['reveal']['changes']);
        $change = $proposal['reveal']['changes'][0];
        self::assertSame('topologies/root.yaml', $change['path']);
        self::assertNotSame($change['before_sha256'], $change['after_sha256']);
        self::assertStringContainsString('-            ip default-gateway 10.0.12.1', $change['diff']);
        self::assertStringContainsString('+            ip default-gateway 10.0.12.254', $change['diff']);
        self::assertFalse($change['truncated']);

        // Source lab project and compiled topology are untouched; no practice lab yet.
        self::assertSame($sourceBefore['projectRevision'], $this->project($labId)['projectRevision']);
        self::assertSame($sourceBefore['projectHash'], $this->project($labId)['projectHash']);
        self::assertSame($labBefore['revision'], $this->json($this->adminRequest('GET', '/api/v2/labs/' . $labId))['data']['revision']);
        self::assertSame(1, count($this->labs()));
        self::assertSame(1, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());

        // Model prompt has only structured allowlisted recipe/target data, not source content or secrets.
        $modelRequest = $this->httpRequests[0]['body'];
        self::assertStringContainsString('Allowed recipes', $modelRequest);
        self::assertStringContainsString('Allowed targets', $modelRequest);
        self::assertStringNotContainsString('ip default-gateway', $modelRequest);
        self::assertStringNotContainsString('10.0.12.1', $modelRequest);
        self::assertStringNotContainsString('configs/r2.cfg', $modelRequest);
        self::assertStringNotContainsString('sk-provider-fault-secret', $modelRequest);
        self::assertStringNotContainsString('fault-rw', $modelRequest);
    }

    public function testConfigFaultScopesInlineEditToResolvedOwnerAndReparses(): void
    {
        $labYaml = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: shared-inline-source\n  name: Shared Inline Lab\n  description: Two inline configs share a line.\nlayout:\n  mode: grid\ntopology:\n  source: ./topologies/root.yaml\n";
        $topology = <<<'YAML'
apiVersion: teralab.io/v2
kind: Topology
metadata:
  id: shared-inline-root
  name: Shared inline root
devices:
  - id: R1
    name: Router 1
    template: vpcs
    ports: 1
    config:
      startup:
        - inline: |
            hostname R1
            ip default-gateway 10.0.12.1
  - id: R2
    name: Router 2
    template: vpcs
    ports: 1
    config:
      startup:
        - inline: |
            hostname R2
            ip default-gateway 10.0.12.1
YAML;
        $labId = $this->createSourceLabFromFiles([
            'lab.yaml' => $labYaml,
            'topologies/root.yaml' => $topology,
        ], 'Shared Inline Lab');
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $r2Target = null;
        foreach ($options['targets'] as $target) {
            if (str_contains((string) $target['label'], 'Router 2 startup config')) {
                $r2Target = $target;
                break;
            }
        }
        self::assertIsArray($r2Target);

        $this->modelFault('wrong_gateway', (string) $r2Target['id']);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $r2Target['id'],
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        self::assertSame('valid', $proposal['status']);
        self::assertSame('topologies/root.yaml', $proposal['reveal']['changes'][0]['path']);

        $file = $this->json($this->adminRequest(
            'GET',
            '/api/v2/ai/faults/proposals/' . $proposal['id'] . '/files?path=topologies/root.yaml',
        ))['data'];
        $content = (string) $file['content'];
        $parsed = Yaml::parse($content);
        self::assertIsArray($parsed);
        self::assertIsArray($parsed['devices'] ?? null);
        $r1 = (string) $parsed['devices'][0]['config']['startup'][0]['inline'];
        $r2 = (string) $parsed['devices'][1]['config']['startup'][0]['inline'];
        self::assertStringContainsString('hostname R1', $r1);
        self::assertStringContainsString('ip default-gateway 10.0.12.1', $r1);
        self::assertStringNotContainsString('10.0.12.254', $r1);
        self::assertStringContainsString('hostname R2', $r2);
        self::assertStringContainsString('ip default-gateway 10.0.12.254', $r2);
        self::assertStringNotContainsString('10.0.12.1', $r2);
    }

    public function testAmbiguousInlineConfigEditIsRefused(): void
    {
        $labYaml = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: ambiguous-inline-source\n  name: Ambiguous Inline Lab\n  description: Two identical inline configs.\nlayout:\n  mode: grid\ntopology:\n  source: ./topologies/root.yaml\n";
        $topology = <<<'YAML'
apiVersion: teralab.io/v2
kind: Topology
metadata:
  id: ambiguous-inline-root
  name: Ambiguous inline root
devices:
  - id: R1
    name: Router 1
    template: vpcs
    ports: 1
    config:
      startup:
        - inline: |
            hostname Shared
            ip default-gateway 10.0.12.1
  - id: R2
    name: Router 2
    template: vpcs
    ports: 1
    config:
      startup:
        - inline: |
            hostname Shared
            ip default-gateway 10.0.12.1
YAML;
        $labId = $this->createSourceLabFromFiles([
            'lab.yaml' => $labYaml,
            'topologies/root.yaml' => $topology,
        ], 'Ambiguous Inline Lab');
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $r2Target = null;
        foreach ($options['targets'] as $target) {
            if (str_contains((string) $target['label'], 'Router 2 startup config')) {
                $r2Target = $target;
                break;
            }
        }
        self::assertIsArray($r2Target);

        $this->modelFault('wrong_gateway', (string) $r2Target['id']);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $r2Target['id'],
        ]);
        self::assertSame(409, $preview->getStatusCode(), (string) $preview->getBody());
        self::assertStringContainsString('ambiguous', strtolower((string) $preview->getBody()));
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
    }

    public function testOversizeStructuredFaultSuggestionReturnsControlledSizeError(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = (string) array_values(array_filter(
            $options['targets'],
            static fn (array $target): bool => str_contains((string) $target['label'], 'Router 1 startup config'),
        ))[0]['id'];
        $this->modelHandler = fn (array $payload): string => str_repeat('a', 65535) . 'é' . str_repeat('b', 32);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(502, $preview->getStatusCode(), (string) $preview->getBody());
        $body = (string) $preview->getBody();
        self::assertStringContainsString('maximum size limit', $body);
        self::assertStringNotContainsString('invalid JSON', $body);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
        $rows = $this->pdo()
            ->query("SELECT result, details_json FROM audit_log WHERE action = 'ai.fault.preview'")
            ->fetchAll();
        self::assertCount(1, $rows);
        self::assertSame('failure', (string) $rows[0]['result']);
        $details = json_decode((string) $rows[0]['details_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('http_502', $details['error_code']);
    }

    public function testCommentedLinksHeaderStillDiscoversWiringTargets(): void
    {
        $files = $this->sourceProjectFiles('Commented Links Lab');
        $files['topologies/root.yaml'] = str_replace(
            "\nlinks:\n",
            "\nlinks: # link list\n",
            $files['topologies/root.yaml'],
        );
        self::assertStringContainsString('links: # link list', $files['topologies/root.yaml']);
        $labId = $this->createSourceLabFromFiles($files, 'Commented Links Lab');
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        self::assertContains('disconnect_link', array_column($options['recipes'], 'id'));
        self::assertContains('swap_interfaces', array_column($options['recipes'], 'id'));
        $wiringTarget = null;
        foreach ($options['targets'] as $target) {
            if ($target['category'] === 'wiring' && in_array('disconnect_link', $target['recipes'], true)) {
                $wiringTarget = $target;
                break;
            }
        }
        self::assertIsArray($wiringTarget);

        $this->modelFault('disconnect_link', (string) $wiringTarget['id']);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'wiring',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $wiringTarget['id'],
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        self::assertSame('valid', $proposal['status']);
        $file = $this->json($this->adminRequest(
            'GET',
            '/api/v2/ai/faults/proposals/' . $proposal['id'] . '/files?path=topologies/root.yaml',
        ))['data'];
        self::assertStringContainsString('# link list', (string) $file['content']);
    }

    public function testFreshComposedV2WorkingCopyIsRequiredAndStaleOrMissingLabsAreRejected(): void
    {
        $this->configureSettings();
        $plain = $this->adminRequest('POST', '/api/v2/labs', ['name' => 'Canvas Only']);
        self::assertSame(201, $plain->getStatusCode(), (string) $plain->getBody());
        $plainId = (string) $this->json($plain)['data']['id'];
        $missing = $this->adminRequest('GET', '/api/v2/labs/' . $plainId . '/ai/faults/options');
        self::assertSame(409, $missing->getStatusCode(), (string) $missing->getBody());
        $missingBody = (string) $missing->getBody();
        self::assertStringContainsString('working copy', $missingBody);
        self::assertTrue(str_contains($missingBody, 'composed YAML') || str_contains($missingBody, 'composed'));

        // Schema-1/lab YAML import keeps schema-1 provenance and has no v2 composed working copy.
        $schemaLab = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => 'Simple YAML Lab',
            'yaml' => "schema: 1\nname: Simple YAML Lab\ntemplate: vpcs\nnodes:\n  PC1:\n    template: vpcs\n",
        ]);
        self::assertSame(201, $schemaLab->getStatusCode(), (string) $schemaLab->getBody());
        $schemaId = (string) $this->json($schemaLab)['data']['id'];
        $schemaOptions = $this->adminRequest('GET', '/api/v2/labs/' . $schemaId . '/ai/faults/options');
        self::assertSame(409, $schemaOptions->getStatusCode(), (string) $schemaOptions->getBody());
        self::assertStringContainsString('composed', (string) $schemaOptions->getBody());

        // A fresh composed lab is accepted, then becomes stale when its saved project draft advances.
        $labId = $this->createSourceLab();
        self::assertSame($labId, $this->faultOptions($labId)['lab_id']);
        $project = $this->project($labId);
        $labYaml = $this->projectFile($labId, 'lab.yaml');
        $edit = $this->adminRequest('PUT', '/api/v2/labs/' . $labId . '/project/files?path=lab.yaml', [
            'content' => $labYaml . "# draft change\n",
            'projectRevision' => $project['projectRevision'],
        ]);
        self::assertSame(200, $edit->getStatusCode(), (string) $edit->getBody());
        $stale = $this->adminRequest('GET', '/api/v2/labs/' . $labId . '/ai/faults/options');
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        $staleBody = strtolower((string) $stale->getBody());
        self::assertTrue(str_contains($staleBody, 'stale') || str_contains($staleBody, 'current compiled topology'));
    }

    public function testSourcedRouteVlanAndWiringRecipesProduceBoundedDiffsAndRejectUnsupportedTargets(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $r2Target = null;
        $linkTarget = null;
        $swapTarget = null;
        foreach ($options['targets'] as $target) {
            if (str_contains((string) $target['label'], 'Router 2 startup config')) {
                $r2Target = $target;
            }
            if ($target['category'] === 'wiring' && in_array('disconnect_link', $target['recipes'], true) && str_contains((string) $target['label'], 'r1-lan')) {
                $linkTarget = $target;
            }
            if ($target['category'] === 'wiring' && in_array('swap_interfaces', $target['recipes'], true) && str_contains((string) $target['label'], 'Router 1 link interfaces')) {
                $swapTarget = $target;
            }
        }
        if ($linkTarget === null) {
            foreach ($options['targets'] as $target) {
                if ($target['category'] === 'wiring' && in_array('disconnect_link', $target['recipes'], true)) {
                    $linkTarget = $target;
                    break;
                }
            }
        }
        if ($swapTarget === null) {
            foreach ($options['targets'] as $target) {
                if ($target['category'] === 'wiring' && in_array('swap_interfaces', $target['recipes'], true)) {
                    $swapTarget = $target;
                    break;
                }
            }
        }
        self::assertIsArray($r2Target);
        self::assertIsArray($linkTarget);
        self::assertIsArray($swapTarget);

        // Sourced config static route changes only the next hop line, preserving comments.
        $this->modelFault('wrong_static_route', (string) $r2Target['id']);
        $route = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'intermediate',
            'mode' => 'review',
            'target' => $r2Target['id'],
        ]);
        self::assertSame(200, $route->getStatusCode(), (string) $route->getBody());
        $routeProposal = $this->json($route)['data']['proposal'];
        self::assertSame('valid', $routeProposal['status']);
        self::assertSame('configs/r2.cfg', $routeProposal['reveal']['changes'][0]['path']);
        $routeDiff = (string) $routeProposal['reveal']['changes'][0]['diff'];
        self::assertStringContainsString('ip route 192.168.30.0 255.255.255.0 10.0.12.254', $routeDiff);
        $sourceCfg = $this->projectFile($labId, 'configs/r2.cfg');
        self::assertStringContainsString('! keep this comment', $sourceCfg);
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $routeProposal['id']);

        // VLAN recipe changes one explicit VLAN value in the sourced config.
        $this->modelFault('wrong_vlan', (string) $r2Target['id']);
        $vlan = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'advanced',
            'mode' => 'review',
            'target' => $r2Target['id'],
        ]);
        self::assertSame(200, $vlan->getStatusCode(), (string) $vlan->getBody());
        $vlanProposal = $this->json($vlan)['data']['proposal'];
        self::assertSame('valid', $vlanProposal['status']);
        $vlanDiff = (string) $vlanProposal['reveal']['changes'][0]['diff'];
        self::assertStringContainsString('- switchport access vlan 10', $vlanDiff);
        self::assertStringContainsString('+ switchport access vlan 11', $vlanDiff);
        $vlanFile = $this->json($this->adminRequest('GET', '/api/v2/ai/faults/proposals/' . $vlanProposal['id'] . '/files?path=configs/r2.cfg'))['data'];
        self::assertStringContainsString('hostname R2', (string) $vlanFile['content']);
        self::assertStringContainsString('! keep this comment', (string) $vlanFile['content']);
        self::assertStringNotContainsString('switchport access vlan 10', (string) $vlanFile['content']);
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $vlanProposal['id']);

        // Disconnect link removes the selected link block and keeps unrelated files/comments.
        $this->modelFault('disconnect_link', (string) $linkTarget['id']);
        $disconnect = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'wiring',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $linkTarget['id'],
        ]);
        self::assertSame(200, $disconnect->getStatusCode(), (string) $disconnect->getBody());
        $disconnectProposal = $this->json($disconnect)['data']['proposal'];
        self::assertSame('valid', $disconnectProposal['status']);
        self::assertSame('topologies/root.yaml', $disconnectProposal['reveal']['changes'][0]['path']);
        $linkFile = $this->json($this->adminRequest('GET', '/api/v2/ai/faults/proposals/' . $disconnectProposal['id'] . '/files?path=topologies/root.yaml'))['data'];
        $linkContent = (string) $linkFile['content'];
        self::assertStringContainsString('# preserve this comment', $linkContent);
        self::assertStringNotContainsString('name: r1-lan', $linkContent);
        self::assertSame(2, substr_count($linkContent, '- endpoints:'));
        self::assertStringContainsString('{device: R1, interface: eth0}', $linkContent);
        self::assertStringContainsString('{device: R2, interface: eth1}', $linkContent);
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $disconnectProposal['id']);

        // Swap recipe swaps two interface attachments on one device and validates.
        $this->modelFault('swap_interfaces', (string) $swapTarget['id']);
        $swap = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'wiring',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $swapTarget['id'],
        ]);
        self::assertSame(200, $swap->getStatusCode(), (string) $swap->getBody());
        $swapProposal = $this->json($swap)['data']['proposal'];
        self::assertSame('valid', $swapProposal['status']);
        $swapFile = $this->json($this->adminRequest('GET', '/api/v2/ai/faults/proposals/' . $swapProposal['id'] . '/files?path=topologies/root.yaml'))['data'];
        $swapContent = (string) $swapFile['content'];
        self::assertStringContainsString('{device: R1, interface: eth1}', $swapContent);
        self::assertStringContainsString('{device: R1, interface: eth0}', $swapContent);
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $swapProposal['id']);

        // Unsupported target and incompatible model choice are rejected with clear diagnostics.
        $configTargetId = 'config:doesnotexist';
        $this->modelFault('wrong_gateway', $configTargetId);
        $badTarget = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $configTargetId,
        ]);
        self::assertSame(422, $badTarget->getStatusCode(), (string) $badTarget->getBody());
        self::assertStringContainsString('not an allowlisted', (string) $this->json($badTarget)['message']);

        $this->modelFault('disconnect_link', (string) $swapTarget['id']);
        $mismatch = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'wiring',
            'difficulty' => 'beginner',
            'mode' => 'review',
        ]);
        self::assertSame(422, $mismatch->getStatusCode(), (string) $mismatch->getBody());
        self::assertStringContainsString('allowlisted', (string) $this->json($mismatch)['message']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
        self::assertSame(1, count($this->labs()));
    }

    public function testSurpriseModeHidesRecipeTargetDiffAndFilesUntilExplicitRevealAndRejectsCrossRouteBypass(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = null;
        foreach ($options['targets'] as $target) {
            if (str_contains((string) $target['label'], 'Router 1 startup config')) {
                $targetId = (string) $target['id'];
                break;
            }
        }
        self::assertIsString($targetId);
        $marker = 'SURPRISE_NARRATIVE_MARKER';
        $this->modelFault('wrong_gateway', $targetId, $marker);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'surprise',
            'target' => $targetId,
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $body = (string) $preview->getBody();
        $proposal = $this->json($preview)['data']['proposal'];
        self::assertSame('surprise', $proposal['mode']);
        self::assertFalse($proposal['revealed']);
        self::assertStringContainsString('Reveal fault', (string) $proposal['preview_notice']);
        self::assertArrayNotHasKey('reveal', $proposal);
        self::assertArrayNotHasKey('files', $proposal);
        self::assertArrayNotHasKey('request', $proposal);
        self::assertArrayNotHasKey('topology', $proposal);
        self::assertStringNotContainsString('wrong_gateway', $body);
        self::assertStringNotContainsString($targetId, $body);
        self::assertStringNotContainsString('10.0.12.254', $body);
        self::assertStringNotContainsString('topologies/root.yaml', $body);
        self::assertStringNotContainsString($marker, $body);

        $id = (string) $proposal['id'];
        $filesBefore = $this->adminRequest('GET', '/api/v2/ai/faults/proposals/' . $id . '/files?path=topologies/root.yaml');
        self::assertSame(409, $filesBefore->getStatusCode(), (string) $filesBefore->getBody());
        self::assertStringContainsString('Reveal', (string) $this->json($filesBefore)['message']);

        // Generation routes cannot access a fault proposal (no bypass of surprise reveal).
        $crossPresent = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id);
        self::assertSame(404, $crossPresent->getStatusCode());
        $crossFile = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id . '/files?path=topologies/root.yaml');
        self::assertSame(404, $crossFile->getStatusCode());

        // Explicit reveal returns exact target/recipe/changes and marks the proposal revealed.
        $reveal = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/reveal');
        self::assertSame(200, $reveal->getStatusCode(), (string) $reveal->getBody());
        $revealData = $this->json($reveal)['data'];
        self::assertTrue($revealData['revealed']);
        self::assertSame($id, $revealData['id']);
        self::assertSame($labId, $revealData['source']['lab_id']);
        self::assertSame('wrong_gateway', $revealData['reveal']['recipe']['id']);
        self::assertSame($targetId, $revealData['reveal']['target']['id']);
        self::assertStringContainsString('10.0.12.254', (string) $revealData['reveal']['changes'][0]['diff']);
        self::assertSame($marker, $revealData['reveal']['narrative']);

        $after = $this->adminRequest('GET', '/api/v2/ai/faults/proposals/' . $id);
        self::assertSame(200, $after->getStatusCode(), (string) $after->getBody());
        $afterData = $this->json($after)['data'];
        self::assertTrue($afterData['revealed']);
        self::assertSame('wrong_gateway', $afterData['reveal']['recipe']['id']);
        $filesAfter = $this->adminRequest('GET', '/api/v2/ai/faults/proposals/' . $id . '/files?path=topologies/root.yaml');
        self::assertSame(200, $filesAfter->getStatusCode(), (string) $filesAfter->getBody());
        self::assertStringContainsString('10.0.12.254', (string) $this->json($filesAfter)['data']['content']);

        // Surprise detail and narrative never leak into audit or log rows.
        $forbiddenAudit = ['wrong_gateway', $targetId, '10.0.12.254', $marker, '10.0.12.1', 'topologies/root.yaml'];
        foreach ($this->pdo()->query('SELECT action, target, details_json FROM audit_log')->fetchAll() as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach ($forbiddenAudit as $needle) {
                self::assertStringNotContainsString($needle, $encoded);
            }
        }
        foreach ($this->logs() as $log) {
            foreach ($forbiddenAudit as $needle) {
                self::assertStringNotContainsString($needle, $log);
            }
        }
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $id);
    }

    public function testReviewImportCreatesStoppedSeparatePracticeCopyAndIsIdempotentWhileSourceStaysUntouched(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = null;
        foreach ($options['targets'] as $target) {
            if (str_contains((string) $target['label'], 'Router 1 startup config')) {
                $targetId = (string) $target['id'];
                break;
            }
        }
        self::assertIsString($targetId);
        $this->agentRunningNodes = [['lab_id' => $labId, 'state' => 'running', 'node_id' => '1']];
        $selfBefore = null;
        foreach ($this->labs() as $row) {
            if ((string) $row['id'] === $labId) {
                $selfBefore = $row;
            }
        }
        self::assertIsArray($selfBefore);
        self::assertTrue((bool) $selfBefore['running']);
        $this->modelFault('wrong_gateway', $targetId, 'IMPORT_NARRATIVE_MARKER');
        $sourceProjectBefore = $this->project($labId);
        $sourceLabBefore = $this->json($this->adminRequest('GET', '/api/v2/labs/' . $labId))['data'];
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
            'learning_goal' => 'LEARNING_GOAL_MARKER practice gateway faults.',
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];

        $wrongHash = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', [
            'proposal_hash' => str_repeat('a', 64),
            'manifest_hash' => $hashes['manifest_hash'],
        ]);
        self::assertSame(409, $wrongHash->getStatusCode());
        self::assertSame(1, count($this->labs()));

        $import = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $import->getStatusCode(), (string) $import->getBody());
        $imported = $this->json($import)['data'];
        self::assertSame('imported', $imported['status']);
        self::assertFalse($imported['reused']);
        self::assertSame('fault', $imported['kind']);
        self::assertSame('review', $imported['mode']);
        self::assertSame($labId, $imported['source_lab_id']);
        self::assertSame($sourceProjectBefore['projectRevision'], $imported['source_project_revision']);
        self::assertFalse($imported['revealed']);
        $practiceId = (string) $imported['lab_id'];
        self::assertNotSame($labId, $practiceId);
        self::assertTrue($imported['lab']['stopped']);
        self::assertTrue($imported['lab']['working_copy']);

        $labs = $this->labs();
        self::assertCount(2, $labs);
        $practiceRow = null;
        foreach ($labs as $row) {
            if ((string) $row['id'] === $practiceId) {
                $practiceRow = $row;
            }
        }
        self::assertIsArray($practiceRow);
        $encodedPracticeRow = json_encode($practiceRow, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach (['wrong_gateway', 'fault_mode', 'recipe_id', 'target_id', 'expected_symptom', 'IMPORT_NARRATIVE_MARKER'] as $needle) {
            self::assertStringNotContainsString($needle, $encodedPracticeRow);
        }
        self::assertStringNotContainsString('gateway', strtolower((string) $practiceRow['name']));

        // Source lab is unchanged; practice copy is stopped with its own editable working copy.
        self::assertSame($sourceProjectBefore['projectRevision'], $this->project($labId)['projectRevision']);
        self::assertSame($sourceProjectBefore['projectHash'], $this->project($labId)['projectHash']);
        self::assertSame($sourceLabBefore['revision'], $this->json($this->adminRequest('GET', '/api/v2/labs/' . $labId))['data']['revision']);
        self::assertStringContainsString('10.0.12.1', $this->projectFile($labId, 'topologies/root.yaml'));
        self::assertStringNotContainsString('10.0.12.254', $this->projectFile($labId, 'topologies/root.yaml'));
        self::assertSame(1, $this->project($practiceId)['projectRevision']);
        $practiceContent = $this->projectFile($practiceId, 'topologies/root.yaml');
        self::assertStringContainsString('10.0.12.254', $practiceContent);
        self::assertStringContainsString('# preserve this comment', $practiceContent);
        $practiceLab = $this->json($this->adminRequest('GET', '/api/v2/labs/' . $practiceId))['data'];
        self::assertSame(0, (int) ($practiceLab['running_nodes'] ?? 0));
        self::assertStringNotContainsString('wrong_gateway', json_encode($practiceLab, JSON_THROW_ON_ERROR));

        // The source lab may stay running throughout preview and practice creation.
        $sourceAfter = null;
        $practiceRowAfter = null;
        foreach ($this->labs() as $row) {
            if ((string) $row['id'] === $labId) {
                $sourceAfter = $row;
            }
            if ((string) $row['id'] === $practiceId) {
                $practiceRowAfter = $row;
            }
        }
        self::assertIsArray($sourceAfter);
        self::assertIsArray($practiceRowAfter);
        self::assertTrue((bool) $sourceAfter['running']);
        self::assertFalse((bool) $practiceRowAfter['running']);
        self::assertSame(0, (int) $practiceRowAfter['running_nodes']);

        // Duplicate confirmation reuses the exact lab result and does not create another.
        $duplicate = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $duplicate->getStatusCode(), (string) $duplicate->getBody());
        $duplicateData = $this->json($duplicate)['data'];
        self::assertTrue($duplicateData['reused']);
        self::assertSame($practiceId, $duplicateData['lab_id']);
        self::assertCount(2, $this->labs());

        // Imported proposal still can be revealed (enough identity/revision retained).
        $reveal = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/reveal');
        self::assertSame(200, $reveal->getStatusCode(), (string) $reveal->getBody());
        self::assertTrue($this->json($reveal)['data']['revealed']);

        // Audit/log rows exclude prompt, learning goal, narrative, files and credentials.
        $forbidden = ['IMPORT_NARRATIVE_MARKER', 'LEARNING_GOAL_MARKER', '10.0.12.254', 'ip default-gateway', 'sk-provider-fault-secret', 'fault-rw'];
        foreach ($this->pdo()->query('SELECT action, target, details_json FROM audit_log')->fetchAll() as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach ($forbidden as $needle) {
                self::assertStringNotContainsString($needle, $encoded);
            }
        }
        foreach ($this->logs() as $log) {
            foreach ($forbidden as $needle) {
                self::assertStringNotContainsString($needle, $log);
            }
        }
    }

    public function testChangedSourceRevisionHashAndProposalMetadataBindingAreDetectedBeforeImport(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = (string) array_values(array_filter(
            $options['targets'],
            static fn (array $target): bool => str_contains((string) $target['label'], 'Router 1 startup config'),
        ))[0]['id'];
        $this->modelFault('wrong_gateway', $targetId);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];

        // Advance the source project revision and re-apply it so it is fresh and current
        // but no longer matches the preview's exact source revision/hash binding.
        $sourceProject = $this->project($labId);
        $labYaml = $this->projectFile($labId, 'lab.yaml');
        $edit = $this->adminRequest('PUT', '/api/v2/labs/' . $labId . '/project/files?path=lab.yaml', [
            'content' => str_replace('Source lab for fault challenges.', 'Changed source for fault challenges.', $labYaml),
            'projectRevision' => $sourceProject['projectRevision'],
        ]);
        self::assertSame(200, $edit->getStatusCode(), (string) $edit->getBody());
        $apply = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => $sourceProject['projectRevision'] + 1,
        ]);
        self::assertSame(200, $apply->getStatusCode(), (string) $apply->getBody());
        $projectAfter = $this->project($labId);
        self::assertSame($sourceProject['projectRevision'] + 1, $projectAfter['projectRevision']);
        self::assertSame('current', $projectAfter['staleness']['state']);

        $changedImport = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(409, $changedImport->getStatusCode(), (string) $changedImport->getBody());
        self::assertStringContainsString('changed', strtolower((string) $this->json($changedImport)['message']));
        self::assertSame(1, count($this->labs()));

        // Tampering stored fault metadata invalidates the bound proposal identity.
        $this->pdo()->prepare("UPDATE ai_generation_proposals SET source_project_hash = :hash WHERE id = :id")
            ->execute([':hash' => str_repeat('f', 64), ':id' => $id]);
        $tampered = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(409, $tampered->getStatusCode(), (string) $tampered->getBody());
        self::assertStringContainsString('identity', (string) $this->json($tampered)['message']);
        self::assertSame(1, count($this->labs()));
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $id);
    }

    public function testTimeoutReconciliationAndDiscardCleanupFailureTolerance(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = (string) array_values(array_filter(
            $options['targets'],
            static fn (array $target): bool => str_contains((string) $target['label'], 'Router 1 startup config'),
        ))[0]['id'];
        $this->modelFault('wrong_gateway', $targetId);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];
        $uploadId = (string) $this->pdo()->query(
            'SELECT upload_id FROM ai_generation_proposals WHERE id = ' . $this->pdo()->quote($id)
        )->fetchColumn();
        self::assertNotSame('', $uploadId);

        $sourceProject = $this->project($labId);
        $importLockHeld = false;
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => 'remote-peer-fault-token',
        ]);
        $this->remoteMcpHandler = function (string $method, array $payload) use ($labId, $sourceProject, $id, &$importLockHeld): array {
            $rpcMethod = (string) ($payload['method'] ?? '');
            if ($rpcMethod === 'tools/list') {
                return $this->rpcResult(['tools' => array_map(
                    static fn (string $name): array => ['name' => $name],
                    self::READ_WRITE_TOOLS,
                )]);
            }
            $tool = (string) ($payload['params']['name'] ?? '');
            if ($tool === 'project_get') {
                return $this->rpcResult([
                    'isError' => false,
                    'structuredContent' => [
                        'ok' => true,
                        'summary' => 'Source project.',
                        'data' => [
                            'labId' => $labId,
                            'root' => $sourceProject['root'],
                            'projectRevision' => $sourceProject['projectRevision'],
                            'projectHash' => $sourceProject['projectHash'],
                            'files' => $sourceProject['files'],
                            'staleness' => ['state' => 'current'],
                        ],
                        'warnings' => [],
                        'pagination' => ['cursor' => null, 'hasMore' => false],
                        'actions' => [],
                        'operation' => null,
                    ],
                ]);
            }
            if ($tool === 'project_upload_complete') {
                return $this->rpcResult([
                    'isError' => false,
                    'structuredContent' => [
                        'ok' => true,
                        'summary' => 'Upload complete.',
                        'data' => [
                            'completed' => true,
                            'frozen' => true,
                            'manifest_hash' => $GLOBALS['__teralab_fault_manifest'] ?? '',
                        ],
                        'warnings' => [],
                        'pagination' => ['cursor' => null, 'hasMore' => false],
                        'actions' => [],
                        'operation' => null,
                    ],
                ]);
            }
            if ($tool === 'project_import') {
                $importLockHeld = $this->proposalLockIsHeld($id);
                throw new \RuntimeException('timeout');
            }

            return ['status' => 502, 'body' => '{"error":{"code":-32603,"message":"unexpected"}}'];
        };
        $GLOBALS['__teralab_fault_manifest'] = $hashes['manifest_hash'];
        $timeout = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(504, $timeout->getStatusCode(), (string) $timeout->getBody());
        self::assertTrue($importLockHeld, 'import must hold the per-proposal lock across the MCP import call');
        $timeoutBody = $this->json($timeout);
        self::assertTrue($timeoutBody['details']['uncertain']);
        self::assertTrue($timeoutBody['details']['retryable']);
        self::assertSame('importing', (string) $this->pdo()->query(
            'SELECT status FROM ai_generation_proposals WHERE id = ' . $this->pdo()->quote($id)
        )->fetchColumn());
        self::assertCount(1, $this->labs());

        // The timed-out call may have completed; simulate the import result directly.
        $manual = $this->adminRequest('POST', '/api/v2/labs/import', [
            'uploadId' => $uploadId,
            'root' => 'lab.yaml',
        ]);
        self::assertContains($manual->getStatusCode(), [200, 201], (string) $manual->getBody());
        $manualLabId = (string) $this->json($manual)['data']['id'];
        self::assertCount(2, $this->labs());

        // Retry on the built-in server reconciles the existing transformed project hash.
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'mcp_token' => $this->configuredMcpToken,
        ]);
        $retry = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $retry->getStatusCode(), (string) $retry->getBody());
        $retryData = $this->json($retry)['data'];
        self::assertTrue($retryData['reused']);
        self::assertTrue($retryData['reconciled']);
        self::assertSame($manualLabId, $retryData['lab_id']);
        self::assertCount(2, $this->labs());
        unset($GLOBALS['__teralab_fault_manifest']);

        // Discard with failing cleanup still removes the local proposal and reports false.
        $this->modelFault('wrong_gateway', $targetId);
        $second = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $second->getStatusCode(), (string) $second->getBody());
        $secondId = (string) $this->json($second)['data']['proposal']['id'];
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => 'remote-peer-fault-token',
        ]);
        $this->remoteMcpHandler = function (string $method, array $payload): array {
            $rpcMethod = (string) ($payload['method'] ?? '');
            if ($rpcMethod === 'tools/list') {
                return $this->rpcResult(['tools' => array_map(
                    static fn (string $name): array => ['name' => $name],
                    self::READ_WRITE_TOOLS,
                )]);
            }

            return ['status' => 502, 'body' => '{"error":{"code":-32603,"message":"cleanup failed"}}'];
        };
        $discard = $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $secondId);
        self::assertSame(200, $discard->getStatusCode(), (string) $discard->getBody());
        $discardData = $this->json($discard)['data'];
        self::assertTrue($discardData['discarded']);
        self::assertFalse($discardData['upload_cleaned']);
        self::assertStringContainsString('expire automatically', (string) $discardData['message']);
        self::assertSame(0, (int) $this->pdo()->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $this->pdo()->quote($secondId)
        )->fetchColumn());
    }

    public function testExpiredFaultProposalsArePurgedFromFaultEntryPointsAndImportedRowsHaveBoundedRetention(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = (string) array_values(array_filter(
            $options['targets'],
            static fn (array $target): bool => str_contains((string) $target['label'], 'Router 1 startup config'),
        ))[0]['id'];
        $this->modelFault('wrong_gateway', $targetId);
        $pdo = $this->pdo();

        // Expired active proposal is purged by a fault options read, with no model call and no generation chat.
        $first = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $firstId = (string) $this->json($first)['data']['proposal']['id'];
        $pdo->prepare('UPDATE ai_generation_proposals SET expires_at = :expires WHERE id = :id')
            ->execute([':expires' => time() - 10, ':id' => $firstId]);
        $requestsBefore = count($this->httpRequests);
        $this->faultOptions($labId);
        self::assertCount($requestsBefore, $this->httpRequests, 'fault options cleanup must not call the model');
        self::assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $pdo->quote($firstId)
        )->fetchColumn());
        self::assertSame(0, (int) $pdo->query(
            "SELECT COUNT(*) FROM audit_log WHERE action = 'ai.generate.chat'"
        )->fetchColumn());

        // Old imported rows are retained only for the bounded idempotency window.
        $second = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $second->getStatusCode(), (string) $second->getBody());
        $secondId = (string) $this->json($second)['data']['proposal']['id'];
        $pdo->prepare(
            "UPDATE ai_generation_proposals SET status = 'imported', expires_at = :expires, imported_at = :imported WHERE id = :id"
        )->execute([':expires' => time() + 3600, ':imported' => time() - 8 * 86400, ':id' => $secondId]);
        $this->faultOptions($labId);
        self::assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $pdo->quote($secondId)
        )->fetchColumn());

        // A recently imported row remains within retention for idempotent confirmation.
        $third = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $third->getStatusCode(), (string) $third->getBody());
        $thirdId = (string) $this->json($third)['data']['proposal']['id'];
        $pdo->prepare(
            "UPDATE ai_generation_proposals SET status = 'imported', expires_at = :expires, imported_at = :imported WHERE id = :id"
        )->execute([':expires' => time() + 3600, ':imported' => time() - 60, ':id' => $thirdId]);
        $this->faultOptions($labId);
        self::assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $pdo->quote($thirdId)
        )->fetchColumn());
    }

    public function testDiscardRefusesImportedOrUnresolvedImportingFaultProposalsAndKeepsRetryReconciliation(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = (string) array_values(array_filter(
            $options['targets'],
            static fn (array $target): bool => str_contains((string) $target['label'], 'Router 1 startup config'),
        ))[0]['id'];
        $this->modelFault('wrong_gateway', $targetId);
        $preview = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
        $proposal = $this->json($preview)['data']['proposal'];
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];

        // Simulate a timed-out/in-progress import: discard must refuse and leave the row/upload for retry reconciliation.
        $pdo = $this->pdo();
        $pdo->prepare(
            "UPDATE ai_generation_proposals SET status = 'importing', import_started_at = :started, "
            . "last_error_code = 'import_uncertain' WHERE id = :id"
        )->execute([':started' => time(), ':id' => $id]);
        $refusedPending = $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $id);
        self::assertSame(409, $refusedPending->getStatusCode(), (string) $refusedPending->getBody());
        self::assertStringContainsString('pending or its outcome is uncertain', (string) $this->json($refusedPending)['message']);
        self::assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $pdo->quote($id)
        )->fetchColumn());

        // The refused discard did not break retry reconciliation; the import now succeeds.
        $retry = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $retry->getStatusCode(), (string) $retry->getBody());
        $retryData = $this->json($retry)['data'];
        self::assertSame('imported', $retryData['status']);
        $practiceId = (string) $retryData['lab_id'];
        self::assertCount(2, $this->labs());

        // Imported proposals cannot be discarded, and duplicate confirmation still reuses the same lab.
        $refusedImported = $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $id);
        self::assertSame(409, $refusedImported->getStatusCode(), (string) $refusedImported->getBody());
        self::assertStringContainsString('Imported proposals cannot be discarded', (string) $this->json($refusedImported)['message']);
        self::assertSame(1, (int) $pdo->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $pdo->quote($id)
        )->fetchColumn());
        $duplicate = $this->adminRequest('POST', '/api/v2/ai/faults/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $duplicate->getStatusCode(), (string) $duplicate->getBody());
        self::assertSame($practiceId, $this->json($duplicate)['data']['lab_id']);
        self::assertCount(2, $this->labs());

        // Discard itself runs under the same per-proposal lock (observed during MCP upload abort).
        $third = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $third->getStatusCode(), (string) $third->getBody());
        $thirdId = (string) $this->json($third)['data']['proposal']['id'];
        $discardLockHeld = false;
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => 'remote-peer-fault-token',
        ]);
        $this->remoteMcpHandler = function (string $method, array $payload) use ($thirdId, &$discardLockHeld): array {
            $rpcMethod = (string) ($payload['method'] ?? '');
            if ($rpcMethod === 'tools/list') {
                return $this->rpcResult(['tools' => array_map(
                    static fn (string $name): array => ['name' => $name],
                    self::READ_WRITE_TOOLS,
                )]);
            }
            if (($payload['params']['name'] ?? '') === 'project_upload_abort') {
                $discardLockHeld = $this->proposalLockIsHeld($thirdId);

                return $this->rpcResult([
                    'isError' => false,
                    'structuredContent' => [
                        'ok' => true,
                        'summary' => 'Upload aborted.',
                        'data' => ['id' => $thirdId, 'deleted' => true],
                        'warnings' => [],
                        'pagination' => ['cursor' => null, 'hasMore' => false],
                        'actions' => [],
                        'operation' => null,
                    ],
                ]);
            }

            return ['status' => 502, 'body' => '{"error":{"code":-32603,"message":"unexpected"}}'];
        };
        $discard = $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $thirdId);
        self::assertSame(200, $discard->getStatusCode(), (string) $discard->getBody());
        self::assertTrue($discardLockHeld, 'discard must hold the per-proposal lock across abort/delete');
        self::assertSame(0, (int) $pdo->query(
            'SELECT COUNT(*) FROM ai_generation_proposals WHERE id = ' . $pdo->quote($thirdId)
        )->fetchColumn());
    }

    public function testSourceFileAndTargetCountBoundsAreEnforced(): void
    {
        $this->configureSettings();

        $oversized = $this->sourceProjectFiles('Oversized Source Lab');
        $oversized['topologies/root.yaml'] .= "\n# " . str_repeat('x', 17000) . "\n";
        $oversizedId = $this->createSourceLabFromFiles($oversized, 'Oversized Source Lab');
        $oversizedResponse = $this->adminRequest('GET', '/api/v2/labs/' . $oversizedId . '/ai/faults/options');
        self::assertSame(409, $oversizedResponse->getStatusCode(), (string) $oversizedResponse->getBody());
        self::assertStringContainsString('exceeds the fault-challenge bounds', (string) $this->json($oversizedResponse)['message']);
        self::assertSame([], $this->httpRequests);

        $devices = '';
        for ($i = 0; $i < 65; $i++) {
            $devices .= "  - id: D{$i}\n"
                . "    name: Device {$i}\n"
                . "    template: vpcs\n"
                . "    config:\n"
                . "      startup:\n"
                . "        - inline: |\n"
                . "            hostname D{$i}\n"
                . "            ip default-gateway 10.0.0.1\n";
        }
        $topology = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata:\n  id: many-root\n  name: Many root\ndevices:\n" . $devices;
        $manyId = $this->createSourceLabFromFiles([
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: many-source\n  name: Many Targets Lab\n  description: Many target bound fixture.\nlayout:\n  mode: grid\ntopology:\n  source: ./topologies/root.yaml\n",
            'topologies/root.yaml' => $topology,
        ], 'Many Targets Lab');
        $many = $this->adminRequest('GET', '/api/v2/labs/' . $manyId . '/ai/faults/options');
        self::assertSame(409, $many->getStatusCode(), (string) $many->getBody());
        self::assertStringContainsString('too many supported fault targets', (string) $this->json($many)['message']);
        self::assertSame([], $this->httpRequests);
    }

    public function testPermissionsModelFailuresProviderAllowlistBoundsAndArbitraryContentIgnored(): void
    {
        $labId = $this->createSourceLab();
        $this->configureSettings();
        $options = $this->faultOptions($labId);
        $targetId = (string) array_values(array_filter(
            $options['targets'],
            static fn (array $target): bool => str_contains((string) $target['label'], 'Router 1 startup config'),
        ))[0]['id'];

        // Non-editor and read-only token are rejected; read-only assistant remains otherwise intact.
        $userCreate = $this->adminRequest('POST', '/api/v2/users', [
            'username' => 'viewer',
            'role' => 'user',
            'password' => self::EDITOR_PASSWORD,
        ]);
        self::assertSame(201, $userCreate->getStatusCode(), (string) $userCreate->getBody());
        $login = $this->requestWithSession('POST', '/api/v2/auth/login', [
            'username' => 'viewer',
            'password' => self::EDITOR_PASSWORD,
        ], '', '');
        $viewerCookie = $this->cookie($login);
        $viewerCsrf = (string) $this->json($login)['csrf_token'];
        $viewerOptions = $this->requestWithSession('GET', '/api/v2/labs/' . $labId . '/ai/faults/options', [], $viewerCookie, $viewerCsrf);
        self::assertSame(403, $viewerOptions->getStatusCode());
        $viewerPreview = $this->requestWithSession('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
        ], $viewerCookie, $viewerCsrf);
        self::assertSame(403, $viewerPreview->getStatusCode());

        [$readToken] = $this->createToken('fault-read', ['read']);
        $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $readToken]);
        $readOnly = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(422, $readOnly->getStatusCode(), (string) $readOnly->getBody());
        self::assertStringContainsString('write scope', (string) $this->json($readOnly)['message']);
        self::assertSame([], $this->httpRequests);

        // Missing token and disabled setup fail closed before model calls.
        $this->adminRequest('PUT', '/api/v2/ai/settings', ['clear_mcp_token' => true]);
        $missingToken = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(409, $missingToken->getStatusCode(), (string) $missingToken->getBody());
        self::assertStringContainsString('No MCP API token', (string) $this->json($missingToken)['message']);
        self::assertSame([], $this->httpRequests);

        $this->switchApp($this->testConfig(mcpEnabled: false));
        $this->configureSettings();
        $mcpDisabled = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(409, $mcpDisabled->getStatusCode(), (string) $mcpDisabled->getBody());
        self::assertStringContainsString('MCP is disabled', (string) $this->json($mcpDisabled)['message']);
        self::assertSame([], $this->httpRequests);

        $this->switchApp($this->testConfig(mcpDisabledTools: ['project_read_file']));
        $this->configureSettings();
        $toolDisabled = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(409, $toolDisabled->getStatusCode(), (string) $toolDisabled->getBody());
        self::assertStringContainsString('project_read_file', (string) $this->json($toolDisabled)['message']);
        self::assertSame([], $this->httpRequests);

        $this->switchApp($this->testConfig(providers: [
            ['id' => 'other', 'label' => 'Other', 'url' => 'https://other.example/v1', 'models' => ['m']],
        ]));
        // Stored provider endpoint is no longer approved after the admin allowlist changes.
        $unapproved = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(409, $unapproved->getStatusCode(), (string) $unapproved->getBody());
        self::assertStringContainsString('not approved', (string) $this->json($unapproved)['message']);
        self::assertSame([], $this->httpRequests);

        // Restore valid app/config for model validation and bounds cases.
        $this->switchApp($this->testConfig());
        $this->configureSettings();
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'fault',
            'recipe_id' => 'wrong_gateway',
            'target_id' => $targetId,
            'narrative' => 'Allowed narrative.',
            'teaching_objective' => 'Allowed objective.',
            'files' => ['evil.yaml' => 'apiVersion: teralab.io/v2'],
            'command' => 'rm -rf /',
            'recipe' => 'arbitrary model field ignored',
        ], JSON_THROW_ON_ERROR);
        $arbitrary = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(200, $arbitrary->getStatusCode(), (string) $arbitrary->getBody());
        $arbitraryProposal = $this->json($arbitrary)['data']['proposal'];
        self::assertSame('valid', $arbitraryProposal['status']);
        self::assertSame(3, $arbitraryProposal['file_count']);
        $modelRequest = $this->httpRequests[0]['body'];
        self::assertStringNotContainsString('evil.yaml', $modelRequest);
        self::assertStringNotContainsString('rm -rf', $modelRequest);
        self::assertStringNotContainsString('sk-provider-fault-secret', $modelRequest);
        $this->adminRequest('DELETE', '/api/v2/ai/faults/proposals/' . $arbitraryProposal['id']);

        // Arbitrary/unknown model recipe and target are rejected without creating a proposal.
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'fault',
            'recipe_id' => 'run_shell',
            'target_id' => $targetId,
        ], JSON_THROW_ON_ERROR);
        $unknownRecipe = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(422, $unknownRecipe->getStatusCode(), (string) $unknownRecipe->getBody());
        self::assertStringNotContainsString('run_shell', (string) $unknownRecipe->getBody());

        $this->modelHandler = fn (): string => json_encode([
            'type' => 'fault',
            'recipe_id' => 'wrong_gateway',
            'target_id' => $targetId,
            'narrative' => 'See /etc/passwd for details.',
        ], JSON_THROW_ON_ERROR);
        $unsafeNarrative = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(422, $unsafeNarrative->getStatusCode(), (string) $unsafeNarrative->getBody());
        self::assertStringNotContainsString('/etc/passwd', (string) $unsafeNarrative->getBody());

        // Malformed model output and invalid input bounds fail clearly.
        $this->modelHandler = fn (): string => 'not json';
        $malformed = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => $targetId,
        ]);
        self::assertSame(502, $malformed->getStatusCode(), (string) $malformed->getBody());

        $invalidCategory = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'kernel',
            'difficulty' => 'beginner',
            'mode' => 'review',
        ]);
        self::assertSame(422, $invalidCategory->getStatusCode());
        $tooLong = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'learning_goal' => str_repeat('G', 1500),
        ]);
        self::assertSame(422, $tooLong->getStatusCode());
        $unknownField = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'recipe_id' => 'wrong_gateway',
        ]);
        self::assertSame(422, $unknownField->getStatusCode());
        $badTarget = $this->adminRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
            'target' => '../etc/passwd',
        ]);
        self::assertSame(422, $badTarget->getStatusCode());
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
        self::assertSame(1, count($this->labs()));

        // Missing CSRF and bearer-token session attempts are rejected.
        $noCsrf = $this->rawRequest('POST', '/api/v2/labs/' . $labId . '/ai/faults/preview', [
            'category' => 'config',
            'difficulty' => 'beginner',
            'mode' => 'review',
        ], $this->cookie, '');
        self::assertSame(403, $noCsrf->getStatusCode());
        $bearer = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/api/v2/labs/' . $labId . '/ai/faults/options',
            ['REMOTE_ADDR' => '127.0.0.1'],
        )->withHeader('Authorization', 'Bearer ' . $readToken);
        self::assertSame(401, $this->app->handle($bearer)->getStatusCode());
    }
}
