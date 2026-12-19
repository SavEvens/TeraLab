<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Response;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Mcp\GatewayException;
use TeraLab\Api\Mcp\GatewayResponse;
use TeraLab\Api\Mcp\InternalRestGateway;
use TeraLab\Api\Mcp\McpException;

final class McpGatewayTest extends TestCase
{
    public function testAllowlistedRoutePropagatesBearerAndOriginalClientAddress(): void
    {
        $captured = null;
        $kernel = AppFactory::create();
        $kernel->addRoutingMiddleware();
        $kernel->map(['GET', 'POST', 'PUT', 'DELETE'], '/{path:.*}', function ($request, $response) use (&$captured) {
            $captured = $request;
            $payload = json_decode((string) $request->getBody(), true);
            if (!is_array($payload)) {
                $payload = [];
            }

            return Json::response($response, ['data' => ['seen' => $payload]]);
        });
        $gateway = new InternalRestGateway(
            static fn () => $kernel,
            'tl_secret_token',
            '203.0.113.44',
        );

        $response = $gateway->request(
            'POST',
            '/api/v2/projects/plan',
            [],
            [],
            ['uploadId' => 'a0123456789abcdef0123456789abcdef', 'includeResolved' => false],
        );
        self::assertInstanceOf(GatewayResponse::class, $response);
        self::assertSame(200, $response->status);
        $data = $response->data();
        self::assertIsArray($data);
        self::assertSame('a0123456789abcdef0123456789abcdef', $data['seen']['uploadId'] ?? null);

        self::assertInstanceOf(ServerRequestInterface::class, $captured);
        self::assertSame('Bearer tl_secret_token', $captured->getHeaderLine('Authorization'));
        self::assertSame('', $captured->getHeaderLine('Cookie'));
        self::assertSame('', $captured->getHeaderLine('X-Forwarded-For'));
        self::assertSame('203.0.113.44', $captured->getServerParams()['REMOTE_ADDR'] ?? null);
        self::assertSame('203.0.113.44', $captured->getAttribute('teralab.client_ip'));
        self::assertSame('/api/v2/projects/plan', $captured->getUri()->getPath());
        self::assertSame('application/json', $captured->getHeaderLine('Content-Type'));
        self::assertNotSame('', $captured->getHeaderLine('Content-Length'));
    }

    public function testQueryAndRawUploadBodyShape(): void
    {
        $captured = null;
        $kernel = AppFactory::create();
        $kernel->addRoutingMiddleware();
        $kernel->map(['GET', 'POST', 'PUT', 'DELETE'], '/{path:.*}', function ($request, $response) use (&$captured) {
            $captured = $request;

            return Json::response($response, ['data' => ['path' => $request->getQueryParams()['path'] ?? null]]);
        });
        $gateway = new InternalRestGateway(
            static fn () => $kernel,
            'tl_token',
            '127.0.0.1',
        );

        $response = $gateway->request(
            'PUT',
            '/api/v2/project-uploads/{id}/files',
            ['id' => 'abc123'],
            ['path' => 'devices/r1.yaml'],
            "body\n",
            ['Content-Type' => 'application/octet-stream', 'X-Content-SHA256' => str_repeat('a', 64)],
        );
        self::assertSame('devices/r1.yaml', $response->data()['path'] ?? null);
        self::assertInstanceOf(ServerRequestInterface::class, $captured);
        self::assertSame('/api/v2/project-uploads/abc123/files', $captured->getUri()->getPath());
        self::assertSame('path=devices%2Fr1.yaml', $captured->getUri()->getQuery());
        self::assertSame("body\n", (string) $captured->getBody());
        self::assertSame('5', $captured->getHeaderLine('Content-Length'));
        self::assertSame(str_repeat('a', 64), $captured->getHeaderLine('X-Content-SHA256'));
    }

    public function testDisallowedRoutesAreImpossible(): void
    {
        $kernel = AppFactory::create();
        $gateway = new InternalRestGateway(
            static fn () => $kernel,
            'tl_token',
            '127.0.0.1',
        );
        foreach ([
            ['GET', '/mcp'],
            ['POST', '/mcp'],
            ['GET', '/api/v2/system/tokens'],
            ['POST', '/api/v2/system/tokens'],
            ['POST', '/api/v2/labs'],
            ['PUT', '/api/v2/labs/{id}'],
            ['DELETE', '/api/v2/system/tokens/{id}'],
            ['POST', '/api/v2/api/v2/labs'],
        ] as [$method, $path]) {
            try {
                $gateway->request($method, $path);
                self::fail('expected disallowed route: ' . $method . ' ' . $path);
            } catch (McpException $exception) {
                self::assertSame('disallowed_route', $exception->errorCode, $method . ' ' . $path);
            }
        }
    }

    public function testPathParametersAreValidatedAndEncoded(): void
    {
        $kernel = AppFactory::create();
        $gateway = new InternalRestGateway(
            static fn () => $kernel,
            'tl_token',
            '127.0.0.1',
        );
        foreach (['', 'a/b', '../x', "a\0b", '.'] as $bad) {
            try {
                $gateway->request('GET', '/api/v2/labs/{id}', ['id' => $bad]);
                self::fail('expected invalid path parameter: ' . $bad);
            } catch (McpException $exception) {
                self::assertSame('invalid_arguments', $exception->errorCode);
            }
        }
        try {
            $gateway->request('GET', '/api/v2/labs/{id}', []);
            self::fail('expected missing path parameter');
        } catch (McpException $exception) {
            self::assertSame('invalid_arguments', $exception->errorCode);
        }
        try {
            $gateway->request('GET', '/api/v2/labs/{id}', ['id' => 'lab', 'extra' => 'x']);
            self::fail('expected unexpected path parameter');
        } catch (McpException $exception) {
            self::assertSame('invalid_arguments', $exception->errorCode);
        }
    }

    public function testApiErrorsAreTranslatedWithoutLeakingRawBodies(): void
    {
        $kernel = AppFactory::create();
        $kernel->addRoutingMiddleware();
        $kernel->map(['GET', 'POST', 'PUT', 'DELETE'], '/{path:.*}', static function ($request, $response) {
            return Json::response($response, [
                'code' => 409,
                'status' => 'error',
                'message' => 'Stop and wipe the lab before applying YAML.',
                'details' => ['revision' => 7],
            ], 409);
        });
        $gateway = new InternalRestGateway(
            static fn () => $kernel,
            'tl_token',
            '127.0.0.1',
        );
        try {
            $gateway->request('POST', '/api/v2/labs/{id}/apply', ['id' => 'lab-1'], [], []);
            self::fail('expected gateway error');
        } catch (GatewayException $exception) {
            self::assertSame(409, $exception->httpStatus);
            self::assertSame('lab_must_be_stopped', $exception->errorCode);
            self::assertFalse($exception->retryable);
            self::assertSame(7, $exception->details['revision'] ?? null);
        }

        $broken = AppFactory::create();
        $broken->addRoutingMiddleware();
        $broken->map(['GET', 'POST', 'PUT', 'DELETE'], '/{path:.*}', static function ($request, $response) {
            return $response->withStatus(200)->withHeader('Content-Type', 'text/plain')->withBody(new \Slim\Psr7\Stream(fopen('php://memory', 'r+')));
        });
        $gateway2 = new InternalRestGateway(
            static fn () => $broken,
            'tl_token',
            '127.0.0.1',
        );
        try {
            $gateway2->request('GET', '/api/v2/labs');
            self::fail('expected invalid response error');
        } catch (GatewayException $exception) {
            self::assertSame('invalid_api_response', $exception->errorCode);
        }
    }
}
