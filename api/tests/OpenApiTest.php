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
