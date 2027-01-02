<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Ai\AiModelDiscoveryService;
use TeraLab\Api\Ai\AiProviderPolicy;
use TeraLab\Api\Ai\AiProviderRegistry;
use TeraLab\Api\Ai\AiSettingsService;
use TeraLab\Api\Ai\AssistantService;
use TeraLab\Api\Auth\AccessService;
use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Http\RequestIp;
use TeraLab\Api\Http\RouteId;

final class AiController
{
    public function __construct(
        private readonly Config $config,
        private readonly AccessService $access,
        private readonly AiSettingsService $settings,
        private readonly AssistantService $assistant,
        private readonly AiProviderRegistry $providers,
        private readonly AiModelDiscoveryService $discovery,
        private readonly AuditLogger $audit,
    ) {
    }

    public function createProvider(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'admin');
        [$userId] = $this->session($request);
        $body = Json::body($request);
        foreach (array_keys($body) as $key) {
            if (!in_array($key, ['url', 'label', 'confirm_lan_origin'], true)) {
                throw new HttpException(422, 'Unsupported model provider field: ' . (string) $key . '.');
            }
        }
        if (array_key_exists('confirm_lan_origin', $body) && !is_string($body['confirm_lan_origin'])) {
            throw new HttpException(422, 'confirm_lan_origin must be a string.');
        }
        $provider = $this->providers->createProvider(
            $body['url'] ?? null,
            $body['label'] ?? null,
            $userId,
            $body['confirm_lan_origin'] ?? null,
        );
        $this->audit->log(
            $userId,
            $this->clientIp($request),
            'ai.provider.create',
            $provider['id'],
            'success',
            [
                'provider' => $provider['id'],
                'label' => $provider['label'],
                'url' => $provider['url'],
                'source' => $provider['source'],
                'lan_approved' => AiProviderPolicy::managedLanApprovalOrigin($provider['url']) !== null,
            ],
        );

        return Json::response($response, ['status' => 'success', 'data' => ['provider' => $provider]], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function removeProvider(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'admin');
        [$userId] = $this->session($request);
        $id = rawurldecode($args['id'] ?? '');
        $provider = $this->providers->removeProvider($id);
        $this->audit->log(
            $userId,
            $this->clientIp($request),
            'ai.provider.remove',
            $provider['id'],
            'success',
            [
                'provider' => $provider['id'],
                'label' => $provider['label'],
                'url' => $provider['url'],
                'source' => $provider['source'],
            ],
        );

        return Json::response($response, ['status' => 'success', 'data' => ['removed' => $provider['id']]]);
    }

    public function discoverModels(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$userId, $sessionId] = $this->session($request);
        $result = $this->discovery->discover(
            $userId,
            $sessionId,
            Json::body($request),
            $this->clientIp($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $result]);
    }

    /**
     * Path-ID spelling of on-demand model discovery. The body form also works
     * for URL-shaped config/env provider IDs that cannot be embedded safely in
     * a path segment.
     *
     * @param array<string, string> $args
     */
    public function discoverProviderModels(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId, $sessionId] = $this->session($request);
        $body = Json::body($request);
        $id = rawurldecode($args['id'] ?? '');
        if (array_key_exists('provider', $body)
            && (!is_string($body['provider']) || trim($body['provider']) !== $id)
        ) {
            throw new HttpException(422, 'provider must match the path provider ID.');
        }
        $body['provider'] = $id;
        $result = $this->discovery->discover(
            $userId,
            $sessionId,
            $body,
            $this->clientIp($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $result]);
    }

    public function settings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$userId, $sessionId] = $this->session($request);

        return Json::response($response, ['data' => $this->settings->state($userId, $sessionId)]);
    }

    public function updateSettings(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$userId, $sessionId] = $this->session($request);
        $state = $this->settings->update($userId, $sessionId, Json::body($request));
        $this->audit->log(
            $userId,
            $this->clientIp($request),
            'ai.settings.update',
            null,
            'success',
            [
                'has_mcp_token' => $state['configured']['mcp_token'] === true,
                'has_provider_api_key' => $state['configured']['provider_api_key'] === true,
                'mcp_server' => $state['settings']['mcp_server'],
                'provider' => $state['settings']['provider'],
            ],
        );

        return Json::response($response, ['status' => 'success', 'data' => $state]);
    }

    public function updateEnabled(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'admin');
        [$userId] = $this->session($request);
        $body = Json::body($request);
        foreach (array_keys($body) as $key) {
            if ($key !== 'enabled') {
                throw new HttpException(422, 'Unsupported AI runtime field: ' . (string) $key . '.');
            }
        }
        $state = $this->settings->setAiEnabled($body['enabled'] ?? null);
        $this->audit->log(
            $userId,
            $this->clientIp($request),
            'ai.runtime.update',
            null,
            'success',
            ['ai_enabled' => $state['ai_enabled']],
        );

        return Json::response($response, ['status' => 'success', 'data' => $state]);
    }

    public function test(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$userId, $sessionId] = $this->session($request);
        $body = Json::body($request);
        $target = $body['target'] ?? null;
        if (!is_string($target) || !in_array($target, ['mcp', 'model'], true)) {
            throw new HttpException(422, 'target must be mcp or model.');
        }
        $result = $this->assistant->testConnection(
            $userId,
            $sessionId,
            $target,
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $result]);
    }

    /**
     * @param array<string, string> $args
     */
    public function assistant(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId, $sessionId] = $this->session($request);
        $labId = RouteId::lab($args['id'] ?? '');
        $result = $this->assistant->chat(
            $userId,
            $sessionId,
            $labId,
            Json::body($request),
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $result]);
    }

    /**
     * @param array<string, string> $args
     */
    public function preview(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId, $sessionId] = $this->session($request);
        $labId = RouteId::lab($args['id'] ?? '');
        $result = $this->assistant->preview(
            $userId,
            $sessionId,
            $labId,
            Json::body($request),
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $result]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function session(ServerRequestInterface $request): array
    {
        $user = $this->access->user($request);
        $session = $request->getAttribute('session');
        $sessionId = $request->getAttribute('session_id');
        if (!is_array($session) || !is_string($sessionId) || $sessionId === '') {
            throw new HttpException(401, 'A browser session is required.');
        }

        return [(string) $user['id'], $sessionId];
    }

    private function clientIp(ServerRequestInterface $request): string
    {
        return RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies);
    }

    private function secure(ServerRequestInterface $request): bool
    {
        return Config::requestIsHttps($request->getServerParams(), $this->config->trustedProxies);
    }

    private function requestId(ServerRequestInterface $request): string
    {
        $requestId = $request->getAttribute('request_id');

        return is_string($requestId) && $requestId !== '' ? $requestId : bin2hex(random_bytes(8));
    }
}
