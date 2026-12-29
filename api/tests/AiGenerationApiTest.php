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
use TeraLab\Api\Tests\Support\StaticAssets;

final class AiGenerationApiTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const VIEWER_PASSWORD = 'Teralab-Viewer-2026!';
    private const PROVIDER_URL = 'https://model.example/v1';
    private const PEER_MCP_URL = 'https://peer.example/mcp';
    private const READ_WRITE_TOOLS = [
        'list_templates',
        'get_template',
        'list_labs',
        'get_lab',
        'project_get',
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
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    private array $httpRequests = [];
    /** @var \Closure(array<string, mixed>): (string|array{status: int, body: string}) */
    private \Closure $modelHandler;
    /** @var (\Closure(string, array<string, mixed>, array<string, string>): array{status: int, body: string})|null */
    private ?\Closure $remoteMcpHandler = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-gen-api-' . bin2hex(random_bytes(6));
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
        $this->modelHandler = fn (array $payload): string => json_encode([
            'type' => 'proposal',
            'files' => $this->validProjectFiles(),
            'learning_objectives' => ['Understand a simple routed network'],
            'summary' => 'A small generated lab.',
        ], JSON_THROW_ON_ERROR);

        $this->config = $this->testConfig();
        $this->installSetupToken($this->config);
        $this->agent = new AgentClient($this->config, static function (): array {
            return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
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
        int $maxRevisions = 3,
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
            aiGenerateMaxRevisions: $maxRevisions,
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

    public function testChatQuestionDoesNotCreateProposalUploadOrLab(): void
    {
        $this->configureSettings();
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'question',
            'question' => 'Should the lab focus on OSPF or BGP?',
        ], JSON_THROW_ON_ERROR);
        $response = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [[
                'role' => 'user',
                'content' => 'Topic: routing lab. Type: routers. Difficulty: beginner. Scale: 2 nodes.',
            ]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertSame('question', $data['type']);
        self::assertSame('Should the lab focus on OSPF or BGP?', $data['question']);
        $pdo = $this->pdo();
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mcp.tool' AND details_json LIKE '%project%'")->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('lab.import', 'lab.create')")->fetchColumn());
        self::assertSame([], $this->labs());
        self::assertSame([], glob($this->config->projectStagingDir . '/*') ?: []);

        // Model request keeps trusted system rules separate from untrusted conversation and catalogue data.
        $model = $this->httpRequests[0];
        $payload = json_decode($model['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('system', $payload['messages'][0]['role']);
        self::assertSame('user', $payload['messages'][1]['role']);
        self::assertStringContainsString('schema-v2', $payload['messages'][0]['content']);
        self::assertStringContainsString('untrusted data', $payload['messages'][0]['content']);
        self::assertStringContainsString('Server catalogue data', $payload['messages'][1]['content']);
        self::assertStringContainsString('Generation conversation', $payload['messages'][1]['content']);
        self::assertStringContainsString('Topic: routing lab', $payload['messages'][1]['content']);
        self::assertStringNotContainsString('mcp-secret', $model['body']);
        self::assertStringNotContainsString('provider-secret', $model['body']);
    }

    public function testGenerationRequiresEditorWriteCapableTokenAndProviderAllowlist(): void
    {
        [$readToken] = $this->createToken('read-only-gen', ['read']);
        $save = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $readToken,
            'provider_api_key' => 'sk-provider-gen-secret',
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());

        $readOnly = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab']],
        ]);
        self::assertSame(422, $readOnly->getStatusCode());
        self::assertStringContainsString('write scope', (string) $this->json($readOnly)['message']);
        self::assertSame([], $this->httpRequests);

        [$writeOnly] = $this->createToken('write-only-gen', ['write']);
        $writeOnlySave = $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $writeOnly]);
        self::assertSame(422, $writeOnlySave->getStatusCode());
        self::assertStringContainsString('read scope', (string) $this->json($writeOnlySave)['message']);
        self::assertSame([], $this->httpRequests);

        // Non-editor account cannot use the generation endpoints even with a token.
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
        $viewerChat = $this->requestWithSession('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab']],
        ], $viewerCookie, $viewerCsrf);
        self::assertSame(403, $viewerChat->getStatusCode());
        self::assertSame([], $this->httpRequests);

        // If an administrator removes the approved endpoint, generation fails closed.
        [$rwToken] = $this->createToken('rw-gen', ['read', 'write']);
        $this->adminRequest('PUT', '/api/v2/ai/settings', ['mcp_token' => $rwToken]);
        $this->switchApp($this->testConfig(providers: [
            ['id' => 'other', 'label' => 'Other', 'url' => 'https://other.example/v1'],
        ]));
        $unapproved = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab']],
        ]);
        self::assertSame(409, $unapproved->getStatusCode());
        self::assertStringContainsString('not approved', (string) $this->json($unapproved)['message']);
        self::assertSame([], $this->httpRequests);

        // Disabled MCP and disabled required tools fail clearly.
        $this->switchApp($this->testConfig(mcpEnabled: false));
        $mcpDisabled = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab']],
        ]);
        self::assertSame(409, $mcpDisabled->getStatusCode());
        self::assertStringContainsString('MCP is disabled', (string) $this->json($mcpDisabled)['message']);

        $this->switchApp($this->testConfig(mcpDisabledTools: ['project_upload_file']));
        $toolDisabled = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab']],
        ]);
        self::assertSame(409, $toolDisabled->getStatusCode());
        self::assertStringContainsString('project_upload_file', (string) $this->json($toolDisabled)['message']);
        self::assertSame([], $this->httpRequests);
    }

    public function testProposalStagesPerFileThroughMcpPreviewsWithoutCreatingLabAndRedactsSecrets(): void
    {
        $this->configureSettings();
        $files = $this->validProjectFiles('Preview Lab');
        $files['topologies/root.yaml'] .= "# UNIQUE_GENERATED_MARKER_XYZ\n";
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $files,
            'learning_objectives' => ['Explain the topology', 'Identify the link'],
            'summary' => 'Generated preview summary.',
        ], JSON_THROW_ON_ERROR);
        $promptMarker = 'PROMPT_SECRET_MARKER_ABC123';
        $response = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [[
                'role' => 'user',
                'content' => 'Topic: small routing lab ' . $promptMarker . '. Type: vpcs. Difficulty: beginner. Scale: 2 nodes.',
            ]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertSame('proposal', $data['type']);
        $proposal = $data['proposal'];
        self::assertSame('valid', $proposal['status']);
        self::assertTrue($proposal['commit_allowed']);
        self::assertSame('', $proposal['block_reason']);
        self::assertSame('lab.yaml', $proposal['root']);
        self::assertSame('Preview Lab', $proposal['requested']['name']);
        self::assertSame(['Explain the topology', 'Identify the link'], $proposal['requested']['learning_objectives']);
        self::assertSame('Generated preview summary.', $proposal['summary']);
        self::assertSame(2, $proposal['topology']['nodes']);
        self::assertSame(1, $proposal['topology']['networks']);
        self::assertGreaterThanOrEqual(1, $proposal['topology']['links']);
        self::assertSame([], $proposal['required_images']);
        self::assertTrue($proposal['images_ready']);
        self::assertSame(2, $proposal['file_count']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}\z/', $proposal['hashes']['proposal_hash']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}\z/', $proposal['hashes']['manifest_hash']);
        self::assertSame([], $proposal['diagnostics']);
        self::assertArrayNotHasKey('files_json', $proposal);
        foreach ($proposal['files'] as $file) {
            self::assertArrayHasKey('path', $file);
            self::assertArrayNotHasKey('content', $file);
        }

        // No lab or upload side effects beyond the staged proposal.
        self::assertSame([], $this->labs());
        $pdo = $this->pdo();
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
        $uploadDirs = glob($this->config->projectStagingDir . '/*') ?: [];
        self::assertNotEmpty($uploadDirs);

        // Reuse of real MCP project workflow and discovery tools; no import/apply/write lifecycle.
        $mcpTools = [];
        foreach ($pdo->query("SELECT details_json FROM audit_log WHERE action = 'mcp.tool'")->fetchAll() as $row) {
            $details = json_decode((string) $row['details_json'], true, 512, JSON_THROW_ON_ERROR);
            $mcpTools[] = (string) ($details['tool'] ?? '');
        }
        self::assertContains('list_templates', $mcpTools);
        self::assertContains('get_template', $mcpTools);
        self::assertContains('project_upload_begin', $mcpTools);
        self::assertContains('project_upload_complete', $mcpTools);
        self::assertContains('project_validate', $mcpTools);
        self::assertSame(2, count(array_keys($mcpTools, 'project_upload_file', true)));
        self::assertNotContains('project_import', $mcpTools);
        self::assertNotContains('start_lab', $mcpTools);
        self::assertNotContains('wipe_lab', $mcpTools);

        $id = (string) $proposal['id'];
        $present = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id);
        self::assertSame(200, $present->getStatusCode(), (string) $present->getBody());
        self::assertSame('valid', $this->json($present)['data']['status']);

        $source = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id . '/files?path=topologies/root.yaml');
        self::assertSame(200, $source->getStatusCode(), (string) $source->getBody());
        $sourceData = $this->json($source)['data'];
        self::assertSame('topologies/root.yaml', $sourceData['path']);
        self::assertTrue($sourceData['bounded']);
        self::assertStringContainsString('UNIQUE_GENERATED_MARKER_XYZ', $sourceData['content']);
        self::assertStringNotContainsString('UNIQUE_GENERATED_MARKER_XYZ', (string) $present->getBody());
        $traversal = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id . '/files?path=../lab.yaml');
        self::assertSame(422, $traversal->getStatusCode());
        $missing = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id . '/files?path=missing.yaml');
        self::assertSame(404, $missing->getStatusCode());

        // Model request body contains neither secrets nor mismatch markers, and audit/log rows exclude prompts/files.
        $modelRequest = $this->httpRequests[0]['body'];
        self::assertStringNotContainsString('mcp-secret', $modelRequest);
        self::assertStringNotContainsString('sk-provider-gen-secret', $modelRequest);
        foreach ($pdo->query('SELECT action, target, details_json FROM audit_log')->fetchAll() as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::assertStringNotContainsString($promptMarker, $encoded);
            self::assertStringNotContainsString('UNIQUE_GENERATED_MARKER_XYZ', $encoded);
            self::assertStringNotContainsString('mcp-secret', $encoded);
            self::assertStringNotContainsString('sk-provider-gen-secret', $encoded);
        }
        foreach ($this->logs() as $log) {
            self::assertStringNotContainsString($promptMarker, $log);
            self::assertStringNotContainsString('UNIQUE_GENERATED_MARKER_XYZ', $log);
            self::assertStringNotContainsString('mcp-secret', $log);
            self::assertStringNotContainsString('sk-provider-gen-secret', $log);
        }
    }

    public function testInvalidProposalDiagnosticsCorrectionAndBoundedRevisions(): void
    {
        $this->switchApp($this->testConfig(maxRevisions: 2));
        $this->configureSettings();
        $invalidFiles = $this->validProjectFiles('Invalid Lab');
        $invalidFiles['topologies/root.yaml'] = str_replace('template: vpcs', 'template: iol', $invalidFiles['topologies/root.yaml']);
        $invalidFiles['topologies/root.yaml'] = str_replace(
            "  - id: R2\n    name: R2\n    template: iol",
            "  - id: R2\n    name: R2\n    template: iol\n    image: missing-image.qcow2",
            $invalidFiles['topologies/root.yaml'],
        );
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $invalidFiles,
            'summary' => 'Invalid images proposal.',
        ], JSON_THROW_ON_ERROR);
        $response = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build an IOL lab']],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $proposal = $this->json($response)['data']['proposal'];
        self::assertSame('invalid', $proposal['status']);
        self::assertFalse($proposal['commit_allowed']);
        self::assertNotSame('', $proposal['block_reason']);
        $codes = array_column($proposal['diagnostics'], 'code');
        self::assertContains('missing_image', $codes);
        self::assertContains('image_unavailable', $codes);
        self::assertNotEmpty($proposal['required_images']);
        self::assertFalse($proposal['images_ready']);
        self::assertSame([], $this->labs());

        $id = (string) $proposal['id'];
        $invalidImport = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', [
            'proposal_hash' => $proposal['hashes']['proposal_hash'],
            'manifest_hash' => $proposal['hashes']['manifest_hash'],
        ]);
        self::assertSame(409, $invalidImport->getStatusCode());
        self::assertStringContainsString('not valid', (string) $this->json($invalidImport)['message']);
        self::assertSame([], $this->labs());

        // A correction produces a new revision and a valid proposal; old upload is aborted.
        $fixedFiles = $this->validProjectFiles('Corrected Lab');
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $fixedFiles,
            'learning_objectives' => ['Validated lab'],
            'summary' => 'Corrected proposal.',
        ], JSON_THROW_ON_ERROR);
        $revise = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/revise', [
            'message' => 'Use vpcs template and no unavailable image.',
        ]);
        self::assertSame(200, $revise->getStatusCode(), (string) $revise->getBody());
        $revised = $this->json($revise)['data']['proposal'];
        self::assertSame('valid', $revised['status']);
        self::assertSame(2, $revised['revision']);
        self::assertTrue($revised['commit_allowed']);
        self::assertSame('Corrected Lab', $revised['requested']['name']);
        self::assertNotSame($proposal['hashes']['proposal_hash'], $revised['hashes']['proposal_hash']);
        $modelCalls = count($this->httpRequests);
        self::assertSame(2, $modelCalls);
        $reviseRequest = $this->httpRequests[1]['body'];
        self::assertStringContainsString('Previous proposal files', $reviseRequest);
        self::assertStringContainsString('Previous validation diagnostics', $reviseRequest);
        self::assertStringContainsString('Use vpcs template', $reviseRequest);
        $mcpTools = [];
        foreach ($this->pdo()->query("SELECT details_json FROM audit_log WHERE action = 'mcp.tool'")->fetchAll() as $row) {
            $details = json_decode((string) $row['details_json'], true, 512, JSON_THROW_ON_ERROR);
            $mcpTools[] = (string) ($details['tool'] ?? '');
        }
        self::assertContains('project_upload_abort', $mcpTools);

        // Revision limit is enforced before another model call.
        $limit = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/revise', [
            'message' => 'One more change.',
        ]);
        self::assertSame(429, $limit->getStatusCode());
        self::assertStringContainsString('limit', (string) $this->json($limit)['message']);
        self::assertCount($modelCalls, $this->httpRequests);

        // Unsafe generated content is rejected with diagnostics and never uploaded.
        $this->switchApp($this->testConfig());
        $this->configureSettings();
        $unsafeFiles = $this->validProjectFiles('Unsafe Lab');
        $unsafeFiles['lab.yaml'] .= "\n# /etc/passwd tl_abcdef0123456789abcdef0123456789\n";
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $unsafeFiles,
        ], JSON_THROW_ON_ERROR);
        $beforeUploads = count(glob($this->config->projectStagingDir . '/*') ?: []);
        $unsafe = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build unsafe']],
        ]);
        self::assertSame(200, $unsafe->getStatusCode(), (string) $unsafe->getBody());
        $unsafeProposal = $this->json($unsafe)['data']['proposal'];
        self::assertSame('invalid', $unsafeProposal['status']);
        self::assertFalse($unsafeProposal['commit_allowed']);
        $unsafeCodes = array_column($unsafeProposal['diagnostics'], 'code');
        self::assertContains('forbidden_content', $unsafeCodes);
        self::assertStringNotContainsString('/etc/passwd', (string) $unsafe->getBody());
        self::assertStringNotContainsString('tl_abcdef0123456789abcdef0123456789', (string) $unsafe->getBody());
        self::assertSame($beforeUploads, count(glob($this->config->projectStagingDir . '/*') ?: []));
    }

    public function testImportBindsHashesCreatesStoppedLabWithWorkingCopyAndIsIdempotent(): void
    {
        $existing = $this->adminRequest('POST', '/api/v2/labs', ['name' => 'Existing Lab']);
        self::assertSame(201, $existing->getStatusCode(), (string) $existing->getBody());
        $existingId = (string) $this->json($existing)['data']['id'];

        $this->configureSettings();
        $files = $this->validProjectFiles('Generated Import Lab');
        $files['lab.yaml'] = str_replace(
            'A generated schema-v2 lab.',
            'A generated schema-v2 lab. UNIQUE_IMPORT_MARKER',
            $files['lab.yaml'],
        );
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $files,
            'learning_objectives' => ['Inspect a generated lab'],
            'summary' => 'Importable proposal.',
        ], JSON_THROW_ON_ERROR);
        $proposal = $this->json($this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build an importable lab']],
        ]))['data']['proposal'];
        self::assertSame('valid', $proposal['status']);
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];

        $wrongHash = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', [
            'proposal_hash' => str_repeat('a', 64),
            'manifest_hash' => $hashes['manifest_hash'],
        ]);
        self::assertSame(409, $wrongHash->getStatusCode());
        self::assertStringContainsString('changed', (string) $this->json($wrongHash)['message']);
        self::assertCount(1, $this->labs());

        $wrongManifest = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', [
            'proposal_hash' => $hashes['proposal_hash'],
            'manifest_hash' => str_repeat('b', 64),
        ]);
        self::assertSame(409, $wrongManifest->getStatusCode());
        self::assertCount(1, $this->labs());

        $import = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $import->getStatusCode(), (string) $import->getBody());
        $imported = $this->json($import)['data'];
        self::assertSame('imported', $imported['status']);
        self::assertFalse($imported['reused']);
        $labId = (string) $imported['lab_id'];
        self::assertNotSame('', $labId);
        self::assertNotSame($existingId, $labId);
        self::assertSame('Generated Import Lab', $imported['name']);
        self::assertSame(1, $imported['revision']);
        self::assertTrue($imported['lab']['stopped']);
        self::assertTrue($imported['lab']['working_copy']);

        $labs = $this->labs();
        self::assertCount(2, $labs);
        $ids = array_column($labs, 'id');
        self::assertContains($existingId, $ids);
        self::assertContains($labId, $ids);
        self::assertSame('Existing Lab', $labs[array_search($existingId, $ids, true)]['name']);
        $newLabRow = $labs[array_search($labId, $ids, true)];
        self::assertFalse($newLabRow['running']);

        $labResponse = $this->adminRequest('GET', '/api/v2/labs/' . $labId);
        self::assertSame(200, $labResponse->getStatusCode(), (string) $labResponse->getBody());
        self::assertSame('Generated Import Lab', $this->json($labResponse)['data']['name']);
        $projectResponse = $this->adminRequest('GET', '/api/v2/labs/' . $labId . '/project');
        self::assertSame(200, $projectResponse->getStatusCode(), (string) $projectResponse->getBody());
        $project = $this->json($projectResponse)['data'];
        self::assertSame(1, $project['projectRevision']);
        self::assertSame('lab.yaml', $project['root']);
        self::assertSame(2, $project['fileCount']);
        self::assertTrue($project['canEdit']);

        // Imported proposal source is no longer retained; preview reports imported state.
        $present = $this->json($this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id))['data'];
        self::assertSame('imported', $present['status']);
        self::assertSame($labId, $present['lab_id']);
        self::assertSame($labId, $present['lab']['id']);
        $source = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id . '/files?path=lab.yaml');
        self::assertSame(404, $source->getStatusCode());

        // Duplicate confirmation returns the existing result and does not create another lab.
        $duplicate = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $duplicate->getStatusCode(), (string) $duplicate->getBody());
        $duplicateData = $this->json($duplicate)['data'];
        self::assertTrue($duplicateData['reused']);
        self::assertSame($labId, $duplicateData['lab_id']);
        self::assertCount(2, $this->labs());
        $importAudits = 0;
        foreach ($this->pdo()->query("SELECT action FROM audit_log WHERE action = 'lab.import'")->fetchAll() as $row) {
            $importAudits++;
        }
        self::assertSame(1, $importAudits);

        // Generated files and model credentials stay out of audit rows.
        foreach ($this->pdo()->query('SELECT action, target, details_json FROM audit_log')->fetchAll() as $row) {
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            self::assertStringNotContainsString('UNIQUE_IMPORT_MARKER', $encoded);
            self::assertStringNotContainsString('mcp-secret', $encoded);
            self::assertStringNotContainsString('sk-provider-gen-secret', $encoded);
        }
    }

    public function testImportTimeoutIsUncertainThenReconcilesExistingLabOnRetry(): void
    {
        $this->configureSettings();
        $files = $this->validProjectFiles('Timeout Lab');
        $files['lab.yaml'] = str_replace('Timeout Lab', 'Timeout Lab UNIQUE_IMPORT_MARKER', $files['lab.yaml']);
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $files,
        ], JSON_THROW_ON_ERROR);
        $proposal = $this->json($this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build timeout lab']],
        ]))['data']['proposal'];
        self::assertSame('valid', $proposal['status']);
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];
        $uploadId = (string) $this->pdo()->query(
            "SELECT upload_id FROM ai_generation_proposals WHERE id = " . $this->pdo()->quote($id)
        )->fetchColumn();
        self::assertNotSame('', $uploadId);

        // Switch to the approved remote target and simulate a timeout on project_import.
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => 'remote-peer-gen-token',
        ]);
        $this->remoteMcpHandler = function (string $method, array $payload, array $headers): array {
            $rpcMethod = (string) ($payload['method'] ?? '');
            if ($rpcMethod === 'tools/list') {
                return $this->rpcResult(['tools' => array_map(
                    static fn (string $name): array => ['name' => $name],
                    self::READ_WRITE_TOOLS,
                )]);
            }
            $tool = (string) ($payload['params']['name'] ?? '');
            if ($tool === 'project_upload_complete') {
                return $this->rpcResult([
                    'isError' => false,
                    'structuredContent' => [
                        'ok' => true,
                        'summary' => 'Upload complete.',
                        'data' => [
                            'completed' => true,
                            'frozen' => true,
                            'manifest_hash' => $GLOBALS['__teralab_manifest'] ?? '',
                        ],
                        'warnings' => [],
                        'pagination' => ['cursor' => null, 'hasMore' => false],
                        'actions' => [],
                        'operation' => null,
                    ],
                ]);
            }
            if ($tool === 'project_import') {
                throw new \RuntimeException('timeout');
            }

            return ['status' => 502, 'body' => '{"error":{"code":-32603,"message":"unexpected"}}'];
        };
        $GLOBALS['__teralab_manifest'] = $hashes['manifest_hash'];
        $timeout = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(504, $timeout->getStatusCode(), (string) $timeout->getBody());
        $timeoutBody = $this->json($timeout);
        self::assertTrue($timeoutBody['details']['uncertain']);
        self::assertTrue($timeoutBody['details']['retryable']);
        self::assertStringContainsString('uncertain', $timeoutBody['message']);
        self::assertSame('importing', (string) $this->pdo()->query(
            "SELECT status FROM ai_generation_proposals WHERE id = " . $this->pdo()->quote($id)
        )->fetchColumn());
        self::assertSame([], $this->labs());

        // Simulate the timed-out call having completed server-side by importing
        // the same frozen upload through the REST route directly.
        $manual = $this->adminRequest('POST', '/api/v2/labs/import', [
            'uploadId' => $uploadId,
            'root' => 'lab.yaml',
        ]);
        self::assertContains($manual->getStatusCode(), [200, 201], (string) $manual->getBody());
        $manualLabId = (string) $this->json($manual)['data']['id'];
        self::assertCount(1, $this->labs());

        // Retry on the built-in server reconciles the existing lab instead of creating a duplicate.
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'mcp_token' => $this->configuredMcpToken,
        ]);
        $retry = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $retry->getStatusCode(), (string) $retry->getBody());
        $retryData = $this->json($retry)['data'];
        self::assertTrue($retryData['reused']);
        self::assertTrue($retryData['reconciled']);
        self::assertSame($manualLabId, $retryData['lab_id']);
        self::assertCount(1, $this->labs());
        unset($GLOBALS['__teralab_manifest']);
    }

    public function testTimeoutWithoutExistingLabRetriesOnceOnly(): void
    {
        $this->configureSettings();
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $this->validProjectFiles('Retry Lab'),
        ], JSON_THROW_ON_ERROR);
        $proposal = $this->json($this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build retry lab']],
        ]))['data']['proposal'];
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => 'remote-peer-gen-token',
        ]);
        $this->remoteMcpHandler = function (string $method, array $payload): array {
            $rpcMethod = (string) ($payload['method'] ?? '');
            if ($rpcMethod === 'tools/list') {
                return $this->rpcResult(['tools' => array_map(
                    static fn (string $name): array => ['name' => $name],
                    self::READ_WRITE_TOOLS,
                )]);
            }
            $tool = (string) ($payload['params']['name'] ?? '');
            if ($tool === 'project_upload_complete') {
                return $this->rpcResult([
                    'isError' => false,
                    'structuredContent' => [
                        'ok' => true,
                        'summary' => 'Upload complete.',
                        'data' => [
                            'completed' => true,
                            'frozen' => true,
                            'manifest_hash' => $GLOBALS['__teralab_manifest2'] ?? '',
                        ],
                        'warnings' => [],
                        'pagination' => ['cursor' => null, 'hasMore' => false],
                        'actions' => [],
                        'operation' => null,
                    ],
                ]);
            }
            throw new \RuntimeException('transport_error');
        };
        $GLOBALS['__teralab_manifest2'] = $hashes['manifest_hash'];
        $timeout = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertContains($timeout->getStatusCode(), [502, 504], (string) $timeout->getBody());
        self::assertSame([], $this->labs());

        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'mcp_token' => $this->configuredMcpToken,
        ]);
        $retry = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $retry->getStatusCode(), (string) $retry->getBody());
        $retryData = $this->json($retry)['data'];
        self::assertFalse($retryData['reused']);
        self::assertCount(1, $this->labs());
        $again = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertTrue($this->json($again)['data']['reused']);
        self::assertCount(1, $this->labs());
        unset($GLOBALS['__teralab_manifest2']);
    }

    public function testServerIdentityBindingAndGeneratedContentGuards(): void
    {
        $this->configureSettings();
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $this->validProjectFiles('Tamper Lab'),
        ], JSON_THROW_ON_ERROR);
        $proposal = $this->json($this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build tamper lab']],
        ]))['data']['proposal'];
        self::assertSame('valid', $proposal['status']);
        $id = (string) $proposal['id'];
        $hashes = $proposal['hashes'];
        // Change stored proposal content while keeping the old preview hashes:
        // the server recomputes the identity and rejects confirmation.
        $statement = $this->pdo()->prepare('UPDATE ai_generation_proposals SET files_json = :files WHERE id = :id');
        $statement->execute([':files' => '{"lab.yaml":"changed"}', ':id' => $id]);
        $tampered = $this->adminRequest('POST', '/api/v2/ai/generate/proposals/' . $id . '/import', $hashes);
        self::assertSame(409, $tampered->getStatusCode());
        self::assertStringContainsString('identity', (string) $this->json($tampered)['message']);
        self::assertSame([], $this->labs());
        $discard = $this->adminRequest('DELETE', '/api/v2/ai/generate/proposals/' . $id);
        self::assertSame(200, $discard->getStatusCode());

        // Archive/ZIP generated projects are rejected without an upload or lab.
        $archiveFiles = $this->validProjectFiles('Archive Lab');
        $archiveFiles['payload.zip'] = "PK\x03\x04data";
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $archiveFiles,
        ], JSON_THROW_ON_ERROR);
        $before = count(glob($this->config->projectStagingDir . '/*') ?: []);
        $archive = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build archive lab']],
        ]);
        self::assertSame(200, $archive->getStatusCode(), (string) $archive->getBody());
        $archiveProposal = $this->json($archive)['data']['proposal'];
        self::assertSame('invalid', $archiveProposal['status']);
        self::assertContains('archive_not_supported', array_column($archiveProposal['diagnostics'], 'code'));
        self::assertSame($before, count(glob($this->config->projectStagingDir . '/*') ?: []));
        self::assertSame([], $this->labs());

        // spec wrapper, schema 1 and null/placeholder values produce diagnostics.
        $badFiles = $this->validProjectFiles('Bad Schema Lab');
        $badFiles['lab.yaml'] = "apiVersion: teralab.io/v2\nkind: Lab\nspec:\n  ignored: true\nmetadata:\n  id: bad\n  name: TODO\n  description:\n";
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $badFiles,
        ], JSON_THROW_ON_ERROR);
        $bad = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build bad schema lab']],
        ]);
        self::assertSame(200, $bad->getStatusCode(), (string) $bad->getBody());
        $badProposal = $this->json($bad)['data']['proposal'];
        self::assertSame('invalid', $badProposal['status']);
        $codes = array_column($badProposal['diagnostics'], 'code');
        self::assertContains('unsupported_wrapper', $codes);
        self::assertContains('placeholder_value', $codes);
        self::assertContains('null_placeholder', $codes);
    }

    public function testDiscardCleansUpUploadAndIsNotFragileWhenCleanupFails(): void
    {
        $this->configureSettings();
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $this->validProjectFiles('Discard Lab'),
        ], JSON_THROW_ON_ERROR);
        $proposal = $this->json($this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build discard lab']],
        ]))['data']['proposal'];
        $id = (string) $proposal['id'];
        $uploadId = (string) $this->pdo()->query(
            "SELECT upload_id FROM ai_generation_proposals WHERE id = " . $this->pdo()->quote($id)
        )->fetchColumn();
        $discard = $this->adminRequest('DELETE', '/api/v2/ai/generate/proposals/' . $id);
        self::assertSame(200, $discard->getStatusCode(), (string) $discard->getBody());
        $discardData = $this->json($discard)['data'];
        self::assertTrue($discardData['discarded']);
        self::assertTrue($discardData['upload_cleaned']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
        self::assertDirectoryDoesNotExist($this->config->projectStagingDir . '/' . $uploadId);
        $after = $this->adminRequest('GET', '/api/v2/ai/generate/proposals/' . $id);
        self::assertSame(404, $after->getStatusCode());

        // Cleanup failure does not make discard fragile.
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $this->validProjectFiles('Discard Failure Lab'),
        ], JSON_THROW_ON_ERROR);
        $second = $this->json($this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build second discard lab']],
        ]))['data']['proposal'];
        $secondId = (string) $second['id'];
        $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'peer',
            'mcp_token' => 'remote-peer-gen-token',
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
        $secondDiscard = $this->adminRequest('DELETE', '/api/v2/ai/generate/proposals/' . $secondId);
        self::assertSame(200, $secondDiscard->getStatusCode(), (string) $secondDiscard->getBody());
        $secondData = $this->json($secondDiscard)['data'];
        self::assertTrue($secondData['discarded']);
        self::assertFalse($secondData['upload_cleaned']);
        self::assertStringContainsString('expire automatically', $secondData['message']);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());
    }

    public function testOversizeStructuredAnswerReturnsControlledSizeErrorAndFailureAudit(): void
    {
        $this->configureSettings();
        $oversized = str_repeat('a', 131071) . 'é' . str_repeat('b', 32);
        $this->modelHandler = fn (): string => $oversized;
        $response = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab from an oversized answer']],
        ]);
        self::assertSame(502, $response->getStatusCode(), (string) $response->getBody());
        $body = (string) $response->getBody();
        self::assertStringContainsString('maximum size limit', $body);
        self::assertStringNotContainsString('invalid JSON', $body);
        self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM ai_generation_proposals')->fetchColumn());

        $rows = $this->pdo()
            ->query("SELECT result, details_json FROM audit_log WHERE action = 'ai.generate.chat'")
            ->fetchAll();
        self::assertCount(1, $rows);
        self::assertSame('failure', (string) $rows[0]['result']);
        $details = json_decode((string) $rows[0]['details_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('failure', $details['outcome']);
        self::assertSame('http_502', $details['error_code']);
    }

    public function testInputOutputBoundsModelFailureAndBrowserSession(): void
    {
        $this->switchApp($this->testConfig(
            maxFiles: 2,
            maxFileBytes: 1024,
            maxTotalBytes: 2048,
            maxPromptBytes: 8192,
            maxOutputTokens: 256,
        ));
        $this->configureSettings();

        $tooMany = [];
        for ($i = 0; $i < 13; $i++) {
            $tooMany[] = ['role' => 'user', 'content' => 'x' . $i];
        }
        $tooManyResponse = $this->adminRequest('POST', '/api/v2/ai/generate/chat', ['messages' => $tooMany]);
        self::assertSame(422, $tooManyResponse->getStatusCode());
        $oversized = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => str_repeat('x', 5000)]],
        ]);
        self::assertSame(422, $oversized->getStatusCode());

        // Model connection failure is clear and leaks nothing.
        $this->modelHandler = fn (): string => throw new \RuntimeException('transport_error');
        $modelFail = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build a lab']],
        ]);
        self::assertSame(502, $modelFail->getStatusCode());
        self::assertStringContainsString('model provider connection failed', (string) $this->json($modelFail)['message']);
        self::assertStringNotContainsString('mcp-secret', (string) $modelFail->getBody());
        self::assertStringNotContainsString('sk-provider-gen-secret', (string) $modelFail->getBody());

        // Generated file count/byte limits become invalid proposal diagnostics and no upload.
        $manyFiles = $this->validProjectFiles('Too Many Files');
        $manyFiles['extra1.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: extra1}\n";
        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $manyFiles,
        ], JSON_THROW_ON_ERROR);
        $tooManyFiles = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build too many files']],
        ]);
        self::assertSame(200, $tooManyFiles->getStatusCode(), (string) $tooManyFiles->getBody());
        $tooManyProposal = $this->json($tooManyFiles)['data']['proposal'];
        self::assertSame('invalid', $tooManyProposal['status']);
        self::assertContains('generation_limit_files', array_column($tooManyProposal['diagnostics'], 'code'));

        $this->modelHandler = fn (): string => json_encode([
            'type' => 'proposal',
            'files' => $this->validProjectFiles(str_repeat('N', 2000)),
        ], JSON_THROW_ON_ERROR);
        $tooBig = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build too big']],
        ]);
        self::assertSame(200, $tooBig->getStatusCode(), (string) $tooBig->getBody());
        $tooBigProposal = $this->json($tooBig)['data']['proposal'];
        self::assertSame('invalid', $tooBigProposal['status']);
        self::assertContains('generation_limit_file_bytes', array_column($tooBigProposal['diagnostics'], 'code'));

        // Malformed model JSON is a clear model error and stores no proposal.
        $this->modelHandler = fn (): string => 'not json';
        $malformed = $this->adminRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'Build malformed']],
        ]);
        self::assertSame(502, $malformed->getStatusCode());

        // Browser session and CSRF are required for generation endpoints.
        $noCsrf = $this->rawRequest('POST', '/api/v2/ai/generate/chat', [
            'messages' => [['role' => 'user', 'content' => 'x']],
        ], $this->cookie, '');
        self::assertSame(403, $noCsrf->getStatusCode());
        [$readToken] = $this->createToken('bearer-gen', ['read']);
        $bearer = (new ServerRequestFactory())->createServerRequest('GET', '/api/v2/ai/generate/proposals/' . str_repeat('a', 32), ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Authorization', 'Bearer ' . $readToken);
        self::assertSame(401, $this->app->handle($bearer)->getStatusCode());
    }

    /**
     * @return array<string, string>
     */
    private function validProjectFiles(string $name = 'Generated Lab'): array
    {
        return [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: generated-lab\n  name: " . json_encode($name, JSON_THROW_ON_ERROR) . "\n  description: A generated schema-v2 lab.\ntopology:\n  source: ./topologies/root.yaml\n",
            'topologies/root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata:\n  id: root\ndevices:\n  - id: R1\n    name: R1\n    template: vpcs\n  - id: R2\n    name: R2\n    template: vpcs\nlinks:\n  - endpoints:\n      - {device: R1, interface: eth0}\n      - {device: R2, interface: eth0}\n",
        ];
    }

    private function configureSettings(): void
    {
        [$token] = $this->createToken('generate-rw', ['read', 'write']);
        $this->configuredMcpToken = $token;
        $response = $this->adminRequest('PUT', '/api/v2/ai/settings', [
            'mcp_server' => 'builtin',
            'provider' => 'local',
            'endpoint' => self::PROVIDER_URL,
            'model' => 'test-model',
            'mcp_token' => $token,
            'provider_api_key' => 'sk-provider-gen-secret',
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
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
