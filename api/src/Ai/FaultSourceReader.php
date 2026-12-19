<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;

/**
 * Reads a fresh composed teralab.io/v2 working copy for a source lab through
 * the existing MCP project read tools. It never mutates the source lab or
 * replaces its project source.
 */
final class FaultSourceReader
{
    public function __construct(
        private readonly Config $config,
        private readonly McpProjectWorkflowClient $mcp,
    ) {
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{
     *     lab_id: string,
     *     project_revision: int,
     *     project_hash: string,
     *     root: string,
     *     files: array<string, string>,
     *     file_count: int,
     *     total_bytes: int,
     *     lab_name: string,
     *     description: string
     * }
     */
    public function readFresh(
        string $userId,
        string $sessionId,
        array $settings,
        string $labId,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): array {
        $data = $this->projectGet($userId, $sessionId, $settings, $labId, $clientIp, $secure, $requestId);
        $this->assertCurrent($data);
        $root = is_string($data['root'] ?? null) ? trim($data['root']) : '';
        if ($root === '') {
            throw new HttpException(409, 'This lab has no project root in its stored composed YAML working copy.');
        }
        try {
            $root = ProjectSnapshot::normalizePath($root);
        } catch (ComposeException) {
            throw new HttpException(409, 'The stored project root path is invalid.');
        }
        $filesMeta = is_array($data['files'] ?? null) ? $data['files'] : [];
        $projectRevision = (int) ($data['projectRevision'] ?? 0);
        $projectHash = is_string($data['projectHash'] ?? null) ? $data['projectHash'] : '';
        if ($projectRevision < 1 || $projectHash === '' || $filesMeta === []) {
            throw new HttpException(409, 'This lab has no complete stored composed YAML working copy.');
        }
        $limits = $this->sourceLimits();
        if (count($filesMeta) > $limits['maxFiles']) {
            throw new HttpException(409, 'The source project exceeds the fault-challenge file bound of ' . $limits['maxFiles'] . '.');
        }
        $files = [];
        $total = 0;
        foreach ($filesMeta as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
                throw new HttpException(409, 'The stored project manifest is invalid.');
            }
            try {
                $path = ProjectSnapshot::normalizePath($entry['path']);
            } catch (ComposeException $exception) {
                throw new HttpException(409, 'The stored project manifest path is invalid.');
            }
            $bytes = (int) ($entry['bytes'] ?? -1);
            $sha = is_string($entry['sha256'] ?? null) ? $entry['sha256'] : '';
            if ($bytes < 0 || $bytes > $limits['maxFileBytes'] || $sha === '') {
                throw new HttpException(409, 'A source project file exceeds the fault-challenge bounds.');
            }
            $total += $bytes;
            if ($total > $limits['maxTotalBytes']) {
                throw new HttpException(409, 'The source project exceeds the fault-challenge byte bound.');
            }
            $read = $this->mcp->call(
                $userId,
                $sessionId,
                $settings,
                'project_read_file',
                [
                    'lab_id' => $labId,
                    'path' => $path,
                    'byte_limit' => max(1, $bytes),
                ],
                $clientIp,
                $secure,
                $requestId,
            );
            $fileData = is_array($read['data']) ? $read['data'] : [];
            $content = is_string($fileData['content'] ?? null) ? $fileData['content'] : null;
            $truncation = is_array($fileData['truncation'] ?? null) ? $fileData['truncation'] : [];
            if ($content === null
                || ($truncation['truncated'] ?? false) === true
                || strlen($content) !== $bytes
                || hash('sha256', $content) !== $sha
            ) {
                throw new HttpException(409, 'The source project changed while being read; refresh and try again.');
            }
            $files[$path] = $content;
        }
        if (!isset($files[$root])) {
            throw new HttpException(409, 'The stored composed project root is missing from its file manifest.');
        }
        $rootDocument = $this->parseYamlDocument($files[$root]);
        if (($rootDocument['apiVersion'] ?? null) !== 'teralab.io/v2'
            || !in_array($rootDocument['kind'] ?? null, ['Lab', 'Topology'], true)
            || array_key_exists('schema', $rootDocument)
            || array_key_exists('spec', $rootDocument)
        ) {
            throw new HttpException(
                409,
                'Fault challenges require a fresh flat teralab.io/v2 composed YAML project. This lab uses schema-1, legacy or canvas-only source.',
            );
        }
        $metadata = is_array($rootDocument['metadata'] ?? null) ? $rootDocument['metadata'] : [];
        $labName = is_string($metadata['name'] ?? null) ? trim($metadata['name']) : '';
        $description = is_string($metadata['description'] ?? null) ? trim($metadata['description']) : '';

        return [
            'lab_id' => $labId,
            'project_revision' => $projectRevision,
            'project_hash' => $projectHash,
            'root' => $root,
            'files' => $files,
            'file_count' => count($files),
            'total_bytes' => $total,
            'lab_name' => $labName !== '' ? $labName : $labId,
            'description' => $description,
        ];
    }

    /**
     * Lightweight confirmation-time source check: revision, hash and fresh
     * staleness must still match the proposal.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $row
     */
    public function assertProposalSourceFresh(
        string $userId,
        string $sessionId,
        array $settings,
        array $row,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): void {
        $labId = (string) ($row['source_lab_id'] ?? '');
        if ($labId === '') {
            throw new HttpException(409, 'The fault challenge has no source lab identity.');
        }
        $data = $this->projectGet($userId, $sessionId, $settings, $labId, $clientIp, $secure, $requestId);
        $this->assertCurrent($data);
        $revision = (int) ($data['projectRevision'] ?? 0);
        $hash = is_string($data['projectHash'] ?? null) ? $data['projectHash'] : '';
        if ($revision !== (int) ($row['source_project_revision'] ?? -1)
            || $hash === ''
            || !hash_equals((string) ($row['source_project_hash'] ?? ''), $hash)
        ) {
            throw new HttpException(
                409,
                'The source lab project changed since this fault challenge preview; request a new challenge.',
                ['source_lab_id' => $labId, 'source_project_revision' => $revision],
            );
        }
    }

    /**
     * @return array{maxFiles: int, maxFileBytes: int, maxTotalBytes: int}
     */
    public function sourceLimits(): array
    {
        $maxTotal = max(512, min(65536, $this->config->aiGenerateMaxTotalBytes));
        $maxFile = max(256, min($maxTotal, min(65536, min(
            $this->config->aiGenerateMaxFileBytes,
            $this->config->mcpMaxFileBytes,
        ))));

        return [
            'maxFiles' => max(1, min(64, $this->config->aiGenerateMaxFiles)),
            'maxFileBytes' => $maxFile,
            'maxTotalBytes' => $maxTotal,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function projectGet(
        string $userId,
        string $sessionId,
        array $settings,
        string $labId,
        string $clientIp,
        bool $secure,
        string $requestId,
    ): array {
        try {
            $result = $this->mcp->call(
                $userId,
                $sessionId,
                $settings,
                'project_get',
                ['lab_id' => $labId],
                $clientIp,
                $secure,
                $requestId,
            );
        } catch (HttpException $exception) {
            if ($exception->status === 404) {
                $message = strtolower($exception->getMessage());
                if (str_contains($message, 'project') || str_contains($message, 'working copy')) {
                    throw new HttpException(
                        409,
                        'This lab has no stored composed YAML project working copy. Fault challenges require a fresh teralab.io/v2 project source.',
                    );
                }
            }
            throw $exception;
        }
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        if ($data === []) {
            throw new HttpException(409, 'This lab has no stored composed YAML project working copy.');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertCurrent(array $data): void
    {
        $staleness = is_array($data['staleness'] ?? null) ? $data['staleness'] : [];
        $state = is_string($staleness['state'] ?? null) ? $staleness['state'] : '';
        if ($state !== 'current') {
            throw new HttpException(
                409,
                'The source lab project working copy is stale relative to the current compiled topology'
                    . ($state !== '' ? ' (state: ' . $state . ')' : '')
                    . '. Refresh or reapply the project before injecting a fault; the source is not modified automatically.',
                ['staleness' => $state !== '' ? $state : 'unknown'],
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseYamlDocument(string $content): array
    {
        try {
            $parsed = Yaml::parse($content, 0, 32, 128);
        } catch (ParseException) {
            throw new HttpException(409, 'The stored project root is not valid YAML.');
        }
        if (!is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
            throw new HttpException(409, 'The stored project root must be a YAML mapping.');
        }

        return $parsed;
    }
}
