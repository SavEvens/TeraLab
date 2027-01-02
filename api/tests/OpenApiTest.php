<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class OpenApiTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $spec;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/docs/openapi.yaml';
        self::assertFileExists($path);
        $parsed = Yaml::parseFile($path);
        self::assertIsArray($parsed);
        /** @var array<string, mixed> $parsed */
        $this->spec = $parsed;
    }

    public function testDocumentShapeAndSecurity(): void
    {
        self::assertSame('3.1.0', $this->spec['openapi']);
        self::assertSame('TeraLab API', $this->spec['info']['title']);
        self::assertArrayHasKey('cookieAuth', $this->spec['components']['securitySchemes']);
        self::assertSame('teralab_session', $this->spec['components']['securitySchemes']['cookieAuth']['name']);
        self::assertArrayHasKey('external', $this->spec['components']['schemas']['Image']['properties']);
    }

    public function testLabListYamlProvenanceFieldIsDocumented(): void
    {
        $properties = $this->spec['components']['schemas']['Lab']['properties'];
        self::assertArrayHasKey('yaml_kind', $properties);
        self::assertSame(['string', 'null'], $properties['yaml_kind']['type']);
        self::assertSame(['simple', 'composed', null], $properties['yaml_kind']['enum']);
        self::assertStringContainsString('extensions.source', (string) $properties['yaml_kind']['description']);
        self::assertStringContainsString('extensions.compose', (string) $properties['yaml_kind']['description']);
    }

    public function testCorePathsAreDocumented(): void
    {
        $paths = $this->spec['paths'];
        self::assertIsArray($paths);
        foreach ([
            '/api/v2/health',
            '/api/v2/version',
            '/api/v2/auth/login',
            '/api/v2/labs',
            '/api/v2/labs/{id}',
            '/api/v2/labs/{id}/start',
            '/api/v2/labs/{id}/stop',
            '/api/v2/labs/{id}/wipe',
            '/api/v2/labs/{id}/export',
            '/api/v2/labs/import',
            '/api/v2/projects/plan',
            '/api/v2/project-uploads',
            '/api/v2/project-uploads/{id}/files',
            '/api/v2/project-uploads/{id}',
            '/api/v2/project-uploads/{id}/complete',
            '/api/v2/labs/{id}/project',
            '/api/v2/labs/{id}/project/files',
            '/api/v2/labs/{id}/project/replace',
            '/api/v2/labs/{id}/composition',
            '/api/v2/labs/{id}/nodes/{node}/console',
            '/api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures',
            '/api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures/{capture}',
            '/api/v2/capture/desktop/exchange',
            '/capture/stream',
            '/api/v2/labs/{id}/nodes/{node}/status',
            '/api/v2/templates',
            '/api/v2/images',
            '/api/v2/images/import',
            '/api/v2/jobs',
            '/api/v2/system/host',
            // Four path templates cover the six user routes (GET/POST on the
            // collection, PATCH/DELETE on the item, plus password and revoke).
            '/api/v2/users',
            '/api/v2/users/{id}',
            '/api/v2/users/{id}/password',
            '/api/v2/users/{id}/sessions/revoke',
        ] as $path) {
            self::assertArrayHasKey($path, $paths, 'missing OpenAPI path ' . $path);
        }
    }

    public function testRawAgentNodePathsAreRemoved(): void
    {
        foreach ([
            '/api/v2/nodes/start',
            '/api/v2/nodes/stop',
            '/api/v2/nodes/wipe',
            '/api/v2/nodes/status',
            '/api/v2/nodes/console',
        ] as $path) {
            self::assertArrayNotHasKey($path, $this->spec['paths'], 'raw node path must be removed: ' . $path);
        }
    }

    public function testLabScopedNodeRoutesDocumentParametersAndSecurity(): void
    {
        $console = $this->spec['paths']['/api/v2/labs/{id}/nodes/{node}/console'] ?? null;
        self::assertIsArray($console);
        self::assertArrayHasKey('post', $console);
        $post = $console['post'];
        self::assertIsArray($post);
        self::assertSame('nodes', $post['tags'][0]);
        self::assertStringContainsString('CSRF', (string) ($post['description'] ?? ''));
        self::assertSame(
            [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                ['name' => 'node', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ],
            $post['parameters'],
        );
        self::assertSame(
            '#/components/schemas/ConsoleSession',
            $post['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref'],
        );

        $status = $this->spec['paths']['/api/v2/labs/{id}/nodes/{node}/status'] ?? null;
        self::assertIsArray($status);
        self::assertArrayHasKey('get', $status);
        $get = $status['get'];
        self::assertIsArray($get);
        self::assertSame('nodes', $get['tags'][0]);
        self::assertStringContainsString('read', (string) ($get['description'] ?? ''));
        self::assertSame(
            [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                ['name' => 'node', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ],
            $get['parameters'],
        );
        self::assertSame(
            '#/components/schemas/NodeStatus',
            $get['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref'],
        );
    }

    public function testCaptureRoutesAndSchemasAreDocumented(): void
    {
        $paths = $this->spec['paths'];
        $create = $paths['/api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures']['post'];
        self::assertSame('captures', $create['tags'][0]);
        self::assertSame(
            ['id', 'node', 'index'],
            array_column($create['parameters'], 'name'),
        );
        self::assertStringContainsString('CSRF', (string) ($create['description'] ?? ''));
        $requestRefs = array_column(
            $create['requestBody']['content']['application/json']['schema']['oneOf'],
            '$ref',
        );
        self::assertSame([
            '#/components/schemas/CaptureRequest',
            '#/components/schemas/DesktopCaptureRequest',
        ], $requestRefs);
        $dataSchema = $create['responses']['201']['content']['application/json']['schema']['properties']['data'];
        self::assertSame([
            '#/components/schemas/CaptureSession',
            '#/components/schemas/DesktopCaptureLaunch',
        ], array_column($dataSchema['oneOf'], '$ref'));
        foreach (['401', '403', '404', '409', '422', '429', '502', '503'] as $status) {
            self::assertArrayHasKey($status, $create['responses'], 'missing create response ' . $status);
        }

        $delete = $paths['/api/v2/labs/{id}/nodes/{node}/interfaces/{index}/captures/{capture}']['delete'];
        self::assertSame('captures', $delete['tags'][0]);
        self::assertSame(
            ['id', 'node', 'index', 'capture'],
            array_column($delete['parameters'], 'name'),
        );
        self::assertSame(
            '#/components/schemas/CaptureStopResult',
            $delete['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref'],
        );

        $exchange = $paths['/api/v2/capture/desktop/exchange']['post'];
        self::assertSame([], $exchange['security'], 'public exchange must not inherit cookie auth');
        self::assertSame(
            '#/components/schemas/DesktopExchangeRequest',
            $exchange['requestBody']['content']['application/json']['schema']['$ref'],
        );
        self::assertSame(
            '#/components/schemas/DesktopExchangeResult',
            $exchange['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref'],
        );
        foreach (['400', '403', '429', '503'] as $status) {
            self::assertArrayHasKey($status, $exchange['responses']);
        }

        $stream = $paths['/capture/stream']['post'];
        self::assertSame([], $stream['security']);
        self::assertSame('X-TeraLab-Capture-Token', $stream['parameters'][0]['name']);
        self::assertSame('header', $stream['parameters'][0]['in']);
        $binary = $stream['responses']['200']['content']['application/x-pcapng']['schema'];
        self::assertSame('string', $binary['type']);
        self::assertSame('binary', $binary['format']);

        $schemas = $this->spec['components']['schemas'];
        self::assertFalse($schemas['CaptureRequest']['additionalProperties']);
        self::assertFalse($schemas['DesktopExchangeRequest']['additionalProperties']);
        self::assertSame(['delivery', 'launch_id', 'code_challenge', 'code_challenge_method'], $schemas['DesktopCaptureRequest']['allOf'][1]['required']);
        foreach (['token', 'ws_path', 'subprotocol', 'stream_path', 'stream_header'] as $field) {
            self::assertArrayNotHasKey($field, $schemas['DesktopCaptureLaunch']['properties']);
        }
        self::assertArrayNotHasKey('audit', $schemas['DesktopExchangeResult']['properties']);
        self::assertSame('/ws/capture', $schemas['CaptureSession']['properties']['ws_path']['enum'][0]);
        self::assertSame('/capture/stream', $schemas['CaptureSession']['properties']['stream_path']['enum'][0]);
        self::assertSame(
            '/api/v2/capture/desktop/exchange',
            $schemas['DesktopCaptureLaunch']['properties']['exchange_path']['enum'][0],
        );

        // Adjacent stale query-token wording must be gone; console behavior is
        // unchanged and still documents the subprotocol transport.
        $consoleSession = $schemas['ConsoleSession'];
        self::assertStringNotContainsString('query parameter', (string) $consoleSession['properties']['ws_path']['description']);
        self::assertStringNotContainsString('plan 07', (string) $consoleSession['properties']['token']['description']);
        self::assertArrayHasKey('subprotocol', $consoleSession['properties']);
    }

    public function testHostNetworkContractIsDocumented(): void
    {
        $network = $this->spec['components']['schemas']['Network'];
        self::assertArrayHasKey('uplink', $network['properties']);
        self::assertSame(15, $network['properties']['uplink']['maxLength']);
        self::assertStringContainsString('administrator', (string) $network['description']);

        $hostStatus = $this->spec['components']['schemas']['HostStatus'];
        self::assertArrayHasKey('host_uplinks', $hostStatus['properties']);
        $interface = $hostStatus['properties']['interfaces']['items']['properties'];
        self::assertArrayHasKey('bridge', $interface);
        self::assertArrayHasKey('uplink', $interface);

        $host = $this->spec['paths']['/api/v2/system/host']['get'];
        self::assertStringContainsString('host_uplinks', (string) $host['description']);
        self::assertStringContainsString('403', implode(',', array_keys($host['responses'])));

        $ensure = $this->spec['paths']['/api/v2/labs/{id}/networks']['post'];
        self::assertStringContainsString('stored', (string) $ensure['description']);
        self::assertArrayHasKey('422', $ensure['responses']);
    }

    public function testComposedProjectAndResolvedContractIsDocumented(): void
    {
        $paths = $this->spec['paths'];
        $schemas = $this->spec['components']['schemas'];

        $project = $paths['/api/v2/labs/{id}/project']['get'];
        self::assertSame('labs', $project['tags'][0]);
        self::assertStringContainsString('Viewer read', (string) $project['description']);
        self::assertStringContainsString('never compiles', (string) $project['description']);
        self::assertSame(
            '#/components/schemas/StoredProjectResponse',
            $project['responses']['200']['content']['application/json']['schema']['$ref'],
        );
        self::assertArrayHasKey('403', $project['responses']);
        self::assertArrayHasKey('404', $project['responses']);

        $files = $paths['/api/v2/labs/{id}/project/files'];
        self::assertSame(['id', 'path'], array_column($files['parameters'], 'name'));
        self::assertSame('query', $files['parameters'][1]['in']);
        self::assertTrue($files['parameters'][1]['required']);
        $write = $files['put'];
        self::assertStringContainsString('CSRF', (string) $write['description']);
        self::assertStringContainsString('projectRevision', (string) $write['description']);
        self::assertStringContainsString('it never', (string) $write['description']);
        self::assertStringContainsString('validates, compiles', (string) $write['description']);
        self::assertSame(
            '#/components/schemas/StoredProjectFileWriteRequest',
            $write['requestBody']['content']['application/json']['schema']['$ref'],
        );
        self::assertSame(
            '#/components/schemas/StoredProjectResponse',
            $write['responses']['200']['content']['application/json']['schema']['$ref'],
        );
        self::assertArrayHasKey('409', $write['responses']);
        $delete = $files['delete'];
        self::assertStringContainsString('CSRF', (string) $delete['description']);
        self::assertArrayHasKey('409', $delete['responses']);
        self::assertStringContainsString('projectRevision', (string) $delete['description']);

        $replace = $paths['/api/v2/labs/{id}/project/replace']['post'];
        self::assertStringContainsString('CSRF', (string) $replace['description']);
        self::assertStringContainsString('consumed only after success', (string) $replace['description']);
        self::assertStringContainsString('never validates or compiles', (string) $replace['description']);
        self::assertSame(
            '#/components/schemas/StoredProjectReplaceRequest',
            $replace['requestBody']['content']['application/json']['schema']['$ref'],
        );
        foreach (['403', '404', '409', '422'] as $status) {
            self::assertArrayHasKey($status, $replace['responses']);
        }

        $composition = $paths['/api/v2/labs/{id}/composition']['get'];
        self::assertStringContainsString('Viewer read', (string) $composition['description']);
        self::assertStringContainsString('source-newer, canvas-newer and both', (string) $composition['description']);
        self::assertSame(
            '#/components/schemas/CompositionResponse',
            $composition['responses']['200']['content']['application/json']['schema']['$ref'],
        );

        self::assertSame([
            'current',
            'source_newer',
            'canvas_newer',
            'both',
        ], $schemas['ComposeStaleness']['properties']['state']['enum']);
        foreach (['sourceNewer', 'canvasNewer', 'both', 'state'] as $field) {
            self::assertContains($field, $schemas['ComposeStaleness']['required']);
        }
        self::assertFalse($schemas['StoredProjectFileWriteRequest']['additionalProperties']);
        self::assertSame(['content', 'projectRevision'], $schemas['StoredProjectFileWriteRequest']['required']);
        self::assertFalse($schemas['StoredProjectReplaceRequest']['additionalProperties']);
        self::assertSame(['uploadId', 'projectRevision'], $schemas['StoredProjectReplaceRequest']['required']);
        foreach (['projectRevision', 'projectHash', 'files', 'applied', 'staleness', 'canEdit', 'permissions'] as $field) {
            self::assertContains($field, $schemas['StoredProject']['required']);
        }
        foreach (['applied_manifest', 'instance_tree', 'node_ids', 'allocations', 'staleness'] as $field) {
            self::assertContains($field, $schemas['CompositionResult']['required']);
        }
        self::assertSame(['kind', 'resolved', 'format', 'yaml'], $schemas['ComposeResolved']['required']);
        self::assertSame('teralab-resolved-v1', $schemas['ComposeResolved']['properties']['format']['enum'][0]);
        self::assertStringContainsString('rejected as authored', (string) $schemas['ComposeResolved']['description']);
        $resolvedResult = $schemas['ComposePlanResult']['properties']['resolved'];
        self::assertSame('#/components/schemas/ComposeResolved', $resolvedResult['$ref']);

        // Nested composition project is documented as the full decorated
        // StoredProject (canEdit/permissions included).
        $nestedProject = $schemas['CompositionResult']['properties']['project'];
        self::assertSame('#/components/schemas/StoredProject', $nestedProject['allOf'][0]['$ref']);
        self::assertTrue($nestedProject['nullable']);
        self::assertStringContainsString('canEdit and permissions', (string) $nestedProject['description']);

        // Per-owner upload quotas and bounded-read upload contract.
        foreach (['maxOwnerSessions', 'maxOwnerFiles', 'maxOwnerBytes'] as $field) {
            self::assertContains($field, $schemas['ProjectUploadLimits']['required']);
            self::assertArrayHasKey($field, $schemas['ProjectUploadLimits']['properties']);
        }
        $upload = $paths['/api/v2/project-uploads'];
        self::assertArrayHasKey('429', $upload['post']['responses']);
        self::assertStringContainsString('per-owner active-session quota', (string) $upload['post']['description']);
        $uploadFile = $paths['/api/v2/project-uploads/{id}/files']['put'];
        self::assertArrayHasKey('429', $uploadFile['responses']);
        self::assertStringContainsString('Content-Length', (string) $uploadFile['description']);
        self::assertStringContainsString('path-prefix collisions', (string) $uploadFile['description']);
        self::assertStringContainsString('Content-Length', (string) $uploadFile['responses']['413']['description']);

        // Maintenance response documents project cleanup counters.
        $maintenance = $schemas['MaintenanceResponse']['properties']['data'];
        foreach (['project_uploads_deleted', 'project_orphans_deleted', 'ai_proposals_deleted'] as $field) {
            self::assertContains($field, $maintenance['required']);
            self::assertArrayHasKey($field, $maintenance['properties']);
        }
        self::assertStringContainsString('project upload sessions', (string) $schemas['MaintenanceResponse']['description']);
        self::assertStringContainsString('staging/old', (string) $schemas['MaintenanceResponse']['description']);

        // Apply accepts JSON {files, root}, and the composition node map is an
        // explicitly string-keyed object (numeric IDs remain keys).
        $apply = $schemas['LabYamlApplyRequest'];
        self::assertArrayHasKey('files', $apply['properties']);
        self::assertSame(['type' => 'string'], $apply['properties']['files']['additionalProperties']);
        self::assertStringContainsString('{files, root?}', (string) $apply['description']);
        self::assertStringContainsString('string-keyed JSON object', (string) $schemas['CompositionResult']['properties']['node_ids']['description']);
    }

    public function testAiAssistantContractIsDocumented(): void
    {
        $paths = $this->spec['paths'];
        foreach ([
            '/api/v2/ai/enabled',
            '/api/v2/ai/settings',
            '/api/v2/ai/test',
            '/api/v2/ai/providers',
            '/api/v2/ai/providers/{id}',
            '/api/v2/ai/models',
            '/api/v2/labs/{id}/ai/assistant',
            '/api/v2/labs/{id}/ai/context',
        ] as $path) {
            self::assertArrayHasKey($path, $paths, 'missing AI path ' . $path);
        }
        $settings = $paths['/api/v2/ai/settings'];
        self::assertArrayHasKey('get', $settings);
        self::assertArrayHasKey('put', $settings);
        self::assertStringContainsString('CSRF', (string) $settings['put']['description']);
        self::assertStringContainsString('cannot', strtolower((string) $settings['put']['description']));
        $runtime = $paths['/api/v2/ai/enabled']['put'];
        self::assertStringContainsString('Administrator', (string) $runtime['description']);
        self::assertStringContainsString('CSRF', (string) $runtime['description']);
        self::assertStringContainsString('SQLite', (string) $runtime['description']);
        self::assertStringContainsString('Precedence', (string) $runtime['description']);
        self::assertStringContainsString('no outbound call', strtolower((string) $runtime['description']));
        self::assertStringContainsString('zero model/MCP transport', (string) $runtime['description']);
        $providerCreate = $paths['/api/v2/ai/providers']['post'];
        self::assertStringContainsString('Administrator', (string) $providerCreate['description']);
        self::assertStringContainsString('CSRF', (string) $providerCreate['description']);
        self::assertStringContainsString('No outbound', (string) $providerCreate['description']);
        self::assertStringContainsString('HTTP and HTTPS', (string) $providerCreate['description']);
        self::assertStringContainsString('confirm_lan_origin', (string) $providerCreate['description']);
        self::assertStringContainsString('target-specific approval', (string) $providerCreate['description']);
        $providerDelete = $paths['/api/v2/ai/providers/{id}']['delete'];
        self::assertStringContainsString('CSRF', (string) $providerDelete['description']);
        self::assertStringContainsString('read-only', (string) $providerDelete['description']);
        $models = $paths['/api/v2/ai/models']['post'];
        self::assertStringContainsString('CSRF', (string) $models['description']);
        self::assertStringContainsString('zero outbound', strtolower((string) $models['description']));
        self::assertStringContainsString('public', strtolower((string) $models['description']));
        self::assertStringContainsString('http and https', strtolower((string) $models['description']));
        self::assertStringContainsString('allowlist', strtolower((string) $models['description']));
        $schemas = $this->spec['components']['schemas'];
        self::assertTrue($schemas['AiModelDiscoveryRequest']['properties']['api_key']['writeOnly']);
        self::assertArrayHasKey('confirm_lan_origin', $schemas['AiProviderCreate']['properties']);
        self::assertSame(
            'AiProviderCreate',
            $schemas['AiProviderCreate']['additionalProperties'] === false ? 'AiProviderCreate' : ''
        );
        self::assertContains('source', $schemas['AiProvider']['required']);
        self::assertContains('read_only', $schemas['AiProvider']['required']);
        self::assertSame(200, $schemas['AiModelDiscoveryResult']['properties']['models']['maxItems']);
        self::assertSame(['enabled'], $schemas['AiRuntimeUpdate']['required']);
        self::assertSame('boolean', $schemas['AiRuntimeUpdate']['properties']['enabled']['type']);
        self::assertFalse($schemas['AiRuntimeUpdate']['additionalProperties']);
        self::assertSame(
            ['ai_enabled', 'ai_enabled_default', 'ai_enabled_override'],
            $schemas['AiRuntimeState']['required'],
        );
        foreach (['ai_enabled', 'ai_enabled_default', 'ai_enabled_override'] as $field) {
            self::assertContains($field, $schemas['AiSettingsState']['required']);
            self::assertArrayHasKey($field, $schemas['AiSettingsState']['properties']);
        }
        self::assertContains('mcp_auth', $schemas['AiSettingsState']['required']);
        self::assertSame(
            [
                'builtin_read_only_eligible',
                'builtin_read_only_automatic',
                'automatic_read_only_active',
                'manual_token_configured',
            ],
            $schemas['AiSettingsState']['properties']['mcp_auth']['required'],
        );
        $mcpAuthProps = $schemas['AiSettingsState']['properties']['mcp_auth']['properties'];
        self::assertStringContainsString(
            'independent of AI/MCP enablement',
            (string) $mcpAuthProps['builtin_read_only_eligible']['description'],
        );
        self::assertStringContainsString(
            'both runtime AI and MCP are enabled',
            (string) $mcpAuthProps['builtin_read_only_automatic']['description'],
        );
        self::assertStringContainsString(
            'no manual session token',
            (string) $mcpAuthProps['automatic_read_only_active']['description'],
        );
        $settingsDesc = strtolower((string) $settings['get']['description']);
        self::assertStringContainsString('never returned', $settingsDesc);
        self::assertStringContainsString('automatic', $settingsDesc);
        $testDesc = strtolower((string) $paths['/api/v2/ai/test']['post']['description']);
        self::assertStringContainsString('automatic read-only', $testDesc);
        self::assertStringContainsString('remote mcp', $testDesc);
        self::assertStringContainsString('authorization', $testDesc);
        $update = $schemas['AiSettingsUpdate'];
        self::assertTrue($update['properties']['mcp_token']['writeOnly']);
        self::assertTrue($update['properties']['provider_api_key']['writeOnly']);
        self::assertStringContainsString('never returned', (string) $update['properties']['mcp_token']['description']);
        self::assertSame(
            ['mcp', 'model'],
            $schemas['AiTestRequest']['properties']['target']['enum']
        );
        $assistant = $paths['/api/v2/labs/{id}/ai/assistant']['post'];
        self::assertStringContainsString('read-only MCP', (string) $assistant['description']);
        self::assertStringContainsString('never loaded', (string) $assistant['description']);
        self::assertSame(
            ['explain_topology', 'suggest_improvements', 'troubleshoot_topology', 'followup'],
            $schemas['AiAssistantRequest']['properties']['action']['enum']
        );
        self::assertSame(
            '#/components/schemas/AiAssistantResponse',
            $assistant['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        $assistantResponse = $schemas['AiAssistantResponse']['properties'];
        self::assertStringContainsString('Markdown', (string) $assistantResponse['answer']['description']);
        self::assertStringContainsString('truncated', (string) $assistantResponse['answer']['description']);
        self::assertSame('boolean', $assistantResponse['truncated']['type']);
        self::assertStringContainsString('finish_reason', (string) $assistantResponse['truncated']['description']);
        self::assertSame(['string', 'null'], $assistantResponse['truncation_reason']['type']);
        self::assertSame(
            ['provider_length', 'server_byte_limit', null],
            $assistantResponse['truncation_reason']['enum']
        );
        self::assertStringContainsString('Markdown', (string) $assistant['description']);
        self::assertSame(
            '#/components/schemas/AiContextResponse',
            $paths['/api/v2/labs/{id}/ai/context']['post']['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
    }

    public function testAiGenerationContractIsDocumented(): void
    {
        $paths = $this->spec['paths'];
        foreach ([
            '/api/v2/ai/generate/chat',
            '/api/v2/ai/generate/proposals/{id}',
            '/api/v2/ai/generate/proposals/{id}/files',
            '/api/v2/ai/generate/proposals/{id}/revise',
            '/api/v2/ai/generate/proposals/{id}/import',
        ] as $path) {
            self::assertArrayHasKey($path, $paths, 'missing generation path ' . $path);
        }
        $chat = $paths['/api/v2/ai/generate/chat']['post'];
        self::assertStringContainsString('CSRF', (string) $chat['description']);
        self::assertStringContainsString('write-capable', (string) $chat['description']);
        $schemas = $this->spec['components']['schemas'];
        self::assertSame(['user', 'assistant'], $schemas['AiGenerateMessage']['properties']['role']['enum']);
        self::assertSame(
            ['valid', 'invalid', 'importing', 'imported'],
            $schemas['AiGenerateProposal']['properties']['status']['enum']
        );
        self::assertSame(
            '#/components/schemas/AiGenerateImportRequest',
            $paths['/api/v2/ai/generate/proposals/{id}/import']['post']['requestBody']['content']['application/json']['schema']['$ref']
        );
        self::assertStringContainsString(
            'idempotent',
            (string) $paths['/api/v2/ai/generate/proposals/{id}/import']['post']['description']
        );
        self::assertSame(
            '#/components/schemas/AiGenerateImportResult',
            $paths['/api/v2/ai/generate/proposals/{id}/import']['post']['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        self::assertSame(
            '#/components/schemas/AiGenerateFileResponse',
            $paths['/api/v2/ai/generate/proposals/{id}/files']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        self::assertSame(
            '#/components/schemas/AiGenerateDiscardResult',
            $paths['/api/v2/ai/generate/proposals/{id}']['delete']['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        self::assertStringContainsString('uncertain', (string) $paths['/api/v2/ai/generate/proposals/{id}/import']['post']['responses']['504']['description']);
    }

    public function testAiFaultContractIsDocumented(): void
    {
        $paths = $this->spec['paths'];
        foreach ([
            '/api/v2/labs/{id}/ai/faults/options',
            '/api/v2/labs/{id}/ai/faults/preview',
            '/api/v2/ai/faults/proposals/{id}',
            '/api/v2/ai/faults/proposals/{id}/reveal',
            '/api/v2/ai/faults/proposals/{id}/files',
            '/api/v2/ai/faults/proposals/{id}/import',
        ] as $path) {
            self::assertArrayHasKey($path, $paths, 'missing fault path ' . $path);
        }
        $schemas = $this->spec['components']['schemas'];
        $preview = $paths['/api/v2/labs/{id}/ai/faults/preview']['post'];
        $faultFile = $paths['/api/v2/ai/faults/proposals/{id}/files']['get'];
        $reveal = $paths['/api/v2/ai/faults/proposals/{id}/reveal']['post'];
        $import = $paths['/api/v2/ai/faults/proposals/{id}/import']['post'];
        self::assertStringContainsString('CSRF', (string) $preview['description']);
        self::assertStringContainsString('write-capable', (string) $preview['description']);
        self::assertStringContainsString('surprise', strtolower((string) $preview['description']));
        self::assertStringContainsString('Never mutates the source lab', (string) $preview['description']);
        self::assertSame(
            '#/components/schemas/AiFaultPreviewRequest',
            $preview['requestBody']['content']['application/json']['schema']['$ref']
        );
        self::assertSame(
            '#/components/schemas/AiFaultPreviewResponse',
            $preview['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        self::assertStringContainsString('reveal', strtolower((string) $faultFile['description']));
        self::assertStringContainsString('surprise', strtolower((string) $reveal['description']));
        self::assertStringContainsString('changed source', strtolower((string) $import['description']));
        self::assertStringContainsString('idempotent', (string) $import['description']);
        self::assertSame(
            '#/components/schemas/AiFaultImportResult',
            $import['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        self::assertSame(
            '#/components/schemas/AiFaultProposal',
            $paths['/api/v2/ai/faults/proposals/{id}']['get']['responses']['200']['content']['application/json']['schema']['properties']['data']['$ref']
        );
        self::assertSame(['config', 'wiring'], $schemas['AiFaultPreviewRequest']['properties']['category']['enum']);
        self::assertSame(['review', 'surprise'], $schemas['AiFaultPreviewRequest']['properties']['mode']['enum']);
        self::assertSame(['valid', 'invalid', 'importing', 'imported'], $schemas['AiFaultProposal']['properties']['status']['enum']);
        self::assertSame('fault', $schemas['AiFaultProposal']['properties']['kind']['enum'][0]);
        self::assertContains('changes', $schemas['AiFaultReveal']['required']);
        self::assertContains('diff', $schemas['AiFaultChange']['required']);
        self::assertTrue($schemas['AiGenerateFileResponse']['properties']['bounded']['enum'][0]);
    }

    public function testEveryOperationHasSummaryAndResponses(): void
    {
        $methods = ['get', 'post', 'put', 'patch', 'delete'];
        foreach ($this->spec['paths'] as $path => $operations) {
            self::assertIsArray($operations);
            foreach ($methods as $method) {
                if (!isset($operations[$method])) {
                    continue;
                }
                $operation = $operations[$method];
                self::assertArrayHasKey('summary', $operation, $method . ' ' . $path . ' needs a summary');
                self::assertArrayHasKey('responses', $operation, $method . ' ' . $path . ' needs responses');
                self::assertNotEmpty($operation['responses']);
            }
        }
    }
}
