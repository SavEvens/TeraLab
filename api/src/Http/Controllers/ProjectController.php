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
use TeraLab\Api\Labs\LabService;

/**
 * Stored prose project working-copy and composition endpoints. Project
 * mutations save drafts only; they never compile or alter the lab file.
 */
final class ProjectController
{
    private const BODY_BYTES = 12582912;

    public function __construct(
        private readonly Config $config,
        private readonly AccessService $access,
        private readonly LabService $service,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param array<string, string> $args
     */
    public function project(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');
        $data = $this->decorate($this->service->projectSummary((string) $lab['id']), $user, $lab);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function file(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');
        $path = $this->pathQuery($request);
        $data = $this->decorate($this->service->projectFile((string) $lab['id'], $path), $user, $lab);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function saveFile(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $path = $this->pathQuery($request);
        $revision = $this->revisionFromQueryOrHeader($request);
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/json')) {
            $body = Json::body($request, self::BODY_BYTES);
            foreach (array_keys($body) as $field) {
                if (!in_array($field, ['content', 'projectRevision'], true)) {
                    throw new HttpException(422, 'Unknown field "' . (string) $field . '".');
                }
            }
            $content = $body['content'] ?? null;
            if (!is_string($content)) {
                throw new HttpException(422, 'content must be text.');
            }
            if (array_key_exists('projectRevision', $body)) {
                $revision = $this->positiveRevision($body['projectRevision']);
            }
        } else {
            $raw = (string) $request->getBody();
            if (strlen($raw) > self::BODY_BYTES) {
                throw new HttpException(413, 'Request body is too large.');
            }
            $content = $raw;
        }
        if ($revision === null) {
            throw new HttpException(422, 'projectRevision is required.');
        }
        $data = $this->decorate(
            $this->service->saveProjectFile((string) $lab['id'], $path, $content, $revision),
            $user,
            $lab,
        );
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.project.file.save',
            (string) $lab['id'],
            'success',
            ['path' => basename($path)],
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function deleteFile(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $path = $this->pathQuery($request);
        $revision = $this->revisionFromQueryOrHeader($request);
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if ($revision === null && str_contains($contentType, 'application/json')) {
            $body = Json::body($request, self::BODY_BYTES);
            if (array_key_exists('projectRevision', $body)) {
                $revision = $this->positiveRevision($body['projectRevision']);
            }
        }
        if ($revision === null) {
            throw new HttpException(422, 'projectRevision is required.');
        }
        $data = $this->decorate(
            $this->service->deleteProjectFile((string) $lab['id'], $path, $revision),
            $user,
            $lab,
        );
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.project.file.delete',
            (string) $lab['id'],
            'success',
            ['path' => basename($path)],
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function replace(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $body = Json::body($request, self::BODY_BYTES);
        foreach (array_keys($body) as $field) {
            if (!in_array($field, ['uploadId', 'root', 'projectRevision'], true)) {
                throw new HttpException(422, 'Unknown field "' . (string) $field . '".');
            }
        }
        $uploadId = $body['uploadId'] ?? null;
        if (!is_string($uploadId) || trim($uploadId) === '') {
            throw new HttpException(422, 'uploadId is required.');
        }
        $root = $body['root'] ?? null;
        if ($root !== null && !is_string($root)) {
            throw new HttpException(422, 'root must be text.');
        }
        $revision = $this->positiveRevision($body['projectRevision'] ?? null);
        $data = $this->decorate(
            $this->service->replaceProjectFromUpload(
                (string) $lab['id'],
                $uploadId,
                (string) $user['id'],
                $root,
                $revision,
            ),
            $user,
            $lab,
        );
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.project.replace',
            (string) $lab['id'],
            'success',
            ['projectRevision' => $data['projectRevision'] ?? null],
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function composition(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');
        $data = $this->decorate($this->service->composition((string) $lab['id']), $user, $lab);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $user
     * @param array<string, mixed> $lab
     * @return array<string, mixed>
     */
    private function decorate(array $data, array $user, array $lab): array
    {
        $role = $this->access->labRole($user, $lab);
        $canEdit = in_array($role, ['editor', 'admin'], true);
        $permissions = ['role' => $role, 'canEdit' => $canEdit];
        $data['canEdit'] = $canEdit;
        $data['permissions'] = $permissions;
        if (is_array($data['project'] ?? null)) {
            $data['project']['canEdit'] = $canEdit;
            $data['project']['permissions'] = $permissions;
        }

        return $data;
    }

    private function pathQuery(ServerRequestInterface $request): string
    {
        $query = $request->getQueryParams();
        $path = $query['path'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new HttpException(422, 'path query parameter is required.');
        }

        return $path;
    }

    private function revisionFromQueryOrHeader(ServerRequestInterface $request): ?int
    {
        $query = $request->getQueryParams();
        if (array_key_exists('projectRevision', $query)) {
            $raw = $query['projectRevision'];
            if (is_int($raw)) {
                return $this->positiveRevision($raw);
            }
            if (is_string($raw) && preg_match('/^\d+\z/', $raw) === 1) {
                return $this->positiveRevision((int) $raw);
            }
            return $this->positiveRevision($raw);
        }
        $header = trim($request->getHeaderLine('X-Project-Revision'));
        if ($header !== '') {
            if (preg_match('/^\d+\z/', $header) !== 1) {
                return $this->positiveRevision($header);
            }
            return $this->positiveRevision((int) $header);
        }

        return null;
    }

    private function positiveRevision(mixed $value): int
    {
        if (!is_int($value) || $value < 1) {
            throw new HttpException(422, 'projectRevision must be a positive integer.');
        }

        return $value;
    }

    private function ip(ServerRequestInterface $request): string
    {
        return RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies);
    }
}
