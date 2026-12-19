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
 * Exact MCP project-workflow allowlist used by Generate a Lab.
 *
 * All calls cross the existing MCP protocol boundary (in-process for the
 * built-in /mcp server, bounded HTTP for approved remote targets), so token
 * scopes, user roles, lab permissions and MCP audit are never bypassed.
 */
final class McpProjectWorkflowClient
{
    public const READ_TOOLS = [
        'list_templates',
        'get_template',
        'list_labs',
        'get_lab',
        'project_get',
        'project_read_file',
        'project_validate',
    ];

    public const WRITE_TOOLS = [
        'project_upload_begin',
        'project_upload_file',
        'project_upload_complete',
        'project_upload_abort',
        'project_import',
    ];

    public const GENERATION_TOOLS = [
        'list_templates',
        'get_template',
        'list_labs',
        'get_lab',
        'project_upload_begin',
        'project_upload_file',
        'project_upload_complete',
        'project_upload_abort',
        'project_validate',
        'project_import',
    ];

    private const TOOL_GROUPS = [
        'list_templates' => 'templates',
        'get_template' => 'templates',
        'list_labs' => 'labs',
        'get_lab' => 'labs',
        'project_get' => 'projects',
        'project_read_file' => 'projects',
        'project_validate' => 'projects',
        'project_upload_begin' => 'projects',
        'project_upload_file' => 'projects',
        'project_upload_complete' => 'projects',
        'project_upload_abort' => 'projects',
        'project_import' => 'projects',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly AiSettingsService $settings,
        private readonly McpEndpoint $mcpEndpoint,
        private readonly AiHttpClient $http,
    ) {
    }

    /**
     * Verify the configured token is user-owned and write-capable and that all
     * required generation/discovery/project tools are available.
     *
     * @param array<string, mixed> $userSettings
     * @param list<string> $extraTools
     */
    public function assertGenerationCapable(
        string $userId,
        string $sessionId,
        array $userSettings,
        string $clientIp,
        bool $secure,
        string $requestId,
        array $extraTools = [],
    ): void {
        if (!$this->config->mcpEnabled) {
            throw new HttpException(409, 'MCP is disabled on this server. An administrator must enable it.');
        }
        $target = $this->settings->resolveMcpServer($userSettings);
        $token = $this->settings->mcpToken($sessionId, $userSettings);
        if ($token === null || $token === '') {
            throw new HttpException(409, 'No MCP API token is configured for this session.');
        }
        $required = array_values(array_unique(array_merge(self::GENERATION_TOOLS, $extraTools)));
        if ($target['builtin']) {
            $this->settings->verifyOwnedMcpTokenScopes($userId, $token, ['read', 'write']);
            foreach ($required as $tool) {
                $group = self::TOOL_GROUPS[$tool] ?? '';
                if (in_array($tool, $this->config->mcpDisabledTools, true)
                    || ($group !== '' && in_array($group, $this->config->mcpDisabledGroups, true))
                ) {
                    throw new HttpException(
                        409,
                        'MCP tool "' . $tool . '" is disabled and required for lab generation or fault challenges.',
                    );
                }
            }

            return;
        }
        $this->settings->validateRemoteToken($token);
        $tools = $this->listRemoteTools($token, $target['url']);
        foreach ($required as $tool) {
            if (!in_array($tool, $tools, true)) {
                throw new HttpException(
                    409,
                    'Lab generation or fault challenges require a write-capable MCP token and enabled project tools; missing "' . $tool . '".',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $userSettings
     * @param array<string, mixed> $arguments
     * @return array{tool: string, summary: string, data: mixed, warnings: list<string>, pagination: array<string, mixed>}
     */
    public function call(
        string $userId,
        string $sessionId,
        array $userSettings,
        string $tool,
        array $arguments,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): array {
        $isRead = in_array($tool, self::READ_TOOLS, true);
        $isWrite = in_array($tool, self::WRITE_TOOLS, true);
        if (!$isRead && !$isWrite) {
            throw new HttpException(403, 'This MCP tool is not available to lab generation.');
        }
        if (!$this->config->mcpEnabled) {
            throw new HttpException(409, 'MCP is disabled on this server. An administrator must enable it.');
        }
        $target = $this->settings->resolveMcpServer($userSettings);
        $token = $this->settings->mcpToken($sessionId, $userSettings);
        if ($token === null || $token === '') {
            throw new HttpException(409, 'No MCP API token is configured for this session.');
        }
        if ($target['builtin']) {
            $required = $isWrite ? ['write'] : ['read'];
            $this->settings->verifyOwnedMcpTokenScopes($userId, $token, $required);
        } else {
            $this->settings->validateRemoteToken($token);
        }

        $result = $this->dispatch(
            $userId,
            $sessionId,
            $target,
            $token,
            'tools/call',
            [
                'name' => $tool,
                'arguments' => (object) $arguments,
                '_meta' => $this->meta(),
            ],
            $tool,
            $clientIp,
            $secure,
            $requestId,
        );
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
            $status = is_int($error['http_status'] ?? null) ? $error['http_status'] : 502;
            if ($code === 'invalid_arguments') {
                $status = 422;
            } elseif ($code === 'forbidden') {
                $status = 403;
            } elseif ($code === 'not_found') {
                $status = 404;
            } elseif ($status < 400 || $status > 599 || $status === 401) {
                $status = 502;
            }
            throw new HttpException($status, $message);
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
     * @return list<string>
     */
    private function listRemoteTools(string $token, string $url): array
    {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => random_int(1, 2147483647),
            'method' => 'tools/list',
            'params' => ['_meta' => $this->meta()],
        ];
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => McpLimits::PROTOCOL_VERSION,
            'Mcp-Method' => 'tools/list',
            'Authorization' => 'Bearer ' . $token,
        ];
        try {
            $response = $this->http->request(
                'POST',
                $url,
                $headers,
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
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
        if ($status === 401) {
            throw new HttpException(409, 'The MCP API token is invalid, expired or revoked.');
        }
        if ($status === 403) {
            throw new HttpException(403, 'MCP access was refused for the selected server.');
        }
        if ($status < 200 || $status >= 300) {
            throw new HttpException(502, 'The MCP tools list request failed (HTTP ' . $status . ').');
        }
        $decoded = json_decode($response['body'], true, 64);
        if (!is_array($decoded) || !is_array($decoded['result'] ?? null)) {
            throw new HttpException(502, 'The MCP server returned an invalid tools list.');
        }
        $names = [];
        foreach ((array) ($decoded['result']['tools'] ?? []) as $tool) {
            if (is_array($tool) && is_string($tool['name'] ?? null)) {
                $names[] = $tool['name'];
            }
        }

        return $names;
    }

    /**
     * @param array{id: string, label: string, url: string, builtin: bool} $target
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function dispatch(
        string $userId,
        string $sessionId,
        array $target,
        string $token,
        string $method,
        array $params,
        ?string $toolName,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): array {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => random_int(1, 2147483647),
            'method' => $method,
            'params' => $params,
        ];
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Accept' => 'application/json, text/event-stream',
            'Content-Type' => 'application/json',
            'MCP-Protocol-Version' => McpLimits::PROTOCOL_VERSION,
            'Mcp-Method' => $method,
            'Authorization' => 'Bearer ' . $token,
        ];
        if ($toolName !== null) {
            $headers['Mcp-Name'] = $toolName;
        }
        if ($target['builtin']) {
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
                ->withBody((new StreamFactory())->createStream($encoded));
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            try {
                $response = $this->mcpEndpoint->handle($request);
            } catch (\Throwable) {
                throw new HttpException(502, 'The MCP request failed.');
            }
            $status = $response->getStatusCode();
            $raw = (string) $response->getBody();
        } else {
            unset($userId, $sessionId);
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
                    throw new HttpException(504, 'The MCP request timed out.');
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
        $decoded = json_decode($raw, true, 128);
        if ($status < 200 || $status >= 300) {
            if (is_array($decoded) && is_array($decoded['error'] ?? null)
                && is_int($decoded['error']['code'] ?? null) && $decoded['error']['code'] === -32602
            ) {
                throw new HttpException(
                    409,
                    $toolName !== null
                        ? 'The MCP tool "' . $toolName . '" is disabled or unavailable.'
                        : 'The MCP request was rejected.',
                );
            }
            throw new HttpException(502, 'The MCP request failed (HTTP ' . $status . ').');
        }
        if (!is_array($decoded)) {
            throw new HttpException(502, 'The MCP server returned an invalid response.');
        }
        if (is_array($decoded['error'] ?? null)) {
            $code = is_int($decoded['error']['code'] ?? null) ? $decoded['error']['code'] : 0;
            if ($code === -32602) {
                throw new HttpException(
                    409,
                    $toolName !== null
                        ? 'The MCP tool "' . $toolName . '" is disabled or unavailable.'
                        : 'The MCP request was rejected.',
                );
            }
            throw new HttpException(502, 'The MCP server rejected the request.');
        }
        $result = $decoded['result'] ?? null;
        if (!is_array($result)) {
            throw new HttpException(502, 'The MCP server returned an invalid result.');
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function meta(): array
    {
        return [
            'io.modelcontextprotocol/protocolVersion' => McpLimits::PROTOCOL_VERSION,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ];
    }
}
