<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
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
        private readonly AuditLogger $audit,
    ) {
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
