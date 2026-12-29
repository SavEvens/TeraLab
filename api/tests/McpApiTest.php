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
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

final class McpApiTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Admin-2026!';
    private const USER_PASSWORD = 'Teralab-Viewer-2026!';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private AgentClient $agent;
    private string $cookie = '';
    private string $csrf = '';
    /** @var array<string, bool> */
    private array $running = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-mcp-api-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: true,
            mcpAllowedOrigins: ['https://client.example'],
            mcpAllowedHosts: ['localhost', '127.0.0.1'],
        );
        foreach (['vpcs', 'iol'] as $id) {
            file_put_contents(
                $this->config->templatesDir . '/' . $id . '.yaml',
                (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'),
            );
        }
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
                $id = (string) ($payload['id'] ?? '');
                unset($this->running[$id]);

                return [200, '{"ok":true,"result":{"state":"ok"}}'];
            }
            if ($path === '/v1/lab.cleanup') {
                return [200, '{"ok":true,"result":{}}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });
        $this->app = (new App($this->config, $this->agent))->create();
        $setup = $this->adminRequest('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->cookie = $this->cookie($setup);
        $this->csrf = (string) $this->json($setup)['csrf_token'];
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testDisabledMcpReturns404(): void
    {
        $config = Config::forTests($this->root, $this->root . '/data');
        $app = (new App($config, $this->agent))->create();
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Host', 'localhost')
            ->withHeader('Authorization', 'Bearer tl_missing')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{}'));
        $response = $app->handle($request);
        self::assertSame(404, $response->getStatusCode());
    }

    public function testDiscoverAndModernOnlyContract(): void
    {
        $read = $this->createToken('read-only', ['read']);
        $response = $this->mcpCall($read, 'server/discover', []);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
        $body = $this->json($response);
        self::assertArrayHasKey('result', $body);
        $result = $body['result'];
        self::assertIsArray($result);
        self::assertSame(['2026-07-28'], $result['supportedVersions'] ?? null);
        $capabilities = $result['capabilities'] ?? null;
        self::assertIsArray($capabilities);
        self::assertArrayHasKey('tools', $capabilities);
        self::assertArrayHasKey('resources', $capabilities);
        self::assertArrayNotHasKey('logging', $capabilities);
        self::assertArrayNotHasKey('prompts', $capabilities);
        $tools = $capabilities['tools'];
        self::assertIsArray($tools);
        self::assertArrayNotHasKey('listChanged', $tools);
        $resources = $capabilities['resources'];
        self::assertIsArray($resources);
        self::assertArrayNotHasKey('subscribe', $resources);
        self::assertArrayNotHasKey('listChanged', $resources);
        self::assertArrayNotHasKey('Mcp-Session-Id', $this->headerMap($response));

        // Modern-only: bare initialize is refused with the supported revision.
        $initialize = $this->rawMcpRequest($read, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'legacy', 'version' => '1']],
        ]);
        self::assertSame(400, $initialize->getStatusCode());
        $initBody = $this->json($initialize);
        self::assertSame(-32022, $initBody['error']['code'] ?? null);

        // GET/DELETE are rejected per transport rules.
        foreach (['GET', 'DELETE'] as $method) {
            $request = (new ServerRequestFactory())->createServerRequest($method, '/mcp', ['REMOTE_ADDR' => '127.0.0.1'])
                ->withHeader('Host', 'localhost')
                ->withHeader('Authorization', 'Bearer ' . $read);
            $response = $this->app->handle($request);
            self::assertSame(405, $response->getStatusCode(), $method);
            self::assertSame('POST, OPTIONS', $response->getHeaderLine('Allow'));
        }
    }

    public function testAuthBearerOnlyAndReadOnlyToolVisibility(): void
    {
        $read = $this->createToken('read-only', ['read']);
        $full = $this->createToken('full', ['read', 'write']);

        // Cookie/session auth is never accepted on /mcp.
        $cookieRequest = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Host', 'localhost')
            ->withCookieParams([Config::COOKIE_NAME => $this->cookie])
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{}'));
        self::assertSame(401, $this->app->handle($cookieRequest)->getStatusCode());

        $bad = $this->rawMcpRequest('tl_invalid', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $this->meta()]]);
        self::assertSame(401, $bad->getStatusCode());

        $readTools = $this->toolNames($this->mcpCall($read, 'tools/list', []));
        $fullTools = $this->toolNames($this->mcpCall($full, 'tools/list', []));
        self::assertContains('list_labs', $readTools);
        self::assertContains('get_lab_topology', $readTools);
        self::assertContains('project_validate', $readTools);
        self::assertNotContains('start_lab', $readTools);
        self::assertNotContains('project_apply', $readTools);
        self::assertNotContains('delete_lab', $readTools);
        self::assertContains('start_lab', $fullTools);
        self::assertContains('project_apply', $fullTools);
        self::assertSame($readTools, array_values(array_unique($readTools)));
        self::assertSame($fullTools, array_values(array_unique($fullTools)));

        // A read-only token cannot call a write tool; the tool is absent and rejected.
        $denied = $this->mcpCall($read, 'tools/call', ['name' => 'start_lab', 'arguments' => ['lab_id' => 'sample']], 'start_lab');
        $deniedBody = $this->json($denied);
        self::assertArrayHasKey('error', $deniedBody);
        self::assertSame(-32602, $deniedBody['error']['code'] ?? null);

        // Read tools work for both token scopes.
        $labs = $this->callTool($read, 'list_labs', []);
        self::assertTrue($labs['ok']);
        self::assertArrayHasKey('data', $labs);
    }

    public function testHeaderVersionAndOriginValidation(): void
    {
        $read = $this->createToken('read-only', ['read']);
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $this->meta()]];

        $missingVersion = $this->rawMcpRequest($read, $body, ['MCP-Protocol-Version' => null]);
        self::assertSame(400, $missingVersion->getStatusCode());
        self::assertSame(-32020, $this->json($missingVersion)['error']['code'] ?? null);

        $wrongMethod = $this->rawMcpRequest($read, $body, ['Mcp-Method' => 'tools/call']);
        self::assertSame(400, $wrongMethod->getStatusCode());
        self::assertSame(-32020, $this->json($wrongMethod)['error']['code'] ?? null);

        $callBody = [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'list_labs', 'arguments' => new \stdClass(), '_meta' => $this->meta()],
        ];
        $wrongName = $this->rawMcpRequest($read, $callBody, ['Mcp-Name' => 'get_lab']);
        self::assertSame(400, $wrongName->getStatusCode());
        self::assertSame(-32020, $this->json($wrongName)['error']['code'] ?? null);

        $allowedOrigin = $this->rawMcpRequest($read, $body, ['Origin' => 'https://client.example']);
        self::assertSame(200, $allowedOrigin->getStatusCode(), (string) $allowedOrigin->getBody());
        self::assertSame('https://client.example', $allowedOrigin->getHeaderLine('Access-Control-Allow-Origin'));

        $badOrigin = $this->rawMcpRequest($read, $body, ['Origin' => 'https://evil.example']);
        self::assertSame(403, $badOrigin->getStatusCode());

        $badHost = $this->rawMcpRequest($read, $body, ['Host' => 'evil.example']);
        self::assertSame(403, $badHost->getStatusCode());

        $preflight = (new ServerRequestFactory())->createServerRequest('OPTIONS', '/mcp', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Host', 'localhost')
            ->withHeader('Origin', 'https://client.example');
        $preflightResponse = $this->app->handle($preflight);
        self::assertSame(204, $preflightResponse->getStatusCode());
        self::assertSame('https://client.example', $preflightResponse->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('POST, OPTIONS', $preflightResponse->getHeaderLine('Access-Control-Allow-Methods'));
        $badPreflight = $preflight->withHeader('Origin', 'https://evil.example');
        self::assertSame(403, $this->app->handle($badPreflight)->getStatusCode());
    }

    public function testPlainHttpIsLoopbackOnlyAndNotificationsAre202(): void
    {
        $read = $this->createToken('read-only', ['read']);
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $this->meta()]];

        $httpPublic = $this->rawMcpRequest($read, $body, [], ['REMOTE_ADDR' => '203.0.113.10']);
        self::assertSame(403, $httpPublic->getStatusCode());

        $httpsPublic = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', ['REMOTE_ADDR' => '203.0.113.10', 'HTTPS' => 'on'])
            ->withHeader('Host', 'localhost')
            ->withHeader('Authorization', 'Bearer ' . $read)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('MCP-Protocol-Version', '2026-07-28')
            ->withHeader('Mcp-Method', 'tools/list')
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        self::assertSame(200, $this->app->handle($httpsPublic)->getStatusCode());

        $notification = [
            'jsonrpc' => '2.0',
            'method' => 'notifications/cancelled',
            'params' => [],
        ];
        $response = $this->rawMcpRequest($read, $notification);
        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    public function testReadOnlyPostClassificationStillRequiresRolesAndOtherPostsAreBlocked(): void
    {
        $read = $this->createToken('read-only', ['read']);
        // Admin has editor role; /labs/validate and /projects/plan accept the read token.
        $validate = $this->apiRequest('POST', '/api/v2/labs/validate', ['yaml' => "schema: 1\nid: v\nname: V\nkind: vpcs\ndefaults: {}\noptions: {}\n"], $read);
        self::assertSame(200, $validate->getStatusCode(), (string) $validate->getBody());
        $plan = $this->apiRequest('POST', '/api/v2/projects/plan', ['yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: R1, name: R1, template: vpcs}\n"], $read);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        // Other non-GET routes still reject a read token.
        $create = $this->apiRequest('POST', '/api/v2/labs', ['name' => 'Should Not Create'], $read);
        self::assertSame(403, $create->getStatusCode());
        $start = $this->apiRequest('POST', '/api/v2/labs/sample-lab/start', [], $read);
        self::assertSame(403, $start->getStatusCode());

        // A read token for a non-editor user is still blocked by the existing role check.
        $this->adminRequest('POST', '/api/v2/users', [
            'username' => 'viewer',
            'role' => 'user',
            'password' => self::USER_PASSWORD,
        ]);
        $viewerToken = $this->createTokenForAdmin('viewer-token', ['read'], 'viewer');
        $viewerValidate = $this->apiRequest('POST', '/api/v2/labs/validate', ['yaml' => "x\n"], $viewerToken);
        self::assertSame(403, $viewerValidate->getStatusCode());
    }

    public function testTokenRevocationAndRateLimitAuditAndMetrics(): void
    {
        $read = $this->createToken('read-only', ['read']);
        $result = $this->callTool($read, 'list_templates', []);
        self::assertTrue($result['ok']);

        $audit = $this->adminRequest('GET', '/api/v2/system/mcp/metrics');
        self::assertSame(200, $audit->getStatusCode());
        $data = $this->json($audit)['data'];
        self::assertIsArray($data);
        self::assertGreaterThanOrEqual(1, $data['total_tool_calls']);
        $tools = $data['tools'];
        self::assertIsArray($tools);
        $names = array_column($tools, 'tool');
        self::assertContains('list_templates', $names);

        // Audit rows carry no bearer token or file content.
        $pdo = (new \TeraLab\Api\Database\Database($this->config))->pdo();
        $rows = $pdo->query("SELECT action, details_json FROM audit_log WHERE action = 'mcp.tool'")->fetchAll();
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            $details = (string) ($row['details_json'] ?? '');
            self::assertStringNotContainsString($read, $details);
            self::assertStringNotContainsString('Bearer', $details);
        }

        // Non-admin cannot read metrics.
        $this->createViewer('metrics-viewer');
        $viewerToken = $this->createTokenForAdmin('metrics-viewer-token', ['read'], 'metrics-viewer');
        $forbidden = $this->apiRequest('GET', '/api/v2/system/mcp/metrics', [], $viewerToken);
        self::assertSame(403, $forbidden->getStatusCode());

        // Revocation applies on the next MCP call.
        $tokens = $this->adminRequest('GET', '/api/v2/system/tokens');
        $tokenRows = $this->json($tokens)['data'];
        self::assertIsArray($tokenRows);
        $tokenId = '';
        foreach ($tokenRows as $row) {
            if (is_array($row) && ($row['name'] ?? '') === 'read-only') {
                $tokenId = (string) ($row['id'] ?? '');
            }
        }
        self::assertNotSame('', $tokenId);
        $revoke = $this->adminRequest('DELETE', '/api/v2/system/tokens/' . $tokenId);
        self::assertSame(200, $revoke->getStatusCode());
        $after = $this->rawMcpRequest($read, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => $this->meta()]]);
        self::assertSame(401, $after->getStatusCode());
    }

    public function testReadToolsLifecycleAndResources(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $create = $this->adminRequest('POST', '/api/v2/labs', [
            'name' => 'MCP Lab',
            'networks' => [['id' => '0', 'name' => 'Net-1']],
            'nodes' => [[
                'id' => '1',
                'name' => 'R1',
                'type' => 'vpcs',
                'cpu' => 1,
                'ram' => 128,
                'interfaces' => [['id' => 0, 'network_id' => '0']],
            ]],
        ]);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $labId = (string) $this->json($create)['data']['id'];

        $templates = $this->callTool($full, 'list_templates', ['kind' => 'vpcs']);
        self::assertTrue($templates['ok']);
        $templateData = $templates['data'];
        self::assertIsArray($templateData);
        self::assertCount(1, $templateData);
        self::assertSame('vpcs', $templateData[0]['kind']);
        $firstPage = $this->callTool($full, 'list_templates', ['limit' => 1]);
        self::assertSame(1, count($firstPage['data']));
        self::assertTrue($firstPage['pagination']['hasMore']);
        self::assertIsString($firstPage['pagination']['cursor']);
        $secondPage = $this->callTool($full, 'list_templates', ['limit' => 1, 'cursor' => $firstPage['pagination']['cursor']]);
        self::assertSame(1, count($secondPage['data']));
        self::assertFalse($secondPage['pagination']['hasMore']);

        $template = $this->callTool($full, 'get_template', ['template_id' => 'vpcs']);
        self::assertTrue($template['ok']);
        self::assertSame('vpcs', $template['data']['kind']);
        self::assertArrayNotHasKey('yaml', $template['data']);
        self::assertArrayHasKey('capabilities', $template['data']);
        self::assertArrayHasKey('readiness', $template['data']);

        $labs = $this->callTool($full, 'list_labs', ['query' => 'MCP']);
        self::assertCount(1, $labs['data']);
        self::assertSame($labId, $labs['data'][0]['id']);

        $lab = $this->callTool($full, 'get_lab', ['lab_id' => $labId]);
        self::assertTrue($lab['ok']);
        self::assertSame(1, $lab['data']['counts']['nodes']);
        self::assertSame(1, $lab['data']['counts']['networks']);
        self::assertArrayNotHasKey('path', $lab['data']);
        self::assertFalse($lab['data']['workflows']['link_impairment']);

        $topology = $this->callTool($full, 'get_lab_topology', ['lab_id' => $labId]);
        self::assertCount(1, $topology['data']['nodes']);
        self::assertArrayNotHasKey('config', $topology['data']['nodes'][0]);
        self::assertCount(1, $topology['data']['links']);
        $withConfig = $this->callTool($full, 'get_lab_topology', ['lab_id' => $labId, 'include_config' => true]);
        self::assertArrayHasKey('config', $withConfig['data']['nodes'][0]);

        $runtime = $this->callTool($full, 'get_lab_runtime', ['lab_id' => $labId]);
        self::assertSame('stopped', $runtime['data']['nodes'][0]['state']);
        self::assertArrayNotHasKey('agent_id', $runtime['data']['nodes'][0]);

        $start = $this->callTool($full, 'start_lab', ['lab_id' => $labId]);
        self::assertTrue($start['ok']);
        self::assertSame('completed', $start['operation']['state']);
        self::assertFalse($start['operation']['pollable']);
        self::assertIsString($start['operation']['job_id']);
        $job = $this->callTool($full, 'get_job', ['job_id' => $start['operation']['job_id']]);
        self::assertSame('succeeded', $job['data']['state']);
        self::assertFalse($job['operation']['pollable']);

        $status = $this->callTool($full, 'get_node_status', ['lab_id' => $labId, 'node_id' => '1']);
        self::assertSame('running', $status['data']['state']);
        self::assertTrue($status['data']['ready']);
        self::assertArrayHasKey('usage', $status['data']);
        self::assertArrayNotHasKey('agent_id', $status['data']);
        $runtime2 = $this->callTool($full, 'get_lab_runtime', ['lab_id' => $labId]);
        self::assertSame('running', $runtime2['data']['nodes'][0]['state']);

        $stop = $this->callTool($full, 'stop_lab', ['lab_id' => $labId]);
        self::assertTrue($stop['ok']);
        $wrongWipe = $this->callTool($full, 'wipe_lab', ['lab_id' => $labId, 'confirm_name' => 'Wrong']);
        self::assertFalse($wrongWipe['ok']);
        self::assertSame('confirmation_mismatch', $wrongWipe['error']['code']);
        $wipe = $this->callTool($full, 'wipe_lab', ['lab_id' => $labId, 'confirm_name' => 'MCP Lab']);
        self::assertTrue($wipe['ok']);

        $nodeStart = $this->callTool($full, 'start_node', ['lab_id' => $labId, 'node_id' => '1']);
        self::assertTrue($nodeStart['ok']);
        $nodeStop = $this->callTool($full, 'stop_node', ['lab_id' => $labId, 'node_id' => '1']);
        self::assertTrue($nodeStop['ok']);
        $wrongNodeWipe = $this->callTool($full, 'wipe_node', ['lab_id' => $labId, 'node_id' => '1', 'confirm_node' => 'wrong']);
        self::assertFalse($wrongNodeWipe['ok']);
        self::assertSame('confirmation_mismatch', $wrongNodeWipe['error']['code']);
        $nodeWipe = $this->callTool($full, 'wipe_node', ['lab_id' => $labId, 'node_id' => '1', 'confirm_node' => 'R1']);
        self::assertTrue($nodeWipe['ok']);

        // Resources: list, read, and templates.
        $resourceList = $this->mcpCall($full, 'resources/list', []);
        self::assertSame(200, $resourceList->getStatusCode(), (string) $resourceList->getBody());
        $resources = $this->json($resourceList)['result']['resources'] ?? [];
        self::assertIsArray($resources);
        $uris = array_column($resources, 'uri');
        self::assertContains('teralab://server/info', $uris);
        self::assertContains('teralab://guides/lifecycle', $uris);
        self::assertContains('teralab://templates', $uris);

        $templateList = $this->mcpCall($full, 'resources/templates/list', []);
        self::assertSame(200, $templateList->getStatusCode(), (string) $templateList->getBody());
        $templatesList = $this->json($templateList)['result']['resourceTemplates'] ?? [];
        self::assertIsArray($templatesList);
        self::assertContains('teralab://templates/{templateId}', array_column($templatesList, 'uriTemplate'));

        $info = $this->readResource($full, 'teralab://server/info');
        $infoData = json_decode($info, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($infoData);
        self::assertSame('2026-07-28', $infoData['mcpProtocolVersion']);
        self::assertFalse($infoData['features']['linkImpairment']);
        self::assertFalse($infoData['linkImpairmentAvailable']);
        $guide = $this->readResource($full, 'teralab://guides/projects');
        self::assertStringContainsString('no ZIP', $guide);
        $templateResource = $this->readResource($full, 'teralab://templates/vpcs');
        $templateData = json_decode($templateResource, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('vpcs', $templateData['kind']);

        $templatesResource = $this->readResource($full, 'teralab://templates');
        $catalog = json_decode($templatesResource, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($catalog);
        self::assertNotEmpty($catalog);

        $delete = $this->callTool($full, 'delete_lab', ['lab_id' => $labId, 'confirm_name' => 'Wrong']);
        self::assertFalse($delete['ok']);
        $delete2 = $this->callTool($full, 'delete_lab', ['lab_id' => $labId, 'confirm_name' => 'MCP Lab']);
        self::assertTrue($delete2['ok']);
        self::assertFalse($delete2['data']['permanent']);
        $after = $this->callTool($full, 'list_labs', []);
        self::assertSame([], $after['data']);
    }

    public function testProjectWorkflowConfirmationsAndReadOnlyValidation(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $read = $this->createToken('read-only', ['read']);
        $files = $this->projectFiles();

        $begin = $this->callTool($full, 'project_upload_begin', ['label' => 'unit fixture']);
        self::assertTrue($begin['ok']);
        $uploadId = (string) $begin['data']['upload_id'];
        self::assertSame('unit fixture', $begin['data']['label']);

        // Read-only tokens do not receive upload tools.
        $readBegin = $this->mcpCall($read, 'tools/call', ['name' => 'project_upload_begin', 'arguments' => new \stdClass()], 'project_upload_begin');
        self::assertSame(-32602, $this->json($readBegin)['error']['code'] ?? null);

        $badPath = $this->callTool($full, 'project_upload_file', [
            'upload_id' => $uploadId,
            'path' => '../escape.yaml',
            'content' => 'x',
        ]);
        self::assertFalse($badPath['ok']);
        self::assertSame('invalid_arguments', $badPath['error']['code']);
        $archive = $this->callTool($full, 'project_upload_file', [
            'upload_id' => $uploadId,
            'path' => 'archive.zip',
            'content' => "PK\x03\x04data",
        ]);
        self::assertFalse($archive['ok']);
        foreach ($files as $path => $content) {
            $stored = $this->callTool($full, 'project_upload_file', [
                'upload_id' => $uploadId,
                'path' => $path,
                'content' => $content,
                'sha256' => hash('sha256', $content),
            ]);
            self::assertTrue($stored['ok'], $path . ': ' . json_encode($stored));
            self::assertSame(hash('sha256', $content), $stored['data']['sha256']);
        }
        $complete = $this->callTool($full, 'project_upload_complete', ['upload_id' => $uploadId]);
        self::assertTrue($complete['ok']);
        self::assertTrue($complete['data']['frozen']);
        self::assertContains('lab.yaml', $complete['data']['rootCandidates']);

        // Read-scoped token can validate through the read-only POST classification.
        $validated = $this->callTool($read, 'project_validate', ['upload_id' => $uploadId]);
        self::assertTrue($validated['ok'], json_encode($validated));
        self::assertTrue($validated['data']['valid']);
        self::assertSame(1, $validated['data']['counts']['nodes']);
        $both = $this->callTool($read, 'project_validate', ['upload_id' => $uploadId, 'lab_id' => 'x', 'project_revision' => 1]);
        self::assertFalse($both['ok']);
        self::assertSame('invalid_arguments', $both['error']['code']);

        $import = $this->callTool($full, 'project_import', ['upload_id' => $uploadId]);
        self::assertTrue($import['ok'], json_encode($import));
        $labId = (string) $import['data']['lab_id'];
        self::assertSame('Lifecycle Lab', $import['data']['name']);
        self::assertIsArray($import['data']['allocations']);

        $project = $this->callTool($read, 'project_get', ['lab_id' => $labId]);
        self::assertTrue($project['ok']);
        self::assertSame(1, $project['data']['projectRevision']);
        $labAfterImport = $this->callTool($read, 'get_lab', ['lab_id' => $labId]);
        self::assertTrue($labAfterImport['ok']);
        self::assertIsArray($labAfterImport['data']['project']);
        self::assertSame(1, $labAfterImport['data']['project']['projectRevision']);
        self::assertCount(count($files), $project['data']['files']);
        $labResource = $this->readResource($read, 'teralab://labs/' . $labId . '/project');
        $labProject = json_decode($labResource, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($labProject);
        self::assertSame(1, $labProject['projectRevision']);

        $file = $this->callTool($read, 'project_read_file', ['lab_id' => $labId, 'path' => 'lab.yaml']);
        self::assertTrue($file['ok']);
        self::assertSame($files['lab.yaml'], $file['data']['content']);
        self::assertFalse($file['data']['truncation']['truncated']);
        $slice = $this->callTool($read, 'project_read_file', ['lab_id' => $labId, 'path' => 'lab.yaml', 'byte_offset' => 0, 'byte_limit' => 5]);
        self::assertSame(substr($files['lab.yaml'], 0, 5), $slice['data']['content']);
        self::assertTrue($slice['data']['truncation']['truncated']);
        self::assertSame(5, $slice['data']['truncation']['nextByteOffset']);
        $lines = $this->callTool($read, 'project_read_file', ['lab_id' => $labId, 'path' => 'lab.yaml', 'line_start' => 1, 'line_end' => 1]);
        self::assertSame('apiVersion: teralab.io/v2', $lines['data']['content']);
        $missing = $this->callTool($read, 'project_read_file', ['lab_id' => $labId, 'path' => 'missing.yaml']);
        self::assertFalse($missing['ok']);
        self::assertSame('not_found', $missing['error']['code']);

        $stale = $this->callTool($full, 'project_save_file', [
            'lab_id' => $labId,
            'path' => 'devices/r1.yaml',
            'content' => $files['devices/r1.yaml'],
            'project_revision' => 99,
        ]);
        self::assertFalse($stale['ok']);
        self::assertSame(409, $stale['error']['http_status']);
        $saved = $this->callTool($full, 'project_save_file', [
            'lab_id' => $labId,
            'path' => 'devices/r1.yaml',
            'content' => $files['devices/r1.yaml'],
            'project_revision' => 1,
        ]);
        self::assertTrue($saved['ok'], json_encode($saved));
        self::assertSame(2, $saved['data']['projectRevision']);

        $wrongDelete = $this->callTool($full, 'project_delete_file', [
            'lab_id' => $labId,
            'path' => 'README.md',
            'project_revision' => 2,
            'confirm_path' => 'wrong.txt',
        ]);
        self::assertFalse($wrongDelete['ok']);
        self::assertSame('confirmation_mismatch', $wrongDelete['error']['code']);
        $deleted = $this->callTool($full, 'project_delete_file', [
            'lab_id' => $labId,
            'path' => 'README.md',
            'project_revision' => 2,
            'confirm_path' => 'README.md',
        ]);
        self::assertTrue($deleted['ok']);
        self::assertSame(3, $deleted['data']['projectRevision']);

        $upload2 = $this->callTool($full, 'project_upload_begin', []);
        $upload2Id = (string) $upload2['data']['upload_id'];
        foreach ($files as $path => $content) {
            self::assertTrue($this->callTool($full, 'project_upload_file', [
                'upload_id' => $upload2Id,
                'path' => $path,
                'content' => $content,
            ])['ok']);
        }
        self::assertTrue($this->callTool($full, 'project_upload_complete', ['upload_id' => $upload2Id])['ok']);
        $wrongReplace = $this->callTool($full, 'project_replace', [
            'lab_id' => $labId,
            'upload_id' => $upload2Id,
            'project_revision' => 3,
            'confirm_replace' => 'Wrong Lab',
        ]);
        self::assertFalse($wrongReplace['ok']);
        self::assertSame('confirmation_mismatch', $wrongReplace['error']['code']);
        $replaced = $this->callTool($full, 'project_replace', [
            'lab_id' => $labId,
            'upload_id' => $upload2Id,
            'project_revision' => 3,
            'confirm_replace' => 'Lifecycle Lab',
        ]);
        self::assertTrue($replaced['ok'], json_encode($replaced));
        self::assertSame(4, $replaced['data']['projectRevision']);

        $wrongApply = $this->callTool($full, 'project_apply', [
            'lab_id' => $labId,
            'revision' => 1,
            'project_revision' => 4,
            'confirm_apply' => 'Wrong Lab',
        ]);
        self::assertFalse($wrongApply['ok']);
        self::assertSame('confirmation_mismatch', $wrongApply['error']['code']);
        $applied = $this->callTool($full, 'project_apply', [
            'lab_id' => $labId,
            'revision' => 1,
            'project_revision' => 4,
            'confirm_apply' => 'Lifecycle Lab',
        ]);
        self::assertTrue($applied['ok'], json_encode($applied));
        self::assertSame(2, $applied['data']['revision']);
        self::assertSame(4, $applied['data']['projectRevision']);
        self::assertIsArray($applied['data']['allocations']);

        $start = $this->callTool($full, 'start_lab', ['lab_id' => $labId]);
        self::assertTrue($start['ok'], json_encode($start));
        $running = $this->callTool($full, 'project_apply', [
            'lab_id' => $labId,
            'revision' => 2,
            'project_revision' => 4,
            'confirm_apply' => 'Lifecycle Lab',
        ]);
        self::assertFalse($running['ok']);
        self::assertSame('lab_must_be_stopped', $running['error']['code']);
        self::assertSame(409, $running['error']['http_status']);
        self::assertTrue($this->callTool($full, 'stop_lab', ['lab_id' => $labId])['ok']);

        // Inner REST audit preserves the outer client address, not a forwarding header.
        $beginIp = $this->callToolWithServer($full, 'project_upload_begin', [], [
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTPS' => 'on',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.9',
        ]);
        self::assertTrue($beginIp['ok']);
        $pdo = (new \TeraLab\Api\Database\Database($this->config))->pdo();
        $rows = $pdo->query("SELECT ip FROM audit_log WHERE action = 'project_upload.create' ORDER BY ts DESC LIMIT 1")->fetchAll();
        self::assertNotEmpty($rows);
        self::assertSame('203.0.113.7', (string) ($rows[0]['ip'] ?? ''));

        $abort = $this->callTool($full, 'project_upload_abort', ['upload_id' => (string) $beginIp['data']['upload_id']]);
        self::assertTrue($abort['ok']);
        $gone = $this->callTool($full, 'project_upload_abort', ['upload_id' => (string) $beginIp['data']['upload_id']]);
        self::assertFalse($gone['ok']);
        self::assertSame('not_found', $gone['error']['code']);
    }

    public function testRateLimitMetricsAndDisabledTools(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $config = Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: true,
            mcpAllowedHosts: ['localhost'],
            mcpRateLimitMax: 1,
            mcpRateLimitWindow: 60,
        );
        $this->config = $config;
        $this->app = (new App($config, $this->agent))->create();
        $first = $this->callTool($full, 'list_templates', []);
        self::assertTrue($first['ok']);
        $second = $this->mcpCall($full, 'tools/list', []);
        self::assertSame(429, $second->getStatusCode());
        self::assertSame('60', $second->getHeaderLine('Retry-After'));
        $metrics = $this->json($this->adminRequest('GET', '/api/v2/system/mcp/metrics'))['data'];
        self::assertGreaterThanOrEqual(1, $metrics['rate_limited']);

        // Disable a tool and a group; both disappear from the catalog.
        $config2 = Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: true,
            mcpAllowedHosts: ['localhost'],
            mcpRateLimitMax: 100,
            mcpDisabledTools: ['list_labs'],
            mcpDisabledGroups: ['projects'],
        );
        $this->config = $config2;
        $this->app = (new App($config2, $this->agent))->create();
        $names = $this->toolNames($this->mcpCall($full, 'tools/list', []));
        self::assertNotContains('list_labs', $names);
        self::assertNotContains('project_validate', $names);
        self::assertContains('list_templates', $names);
    }

    public function testToolCatalogContractAndAnnotations(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $first = $this->json($this->mcpCall($full, 'tools/list', []));
        $second = $this->json($this->mcpCall($full, 'tools/list', []));
        self::assertSame($first['result']['tools'] ?? null, $second['result']['tools'] ?? null, 'tool list must be deterministic');
        $tools = $first['result']['tools'] ?? null;
        self::assertIsArray($tools);
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/mcp-tool-schemas.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($fixture);
        self::assertSame($fixture, $tools, 'tool schema snapshot fixture is stale');
        $names = array_map(static fn (array $tool): string => (string) $tool['name'], $tools);
        self::assertSame([
            'list_templates',
            'get_template',
            'list_labs',
            'get_lab',
            'delete_lab',
            'start_lab',
            'stop_lab',
            'wipe_lab',
            'get_lab_topology',
            'get_lab_runtime',
            'get_node_status',
            'start_node',
            'stop_node',
            'wipe_node',
            'get_job',
            'project_upload_begin',
            'project_upload_file',
            'project_upload_complete',
            'project_upload_abort',
            'project_validate',
            'project_import',
            'project_get',
            'project_read_file',
            'project_save_file',
            'project_delete_file',
            'project_replace',
            'project_apply',
        ], $names);
        $destructive = ['delete_lab', 'wipe_lab', 'wipe_node', 'project_delete_file', 'project_replace', 'project_apply'];
        foreach ($tools as $tool) {
            self::assertIsArray($tool);
            $name = (string) $tool['name'];
            $input = $tool['inputSchema'] ?? null;
            self::assertIsArray($input);
            self::assertSame('object', $input['type'] ?? null);
            self::assertFalse($input['additionalProperties'] ?? null, $name . ' must reject unknown properties');
            $properties = $input['properties'] ?? [];
            self::assertIsArray($properties);
            foreach (array_keys($properties) as $property) {
                self::assertNotContains(strtolower((string) $property), ['token', 'password', 'authorization', 'secret', 'api_token']);
            }
            $output = $tool['outputSchema'] ?? null;
            self::assertIsArray($output);
            foreach (['ok', 'summary', 'data', 'warnings', 'pagination', 'actions', 'operation'] as $required) {
                self::assertContains($required, $output['required'] ?? []);
            }
            $annotations = $tool['annotations'] ?? [];
            self::assertIsArray($annotations);
            $readOnly = $annotations['readOnlyHint'] ?? null;
            self::assertIsBool($readOnly, $name . ' readOnlyHint');
            if (in_array($name, $destructive, true)) {
                self::assertFalse($readOnly);
                self::assertTrue($annotations['destructiveHint'] ?? false, $name . ' destructiveHint');
                self::assertStringContainsString('confirm', strtolower((string) $tool['description']));
            }
        }
    }

    public function testResolvedPlanOutputIsStrictlyBounded(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $devices = '';
        for ($index = 1; $index <= 450; $index++) {
            $devices .= "  - {id: D{$index}, name: N{$index}, template: vpcs}\n";
        }
        $files = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: big, name: Big Project}\ntopology:\n  source: ./topologies/root.yaml\n",
            'topologies/root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ndevices:\n" . $devices,
        ];
        $begin = $this->callTool($full, 'project_upload_begin', []);
        $uploadId = (string) $begin['data']['upload_id'];
        foreach ($files as $path => $content) {
            self::assertTrue($this->callTool($full, 'project_upload_file', [
                'upload_id' => $uploadId,
                'path' => $path,
                'content' => $content,
            ])['ok'], $path);
        }
        self::assertTrue($this->callTool($full, 'project_upload_complete', ['upload_id' => $uploadId])['ok']);
        $plan = $this->callTool($full, 'project_validate', ['upload_id' => $uploadId, 'include_resolved' => true]);
        self::assertTrue($plan['ok'], json_encode($plan));
        self::assertTrue($plan['data']['valid']);
        self::assertTrue($plan['data']['resolved']['truncated']);
        self::assertGreaterThan(65536, $plan['data']['resolved']['original_bytes']);
        self::assertStringContainsString('project_read_file', $plan['data']['resolved']['strategy']);
        self::assertNotEmpty($plan['warnings']);
        self::assertArrayNotHasKey('payload', $plan['data']['resolved']);
    }

    public function testSubscriptionsListenIsRejectedWithoutSse(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $response = $this->rawMcpRequest($full, [
            'jsonrpc' => '2.0',
            'id' => 9,
            'method' => 'subscriptions/listen',
            'params' => ['notifications' => new \stdClass(), '_meta' => $this->meta()],
        ], ['Mcp-Method' => 'subscriptions/listen']);
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('application/json', $this->headerMap($response)['content-type'] ?? null);
        self::assertStringNotContainsString('text/event-stream', strtolower($response->getHeaderLine('Content-Type')));
        self::assertStringNotContainsString('notifications/subscriptions/acknowledged', (string) $response->getBody());
        self::assertArrayNotHasKey('mcp-session-id', $this->headerMap($response));
        $body = $this->json($response);
        self::assertSame(-32601, $body['error']['code'] ?? null);
        self::assertSame(9, $body['id'] ?? null);
        // Rejecting the unsupported subscription method does not disturb normal transport.
        $ok = $this->mcpCall($full, 'tools/list', []);
        self::assertSame(200, $ok->getStatusCode(), (string) $ok->getBody());
        self::assertSame('application/json', $this->headerMap($ok)['content-type'] ?? null);

        // Other negotiated/removed methods remain SDK-owned JSON-RPC errors.
        foreach ([
            ['ping', []],
            ['resources/subscribe', ['uri' => 'teralab://server/info']],
        ] as [$method, $params]) {
            $removed = $this->rawMcpRequest($full, [
                'jsonrpc' => '2.0',
                'id' => 10,
                'method' => $method,
                'params' => $params + ['_meta' => $this->meta()],
            ], ['Mcp-Method' => $method]);
            self::assertSame(404, $removed->getStatusCode(), $method);
            self::assertSame('application/json', $this->headerMap($removed)['content-type'] ?? null, $method);
            self::assertSame(-32601, $this->json($removed)['error']['code'] ?? null, $method);
        }

        // A normal tool call still negotiates JSON with an event-stream-capable client.
        $listed = $this->callTool($full, 'list_templates', []);
        self::assertTrue($listed['ok']);
    }

    public function testProjectReadFileLineContinuationIsLossless(): void
    {
        $read = $this->createToken('read-only', ['read']);
        $create = $this->adminRequest('POST', '/api/v2/labs', ['name' => 'Large Read Lab']);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $labId = (string) $this->json($create)['data']['id'];

        $cap = 262144;
        $bigSingle = "prefix-é-漢-" . str_repeat('é', 140000) . '-tail';
        $multiLines = str_repeat('é', 50000) . "\n" . str_repeat('漢', 40000) . "\n" . str_repeat('z', 60000);
        $boundaryLines = str_repeat('x', $cap) . "\n" . 'tail';
        $utf8Boundary = str_repeat('a', $cap - 1) . 'é' . str_repeat('b', 100);
        $files = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: large-read, name: Large Read}\n",
            'big-single.txt' => $bigSingle,
            'multi-lines.txt' => $multiLines,
            'boundary-lines.txt' => $boundaryLines,
            'utf8-boundary.txt' => $utf8Boundary,
        ];
        $store = new ProjectWorkingCopyStore($this->config);
        $store->replace($labId, ProjectSnapshot::fromMap($files), 'lab.yaml', 0);

        $readAll = function (string $path, int $lineStart, int $lineEnd) use ($read, $labId): array {
            $chunks = [];
            $calls = 0;
            $nextLine = null;
            $lineOffset = 0;
            do {
                $arguments = [
                    'lab_id' => $labId,
                    'path' => $path,
                    'line_start' => $nextLine ?? $lineStart,
                    'line_end' => $lineEnd,
                ];
                if ($nextLine !== null) {
                    $arguments['line_byte_offset'] = $lineOffset;
                }
                $result = $this->callTool($read, 'project_read_file', $arguments);
                self::assertTrue($result['ok'], json_encode($result));
                $truncation = $result['data']['truncation'];
                $chunks[] = (string) $result['data']['content'];
                $calls++;
                if ($truncation['truncated'] === true) {
                    self::assertIsInt($truncation['nextLine']);
                    self::assertGreaterThanOrEqual(1, $truncation['nextLine'], 'nextLine below first line');
                    self::assertLessThanOrEqual($truncation['totalLines'], $truncation['nextLine'], 'nextLine out of bounds');
                    self::assertIsInt($truncation['nextLineByteOffset']);
                    self::assertGreaterThanOrEqual(0, $truncation['nextLineByteOffset']);
                    $nextLine = (int) $truncation['nextLine'];
                    $lineOffset = (int) $truncation['nextLineByteOffset'];
                } else {
                    self::assertNull($truncation['nextLine']);
                    self::assertNull($truncation['nextLineByteOffset']);
                    $nextLine = null;
                }
                self::assertLessThan(20, $calls, 'continuation did not make bounded progress');
            } while ($nextLine !== null);

            return [implode('', $chunks), $calls];
        };

        [$singleText, $singleCalls] = $readAll('big-single.txt', 1, 1);
        self::assertSame($bigSingle, $singleText);
        self::assertGreaterThan(1, $singleCalls);
        self::assertStringNotContainsString("\n", $singleText);

        [$multiText, $multiCalls] = $readAll('multi-lines.txt', 1, 3);
        self::assertSame($multiLines, $multiText);
        self::assertGreaterThan(1, $multiCalls);

        [$boundaryText, $boundaryCalls] = $readAll('boundary-lines.txt', 1, 2);
        self::assertSame($boundaryLines, $boundaryText);
        self::assertSame(2, $boundaryCalls);

        [$utf8Text] = $readAll('utf8-boundary.txt', 1, 1);
        self::assertSame($utf8Boundary, $utf8Text);
    }

    public function testProtocolErrorsUnknownToolsAndInputValidation(): void
    {
        $full = $this->createToken('full', ['read', 'write']);
        $unknownMethod = $this->mcpCall($full, 'no/such/method', []);
        self::assertSame(404, $unknownMethod->getStatusCode());
        self::assertSame(-32601, $this->json($unknownMethod)['error']['code'] ?? null);

        $unknownTool = $this->mcpCall($full, 'tools/call', ['name' => 'no_such_tool', 'arguments' => new \stdClass()], 'no_such_tool');
        self::assertSame(400, $unknownTool->getStatusCode());
        self::assertSame(-32602, $this->json($unknownTool)['error']['code'] ?? null);

        $unknownArgument = $this->mcpCall(
            $full,
            'tools/call',
            ['name' => 'list_labs', 'arguments' => ['bogus' => true]],
            'list_labs',
        );
        self::assertSame(400, $unknownArgument->getStatusCode());
        self::assertSame(-32602, $this->json($unknownArgument)['error']['code'] ?? null);

        $malformed = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Host', 'localhost')
            ->withHeader('Authorization', 'Bearer ' . $full)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('MCP-Protocol-Version', '2026-07-28')
            ->withHeader('Mcp-Method', 'tools/list')
            ->withBody((new StreamFactory())->createStream('{broken'));
        $response = $this->app->handle($malformed);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32700, $this->json($response)['error']['code'] ?? null);

        // Unsupported modern revision is refused with -32022.
        $unsupportedMeta = [
            'io.modelcontextprotocol/protocolVersion' => '2099-01-01',
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ];
        $unsupported = $this->rawMcpRequest($full, [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/list',
            'params' => ['_meta' => $unsupportedMeta],
        ], ['MCP-Protocol-Version' => '2099-01-01']);
        self::assertSame(400, $unsupported->getStatusCode());
        self::assertSame(-32022, $this->json($unsupported)['error']['code'] ?? null);
    }

    public function testViewerIsolationTokenExpiryAndFileLimit(): void
    {
        $this->createViewer('limited-viewer');
        $viewerRead = $this->createTokenForAdmin('viewer-read', ['read'], 'limited-viewer');
        $viewerWrite = $this->createTokenForAdmin('viewer-write', ['read', 'write'], 'limited-viewer');

        $create = $this->adminRequest('POST', '/api/v2/labs', ['name' => 'Private Admin Lab']);
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $labId = (string) $this->json($create)['data']['id'];

        $labs = $this->callTool($viewerRead, 'list_labs', []);
        self::assertSame([], $labs['data']);
        $lab = $this->callTool($viewerRead, 'get_lab', ['lab_id' => $labId]);
        self::assertFalse($lab['ok']);
        self::assertSame('forbidden', $lab['error']['code']);
        self::assertSame(403, $lab['error']['http_status']);
        $projectResource = $this->mcpCall($viewerRead, 'resources/read', ['uri' => 'teralab://labs/' . $labId . '/project'], 'teralab://labs/' . $labId . '/project');
        self::assertNotSame(200, $projectResource->getStatusCode(), (string) $projectResource->getBody());
        self::assertArrayHasKey('error', $this->json($projectResource));
        $start = $this->callTool($viewerWrite, 'start_lab', ['lab_id' => $labId]);
        self::assertFalse($start['ok']);
        self::assertSame('forbidden', $start['error']['code']);

        // Token expiry between calls is rejected.
        $expiring = $this->createTokenForAdmin('expiring-token', ['read'], 'limited-viewer');
        $pdo = (new \TeraLab\Api\Database\Database($this->config))->pdo();
        $pdo->exec("UPDATE api_tokens SET expires_at = 1 WHERE name = 'expiring-token'");
        $expired = $this->rawMcpRequest($expiring, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => $this->meta()],
        ]);
        self::assertSame(401, $expired->getStatusCode());

        // Per-file cap uses the configured MCP limit.
        $smallConfig = Config::forTests(
            $this->root,
            $this->root . '/data',
            mcpEnabled: true,
            mcpAllowedHosts: ['localhost'],
            mcpMaxFileBytes: 8,
        );
        $this->config = $smallConfig;
        $this->app = (new App($smallConfig, $this->agent))->create();
        $adminToken = $this->createToken('full-small', ['read', 'write']);
        $begin = $this->callTool($adminToken, 'project_upload_begin', []);
        $uploadId = (string) $begin['data']['upload_id'];
        $tooLarge = $this->callTool($adminToken, 'project_upload_file', [
            'upload_id' => $uploadId,
            'path' => 'lab.yaml',
            'content' => '123456789',
        ]);
        self::assertFalse($tooLarge['ok']);
        self::assertSame('file_too_large', $tooLarge['error']['code']);
        self::assertSame(413, $tooLarge['error']['http_status']);
    }

    /**
     * @return array<string, string>
     */
    private function projectFiles(): array
    {
        return [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata:\n  id: lifecycle\n  name: Lifecycle Lab\ntopology:\n  source: ./topologies/root.yaml\n",
            'topologies/root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ndevices:\n  - id: R1\n    source: ../devices/r1.yaml\n",
            'devices/r1.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1, name: R1}\ntemplate: vpcs\n",
            'README.md' => "readme\n",
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, string> $server
     * @return array<string, mixed>
     */
    private function callToolWithServer(string $token, string $tool, array $arguments, array $server): array
    {
        $response = $this->mcpCall($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $tool, $server);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertArrayHasKey('result', $body, json_encode($body, JSON_THROW_ON_ERROR));
        $result = $body['result'];
        self::assertIsArray($result);
        self::assertArrayHasKey('structuredContent', $result, json_encode($result, JSON_THROW_ON_ERROR));
        $structured = $result['structuredContent'];
        self::assertIsArray($structured);

        return $structured;
    }

    private function readResource(string $token, string $uri): string
    {
        $response = $this->mcpCall($token, 'resources/read', ['uri' => $uri], $uri);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertArrayHasKey('result', $body, json_encode($body, JSON_THROW_ON_ERROR));
        $contents = $body['result']['contents'] ?? null;
        self::assertIsArray($contents);
        self::assertNotEmpty($contents);
        $text = $contents[0]['text'] ?? null;
        self::assertIsString($text);

        return $text;
    }

    /**
     * @param list<string> $scopes
     */
    private function createToken(string $name, array $scopes): string
    {
        $response = $this->adminRequest('POST', '/api/v2/system/tokens', ['name' => $name, 'scopes' => $scopes]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $token = $this->json($response)['data']['token'] ?? null;
        self::assertIsString($token);

        return $token;
    }

    private function createViewer(string $username): void
    {
        $response = $this->adminRequest('POST', '/api/v2/users', [
            'username' => $username,
            'role' => 'user',
            'password' => self::USER_PASSWORD,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @param list<string> $scopes
     */
    private function createTokenForAdmin(string $name, array $scopes, string $username): string
    {
        // Independent client session for the target user: do not present the
        // admin cookie, which a successful switch would supersede and revoke.
        $login = $this->requestWithSession(
            'POST',
            '/api/v2/auth/login',
            ['username' => $username, 'password' => self::USER_PASSWORD],
            '',
            '',
        );
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $cookie = $this->cookie($login);
        $csrf = (string) $this->json($login)['csrf_token'];
        $response = $this->requestWithSession('POST', '/api/v2/system/tokens', ['name' => $name, 'scopes' => $scopes], $cookie, $csrf);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $token = $this->json($response)['data']['token'] ?? null;
        self::assertIsString($token);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        return [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $server
     */
    private function mcpCall(string $token, string $method, array $params, ?string $name = null, array $server = []): ResponseInterface
    {
        $params['_meta'] = $this->meta();
        $body = ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];

        return $this->rawMcpRequest($token, $body, $name === null ? [] : ['Mcp-Name' => $name], $server);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string|null> $headers
     * @param array<string, string> $server
     */
    private function rawMcpRequest(string $token, array $body, array $headers = [], array $server = []): ResponseInterface
    {
        $server = $server + ['REMOTE_ADDR' => '127.0.0.1'];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', $server)
            ->withHeader('Host', $headers['Host'] ?? 'localhost')
            ->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withHeader('MCP-Protocol-Version', $headers['MCP-Protocol-Version'] ?? '2026-07-28')
            ->withHeader('Mcp-Method', $headers['Mcp-Method'] ?? (string) ($body['method'] ?? ''))
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        if (isset($headers['Mcp-Name'])) {
            $request = $request->withHeader('Mcp-Name', (string) $headers['Mcp-Name']);
        }
        foreach (['Origin'] as $header) {
            if (isset($headers[$header])) {
                $request = $request->withHeader($header, (string) $headers[$header]);
            }
        }
        if (array_key_exists('MCP-Protocol-Version', $headers) && $headers['MCP-Protocol-Version'] === null) {
            $request = $request->withoutHeader('MCP-Protocol-Version');
        }

        return $this->app->handle($request);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callTool(string $token, string $tool, array $arguments): array
    {
        $response = $this->mcpCall($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $tool);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('application/json', $this->headerMap($response)['content-type'] ?? null);
        $body = $this->json($response);
        self::assertArrayHasKey('result', $body, json_encode($body, JSON_THROW_ON_ERROR));
        $result = $body['result'];
        self::assertIsArray($result);
        self::assertArrayHasKey('structuredContent', $result, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertArrayHasKey('content', $result);
        $content = $result['content'];
        self::assertIsArray($content);
        self::assertNotEmpty($content);
        $text = $content[0]['text'] ?? null;
        self::assertIsString($text);
        self::assertSame(json_decode($text, true, 512, JSON_THROW_ON_ERROR), $result['structuredContent']);
        $structured = $result['structuredContent'];
        self::assertIsArray($structured);

        return $structured;
    }

    /**
     * @return list<string>
     */
    private function toolNames(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        $result = $body['result'] ?? null;
        self::assertIsArray($result);
        $tools = $result['tools'] ?? null;
        self::assertIsArray($tools);
        $names = [];
        foreach ($tools as $tool) {
            if (is_array($tool) && is_string($tool['name'] ?? null)) {
                $names[] = $tool['name'];
            }
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private function headerMap(ResponseInterface $response): array
    {
        $map = [];
        foreach (array_keys($response->getHeaders()) as $name) {
            $map[strtolower((string) $name)] = $response->getHeaderLine((string) $name);
        }

        return $map;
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
    private function requestWithSession(string $method, string $path, array $body, string $cookie, string $csrf): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1']);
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
     * @param array<string, mixed> $body
     */
    private function apiRequest(string $method, string $path, array $body, string $bearer): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('Authorization', 'Bearer ' . $bearer);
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
