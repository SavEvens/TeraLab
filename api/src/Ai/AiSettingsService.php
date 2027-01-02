<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use PDO;
use TeraLab\Api\Auth\TokenService;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Per-user nonsecret AI preferences and session-scoped write-only secrets.
 *
 * Secrets are stored encrypted in `ai_session_secrets` keyed by the session
 * hash (foreign key cascade removes them on logout/revocation/password change).
 * They are never returned by any method or included in audit details.
 */
final class AiSettingsService
{
    private readonly AiSecretBox $secrets;
    private readonly AiProviderRegistry $registry;
    private readonly AiRuntimeService $runtime;
    private readonly AiBuiltinMcpCredentialService $builtinMcp;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly TokenService $tokens,
        ?AiSecretBox $secrets = null,
        ?AiProviderRegistry $registry = null,
        ?AiRuntimeService $runtime = null,
        ?AiBuiltinMcpCredentialService $builtinMcp = null,
    ) {
        $this->secrets = $secrets ?? new AiSecretBox($config->dataDir . '/ai-secret.key');
        $this->registry = $registry ?? new AiProviderRegistry($config, $pdo);
        $this->runtime = $runtime ?? new AiRuntimeService($pdo, $config);
        $this->builtinMcp = $builtinMcp ?? new AiBuiltinMcpCredentialService($pdo, $config, $tokens, $this->secrets);
    }

    public function aiEnabled(): bool
    {
        return $this->runtime->enabled();
    }

    /**
     * @return array{ai_enabled: bool, ai_enabled_default: bool, ai_enabled_override: ?bool}
     */
    public function runtimeState(): array
    {
        return $this->runtime->snapshot();
    }

    /**
     * @return array{ai_enabled: bool, ai_enabled_default: bool, ai_enabled_override: ?bool}
     */
    public function setAiEnabled(mixed $enabled): array
    {
        return $this->runtime->set($enabled);
    }

    /**
     * @return list<array{id: string, label: string, url: string, models: list<string>, source: string, read_only: bool}>
     */
    public function providers(): array
    {
        return $this->registry->all();
    }

    public function registry(): AiProviderRegistry
    {
        return $this->registry;
    }

    /**
     * @return list<array{id: string, label: string, url: string, builtin: bool}>
     */
    public function mcpServers(): array
    {
        $servers = [[
            'id' => 'builtin',
            'label' => 'This TeraLab server',
            'url' => '/mcp',
            'builtin' => true,
        ]];
        foreach ($this->config->aiMcpServers as $entry) {
            if ($entry['id'] === 'builtin') {
                continue;
            }
            $servers[] = [
                'id' => $entry['id'],
                'label' => $entry['label'],
                'url' => $entry['url'],
                'builtin' => false,
            ];
        }

        return $servers;
    }

    /**
     * @return array{mcp_server: string, mcp_server_url: string, provider: string, model: string, endpoint: string, updated_at: ?int}
     */
    public function settings(string $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT mcp_server, mcp_server_url, provider, model, endpoint, updated_at '
            . 'FROM user_ai_settings WHERE user_id = :user_id'
        );
        $statement->execute([':user_id' => $userId]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return [
                'mcp_server' => 'builtin',
                'mcp_server_url' => '/mcp',
                'provider' => '',
                'model' => '',
                'endpoint' => '',
                'updated_at' => null,
            ];
        }

        return [
            'mcp_server' => (string) ($row['mcp_server'] ?? 'builtin'),
            'mcp_server_url' => (string) ($row['mcp_server_url'] ?? '/mcp'),
            'provider' => (string) ($row['provider'] ?? ''),
            'model' => (string) ($row['model'] ?? ''),
            'endpoint' => (string) ($row['endpoint'] ?? ''),
            'updated_at' => $row['updated_at'] !== null ? (int) $row['updated_at'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function state(string $userId, string $sessionId): array
    {
        $settings = $this->settings($userId);
        $providers = $this->providers();
        $mcpServers = $this->mcpServers();
        $mcpResolved = $this->findMcpServer($settings['mcp_server']);
        $providerResolved = $this->registry->matchSettings($settings);
        $providerApproved = $providerResolved !== null;
        $secrets = $this->secretFlags(
            $sessionId,
            $this->mcpBinding($settings['mcp_server'], $settings['mcp_server_url']),
            $settings,
        );
        $runtime = $this->runtime->snapshot();
        $mcpEnabled = $this->config->mcpEnabled;
        $builtinSelected = $settings['mcp_server'] === 'builtin';
        $automaticBuiltinEligible = $builtinSelected && $this->builtinMcp->automaticAvailableForUser($userId);
        $automaticBuiltinAvailable = $automaticBuiltinEligible && $runtime['ai_enabled'] && $mcpEnabled;

        return [
            'settings' => [
                'mcp_server' => $settings['mcp_server'],
                'mcp_server_url' => $settings['mcp_server_url'],
                'mcp_server_approved' => $mcpResolved !== null
                    && $mcpResolved['url'] === $settings['mcp_server_url'],
                'provider' => $settings['provider'],
                'model' => $settings['model'],
                'endpoint' => $settings['endpoint'],
                'provider_endpoint_approved' => $providerApproved,
                'updated_at' => $settings['updated_at'],
            ],
            'providers' => $providers,
            'mcp_servers' => $mcpServers,
            'configured' => [
                'mcp_token' => $secrets['mcp_token'],
                'provider_api_key' => $secrets['provider_api_key'],
            ],
            'mcp_auth' => [
                'builtin_read_only_eligible' => $automaticBuiltinEligible,
                'builtin_read_only_automatic' => $automaticBuiltinAvailable,
                'automatic_read_only_active' => $automaticBuiltinAvailable && !$secrets['mcp_token'],
                'manual_token_configured' => $secrets['mcp_token'],
            ],
            'ai_enabled' => $runtime['ai_enabled'],
            'ai_enabled_default' => $runtime['ai_enabled_default'],
            'ai_enabled_override' => $runtime['ai_enabled_override'],
            'mcp_enabled' => $mcpEnabled,
            'starter_actions' => AssistantService::starterActions(),
            'context_notice' => 'Only the saved lab name, revision, bounded topology summaries and runtime/node status '
                . 'fetched through read-only MCP tools are sent to the selected external model. Node configurations, '
                . 'console output, API tokens, provider keys and other labs are excluded.',
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function update(string $userId, string $sessionId, array $body): array
    {
        $current = $this->settings($userId);
        $supported = [
            'mcp_server',
            'mcp_server_url',
            'provider',
            'model',
            'endpoint',
            'mcp_token',
            'provider_api_key',
            'clear_mcp_token',
            'clear_provider_api_key',
        ];
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $supported, true)) {
                throw new HttpException(422, 'Unsupported AI setting: ' . (string) $key . '.');
            }
        }

        $next = $current;
        if (array_key_exists('mcp_server', $body)) {
            $serverId = $this->requiredString($body['mcp_server'], 'mcp_server', 512);
            $server = $this->findMcpServer($serverId);
            if ($server === null) {
                throw new HttpException(422, 'The selected MCP server is not approved by an administrator.');
            }
            $next['mcp_server'] = $server['id'];
            $next['mcp_server_url'] = $server['url'];
        }
        if (array_key_exists('mcp_server_url', $body)) {
            $url = $body['mcp_server_url'];
            if (!is_string($url) || trim($url) !== $next['mcp_server_url']) {
                throw new HttpException(422, 'mcp_server_url must match the approved MCP server connection.');
            }
        }

        $endpointTouched = array_key_exists('endpoint', $body);
        $providerTouched = array_key_exists('provider', $body);
        if ($endpointTouched || $providerTouched) {
            $endpointRaw = $endpointTouched ? $body['endpoint'] : null;
            $providerRaw = $providerTouched ? $body['provider'] : null;
            if (($endpointTouched && !is_string($endpointRaw))
                || ($providerTouched && !is_string($providerRaw))
            ) {
                throw new HttpException(422, 'provider and endpoint must be strings.');
            }
            $endpointInput = $endpointTouched ? trim((string) $endpointRaw) : null;
            $providerInput = $providerTouched ? trim((string) $providerRaw) : null;
            if ($endpointTouched && $endpointInput === '') {
                if ($providerInput !== null && $providerInput !== '') {
                    $entry = $this->registry->findByIdentity($providerInput);
                    if ($entry === null) {
                        throw new HttpException(422, 'The selected model provider is not approved by an administrator.');
                    }
                    $next['provider'] = $entry['id'];
                    $next['endpoint'] = $entry['url'];
                } else {
                    $next['provider'] = '';
                    $next['endpoint'] = '';
                }
            } elseif ($providerTouched && !$endpointTouched) {
                if ($providerInput === '') {
                    $next['provider'] = '';
                    $next['endpoint'] = '';
                } else {
                    $entry = $this->registry->findByIdentity((string) $providerInput);
                    if ($entry === null) {
                        throw new HttpException(422, 'The selected model provider is not approved by an administrator.');
                    }
                    $next['provider'] = $entry['id'];
                    $next['endpoint'] = $entry['url'];
                }
            } else {
                $endpoint = rtrim((string) $endpointInput, '/');
                $entry = $this->registry->findByEndpoint($endpoint);
                if ($entry === null) {
                    throw new HttpException(422, 'The selected model endpoint is not approved by an administrator.');
                }
                $providerCheck = $providerTouched ? (string) $providerInput : $current['provider'];
                if ($providerCheck !== '' && $providerCheck !== $entry['id']
                    && $providerCheck !== $entry['url'] && $providerCheck !== $entry['label']
                ) {
                    throw new HttpException(422, 'The selected model provider does not match the approved endpoint.');
                }
                $next['provider'] = $entry['id'];
                $next['endpoint'] = $entry['url'];
            }
        }
        if (array_key_exists('model', $body)) {
            $model = $body['model'];
            if (!is_string($model)) {
                throw new HttpException(422, 'model must be a string.');
            }
            $model = trim($model);
            if (strlen($model) > 128 || preg_match('//u', $model) !== 1
                || preg_match('/[\x00-\x1F\x7F]/', $model) === 1
            ) {
                throw new HttpException(422, 'model must be 0-128 printable characters.');
            }
            $next['model'] = $model;
        }
        if ($next['endpoint'] !== '' && $this->registry->matchSettings($next) === null) {
            throw new HttpException(422, 'The selected model endpoint is not approved by an administrator.');
        }

        $secrets = $this->loadSecretRow($sessionId);
        $currentMcpBinding = $this->mcpBinding($current['mcp_server'], $current['mcp_server_url']);
        $nextMcpBinding = $this->mcpBinding($next['mcp_server'], $next['mcp_server_url']);
        $currentProviderBinding = $this->registry->bindingForSettings($current);
        $nextProviderBinding = $this->registry->bindingForSettings($next);
        $mcpTargetChanged = !hash_equals($currentMcpBinding, $nextMcpBinding);
        $providerTargetChanged = !hash_equals($currentProviderBinding, $nextProviderBinding);

        $mcpTokenChanged = false;
        $providerKeyChanged = false;
        $mcpToken = $secrets['mcp_token_enc'] ?? null;
        $mcpTokenBinding = $secrets['mcp_token_binding'] ?? null;
        $providerKey = $secrets['provider_api_key_enc'] ?? null;
        $providerKeyBinding = $secrets['provider_key_binding'] ?? null;

        // A stored credential is usable only while its binding matches the
        // previous selected target. Unbound/legacy or mismatched values are
        // cleared instead of being carried forward to another target.
        if ($mcpToken !== null && (!is_string($mcpTokenBinding) || !hash_equals($mcpTokenBinding, $currentMcpBinding))) {
            $mcpToken = null;
            $mcpTokenBinding = null;
            $mcpTokenChanged = true;
        }
        if ($providerKey !== null
            && (!is_string($providerKeyBinding) || !$this->settingsProviderBindingMatches($providerKeyBinding, $current))
        ) {
            $providerKey = null;
            $providerKeyBinding = null;
            $providerKeyChanged = true;
        }
        if ($mcpTargetChanged && ($mcpToken !== null || $mcpTokenBinding !== null)) {
            $mcpToken = null;
            $mcpTokenBinding = null;
            $mcpTokenChanged = true;
        }
        if ($providerTargetChanged && ($providerKey !== null || $providerKeyBinding !== null)) {
            $providerKey = null;
            $providerKeyBinding = null;
            $providerKeyChanged = true;
        }

        $clearMcp = $this->optionalBool($body, 'clear_mcp_token');
        $clearProvider = $this->optionalBool($body, 'clear_provider_api_key');
        $newMcpToken = $this->optionalSecret($body, 'mcp_token');
        $newProviderKey = $this->optionalSecret($body, 'provider_api_key');
        if ($clearMcp && $newMcpToken !== null) {
            throw new HttpException(422, 'Provide either mcp_token or clear_mcp_token, not both.');
        }
        if ($clearProvider && $newProviderKey !== null) {
            throw new HttpException(422, 'Provide either provider_api_key or clear_provider_api_key, not both.');
        }
        if ($clearMcp) {
            $mcpToken = null;
            $mcpTokenBinding = null;
            $mcpTokenChanged = true;
        } elseif ($newMcpToken !== null) {
            $this->verifyMcpTokenForSettings($userId, $next, $newMcpToken);
            $mcpToken = $this->secrets->encrypt($newMcpToken);
            $mcpTokenBinding = $nextMcpBinding;
            $mcpTokenChanged = true;
        }
        if ($clearProvider) {
            $providerKey = null;
            $providerKeyBinding = null;
            $providerKeyChanged = true;
        } elseif ($newProviderKey !== null) {
            $providerKey = $this->secrets->encrypt($newProviderKey);
            $providerKeyBinding = $nextProviderBinding;
            $providerKeyChanged = true;
        }

        $now = time();
        $statement = $this->pdo->prepare(
            'INSERT INTO user_ai_settings '
            . '(user_id, mcp_server, mcp_server_url, provider, model, endpoint, updated_at) '
            . 'VALUES (:user_id, :mcp_server, :mcp_server_url, :provider, :model, :endpoint, :updated_at) '
            . 'ON CONFLICT(user_id) DO UPDATE SET mcp_server = :mcp_server, '
            . 'mcp_server_url = :mcp_server_url, provider = :provider, model = :model, '
            . 'endpoint = :endpoint, updated_at = :updated_at'
        );
        $statement->execute([
            ':user_id' => $userId,
            ':mcp_server' => $next['mcp_server'],
            ':mcp_server_url' => $next['mcp_server_url'],
            ':provider' => $next['provider'],
            ':model' => $next['model'],
            ':endpoint' => $next['endpoint'],
            ':updated_at' => $now,
        ]);

        if ($mcpTokenChanged || $providerKeyChanged) {
            $this->storeSecretRow(
                $sessionId,
                $mcpToken,
                $mcpTokenChanged ? $mcpTokenBinding : ($mcpToken !== null ? $currentMcpBinding : null),
                $providerKey,
                $providerKeyChanged ? $providerKeyBinding : ($providerKey !== null ? $currentProviderBinding : null),
                $now,
            );
        }
        if ($newMcpToken !== null || $mcpTargetChanged) {
            $this->builtinMcp->revokeSession($sessionId);
        }

        return $this->state($userId, $sessionId);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{id: string, label: string, url: string, builtin: bool}
     */
    public function resolveMcpServer(array $settings): array
    {
        $server = $this->findMcpServer($settings['mcp_server'] ?? '');
        if ($server === null || $server['url'] !== ($settings['mcp_server_url'] ?? '')) {
            throw new HttpException(409, 'The selected MCP server is not approved by an administrator.');
        }

        return $server;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{id: string, label: string, url: string, models: list<string>}
     */
    public function resolveProvider(array $settings): array
    {
        $endpoint = trim((string) ($settings['endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new HttpException(422, 'Configure an administrator-approved model provider endpoint first.');
        }
        $entry = $this->registry->findByEndpoint($endpoint);
        if ($entry === null) {
            throw new HttpException(409, 'The selected model endpoint is not approved by an administrator.');
        }
        $provider = (string) ($settings['provider'] ?? '');
        if ($provider !== '' && $provider !== $entry['id']
            && $provider !== $entry['url'] && $provider !== $entry['label']
        ) {
            throw new HttpException(409, 'The selected model provider does not match the approved endpoint.');
        }
        $model = trim((string) ($settings['model'] ?? ''));
        if ($model === '') {
            throw new HttpException(422, 'Configure a model name first.');
        }
        if (strlen($model) > 128 || preg_match('//u', $model) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $model) === 1
        ) {
            throw new HttpException(422, 'The configured model name is invalid.');
        }

        return $entry;
    }

    /**
     * Lazy read-only credential for the built-in MCP server. Only available for
     * an active non-guest browser session while AI and MCP are enabled.
     */
    public function automaticBuiltinMcpToken(string $userId, string $sessionId): string
    {
        if (!$this->runtime->enabled()) {
            throw new HttpException(409, 'The AI assistant is disabled by an administrator.');
        }
        if (!$this->config->mcpEnabled) {
            throw new HttpException(409, 'MCP is disabled on this server. An administrator must enable it.');
        }

        return $this->builtinMcp->tokenForSession($userId, $sessionId);
    }

    /**
     * Decrypt a session MCP token only when it is bound to the currently
     * selected MCP server target. Mismatched or unbound values return null.
     *
     * @param array<string, mixed> $settings
     */
    public function mcpToken(string $sessionId, array $settings): ?string
    {
        $row = $this->loadSecretRow($sessionId);
        if ($row === null || $row['mcp_token_enc'] === null) {
            return null;
        }
        $expected = $this->mcpBinding(
            (string) ($settings['mcp_server'] ?? ''),
            (string) ($settings['mcp_server_url'] ?? ''),
        );
        if (!is_string($row['mcp_token_binding'] ?? null)
            || !hash_equals($row['mcp_token_binding'], $expected)
        ) {
            return null;
        }
        try {
            return $this->secrets->decrypt((string) $row['mcp_token_enc']);
        } catch (\Throwable) {
            throw new HttpException(409, 'Stored MCP credentials could not be read. Re-enter the token.');
        }
    }

    /**
     * Decrypt a session provider key only when it is bound to the currently
     * selected provider endpoint target. Mismatched or unbound values return null.
     *
     * @param array<string, mixed> $settings
     */
    public function providerApiKey(string $sessionId, array $settings): ?string
    {
        $row = $this->loadSecretRow($sessionId);
        if ($row === null || $row['provider_api_key_enc'] === null) {
            return null;
        }
        if (!is_string($row['provider_key_binding'] ?? null)
            || !$this->settingsProviderBindingMatches($row['provider_key_binding'], $settings)
        ) {
            return null;
        }
        try {
            return $this->secrets->decrypt((string) $row['provider_api_key_enc']);
        } catch (\Throwable) {
            throw new HttpException(409, 'Stored provider credentials could not be read. Re-enter the API key.');
        }
    }

    /**
     * Decrypt a session provider key only when it is bound to exactly this
     * approved provider record. Used by on-demand model discovery before any
     * settings/model selection is saved.
     *
     * @param array{id: string, label: string, url: string, source?: string} $provider
     */
    public function providerApiKeyForProvider(string $sessionId, array $provider): ?string
    {
        $row = $this->loadSecretRow($sessionId);
        if ($row === null || $row['provider_api_key_enc'] === null) {
            return null;
        }
        $binding = $row['provider_key_binding'] ?? null;
        $matched = is_string($binding) && hash_equals($this->registry->bindingKey($provider), $binding);
        if (!$matched && is_string($binding)
            && ($provider['source'] ?? '') === AiProviderRegistry::SOURCE_CONFIG
        ) {
            $matched = hash_equals(
                $this->legacyProviderBinding((string) $provider['id'], (string) $provider['url']),
                $binding,
            );
        }
        if (!$matched) {
            return null;
        }
        try {
            return $this->secrets->decrypt((string) $row['provider_api_key_enc']);
        } catch (\Throwable) {
            throw new HttpException(409, 'Stored provider credentials could not be read. Re-enter the API key.');
        }
    }

    /**
     * Built-in MCP targets require a user-owned local token; approved remote
     * targets accept their own bearer token, validated only for shape.
     *
     * @param array<string, mixed> $settings
     */
    private function verifyMcpTokenForSettings(string $userId, array $settings, string $token): void
    {
        $server = $this->findMcpServer((string) ($settings['mcp_server'] ?? ''));
        if ($server === null || $server['url'] !== ($settings['mcp_server_url'] ?? '')) {
            throw new HttpException(422, 'The selected MCP server is not approved by an administrator.');
        }
        if ($server['builtin']) {
            $this->verifyOwnedMcpToken($userId, $token);
        } else {
            $this->validateRemoteToken($token);
        }
    }

    /**
     * Validate that an MCP token belongs to the signed-in user, is active and
     * carries read scope. Never include the token value in errors or logs.
     *
     * @return array{user: array<string, mixed>, scopes: list<string>, token_id: string}
     */
    public function verifyOwnedMcpToken(string $userId, string $token): array
    {
        return $this->verifyOwnedMcpTokenScopes($userId, $token, ['read']);
    }

    /**
     * Validate token ownership and require every listed scope. Used by the
     * generate workflow, which needs both read discovery and write uploads.
     *
     * @param list<string> $requiredScopes
     * @return array{user: array<string, mixed>, scopes: list<string>, token_id: string}
     */
    public function verifyOwnedMcpTokenScopes(string $userId, string $token, array $requiredScopes): array
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 512 || preg_match('/[\x00-\x20\x7F]/', $token) === 1) {
            throw new HttpException(422, 'The MCP API token is invalid.');
        }
        try {
            $context = $this->tokens->authenticate($token);
        } catch (HttpException) {
            throw new HttpException(422, 'The MCP API token is invalid, expired or revoked.');
        }
        if ($context === null) {
            throw new HttpException(422, 'The MCP API token is invalid, expired or revoked.');
        }
        if ((string) ($context['user']['id'] ?? '') !== $userId) {
            throw new HttpException(403, 'The MCP API token does not belong to the signed-in user.');
        }
        foreach (array_unique($requiredScopes) as $scope) {
            if (!in_array($scope, $context['scopes'], true)) {
                $message = $scope === 'write'
                    ? 'The MCP API token must include write scope for lab generation or fault challenges.'
                    : 'The MCP API token must include ' . $scope . ' scope.';
                throw new HttpException(422, $message);
            }
        }

        return $context;
    }

    public function validateRemoteToken(string $token): void
    {
        if ($token === '' || strlen($token) > 2048
            || preg_match('/[\x00-\x20\x7F]/', $token) === 1
        ) {
            throw new HttpException(422, 'The MCP API token is invalid.');
        }
    }

    /**
     * @return array{id: string, label: string, url: string, builtin: bool}|null
     */
    private function findMcpServer(string $id): ?array
    {
        foreach ($this->mcpServers() as $server) {
            if ($server['id'] === $id) {
                return $server;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $providerSettings
     * @return array{mcp_token: bool, provider_api_key: bool}
     */
    private function secretFlags(string $sessionId, string $mcpBinding, array $providerSettings): array
    {
        if ($sessionId === '') {
            return ['mcp_token' => false, 'provider_api_key' => false];
        }
        $row = $this->loadSecretRow($sessionId);
        if ($row === null) {
            return ['mcp_token' => false, 'provider_api_key' => false];
        }

        return [
            'mcp_token' => $row['mcp_token_enc'] !== null
                && is_string($row['mcp_token_binding'])
                && hash_equals($row['mcp_token_binding'], $mcpBinding),
            'provider_api_key' => $row['provider_api_key_enc'] !== null
                && is_string($row['provider_key_binding'])
                && $this->settingsProviderBindingMatches($row['provider_key_binding'], $providerSettings),
        ];
    }

    /**
     * @return array{
     *     mcp_token_enc: ?string,
     *     mcp_token_binding: ?string,
     *     provider_api_key_enc: ?string,
     *     provider_key_binding: ?string
     * }|null
     */
    private function loadSecretRow(string $sessionId): ?array
    {
        if ($sessionId === '') {
            return null;
        }
        $statement = $this->pdo->prepare(
            'SELECT mcp_token_enc, mcp_token_binding, provider_api_key_enc, provider_key_binding '
            . 'FROM ai_session_secrets WHERE session_id_hash = :hash'
        );
        $statement->execute([':hash' => $this->sessionHash($sessionId)]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }

        return [
            'mcp_token_enc' => is_string($row['mcp_token_enc'] ?? null) ? $row['mcp_token_enc'] : null,
            'mcp_token_binding' => is_string($row['mcp_token_binding'] ?? null) ? $row['mcp_token_binding'] : null,
            'provider_api_key_enc' => is_string($row['provider_api_key_enc'] ?? null) ? $row['provider_api_key_enc'] : null,
            'provider_key_binding' => is_string($row['provider_key_binding'] ?? null) ? $row['provider_key_binding'] : null,
        ];
    }

    private function storeSecretRow(
        string $sessionId,
        ?string $mcpTokenEnc,
        ?string $mcpTokenBinding,
        ?string $providerKeyEnc,
        ?string $providerKeyBinding,
        int $now,
    ): void {
        if ($mcpTokenEnc === null && $providerKeyEnc === null) {
            $delete = $this->pdo->prepare('DELETE FROM ai_session_secrets WHERE session_id_hash = :hash');
            $delete->execute([':hash' => $this->sessionHash($sessionId)]);

            return;
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO ai_session_secrets '
            . '(session_id_hash, mcp_token_enc, mcp_token_binding, provider_api_key_enc, provider_key_binding, updated_at) '
            . 'VALUES (:hash, :mcp, :mcp_binding, :provider, :provider_binding, :updated_at) '
            . 'ON CONFLICT(session_id_hash) DO UPDATE SET mcp_token_enc = :mcp, '
            . 'mcp_token_binding = :mcp_binding, provider_api_key_enc = :provider, '
            . 'provider_key_binding = :provider_binding, updated_at = :updated_at'
        );
        $statement->execute([
            ':hash' => $this->sessionHash($sessionId),
            ':mcp' => $mcpTokenEnc,
            ':mcp_binding' => $mcpTokenEnc !== null ? $mcpTokenBinding : null,
            ':provider' => $providerKeyEnc,
            ':provider_binding' => $providerKeyEnc !== null ? $providerKeyBinding : null,
            ':updated_at' => $now,
        ]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function settingsProviderBindingMatches(string $stored, array $settings): bool
    {
        if (hash_equals($this->registry->bindingForSettings($settings), $stored)) {
            return true;
        }
        $provider = $this->registry->matchSettings($settings);
        if ($provider === null || $provider['source'] !== AiProviderRegistry::SOURCE_CONFIG) {
            return false;
        }
        $legacySettings = $this->legacyProviderBinding(
            (string) ($settings['provider'] ?? ''),
            (string) ($settings['endpoint'] ?? ''),
        );
        if (hash_equals($legacySettings, $stored)) {
            return true;
        }
        $legacyEntry = $this->legacyProviderBinding($provider['id'], $provider['url']);

        return hash_equals($legacyEntry, $stored);
    }

    /**
     * Legacy session binding for immutable config/env providers. Database
     * providers never accept this form, so recreated endpoints cannot inherit
     * old keys.
     */
    private function legacyProviderBinding(string $provider, string $endpoint): string
    {
        return hash('sha256', json_encode([
            'kind' => 'provider',
            'provider' => trim($provider),
            'endpoint' => rtrim(trim($endpoint), '/'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function mcpBinding(string $serverId, string $serverUrl): string
    {
        return hash('sha256', json_encode([
            'kind' => 'mcp',
            'id' => trim($serverId),
            'url' => rtrim(trim($serverUrl), '/'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function sessionHash(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    private function requiredString(mixed $value, string $field, int $maxBytes): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new HttpException(422, $field . ' is required.');
        }
        $value = trim($value);
        if (strlen($value) > $maxBytes || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new HttpException(422, $field . ' is invalid.');
        }

        return $value;
    }

    /**
     * Empty or absent token/key keeps the current session credential.
     *
     * @param array<string, mixed> $body
     */
    private function optionalSecret(array $body, string $key): ?string
    {
        if (!array_key_exists($key, $body)) {
            return null;
        }
        $value = $body[$key];
        if (!is_string($value)) {
            throw new HttpException(422, $key . ' must be a string.');
        }
        if (trim($value) === '') {
            return null;
        }
        if (strlen($value) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new HttpException(422, $key . ' is invalid.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function optionalBool(array $body, string $key): bool
    {
        if (!array_key_exists($key, $body)) {
            return false;
        }
        $value = $body[$key];
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }
        throw new HttpException(422, $key . ' must be a boolean.');
    }
}
