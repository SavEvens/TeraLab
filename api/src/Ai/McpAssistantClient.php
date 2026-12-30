<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Mcp\McpEndpoint;
use TeraLab\Api\Mcp\McpLimits;

/**
 * Calls only read-only TeraLab MCP tools through the MCP protocol boundary.
 *
 * The built-in `/mcp` target is dispatched in-process through the real
 * McpEndpoint (still performing MCP token auth, scopes, RBAC and inner REST
 * dispatch). Administrator-approved remote MCP servers use the same JSON-RPC
 * headers over the bounded HTTP transport. No alternate tool backend exists.
 */
final class McpAssistantClient
{
    /** Read-only tools this assistant/client may ever invoke. */
    public const READ_TOOLS = [
        'list_labs',
        'get_lab',
        'get_lab_topology',
        'get_lab_runtime',
        'get_node_status',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly AiSettingsService $settings,
        private readonly McpEndpoint $mcpEndpoint,
        private readonly AiHttpClient $http,
    ) {
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $arguments
     * @return array{tool: string, summary: string, data: mixed, warnings: list<string>, pagination: array<string, mixed>}
     */
    public function callReadTool(
        string $userId,
        string $sessionId,
        array $settings,
        string $tool,
        array $arguments,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): array {
        if (!in_array($tool, self::READ_TOOLS, true)) {
            throw new HttpException(403, 'Only read-only MCP tools are available to the assistant.');
        }
        if (!$this->config->mcpEnabled) {
            throw new HttpException(409, 'MCP is disabled on this server. An administrator must enable it.');
        }
        $target = $this->settings->resolveMcpServer($settings);
        $manualToken = $this->settings->mcpToken($sessionId, $settings);
        if ($target['builtin']) {
            if ($manualToken !== null && $manualToken !== '') {
                $this->settings->verifyOwnedMcpToken($userId, $manualToken);
                $token = $manualToken;
            } else {
                $token = $this->settings->automaticBuiltinMcpToken($userId, $sessionId);
            }
        } else {
            if ($manualToken === null || $manualToken === '') {
                throw new HttpException(409, 'No MCP API token is configured for this session.');
            }
            $this->settings->validateRemoteToken($manualToken);
            $token = $manualToken;
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id' => random_int(1, 2147483647),
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => (object) $arguments,
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => McpLimits::PROTOCOL_VERSION,
                    'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
                ],
            ],
        ];
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => McpLimits::PROTOCOL_VERSION,
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => $tool,
            'Authorization' => 'Bearer ' . $token,
        ];

        if ($target['builtin']) {
            [$status, $raw] = $this->dispatchBuiltin($headers, $encoded, $clientIp, $secure, $requestId);
        } else {
            try {
                $response = $this->http->request(
                    'POST',
                    $target['url'],
                    $headers,
                    $encoded,
                    max(1, min(120, $this->config->aiRequestTimeout)),
                    1048576,
                );
            } catch (\Throwable $exception) {
                if ($exception->getMessage() === 'timeout') {
                    throw new HttpException(504, 'The MCP server timed out.');
                }
                throw new HttpException(502, 'The MCP server connection failed.');
            }
            $status = $response['status'];
            $raw = $response['body'];
        }

        if ($status === 401) {
            throw new HttpException(409, 'The MCP API token is invalid, expired or revoked.');
        }
        if ($status === 403) {
            throw new HttpException(403, 'MCP access was refused. Check the token scope, role and allowed host/origin.');
        }
        if ($status === 404) {
            throw new HttpException(409, 'MCP is disabled or the selected MCP server was not found.');
        }
        if ($status === 429) {
            throw new HttpException(429, 'MCP rate limit reached. Try again later.');
        }
        if ($status < 200 || $status >= 300) {
            $maybe = json_decode($raw, true, 128);
            if (is_array($maybe) && is_array($maybe['error'] ?? null)
                && is_int($maybe['error']['code'] ?? null) && $maybe['error']['code'] === -32602
            ) {
                throw new HttpException(409, 'The MCP tool "' . $tool . '" is disabled or unavailable.');
            }
            throw new HttpException(502, 'The MCP request failed (HTTP ' . $status . ').');
        }
        $decoded = json_decode($raw, true, 128);
        if (!is_array($decoded)) {
            throw new HttpException(502, 'The MCP server returned an invalid response.');
        }
        if (is_array($decoded['error'] ?? null)) {
            $error = $decoded['error'];
            $code = is_int($error['code'] ?? null) ? $error['code'] : 0;
            if ($code === -32602) {
                throw new HttpException(409, 'The MCP tool "' . $tool . '" is disabled or unavailable.');
            }
            throw new HttpException(502, 'The MCP server rejected the tool call.');
        }
        $result = $decoded['result'] ?? null;
        if (!is_array($result)) {
            throw new HttpException(502, 'The MCP server returned an invalid tool result.');
        }
        $structured = $result['structuredContent'] ?? null;
        if (!is_array($structured)) {
            $content = $result['content'] ?? null;
            if (is_array($content) && is_array($content[0] ?? null) && is_string($content[0]['text'] ?? null)) {
                $parsed = json_decode($content[0]['text'], true, 128);
                $structured = is_array($parsed) ? $parsed : null;
            }
        }
        if (!is_array($structured)) {
            throw new HttpException(502, 'The MCP server returned an invalid tool result.');
        }
        if (($result['isError'] ?? false) === true || ($structured['ok'] ?? true) === false) {
            $error = is_array($structured['error'] ?? null) ? $structured['error'] : [];
            $code = is_string($error['code'] ?? null) ? $error['code'] : 'tool_error';
            $message = is_string($error['message'] ?? null) && $error['message'] !== ''
                ? $error['message']
                : 'The MCP tool call failed.';
            $httpStatus = is_int($error['http_status'] ?? null) ? $error['http_status'] : 502;
            if ($code === 'invalid_arguments') {
                $httpStatus = 422;
            } elseif ($code === 'forbidden') {
                $httpStatus = 403;
            } elseif ($code === 'not_found') {
                $httpStatus = 404;
            } elseif ($httpStatus < 400 || $httpStatus > 599 || $httpStatus === 401) {
                $httpStatus = 502;
            }
            throw new HttpException($httpStatus, $message);
        }
        $warnings = [];
        foreach ((array) ($structured['warnings'] ?? []) as $warning) {
            if (is_string($warning)) {
                $warnings[] = $warning;
            }
        }

        return [
            'tool' => $tool,
            'summary' => is_string($structured['summary'] ?? null) ? $structured['summary'] : '',
            'data' => $structured['data'] ?? null,
            'warnings' => $warnings,
            'pagination' => is_array($structured['pagination'] ?? null) ? $structured['pagination'] : [],
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: string}
     */
    private function dispatchBuiltin(
        array $headers,
        string $encoded,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): array {
        $host = 'localhost';
        if ($this->config->mcpAllowedHosts !== []) {
            $candidate = trim((string) $this->config->mcpAllowedHosts[0]);
            if ($candidate !== '' && $candidate !== '*') {
                $host = $candidate;
            }
        }
        $server = ['REMOTE_ADDR' => $clientIp];
        if ($secure) {
            $server['HTTPS'] = 'on';
        }
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/mcp', $server)
            ->withHeader('Host', $host)
            ->withAttribute('request_id', $requestId)
            ->withAttribute('teralab.internal_builtin_mcp', true)
            ->withBody((new StreamFactory())->createStream($encoded));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        try {
            $response = $this->mcpEndpoint->handle($request);
        } catch (\Throwable) {
            throw new HttpException(502, 'The MCP request failed.');
        }

        return [$response->getStatusCode(), (string) $response->getBody()];
    }
}
