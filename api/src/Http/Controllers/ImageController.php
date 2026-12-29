<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Auth\AccessService;
use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Http\RouteId;
use TeraLab\Api\Http\RequestIp;
use TeraLab\Api\Image\AgentImageInventory;
use TeraLab\Api\Image\ImageStore;
use TeraLab\Api\Image\ImageUsageInventory;
use TeraLab\Api\Image\ImageUsageLock;
use TeraLab\Api\Image\LegacyAddonsImporter;
use TeraLab\Api\System\DemoGuard;
use TeraLab\Api\System\DemoPolicy;

final class ImageController
{
    public function __construct(
        private readonly ImageStore $store,
        private readonly AgentClient $agent,
        private readonly AuditLogger $audit,
        private readonly AccessService $access,
        private readonly ImageUsageInventory $usage,
        private readonly AgentImageInventory $runtimeInventory,
        private readonly ImageUsageLock $usageLock,
        private readonly LegacyAddonsImporter $importer,
        private readonly Config $config,
        private readonly DemoGuard $demoGuard,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $isAdmin = $this->access->isAdmin($this->access->user($request));
        $rows = [];
        foreach ($this->store->all() as $image) {
            $rows[] = $this->present($image, $isAdmin);
        }

        return Json::response($response, ['data' => $rows]);
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $image = $this->store->find(RouteId::image($args['id'] ?? ''));
        if ($image === null) {
            throw new HttpException(404, 'Image not found.');
        }
        $isAdmin = $this->access->isAdmin($this->access->user($request));

        return Json::response($response, ['data' => $this->present($image, $isAdmin)]);
    }

    /**
     * Image reads stay available to every authenticated user, but absolute
     * store and backing-file paths are operational detail for administrators.
     * The store itself and admin mutation responses are unchanged.
     *
     * @param array<string, mixed> $image
     * @return array<string, mixed>
     */
    private function present(array $image, bool $isAdmin): array
    {
        if ($isAdmin) {
            return $image;
        }
        unset($image['path'], $image['backing_file']);

        return $image;
    }

    /**
     * Adopt images from an existing addons tree (dry run or import).
     */
    public function importLegacy(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->assertNotGuest($request);
        $this->access->requireRole($this->access->user($request), 'admin');
        $body = Json::body($request);

        $root = $body['root'] ?? LegacyAddonsImporter::DEFAULT_ROOT;
        if (!is_string($root) || trim($root) === '') {
            throw new HttpException(422, 'root must be a non-empty absolute path.');
        }
        if ($this->hasControlCharacter($root)) {
            throw new HttpException(422, 'root must not contain control characters.');
        }

        $dryRun = $body['dry_run'] ?? true;
        if (!is_bool($dryRun)) {
            throw new HttpException(422, 'dry_run must be a boolean.');
        }

        $user = $request->getAttribute('user');
        $userId = is_array($user) && isset($user['id']) && is_string($user['id']) ? $user['id'] : null;

        if ($dryRun) {
            return Json::response($response, [
                'status' => 'success',
                'data' => $this->importer->scan($root),
            ]);
        }

        $files = $body['files'] ?? null;
        if (!is_array($files) || $files === []) {
            throw new HttpException(422, 'files is required when dry_run is false.');
        }
        if (!array_is_list($files)) {
            throw new HttpException(422, 'files must be a JSON list of relative paths, not an object.');
        }
        $requested = [];
        foreach ($files as $file) {
            if (!is_string($file) || $file === '') {
                throw new HttpException(422, 'files must be a list of relative paths.');
            }
            if ($this->hasControlCharacter($file)) {
                throw new HttpException(422, 'files must not contain control characters.');
            }
            $requested[] = $file;
        }

        $templates = $body['templates'] ?? [];
        if (!is_array($templates)) {
            throw new HttpException(422, 'templates must be an object keyed by relative path.');
        }
        $overrides = [];
        foreach ($templates as $path => $template) {
            if (!is_string($path) || !is_string($template) || $template === '') {
                throw new HttpException(422, 'templates must map relative paths to template ids.');
            }
            $overrides[$path] = $template;
        }

        $data = $this->importer->import($root, $requested, $overrides, $userId);
        $this->audit->log($userId, $this->ip($request), 'image.import', (string) $data['root'], 'success', [
            'root' => $data['root'],
            'summary' => $data['summary'],
        ]);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    public function upload(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->assertNotGuest($request);
        $this->access->requireRole($this->access->user($request), 'admin');
        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if (!$file instanceof \Psr\Http\Message\UploadedFileInterface) {
            $length = (int) $request->getHeaderLine('Content-Length');
            if ($length > 0) {
                throw new HttpException(413, 'The upload was rejected before TeraLab received it. Raise PHP upload_max_filesize and post_max_size (the installer sets 4G).');
            }
            throw new HttpException(422, 'A multipart "file" field is required.');
        }

        $body = $request->getParsedBody();
        $fields = is_array($body) ? $body : [];
        $kind = $this->stringField($fields, 'kind');
        $name = $this->stringField($fields, 'name');
        if ($kind === null) {
            $kind = $this->kindFromName($file->getClientFilename() ?? '');
        }

        $user = $request->getAttribute('user');
        $userId = is_array($user) && isset($user['id']) && is_string($user['id']) ? $user['id'] : null;

        $image = $this->store->store($file, $kind, $name, $userId);
        $this->audit->log($userId, $this->ip($request), 'image.upload', (string) $image['id'], 'success', [
            'sha256' => $image['sha256'],
            'kind' => $image['kind'],
            'size' => $image['size'],
            'name' => $image['name'],
        ]);

        return Json::response($response, ['status' => 'success', 'data' => $image], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->assertNotGuest($request);
        $this->access->requireRole($this->access->user($request), 'admin');
        $id = RouteId::image($args['id'] ?? '');
        if ($this->store->find($id) === null) {
            throw new HttpException(404, 'Image not found.');
        }

        $deleted = null;
        $this->usageLock->withExclusive(function () use ($id, &$deleted): void {
            // Re-read the row and every reference while new use is locked out,
            // so the final check and the removal see one consistent inventory.
            $image = $this->store->find($id);
            if ($image === null) {
                throw new HttpException(404, 'Image not found.');
            }
            try {
                $status = $this->agent->status();
            } catch (\Throwable) {
                throw new HttpException(
                    503,
                    'The agent status is unavailable; refusing to delete an image without the full inventory.',
                );
            }
            $nodeImages = $this->runtimeInventory->activePaths($status);
            $this->usage->assertUnused($image);
            $this->store->delete($id, $nodeImages);
            $deleted = $image;
        });

        $user = $request->getAttribute('user');
        $userId = is_array($user) && isset($user['id']) && is_string($user['id']) ? $user['id'] : null;
        $this->audit->log($userId, $this->ip($request), 'image.delete', (string) ($args['id'] ?? ''), 'success', [
            'reference' => is_array($deleted) ? ($deleted['reference'] ?? null) : null,
            'sha256' => is_array($deleted) ? ($deleted['sha256'] ?? null) : null,
        ]);

        return Json::response($response, ['status' => 'success']);
    }

    /**
     * @param array<string, string> $args
     */
    public function rename(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->assertNotGuest($request);
        $this->access->requireRole($this->access->user($request), 'admin');
        $body = Json::body($request);
        $id = RouteId::image($args['id'] ?? '');
        $name = $body['name'] ?? null;
        $reference = $body['reference'] ?? null;
        if (!is_string($name) && !is_string($reference)) {
            throw new HttpException(422, 'name or reference is required.');
        }
        if (!is_string($name)) {
            $existing = $this->store->find($id);
            $name = is_array($existing) ? (string) ($existing['name'] ?? '') : '';
        }
        $image = $this->store->rename(
            $id,
            $name,
            is_string($reference) ? $reference : null,
        );
        $user = $request->getAttribute('user');
        $userId = is_array($user) && isset($user['id']) && is_string($user['id']) ? $user['id'] : null;
        $this->audit->log($userId, $this->ip($request), 'image.rename', (string) $image['id'], 'success', [
            'name' => $name,
            'reference' => $image['reference'] ?? null,
        ]);

        return Json::response($response, ['status' => 'success', 'data' => $image]);
    }

    public function templates(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Json::response($response, ['data' => $this->store->templates()]);
    }

    /**
     * @param array<string, string> $args
     */
    public function mapTemplate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $this->assertNotGuest($request);
        $this->access->requireRole($this->access->user($request), 'admin');
        $body = Json::body($request);
        $template = $body['template'] ?? null;
        if (!is_string($template) || $template === '') {
            throw new HttpException(422, 'template is required.');
        }
        $image = $this->store->mapTemplate(RouteId::image($args['id'] ?? ''), $template);
        $user = $request->getAttribute('user');
        $userId = is_array($user) && isset($user['id']) && is_string($user['id']) ? $user['id'] : null;
        $this->audit->log($userId, $this->ip($request), 'image.template', (string) $image['id'], 'success', ['template' => $template]);

        return Json::response($response, ['status' => 'success', 'data' => $image]);
    }

    /**
     * Images are shared by every lab on the box; guests must not delete,
     * rename, remap or import them. Reads (index/show/templates) stay open.
     */
    private function assertNotGuest(ServerRequestInterface $request): void
    {
        $user = $this->access->user($request);
        $actor = $this->demoGuard->actor((string) ($user['id'] ?? ''));
        if ($actor !== null && DemoPolicy::isGuest($actor)) {
            throw new HttpException(403, 'The demo does not allow image changes.');
        }
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function stringField(array $fields, string $key): ?string
    {
        $value = $fields[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function hasControlCharacter(string $value): bool
    {
        return preg_match('/[\x00-\x1f]/', $value) === 1;
    }

    private function ip(ServerRequestInterface $request): string
    {
        return RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies);
    }

    private function kindFromName(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'qcow2' => 'qemu',
            'iso' => 'iso',
            'bin' => 'iol',
            default => '',
        };
    }
}
