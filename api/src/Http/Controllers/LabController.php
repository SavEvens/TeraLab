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
use TeraLab\Api\Jobs\JobService;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\LabLocks;
use TeraLab\Api\Labs\LabRepository;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\System\DemoSweeper;

final class LabController
{
    /**
     * Validate/apply carry a full YAML document in JSON; allow the 10 MB YAML
     * cap plus JSON escaping overhead, but not an unbounded body.
     */
    private const YAML_BODY_BYTES = 12582912;

    public function __construct(
        private readonly LabRepository $labs,
        private readonly LabService $service,
        private readonly AccessService $access,
        private readonly LabLocks $locks,
        private readonly AuditLogger $audit,
        private readonly JobService $jobs,
        private readonly Config $config,
        private readonly DemoSweeper $sweeper,
    ) {
    }

    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        // Lazy demo housekeeping: interval-gated, so this is a single indexed
        // settings read on the common path.
        $this->sweeper->sweepIfDue();
        $labs = $this->access->filterLabs($user, $this->labs->all());
        $running = $this->service->runningLabs();
        $ownerIDs = [];
        foreach ($labs as $lab) {
            $owner = $lab['attributes']['owner'] ?? null;
            if (is_string($owner) && $owner !== '') {
                $ownerIDs[] = $owner;
            }
        }
        $usernames = $this->access->usernames($ownerIDs);
        foreach ($labs as &$lab) {
            $labID = (string) ($lab['id'] ?? '');
            $lab['running_nodes'] = $running[$labID] ?? 0;
            $lab['running'] = $lab['running_nodes'] > 0;
            // List rows carry the owner id (the same value as
            // LabService::metadata()) so the UI can offer owner actions.
            // owner_username is additive display data resolved from the current
            // user record, never from the imported author text.
            $owner = $lab['attributes']['owner'] ?? null;
            $lab['owner'] = $owner;
            $lab['owner_username'] = is_string($owner) && isset($usernames[$owner])
                ? $usernames[$owner]
                : null;
            $extensions = is_array($lab['extensions'] ?? null) ? $lab['extensions'] : [];
            $composed = is_array($extensions['compose'] ?? null);
            $source = is_array($extensions['source'] ?? null) ? $extensions['source'] : [];
            $lab['composed'] = $composed;
            $lab['yaml_kind'] = $composed
                ? 'composed'
                : (($source['kind'] ?? null) === 'yaml' ? 'simple' : null);
            unset($lab['attributes'], $lab['extra_xml'], $lab['objects_extra'], $lab['extensions']);
        }
        unset($lab);

        return Json::response($response, ['data' => $labs]);
    }

    /**
     * @param array<string, string> $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');
        $lab = $this->service->present($lab);
        $lab['lock'] = $this->locks->current((string) $lab['id']);

        return Json::response($response, ['data' => $lab]);
    }

    public function create(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $lab = $this->service->create(
            Json::body($request),
            $this->author($request),
            (string) $user['id'],
            isAdmin: $this->access->isAdmin($user),
        );
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.create', (string) $lab['id'], 'success');

        return Json::response($response, ['status' => 'success', 'data' => $lab], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function save(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $authorized = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $labID = (string) $authorized['id'];
        $body = Json::body($request);
        $revision = null;
        if (array_key_exists('revision', $body)) {
            if (!is_int($body['revision'])) {
                throw new HttpException(422, 'revision must be an integer.');
            }
            $revision = $body['revision'];
        }
        $lab = $this->service->save(
            $labID,
            $body,
            $revision,
            (string) $user['id'],
            $this->access->isAdmin($user),
        );
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.save',
            (string) $lab['id'],
            'success',
            $this->uplinkAudit($authorized, $lab),
        );

        return Json::response($response, ['status' => 'success', 'data' => $lab]);
    }

    public function import(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $files = $request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if (!$file instanceof \Psr\Http\Message\UploadedFileInterface) {
            $contentType = strtolower($request->getHeaderLine('Content-Type'));
            if (str_contains($contentType, 'application/json')) {
                $body = Json::body($request, self::YAML_BODY_BYTES);
                $uploadId = $body['uploadId'] ?? null;
                if (!is_string($uploadId) || trim($uploadId) === '') {
                    throw new HttpException(422, 'uploadId is required.');
                }
                $root = $body['root'] ?? null;
                if ($root !== null && !is_string($root)) {
                    throw new HttpException(422, 'root must be text.');
                }
                $lab = $this->service->importProjectUpload(
                    $uploadId,
                    $root,
                    $this->author($request),
                    (string) $user['id'],
                    $this->access->isAdmin($user),
                    (string) $user['id'],
                );
                $this->audit->log(
                    (string) $user['id'],
                    $this->ip($request),
                    'lab.import',
                    (string) $lab['id'],
                    'success',
                    ['source' => 'project'] + $this->uplinkAudit([], $lab),
                );

                return $this->importResponse($response, $lab);
            }
            $length = (int) $request->getHeaderLine('Content-Length');
            if ($length > 0) {
                throw new HttpException(413, 'The upload was rejected before TeraLab received it. Raise PHP upload_max_filesize and post_max_size.');
            }
            throw new HttpException(422, 'A multipart "file" field is required.');
        }

        $filename = (string) ($file->getClientFilename() ?? '');
        $contents = $this->uploadContents($file);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $source = match (true) {
            in_array($extension, ['yaml', 'yml'], true) => 'yaml',
            $extension === 'unl' => 'unl',
            default => $this->looksLikeXml($contents) ? 'unl' : 'yaml',
        };

        if ($source === 'yaml') {
            $lab = $this->service->importYaml(
                $contents,
                $filename !== '' ? $filename : 'lab.yaml',
                $this->author($request),
                (string) $user['id'],
                $this->access->isAdmin($user),
            );
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.import',
                (string) $lab['id'],
                'success',
                ['source' => 'yaml'] + $this->uplinkAudit([], $lab),
            );

            return $this->importResponse($response, $lab);
        }

        $stream = $file->getStream();
        $stream->rewind();
        try {
            $lab = $this->service->import(
                $file,
                $this->author($request),
                (string) $user['id'],
                $this->access->isAdmin($user),
            );
        } catch (HttpException|\RuntimeException $xmlError) {
            if ($this->looksLikeXml($contents)) {
                throw $xmlError;
            }
            try {
                $lab = $this->service->importYaml(
                    $contents,
                    $filename !== '' ? $filename : 'lab.yaml',
                    $this->author($request),
                    (string) $user['id'],
                    $this->access->isAdmin($user),
                );
            } catch (HttpException|\RuntimeException $yamlError) {
                throw new HttpException(
                    422,
                    'The file is neither a valid lab export nor a valid YAML lab. XML: '
                        . $xmlError->getMessage() . ' YAML: ' . $yamlError->getMessage(),
                );
            }
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.import',
                (string) $lab['id'],
                'success',
                ['source' => 'yaml'] + $this->uplinkAudit([], $lab),
            );

            return $this->importResponse($response, $lab);
        }
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.import',
            (string) $lab['id'],
            'success',
            ['source' => 'unl'] + $this->uplinkAudit([], $lab),
        );

        return $this->importResponse($response, $lab);
    }

    public function validate(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $body = Json::body($request, self::YAML_BODY_BYTES);
        $yaml = $body['yaml'] ?? null;
        if (!is_string($yaml)) {
            throw new HttpException(422, 'yaml is required.');
        }
        $filename = $body['filename'] ?? null;
        if ($filename !== null && !is_string($filename)) {
            throw new HttpException(422, 'filename must be text.');
        }
        $target = is_string($filename) && trim($filename) !== '' ? $filename : 'lab.yaml';
        $result = $this->service->validateYaml($yaml, $target);
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.validate',
            $this->auditFilename($target),
            'success',
            ['valid' => $result['valid'], 'nodes' => $result['counts']['nodes'], 'networks' => $result['counts']['networks']],
        );

        return Json::response($response, ['status' => 'success', 'data' => $result]);
    }

    public function plan(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $body = $this->projectBody($request, self::YAML_BODY_BYTES);
        $allowed = [
            'yaml', 'filename', 'files', 'uploadId', 'labId', 'projectRevision',
            'root', 'includeResolved',
        ];
        foreach (array_keys($body) as $field) {
            if (!in_array($field, $allowed, true)) {
                throw new HttpException(422, 'Unknown field "' . (string) $field . '".');
            }
        }
        $includeResolved = $body['includeResolved'] ?? false;
        if (!is_bool($includeResolved)) {
            throw new HttpException(422, 'includeResolved must be a boolean.');
        }
        $sources = [];
        foreach (['yaml', 'files', 'uploadId', 'labId'] as $source) {
            if (array_key_exists($source, $body)) {
                $sources[] = $source;
            }
        }
        if (count($sources) !== 1) {
            throw new HttpException(
                422,
                count($sources) === 0
                    ? 'One of yaml, files, uploadId, or labId is required.'
                    : 'Provide only one of yaml, files, uploadId, or labId.',
            );
        }
        $root = $body['root'] ?? null;
        if ($root !== null && !is_string($root)) {
            throw new HttpException(422, 'root must be text.');
        }
        $projectRevision = $body['projectRevision'] ?? null;
        if ($projectRevision !== null && (!is_int($projectRevision) || $projectRevision < 1)) {
            throw new HttpException(422, 'projectRevision must be a positive integer.');
        }
        try {
            if ($sources[0] === 'yaml') {
                $yaml = $body['yaml'];
                if (!is_string($yaml)) {
                    throw new HttpException(422, 'yaml must be text.');
                }
                $filename = $body['filename'] ?? 'lab.yaml';
                if (!is_string($filename)) {
                    throw new HttpException(422, 'filename must be text.');
                }
                $snapshot = ProjectSnapshot::fromSingleYaml($yaml, $filename);
                $plan = $this->service->planSnapshot($snapshot, null);
            } elseif ($sources[0] === 'files') {
                if (!is_array($body['files'])) {
                    throw new HttpException(422, 'files must be a mapping of relative paths to file contents.');
                }
                $snapshot = ProjectSnapshot::fromMap($body['files'], $root);
                $plan = $this->service->planSnapshot($snapshot, $root);
            } elseif ($sources[0] === 'uploadId') {
                $uploadId = $body['uploadId'];
                if (!is_string($uploadId) || trim($uploadId) === '') {
                    throw new HttpException(422, 'uploadId must be text.');
                }
                $plan = $this->service->planUpload($uploadId, (string) $user['id'], $root);
            } else {
                if (!is_int($projectRevision)) {
                    throw new HttpException(422, 'projectRevision is required with labId.');
                }
                $labId = $body['labId'];
                if (!is_string($labId) || trim($labId) === '') {
                    throw new HttpException(422, 'labId must be text.');
                }
                $lab = $this->access->assertLabAccessWithRole($user, $labId, 'editor');
                $plan = $this->service->planSavedProject((string) $lab['id'], $projectRevision);
            }
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage(), [
                'diagnostics' => array_map(
                    static fn ($diagnostic): array => $diagnostic->toArray(),
                    $exception->diagnostics,
                ),
            ]);
        }
        $data = $plan->toArray($includeResolved);
        $target = is_array($plan->manifest[0] ?? null) && is_string($plan->manifest[0]['path'] ?? null)
            ? $plan->manifest[0]['path']
            : 'lab.yaml';
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.plan',
            $this->auditFilename($target),
            'success',
            [
                'valid' => $data['valid'],
                'nodes' => $data['counts']['nodes'],
                'networks' => $data['counts']['networks'],
            ],
        );

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function apply(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $body = $this->projectBody($request, self::YAML_BODY_BYTES);
        $revision = $body['revision'] ?? null;
        if ($revision !== null && !is_int($revision)) {
            throw new HttpException(422, 'revision must be an integer.');
        }
        $uploadId = $body['uploadId'] ?? null;
        $projectRevision = $body['projectRevision'] ?? null;
        $yaml = $body['yaml'] ?? null;
        $files = $body['files'] ?? null;
        $root = $body['root'] ?? null;
        if ($root !== null && !is_string($root)) {
            throw new HttpException(422, 'root must be text.');
        }
        $sources = [];
        foreach (['yaml', 'uploadId', 'projectRevision', 'files'] as $key) {
            if (array_key_exists($key, $body)) {
                $sources[] = $key;
            }
        }
        if (count($sources) > 1) {
            throw new HttpException(422, 'Provide only one of yaml, uploadId, projectRevision, or files.');
        }
        if ($uploadId !== null) {
            if (!is_string($uploadId) || trim($uploadId) === '') {
                throw new HttpException(422, 'uploadId must be text.');
            }
            $applied = $this->service->applyProjectUpload(
                (string) $lab['id'],
                $uploadId,
                $root,
                is_int($revision) ? $revision : null,
                (string) $user['id'],
                $this->access->isAdmin($user),
                (string) $user['id'],
            );
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.apply',
                (string) $lab['id'],
                'success',
                ['revision' => $applied['revision'] ?? null, 'source' => 'project'] + $this->uplinkAudit($lab, $applied),
            );
        } elseif ($projectRevision !== null) {
            if (!is_int($projectRevision) || $projectRevision < 1) {
                throw new HttpException(422, 'projectRevision must be a positive integer.');
            }
            $applied = $this->service->applySavedProject(
                (string) $lab['id'],
                $projectRevision,
                is_int($revision) ? $revision : null,
                (string) $user['id'],
                $this->access->isAdmin($user),
            );
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.apply',
                (string) $lab['id'],
                'success',
                ['revision' => $applied['revision'] ?? null, 'source' => 'saved_project'] + $this->uplinkAudit($lab, $applied),
            );
        } elseif (array_key_exists('files', $body)) {
            if (!is_array($files)) {
                throw new HttpException(422, 'files must be a mapping of relative paths to file contents.');
            }
            $applied = $this->service->applyProjectFiles(
                (string) $lab['id'],
                $files,
                $root,
                is_int($revision) ? $revision : null,
                (string) $user['id'],
                $this->access->isAdmin($user),
            );
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.apply',
                (string) $lab['id'],
                'success',
                ['revision' => $applied['revision'] ?? null, 'source' => 'project_files'] + $this->uplinkAudit($lab, $applied),
            );
        } else {
            if (!is_string($yaml)) {
                throw new HttpException(422, 'yaml is required.');
            }
            $filename = $body['filename'] ?? null;
            if ($filename !== null && !is_string($filename)) {
                throw new HttpException(422, 'filename must be text.');
            }
            $applied = $this->service->applyYaml(
                (string) $lab['id'],
                $yaml,
                is_string($filename) ? $filename : null,
                is_int($revision) ? $revision : null,
                (string) $user['id'],
                $this->access->isAdmin($user),
            );
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.apply',
                (string) $lab['id'],
                'success',
                ['revision' => $applied['revision'] ?? null] + $this->uplinkAudit($lab, $applied),
            );
        }

        return Json::response($response, [
            'status' => 'success',
            'data' => $applied,
            'meta' => ['warnings' => $applied['warnings'] ?? []],
        ]);
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function importResponse(ResponseInterface $response, array $lab): ResponseInterface
    {
        return Json::response($response, [
            'status' => 'success',
            'data' => $lab,
            'meta' => ['warnings' => $lab['warnings'] ?? []],
        ], 201);
    }

    /**
     * Parse a YAML/project request body while distinguishing a JSON object
     * `files` map (including numeric keys such as "0") from a JSON array.
     *
     * @return array<string, mixed>
     */
    private function projectBody(ServerRequestInterface $request, int $maxBytes): array
    {
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if ($contentType !== '' && !str_contains($contentType, 'application/json')) {
            throw new HttpException(415, 'Expected an application/json body.');
        }
        $raw = (string) $request->getBody();
        if (strlen($raw) > $maxBytes) {
            throw new HttpException(413, 'Request body is too large.');
        }
        if ($raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $shape = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'Malformed JSON body.');
        }
        if (!is_array($decoded)) {
            throw new HttpException(400, 'JSON body must be an object.');
        }
        if (is_object($shape) && property_exists($shape, 'files') && !is_object($shape->files)) {
            throw new HttpException(422, 'files must be a mapping of relative paths to file contents.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function uploadContents(\Psr\Http\Message\UploadedFileInterface $file): string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new HttpException(400, 'The lab upload did not complete.');
        }
        $stream = $file->getStream();
        $stream->rewind();
        $contents = $stream->getContents();
        if ($contents === '' || strlen($contents) > 10485760) {
            throw new HttpException(422, 'The lab file is empty or too large.');
        }

        return $contents;
    }

    /**
     * Host binding changes are server-derived (never request-controlled) and
     * are attached as a detail field to the existing lab audit entries.
     *
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $next
     * @return array<string, mixed>
     */
    private function uplinkAudit(array $previous, array $next): array
    {
        $changes = $this->service->hostUplinkAuditDetails(
            is_array($previous['network_list'] ?? null) ? $previous['network_list'] : [],
            is_array($next['network_list'] ?? null) ? $next['network_list'] : [],
        );

        return $changes === [] ? [] : ['uplink_changes' => $changes];
    }

    /**
     * Audit details are client-controlled; keep them short and path-free.
     */
    private function auditFilename(string $filename): string
    {
        $name = basename(trim($filename));
        if ($name === '' || $name === '.' || $name === '..') {
            return 'lab.yaml';
        }
        if (preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            return 'lab.yaml';
        }

        return mb_strcut($name, 0, 128, 'UTF-8');
    }

    private function looksLikeXml(string $contents): bool
    {
        $contents = (string) preg_replace('/^\xEF\xBB\xBF/', '', $contents);

        return str_starts_with(ltrim($contents), '<');
    }

    /**
     * @param array<string, string> $args
     */
    public function export(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');
        $export = $this->service->export((string) $lab['id']);
        $response->getBody()->write($export['xml']);

        return $response
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $export['filename'] . '"');
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'admin');
        $this->service->delete((string) $lab['id'], (string) $user['id']);
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.delete', (string) $lab['id'], 'success');

        return Json::response($response, ['status' => 'success']);
    }

    public function trash(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $entries = $this->service->trash();
        if (!$this->access->isAdmin($user)) {
            $entries = array_values(array_filter(
                $entries,
                static fn (array $entry): bool => (string) ($entry['deleted_by'] ?? '') === (string) $user['id'],
            ));
        }

        return Json::response($response, ['data' => $entries]);
    }

    /**
     * @param array<string, string> $args
     */
    public function restore(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $entry = $this->assertTrashEntry($user, $args['id'] ?? '');
        $lab = $this->service->restore((string) $entry['id']);
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.restore',
            (string) $lab['id'],
            'success',
            $this->uplinkAudit([], $lab),
        );

        return Json::response($response, ['status' => 'success', 'data' => $lab]);
    }

    /**
     * @param array<string, string> $args
     */
    public function purge(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $this->access->requireRole($user, 'editor');
        $entry = $this->assertTrashEntry($user, $args['id'] ?? '');
        $this->service->purge((string) $entry['id']);
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.purge', (string) $entry['id'], 'success');

        return Json::response($response, ['status' => 'success']);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function assertTrashEntry(array $user, string $id): array
    {
        $entry = $this->service->resolveTrashEntry($id);
        if (!$this->access->isAdmin($user) && (string) ($entry['deleted_by'] ?? '') !== (string) $user['id']) {
            throw new HttpException(403, 'You cannot restore a lab deleted by another user.');
        }

        return $entry;
    }

    /**
     * @param array<string, string> $args
     */
    public function start(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        // Reclaim demo capacity before the start so the floor check sees a
        // freshly swept host. LabService is not given the sweeper: that would
        // form a DI cycle (sweeper -> lab service), so the trigger lives here.
        $this->sweeper->sweepIfDue();
        $jobID = $this->jobs->start('lab.start', (string) $user['id'], ['lab_id' => $lab['id']]);
        try {
            $data = $this->service->start((string) $lab['id'], (string) $user['id'], $this->access->isAdmin($user));
            $this->jobs->succeed($jobID, $data);
        } catch (\Throwable $exception) {
            $this->jobs->fail($jobID, $exception->getMessage());
            throw $exception;
        }
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.start', (string) $lab['id'], 'success');

        return Json::response($response, ['status' => 'success', 'job_id' => $jobID, 'data' => $data], 202);
    }

    /**
     * @param array<string, string> $args
     */
    public function stop(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $jobID = $this->jobs->start('lab.stop', (string) $user['id'], ['lab_id' => $lab['id']]);
        try {
            $data = $this->service->stop((string) $lab['id'], (string) $user['id'], $this->access->isAdmin($user));
            $this->jobs->succeed($jobID, $data);
        } catch (\Throwable $exception) {
            $this->jobs->fail($jobID, $exception->getMessage());
            throw $exception;
        }
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.stop', (string) $lab['id'], 'success');

        return Json::response($response, ['status' => 'success', 'job_id' => $jobID, 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function wipe(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $jobID = $this->jobs->start('lab.wipe', (string) $user['id'], ['lab_id' => $lab['id']]);
        try {
            $data = $this->service->wipe((string) $lab['id'], (string) $user['id'], $this->access->isAdmin($user));
            $this->jobs->succeed($jobID, $data);
        } catch (\Throwable $exception) {
            $this->jobs->fail($jobID, $exception->getMessage());
            throw $exception;
        }
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.wipe', (string) $lab['id'], 'success');

        return Json::response($response, ['status' => 'success', 'job_id' => $jobID, 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function nodes(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');

        return Json::response($response, [
            'data' => $this->service->nodes((string) $lab['id']),
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function duplicate(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $copy = $this->service->duplicate(
            (string) $lab['id'],
            (string) $user['id'],
            $this->access->isAdmin($user),
        );
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.duplicate',
            (string) $copy['id'],
            'success',
            $this->uplinkAudit([], $copy),
        );

        return Json::response($response, ['status' => 'success', 'data' => $copy], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function move(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $body = Json::body($request);
        $folder = $body['folder'] ?? '';
        if (!is_string($folder)) {
            throw new HttpException(422, 'folder must be a string.');
        }
        $moved = $this->service->move((string) $lab['id'], $folder, (string) $user['id']);
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.move', (string) $lab['id'], 'success', ['folder' => $folder]);

        return Json::response($response, ['status' => 'success', 'data' => $moved]);
    }

    /**
     * @param array<string, string> $args
     */
    public function snapshots(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');

        return Json::response($response, ['data' => $this->service->snapshots((string) $lab['id'])]);
    }

    /**
     * @param array<string, string> $args
     */
    public function createSnapshot(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $body = Json::body($request);
        $name = $body['name'] ?? ('Snapshot ' . gmdate('Y-m-d H:i'));
        if (!is_string($name)) {
            throw new HttpException(422, 'name must be a string.');
        }
        $snapshot = $this->service->createSnapshot((string) $lab['id'], $name, (string) $user['id']);
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.snapshot.create', (string) $lab['id'], 'success', ['snapshot' => $snapshot['id']]);

        return Json::response($response, ['status' => 'success', 'data' => $snapshot], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function restoreSnapshot(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $restored = $this->service->restoreSnapshot(
            (string) $lab['id'],
            $args['snapshot'] ?? '',
            (string) $user['id'],
            $this->access->isAdmin($user),
        );
        $this->audit->log(
            (string) $user['id'],
            $this->ip($request),
            'lab.snapshot.restore',
            (string) $lab['id'],
            'success',
            ['snapshot' => $args['snapshot'] ?? ''] + $this->uplinkAudit($lab, $restored),
        );

        return Json::response($response, ['status' => 'success', 'data' => $restored]);
    }

    /**
     * @param array<string, string> $args
     */
    public function deleteSnapshot(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $this->service->deleteSnapshot((string) $lab['id'], $args['snapshot'] ?? '');
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.snapshot.delete', (string) $lab['id'], 'success', ['snapshot' => $args['snapshot'] ?? '']);

        return Json::response($response, ['status' => 'success']);
    }

    /**
     * @param array<string, string> $args
     */
    public function nodeStart(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->nodeAction($request, $response, $args, 'start');
    }

    /**
     * @param array<string, string> $args
     */
    public function nodeStop(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->nodeAction($request, $response, $args, 'stop');
    }

    /**
     * @param array<string, string> $args
     */
    public function nodeWipe(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        return $this->nodeAction($request, $response, $args, 'wipe');
    }

    /**
     * @param array<string, string> $args
     */
    private function nodeAction(ServerRequestInterface $request, ResponseInterface $response, array $args, string $action): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        if ($action === 'start') {
            // Same lazy housekeeping as a whole-lab start, so a guest node
            // start also sees a freshly swept host before the memory-floor
            // check. Run it only after authorization.
            $this->sweeper->sweepIfDue();
        }
        $nodeID = $args['node'] ?? '';
        $isAdmin = $this->access->isAdmin($user);
        try {
            $data = match ($action) {
                'start' => $this->service->startNode((string) $lab['id'], $nodeID, (string) $user['id'], $isAdmin),
                'stop' => $this->service->stopNode((string) $lab['id'], $nodeID, (string) $user['id'], $isAdmin),
                'wipe' => $this->service->wipeNode((string) $lab['id'], $nodeID, (string) $user['id'], $isAdmin),
                default => [],
            };
        } catch (HttpException $exception) {
            $this->audit->log(
                (string) $user['id'],
                $this->ip($request),
                'lab.node.' . $action,
                (string) $lab['id'],
                'error',
                ['node' => $nodeID, 'message' => $exception->getMessage()],
            );
            throw $exception;
        }
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.node.' . $action, (string) $lab['id'], 'success', ['node' => $nodeID]);

        return Json::response($response, ['status' => 'success', 'data' => $data]);
    }

    /**
     * @param array<string, string> $args
     */
    public function nodeStatus(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'user');

        return Json::response($response, [
            'data' => $this->service->nodeStatus((string) $lab['id'], $args['node'] ?? ''),
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function permissions(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'admin');

        return Json::response($response, ['data' => $this->access->permissions((string) $lab['id'])]);
    }

    /**
     * @param array<string, string> $args
     */
    public function grant(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'admin');
        $body = Json::body($request);
        $username = $body['username'] ?? null;
        $role = $body['role'] ?? 'editor';
        if (!is_string($username) || !is_string($role)) {
            throw new HttpException(422, 'username and role are required.');
        }
        $target = $this->access->findUserByUsername($username);
        if ($target === null) {
            throw new HttpException(404, 'User not found.');
        }
        $this->access->grant((string) $lab['id'], (string) $target['id'], $role);
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.permission.grant', (string) $lab['id'], 'success', ['username' => $username, 'role' => $role]);

        return Json::response($response, ['status' => 'success', 'data' => $this->access->permissions((string) $lab['id'])]);
    }

    /**
     * @param array<string, string> $args
     */
    public function revoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'admin');
        $target = $this->access->findUserByUsername((string) ($args['username'] ?? ''));
        if ($target === null) {
            throw new HttpException(404, 'User not found.');
        }
        $this->access->revoke((string) $lab['id'], (string) $target['id']);
        $this->audit->log((string) $user['id'], $this->ip($request), 'lab.permission.revoke', (string) $lab['id'], 'success', ['username' => $target['username']]);

        return Json::response($response, ['status' => 'success', 'data' => $this->access->permissions((string) $lab['id'])]);
    }

    private function author(ServerRequestInterface $request): ?string
    {
        $user = $request->getAttribute('user');
        if (is_array($user) && isset($user['username']) && is_string($user['username'])) {
            return $user['username'];
        }

        return null;
    }

    private function ip(ServerRequestInterface $request): string
    {
        return RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies);
    }
}
