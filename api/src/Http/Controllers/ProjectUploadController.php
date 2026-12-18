<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Auth\AccessService;
use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Http\RequestIp;
use TeraLab\Api\Labs\Compose\ProjectUploadStore;

final class ProjectUploadController
{
    private readonly ProjectUploadStore $store;

    public function __construct(
        private readonly Config $config,
        private readonly AccessService $access,
        private readonly AuditLogger $audit,
        ?ProjectUploadStore $store = null,
    ) {
        $this->store = $store ?? new ProjectUploadStore($config);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $data = $this->store->create((string) $user['id']);
        $this->audit->log((string) $user['id'], RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies), 'project_upload.create', (string) $data['id'], 'success');

        return Json::response($response, ['status' => 'success', 'data' => $data], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function put(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $id = (string) ($args['id'] ?? '');
        $path = $this->queryPath($request);
        $length = (int) $request->getHeaderLine('Content-Length');
        if ($length > ProjectUploadStore::MAX_FILE_BYTES) {
            throw new HttpException(413, 'A project file may be at most 10 MB.');
        }
        $contents = (string) $request->getBody();
        $expected = $this->sha256Header($request);
        $data = $this->store->put($id, (string) $user['id'], $path, $contents, $expected);
        $this->audit->log(
            (string) $user['id'],
            RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies),
            'project_upload.file',
            $id,
            'success',
            ['path' => $data['path'], 'sha256' => $data['sha256'], 'bytes' => $data['bytes']],
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $id = (string) ($args['id'] ?? '');
        $data = $this->store->inspect($id, (string) $user['id']);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function complete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $id = (string) ($args['id'] ?? '');
        $data = $this->store->complete($id, (string) $user['id']);
        $this->audit->log((string) $user['id'], RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies), 'project_upload.complete', $id, 'success', [
            'file_count' => $data['file_count'],
            'bytes' => $data['bytes'],
            'root_candidates' => $data['rootCandidates'],
        ]);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $id = (string) ($args['id'] ?? '');
        $this->store->delete($id, (string) $user['id']);
        $this->audit->log((string) $user['id'], RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies), 'project_upload.delete', $id, 'success');

        return Json::response($response, ['status' => 'success', 'data' => ['id' => $id, 'deleted' => true]]);
    }

    private function queryPath(ServerRequestInterface $request): string
    {
        $query = $request->getQueryParams();
        $path = $query['path'] ?? null;
        if (!is_string($path)) {
            parse_str($request->getUri()->getQuery(), $parsed);
            $path = $parsed['path'] ?? null;
        }
        if (!is_string($path) || $path === '') {
            throw new HttpException(422, 'A relative path query parameter is required.');
        }

        return $path;
    }

    private function sha256Header(ServerRequestInterface $request): ?string
    {
        foreach (['X-Content-SHA256', 'X-File-SHA256', 'X-TeraLab-File-SHA256', 'X-Checksum-SHA256'] as $name) {
            $value = trim($request->getHeaderLine($name));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
