<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Ai\GenerationService;
use TeraLab\Api\Auth\AccessService;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Http\RequestIp;

final class AiGenerationController
{
    public function __construct(
        private readonly Config $config,
        private readonly AccessService $access,
        private readonly GenerationService $generation,
    ) {
    }

    public function chat(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        [$userId, $sessionId] = $this->session($request, true);
        $data = $this->generation->chat(
            $userId,
            $sessionId,
            Json::body($request),
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function revise(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId, $sessionId] = $this->session($request, true);
        $data = $this->generation->revise(
            $userId,
            $sessionId,
            $this->proposalId($args['id'] ?? ''),
            Json::body($request),
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function present(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId] = $this->session($request, false);
        $data = $this->generation->present($userId, $this->proposalId($args['id'] ?? ''));

        return Json::response($response, ['data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function file(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId] = $this->session($request, false);
        $query = $request->getQueryParams();
        $path = $query['path'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new HttpException(422, 'A relative path query parameter is required.');
        }
        $data = $this->generation->file($userId, $this->proposalId($args['id'] ?? ''), $path);

        return Json::response($response, ['data' => $data])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param array<string, string> $args
     */
    public function import(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId, $sessionId] = $this->session($request, true);
        $data = $this->generation->import(
            $userId,
            $sessionId,
            $this->proposalId($args['id'] ?? ''),
            Json::body($request),
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function discard(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args,
    ): ResponseInterface {
        [$userId, $sessionId] = $this->session($request, false);
        $data = $this->generation->discard(
            $userId,
            $sessionId,
            $this->proposalId($args['id'] ?? ''),
            $this->clientIp($request),
            $this->secure($request),
            $this->requestId($request),
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function session(ServerRequestInterface $request, bool $requireEditor): array
    {
        $user = $this->access->user($request);
        $session = $request->getAttribute('session');
        $sessionId = $request->getAttribute('session_id');
        if (!is_array($session) || !is_string($sessionId) || $sessionId === '') {
            throw new HttpException(401, 'A browser session is required.');
        }
        if ($requireEditor) {
            $this->access->requireRole($user, 'editor');
        }

        return [(string) $user['id'], $sessionId];
    }

    private function proposalId(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[a-f0-9]{32}\z/', $value) !== 1) {
            throw new HttpException(422, 'Invalid proposal id.');
        }

        return $value;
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
