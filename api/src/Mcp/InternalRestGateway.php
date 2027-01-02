<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Closure;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * Token-bound in-process dispatcher into the existing Slim REST kernel.
 *
 * Servers are never called directly: every MCP effect is an allowlisted
 * internal HTTP request that reruns authentication, scopes, RBAC, validation
 * and policy through the real REST pipeline.
 */
final class InternalRestGateway implements TeraLabGateway
{
    /** @var array<string, list<string>> */
    private const ROUTES = [
        'GET' => [
            '/api/v2/labs',
            '/api/v2/labs/{id}',
            '/api/v2/labs/{id}/nodes',
            '/api/v2/labs/{id}/nodes/{node}/status',
            '/api/v2/labs/{id}/project',
            '/api/v2/labs/{id}/project/files',
            '/api/v2/labs/{id}/composition',
            '/api/v2/templates',
            '/api/v2/templates/{id}',
            '/api/v2/jobs/{id}',
        ],
        'POST' => [
            '/api/v2/labs/{id}/start',
            '/api/v2/labs/{id}/stop',
            '/api/v2/labs/{id}/wipe',
            '/api/v2/labs/{id}/nodes/{node}/start',
            '/api/v2/labs/{id}/nodes/{node}/stop',
            '/api/v2/labs/{id}/nodes/{node}/wipe',
            '/api/v2/labs/import',
            '/api/v2/labs/validate',
            '/api/v2/projects/plan',
            '/api/v2/labs/{id}/project/replace',
            '/api/v2/labs/{id}/apply',
            '/api/v2/project-uploads',
            '/api/v2/project-uploads/{id}/complete',
        ],
        'PUT' => [
            '/api/v2/project-uploads/{id}/files',
            '/api/v2/labs/{id}/project/files',
        ],
        'DELETE' => [
            '/api/v2/labs/{id}',
            '/api/v2/labs/{id}/project/files',
            '/api/v2/project-uploads/{id}',
        ],
    ];

    /**
     * @param Closure(): (SlimApp<\DI\Container>|SlimApp<\Psr\Container\ContainerInterface|null>) $kernelFactory
     */
    public function __construct(
        private readonly Closure $kernelFactory,
        private readonly string $bearer,
        private readonly string $clientIp,
    ) {
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, string|int|bool> $query
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     */
    public function request(
        string $method,
        string $template,
        array $parameters = [],
        array $query = [],
        array|string|null $body = null,
        array $headers = [],
    ): GatewayResponse {
        $method = strtoupper($method);
        if (!in_array($template, self::ROUTES[$method] ?? [], true)) {
            throw new McpException('disallowed_route', 'The requested REST route is not available to MCP tools.', 500);
        }
        if (str_starts_with($template, '/mcp') || str_contains($template, '/mcp/')) {
            throw new McpException('disallowed_route', 'Recursive MCP requests are not allowed.', 500);
        }

        $path = $this->expandPath($template, $parameters);
        $queryString = '';
        if ($query !== []) {
            $normalized = [];
            foreach ($query as $key => $value) {
                $normalized[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
            $queryString = '?' . http_build_query($normalized, '', '&', PHP_QUERY_RFC3986);
        }

        $request = (new ServerRequestFactory())->createServerRequest(
            $method,
            $path . $queryString,
            ['REMOTE_ADDR' => $this->clientIp],
        );
        $request = $request
            ->withHeader('Authorization', 'Bearer ' . $this->bearer)
            ->withHeader('Accept', 'application/json')
            ->withAttribute('teralab.client_ip', $this->clientIp)
            ->withAttribute('teralab.internal_mcp_gateway', true);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if (is_array($body)) {
            $encoded = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Content-Length', (string) strlen($encoded))
                ->withBody((new StreamFactory())->createStream($encoded));
        } elseif (is_string($body)) {
            $request = $request
                ->withHeader('Content-Length', (string) strlen($body))
                ->withBody((new StreamFactory())->createStream($body));
        }

        try {
            $kernel = ($this->kernelFactory)();
            $response = $kernel->handle($request);
        } catch (\Throwable $exception) {
            throw new GatewayException(500, 'The API request failed.', [], 'api_unavailable');
        }

        $raw = (string) $response->getBody();
        $status = $response->getStatusCode();
        $decoded = [];
        if ($raw === '' && $status < 400) {
            throw new GatewayException(502, 'The API returned an empty response.', [], 'invalid_api_response');
        }
        if ($raw !== '') {
            try {
                $candidate = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new GatewayException(502, 'The API returned an invalid response.', [], 'invalid_api_response');
            }
            if (!is_array($candidate)) {
                throw new GatewayException(502, 'The API returned an invalid response.', [], 'invalid_api_response');
            }
            /** @var array<string, mixed> $candidate */
            $decoded = $candidate;
        }

        if ($status >= 400) {
            $message = $decoded['message'] ?? null;
            if (!is_string($message) || $message === '') {
                $message = 'The API request failed.';
            }
            $details = $decoded['details'] ?? null;
            if (!is_array($details)) {
                $details = [];
            }
            /** @var array<string, mixed> $details */
            throw new GatewayException($status, $message, $details);
        }

        return new GatewayResponse($status, $decoded);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function expandPath(string $template, array $parameters): string
    {
        $used = [];
        $expanded = preg_replace_callback('/\{([A-Za-z][A-Za-z0-9_]*)\}/', function (array $match) use ($parameters, &$used): string {
            $name = $match[1];
            $value = $parameters[$name] ?? null;
            if (!is_string($value)) {
                throw new McpException('invalid_arguments', 'Missing path parameter "' . $name . '".', 422);
            }
            if ($value === ''
                || strlen($value) > McpLimits::MAX_ID_BYTES
                || preg_match('/[\/\\\\\x00-\x1F\x7F]/', $value) === 1
                || $value === '.'
                || $value === '..'
            ) {
                throw new McpException('invalid_arguments', 'Invalid path parameter "' . $name . '".', 422);
            }
            $used[$name] = true;

            return rawurlencode($value);
        }, $template);
        if (!is_string($expanded)) {
            throw new McpException('disallowed_route', 'The requested REST route is not available to MCP tools.', 500);
        }
        foreach (array_keys($parameters) as $name) {
            if (!isset($used[$name])) {
                throw new McpException('invalid_arguments', 'Unexpected path parameter "' . $name . '".', 422);
            }
        }

        return $expanded;
    }

    /**
     * Exposed for route-allowlist contract tests.
     *
     * @return array<string, list<string>>
     */
    public static function routes(): array
    {
        return self::ROUTES;
    }
}
