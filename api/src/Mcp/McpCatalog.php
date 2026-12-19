<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ResourceTemplate;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;

final class McpCatalog
{
    /**
     * @return array{tools: int, resources: int}
     */
    public static function configure(Builder $builder, McpContext $context): array
    {
        $enabledTools = 0;
        foreach (self::toolSpecs() as $spec) {
            if (!self::toolAllowed($spec, $context)) {
                continue;
            }
            $tool = new Tool(
                name: $spec['name'],
                title: null,
                inputSchema: $spec['input'],
                description: $spec['description'],
                annotations: $spec['annotations'],
                outputSchema: McpResponder::outputSchema(),
            );
            $builder->add($tool, new McpToolHandler($spec['name'], $context, $spec['callback']));
            $enabledTools++;
        }

        $enabledResources = 0;
        if ($context->caller->canRead()) {
            foreach (self::staticResources() as $resource) {
                $definition = new ResourceDefinition(
                    uri: $resource['uri'],
                    name: $resource['name'],
                    description: $resource['description'],
                    mimeType: $resource['mimeType'],
                );
                $builder->add($definition, new McpResourceHandler($context, $resource['callback']));
                $enabledResources++;
            }
            foreach (self::templateResources() as $resource) {
                $definition = new ResourceTemplate(
                    uriTemplate: $resource['uriTemplate'],
                    name: $resource['name'],
                    description: $resource['description'],
                    mimeType: $resource['mimeType'],
                );
                $builder->add($definition, new McpResourceTemplateHandler($context, $resource['callback']));
                $enabledResources++;
            }
        }

        return ['tools' => $enabledTools, 'resources' => $enabledResources];
    }

    /**
     * @param array{name: string, group: string, mode: string} $spec
     */
    private static function toolAllowed(array $spec, McpContext $context): bool
    {
        if (in_array($spec['name'], $context->config->mcpDisabledTools, true)
            || in_array($spec['group'], $context->config->mcpDisabledGroups, true)
        ) {
            return false;
        }
        if ($spec['mode'] === 'read') {
            return $context->caller->canRead();
        }

        return $context->caller->canWrite();
    }

    /**
     * @return list<array{
     *     name: string,
     *     group: string,
     *     mode: string,
     *     description: string,
     *     input: array<string, mixed>,
     *     annotations: ToolAnnotations,
     *     callback: callable(array<string, mixed>, McpContext): mixed
     * }>
     */
    private static function toolSpecs(): array
    {
        return [
            self::readTool(
                'list_templates',
                'templates',
                'List usable appliance templates before authoring. Kind determines engine, interface defaults and configuration behavior. Returns compact summaries with opaque pagination.',
                self::object([
                    'kind' => self::enumProperty(['qemu', 'vpcs', 'iol', 'dynamips', 'docker']),
                    'query' => self::stringProperty('Optional text filter over id, name and kind.', 128),
                    'limit' => self::intProperty('Page size, 1-100.', 1, McpLimits::MAX_PAGE_LIMIT),
                    'cursor' => self::stringProperty('Opaque pagination cursor.', 512),
                ]),
                [self::class, 'toolListTemplates'],
            ),
            self::readTool(
                'get_template',
                'templates',
                'Return one template\'s defaults, options, interface defaults, engine capability limitations, image requirements, config delivery and readiness semantics. No host paths.',
                self::object([
                    'template_id' => self::idProperty('Template identifier.'),
                ], ['template_id']),
                [self::class, 'toolGetTemplate'],
            ),
            self::readTool(
                'list_labs',
                'labs',
                'List labs visible to this token with revision and concise metadata. Access is filtered by the same REST authorization as the web UI.',
                self::object([
                    'query' => self::stringProperty('Optional case-insensitive text filter.', 128),
                    'tag' => self::stringProperty('Optional exact tag filter.', 128),
                    'limit' => self::intProperty('Page size, 1-100.', 1, McpLimits::MAX_PAGE_LIMIT),
                    'cursor' => self::stringProperty('Opaque pagination cursor.', 512),
                ]),
                [self::class, 'toolListLabs'],
            ),
            self::readTool(
                'get_lab',
                'labs',
                'Inspect one lab\'s metadata, revision, warnings, format/project state, counts and available workflows. Requires read access to the lab.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                ], ['lab_id']),
                [self::class, 'toolGetLab'],
            ),
            self::destructiveTool(
                'delete_lab',
                'lifecycle',
                'Move a lab to the trash (not permanent purge). Requires write token and per-lab admin role. confirm_name must exactly match the current lab name; revision, when supplied, must match the current lab revision.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'confirm_name' => self::stringProperty('Exact current lab name used as destructive confirmation.', McpLimits::MAX_CONFIRM_BYTES),
                    'revision' => self::intProperty('Optional expected current lab revision.', 1),
                ], ['lab_id', 'confirm_name']),
                [self::class, 'toolDeleteLab'],
            ),
            self::writeTool(
                'start_lab',
                'lifecycle',
                'Start all stopped engine nodes in a lab. No duplicate starts; may take time while the agent works. Requires write token and lab editor role. The call is synchronous: the returned job id records the completed operation, not a background queue.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                ], ['lab_id']),
                [self::class, 'toolStartLab'],
            ),
            self::writeTool(
                'stop_lab',
                'lifecycle',
                'Stop running engine nodes in a lab. Requires write token and lab editor role. Safe for an already stopped lab; synchronous.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                ], ['lab_id']),
                [self::class, 'toolStopLab'],
            ),
            self::destructiveTool(
                'wipe_lab',
                'lifecycle',
                'Stop and erase the lab runtime state; definitions and snapshots remain. Requires write token, lab editor role and confirm_name matching the current lab name.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'confirm_name' => self::stringProperty('Exact current lab name used as destructive confirmation.', McpLimits::MAX_CONFIRM_BYTES),
                ], ['lab_id', 'confirm_name']),
                [self::class, 'toolWipeLab'],
            ),
            self::readTool(
                'get_lab_topology',
                'labs',
                'Inspect flat topology: nodes, interfaces, networks and links. Node configs are excluded unless include_config is true; configs are bounded and truncated explicitly.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'include_config' => self::boolProperty('Include node startup configs (bounded). Default false.'),
                    'limit' => self::intProperty('Page size over topology entries, 1-100.', 1, McpLimits::MAX_PAGE_LIMIT),
                    'cursor' => self::stringProperty('Opaque pagination cursor.', 512),
                ], ['lab_id']),
                [self::class, 'toolGetLabTopology'],
            ),
            self::readTool(
                'get_lab_runtime',
                'runtime',
                'Inspect node runtime state and readiness for one lab. Control-plane node ids only; agent ids and host paths are never returned.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                ], ['lab_id']),
                [self::class, 'toolGetLabRuntime'],
            ),
            self::readTool(
                'get_node_status',
                'runtime',
                'Inspect one node\'s runtime state, readiness and available usage/error details. Control-plane lab and node ids only.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'node_id' => self::idProperty('Control-plane node id.'),
                ], ['lab_id', 'node_id']),
                [self::class, 'toolGetNodeStatus'],
            ),
            self::writeTool(
                'start_node',
                'lifecycle',
                'Start one stopped node. Requires write token and lab editor role; may take time for the node to become ready. Synchronous.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'node_id' => self::idProperty('Control-plane node id.'),
                ], ['lab_id', 'node_id']),
                [self::class, 'toolStartNode'],
            ),
            self::writeTool(
                'stop_node',
                'lifecycle',
                'Stop one node. Requires write token and lab editor role; synchronous.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'node_id' => self::idProperty('Control-plane node id.'),
                ], ['lab_id', 'node_id']),
                [self::class, 'toolStopNode'],
            ),
            self::destructiveTool(
                'wipe_node',
                'lifecycle',
                'Erase one node\'s runtime state. Requires write token, lab editor role and confirm_node matching the current node name or id.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'node_id' => self::idProperty('Control-plane node id.'),
                    'confirm_node' => self::stringProperty('Exact current node name or id used as destructive confirmation.', McpLimits::MAX_CONFIRM_BYTES),
                ], ['lab_id', 'node_id', 'confirm_node']),
                [self::class, 'toolWipeNode'],
            ),
            self::readTool(
                'get_job',
                'jobs',
                'Inspect a recorded operation by id. Existing ownership rules apply. Synchronous operations are already finished when returned; a job id is not a polling promise and queued-only cancellation is separate.',
                self::object([
                    'job_id' => self::idProperty('Recorded job id.'),
                ], ['job_id']),
                [self::class, 'toolGetJob'],
            ),
            self::writeTool(
                'project_upload_begin',
                'projects',
                'Start a temporary owner-bound project upload session. Requires write token and editor role. No validation runs yet; upload one file per call (no ZIP/archive).',
                self::object([
                    'label' => self::stringProperty('Optional client label echoed in the response; it is not stored.', 128),
                ]),
                [self::class, 'toolProjectUploadBegin'],
            ),
            self::writeTool(
                'project_upload_file',
                'projects',
                'Upload one UTF-8 project file into a pending upload session. Requires write token and editor role. Per-file MCP cap is configured (default 256 KiB); archives are rejected by REST.',
                self::object([
                    'upload_id' => self::idProperty('Upload session id.'),
                    'path' => self::stringProperty('Relative forward-slash logical project path.', McpLimits::MAX_PATH_BYTES),
                    'content' => self::stringProperty('UTF-8 file content.', McpLimits::MAX_READ_BYTES),
                    'sha256' => self::stringProperty('Optional client SHA-256 hex digest for integrity/idempotency.', McpLimits::MAX_SHA256_BYTES),
                ], ['upload_id', 'path', 'content']),
                [self::class, 'toolProjectUploadFile'],
            ),
            self::writeTool(
                'project_upload_complete',
                'projects',
                'Freeze a staged project upload after every file has arrived. Returns manifest counts and detected root candidates; requires write token and editor role.',
                self::object([
                    'upload_id' => self::idProperty('Upload session id.'),
                ], ['upload_id']),
                [self::class, 'toolProjectUploadComplete'],
            ),
            self::writeTool(
                'project_upload_abort',
                'projects',
                'Delete an unfinished or unwanted project upload session. Requires write token and editor role.',
                self::object([
                    'upload_id' => self::idProperty('Upload session id.'),
                ], ['upload_id']),
                [self::class, 'toolProjectUploadAbort'],
            ),
            self::readTool(
                'project_validate',
                'projects',
                'Validate an immutable completed upload or a saved working-copy revision without writing a lab. Provide exactly one of upload_id or lab_id+project_revision. Requires read token; the REST route keeps its editor-role precondition. Resolved YAML is summary-first and strictly truncated.',
                self::object([
                    'upload_id' => self::idProperty('Completed staged upload id.'),
                    'lab_id' => self::idProperty('Existing lab id for saved working-copy validation.'),
                    'project_revision' => self::intProperty('Saved working-copy revision to validate (requires lab_id).', 1),
                    'include_resolved' => self::boolProperty('Include bounded resolved representation. Default false.'),
                ]),
                [self::class, 'toolProjectValidate'],
            ),
            self::writeTool(
                'project_import',
                'projects',
                'Create a lab from a completed, validated staged project and store its working copy. Requires write token and editor role; existing template policy applies and the REST import is atomic.',
                self::object([
                    'upload_id' => self::idProperty('Completed staged upload id.'),
                    'root' => self::stringProperty('Optional explicit project root present in the upload.', McpLimits::MAX_PATH_BYTES),
                ], ['upload_id']),
                [self::class, 'toolProjectImport'],
            ),
            self::readTool(
                'project_get',
                'projects',
                'Inspect a lab\'s stored source project: manifest, file tree, revisions and staleness. Viewer read access; no compile.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                ], ['lab_id']),
                [self::class, 'toolProjectGet'],
            ),
            self::readTool(
                'project_read_file',
                'projects',
                'Read one stored project source/config file with explicit truncation metadata. Supports optional byte range (byte_offset/byte_limit) or line range (line_start/line_end, 1-based inclusive). Truncated line ranges return nextLine and nextLineByteOffset for lossless continuation; pass them back as line_start and line_byte_offset. Requires read access.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'path' => self::stringProperty('Relative forward-slash stored project path.', McpLimits::MAX_PATH_BYTES),
                    'byte_offset' => self::intProperty('Optional UTF-8 byte offset.', 0),
                    'byte_limit' => self::intProperty('Optional byte count, max ' . McpLimits::MAX_READ_BYTES . '.', 1, McpLimits::MAX_READ_BYTES),
                    'line_start' => self::intProperty('Optional 1-based first line.', 1),
                    'line_end' => self::intProperty('Optional 1-based last line (inclusive).', 1),
                    'line_byte_offset' => self::intProperty('Optional UTF-8 byte offset within line_start for lossless line-range continuation.', 0),
                ], ['lab_id', 'path']),
                [self::class, 'toolProjectReadFile'],
            ),
            self::writeTool(
                'project_save_file',
                'projects',
                'Add or replace one file in a lab\'s working copy draft; never compiles or changes the lab. Requires write token, editor lab role and expected project_revision (409 when stale).',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'path' => self::stringProperty('Relative forward-slash stored project path.', McpLimits::MAX_PATH_BYTES),
                    'content' => self::stringProperty('UTF-8 file content.', McpLimits::MAX_READ_BYTES),
                    'project_revision' => self::intProperty('Expected saved project revision.', 1),
                ], ['lab_id', 'path', 'content', 'project_revision']),
                [self::class, 'toolProjectSaveFile'],
            ),
            self::destructiveTool(
                'project_delete_file',
                'projects',
                'Remove one file from the working-copy draft; no history. Requires write token, editor lab role, expected project_revision and confirm_path matching path exactly.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'path' => self::stringProperty('Relative forward-slash stored project path.', McpLimits::MAX_PATH_BYTES),
                    'project_revision' => self::intProperty('Expected saved project revision.', 1),
                    'confirm_path' => self::stringProperty('Exact path confirmation.', McpLimits::MAX_PATH_BYTES),
                ], ['lab_id', 'path', 'project_revision', 'confirm_path']),
                [self::class, 'toolProjectDeleteFile'],
            ),
            self::destructiveTool(
                'project_replace',
                'projects',
                'Atomically replace a lab\'s working copy from a completed upload; does not compile or apply. Requires write token, editor lab role, expected project_revision and confirm_replace matching the current lab name or id.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'upload_id' => self::idProperty('Completed staged upload id.'),
                    'project_revision' => self::intProperty('Expected saved project revision.', 1),
                    'confirm_replace' => self::stringProperty('Exact current lab name or id confirmation.', McpLimits::MAX_CONFIRM_BYTES),
                ], ['lab_id', 'upload_id', 'project_revision', 'confirm_replace']),
                [self::class, 'toolProjectReplace'],
            ),
            self::destructiveTool(
                'project_apply',
                'projects',
                'Compile and apply an exact saved revision or uploaded snapshot to a stopped lab. Requires write token, editor lab role, existing template policy, exactly one of project_revision or upload_id, expected lab revision and confirm_apply matching the current lab name or id. A running or stale lab returns a conflict.',
                self::object([
                    'lab_id' => self::idProperty('Control-plane lab id.'),
                    'revision' => self::intProperty('Expected current lab revision.', 1),
                    'project_revision' => self::intProperty('Saved working-copy revision to apply.'),
                    'upload_id' => self::idProperty('Completed staged upload id to apply.'),
                    'confirm_apply' => self::stringProperty('Exact current lab name or id confirmation.', McpLimits::MAX_CONFIRM_BYTES),
                ], ['lab_id', 'revision', 'confirm_apply']),
                [self::class, 'toolProjectApply'],
            ),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(array<string, mixed>, McpContext): mixed $callback
     * @return array{name: string, group: string, mode: string, description: string, input: array<string, mixed>, annotations: ToolAnnotations, callback: callable(array<string, mixed>, McpContext): mixed}
     */
    private static function readTool(string $name, string $group, string $description, array $input, callable $callback): array
    {
        return self::toolSpec($name, $group, 'read', $description, $input, $callback, new ToolAnnotations(readOnlyHint: true));
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(array<string, mixed>, McpContext): mixed $callback
     * @return array{name: string, group: string, mode: string, description: string, input: array<string, mixed>, annotations: ToolAnnotations, callback: callable(array<string, mixed>, McpContext): mixed}
     */
    private static function writeTool(string $name, string $group, string $description, array $input, callable $callback): array
    {
        return self::toolSpec($name, $group, 'write', $description, $input, $callback, new ToolAnnotations(readOnlyHint: false, destructiveHint: false));
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(array<string, mixed>, McpContext): mixed $callback
     * @return array{name: string, group: string, mode: string, description: string, input: array<string, mixed>, annotations: ToolAnnotations, callback: callable(array<string, mixed>, McpContext): mixed}
     */
    private static function destructiveTool(string $name, string $group, string $description, array $input, callable $callback): array
    {
        return self::toolSpec($name, $group, 'destructive', $description, $input, $callback, new ToolAnnotations(readOnlyHint: false, destructiveHint: true));
    }

    /**
     * @param callable(array<string, mixed>, McpContext): mixed $callback
     * @param array<string, mixed> $input
     * @return array{name: string, group: string, mode: string, description: string, input: array<string, mixed>, annotations: ToolAnnotations, callback: callable(array<string, mixed>, McpContext): mixed}
     */
    private static function toolSpec(string $name, string $group, string $mode, string $description, array $input, callable $callback, ToolAnnotations $annotations): array
    {
        if (!str_contains(strtolower($description), 'token')) {
            $description .= $mode === 'read'
                ? ' Requires a read-scoped API token; existing user and lab read permissions apply.'
                : ' Requires a write-scoped API token; existing user and lab roles apply.';
        }
        return [
            'name' => $name,
            'group' => $group,
            'mode' => $mode,
            'description' => $description,
            'input' => $input,
            'annotations' => $annotations,
            'callback' => $callback,
        ];
    }

    /**
     * @return list<array{uri: string, name: string, description: string, mimeType: string, callback: callable(string, McpContext): string}>
     */
    private static function staticResources(): array
    {
        return [
            [
                'uri' => 'teralab://server/info',
                'name' => 'server_info',
                'description' => 'TeraLab MCP version, protocol revision, workflow features, limits and link impairment availability. No secrets or host paths.',
                'mimeType' => 'application/json',
                'callback' => [self::class, 'resourceServerInfo'],
            ],
            [
                'uri' => 'teralab://guides/lifecycle',
                'name' => 'lifecycle_guide',
                'description' => 'Stopped-lab apply, stop vs wipe, node readiness and synchronous timeout behavior.',
                'mimeType' => 'text/markdown',
                'callback' => [self::class, 'resourceLifecycleGuide'],
            ],
            [
                'uri' => 'teralab://guides/projects',
                'name' => 'projects_guide',
                'description' => 'Flat v2 project summary, explicit IDs, variables, allocations, per-file upload/no ZIP, validate/import/edit/apply workflow.',
                'mimeType' => 'text/markdown',
                'callback' => [self::class, 'resourceProjectsGuide'],
            ],
            [
                'uri' => 'teralab://guides/errors',
                'name' => 'errors_guide',
                'description' => 'Error categories, confirmation requirements and recovery behavior.',
                'mimeType' => 'text/markdown',
                'callback' => [self::class, 'resourceErrorsGuide'],
            ],
            [
                'uri' => 'teralab://templates',
                'name' => 'templates_catalog',
                'description' => 'Generated template catalogue from the existing REST template repository, without host paths or raw YAML.',
                'mimeType' => 'application/json',
                'callback' => [self::class, 'resourceTemplates'],
            ],
        ];
    }

    /**
     * @return list<array{uriTemplate: string, name: string, description: string, mimeType: string, callback: callable(string, array<string, string>, McpContext): string}>
     */
    private static function templateResources(): array
    {
        return [
            [
                'uriTemplate' => 'teralab://templates/{templateId}',
                'name' => 'template_detail',
                'description' => 'One template\'s structured properties and capabilities; authorized per read with no host paths.',
                'mimeType' => 'application/json',
                'callback' => [self::class, 'resourceTemplateDetail'],
            ],
            [
                'uriTemplate' => 'teralab://labs/{labId}/project',
                'name' => 'lab_project',
                'description' => 'Stored project manifest, file tree, revisions and staleness for one authorized lab.',
                'mimeType' => 'application/json',
                'callback' => [self::class, 'resourceLabProject'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Tool handlers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolListTemplates(array $arguments, McpContext $context): CallToolResult
    {
        $kind = McpValidation::string($arguments, 'kind', false, 32);
        if ($kind !== null && !in_array($kind, ['qemu', 'vpcs', 'iol', 'dynamips', 'docker'], true)) {
            throw new McpException('invalid_arguments', 'kind is not a supported template kind.', 422);
        }
        $query = McpValidation::string($arguments, 'query', false, 128);
        $limit = McpValidation::limit($arguments);
        $cursor = McpValidation::cursor($arguments);
        $response = $context->gateway->request('GET', '/api/v2/templates');
        $data = self::requireData($response, 'template catalogue');
        $rows = self::listData($data);
        $items = [];
        foreach ($rows as $template) {
            if (!is_array($template)) {
                continue;
            }
            $id = (string) ($template['id'] ?? '');
            $name = (string) ($template['name'] ?? '');
            $templateKind = (string) ($template['kind'] ?? '');
            if ($kind !== null && $templateKind !== $kind) {
                continue;
            }
            if ($query !== null && $query !== '' && stripos($id . ' ' . $name . ' ' . $templateKind, $query) === false) {
                continue;
            }
            $items[] = [
                'id' => $id,
                'name' => $name,
                'kind' => $templateKind,
                'defaults' => self::templateDefaults($template),
                'capabilities' => self::templateCapabilitySummary($templateKind),
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
        $page = Paginator::page($items, $limit, $cursor);

        return McpResponder::success(
            'Found ' . count($page['items']) . ' template' . (count($page['items']) === 1 ? '' : 's') . ($page['hasMore'] ? ' (more available).' : '.'),
            $page['items'],
            [],
            $page['cursor'],
            $page['hasMore'],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolGetTemplate(array $arguments, McpContext $context): CallToolResult
    {
        $id = McpValidation::requiredId($arguments, 'template_id');
        $response = $context->gateway->request('GET', '/api/v2/templates/{id}', ['id' => $id]);
        $template = self::requireDataArray($response, 'template');

        return McpResponder::success(
            'Template ' . $id . ' (' . (string) ($template['kind'] ?? 'unknown') . ').',
            self::templateDetail($template),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolListLabs(array $arguments, McpContext $context): CallToolResult
    {
        $query = McpValidation::string($arguments, 'query', false, 128);
        $tag = McpValidation::string($arguments, 'tag', false, 128);
        $limit = McpValidation::limit($arguments);
        $cursor = McpValidation::cursor($arguments);
        $response = $context->gateway->request('GET', '/api/v2/labs');
        $data = self::requireData($response, 'lab list');
        $rows = self::listData($data);
        $items = [];
        foreach ($rows as $lab) {
            if (!is_array($lab)) {
                continue;
            }
            if ($tag !== null && $tag !== '') {
                $tags = is_array($lab['tags'] ?? null) ? $lab['tags'] : [];
                if (!in_array($tag, $tags, true)) {
                    continue;
                }
            }
            if ($query !== null && $query !== '') {
                $haystack = (string) ($lab['id'] ?? '') . ' ' . (string) ($lab['name'] ?? '');
                if (stripos($haystack, $query) === false) {
                    continue;
                }
            }
            $items[] = [
                'id' => (string) ($lab['id'] ?? ''),
                'name' => (string) ($lab['name'] ?? ''),
                'revision' => (int) ($lab['revision'] ?? 0),
                'format' => (string) ($lab['format'] ?? 'legacy'),
                'yaml_kind' => $lab['yaml_kind'] ?? null,
                'composed' => ($lab['composed'] ?? false) === true,
                'running' => ($lab['running'] ?? false) === true,
                'running_nodes' => (int) ($lab['running_nodes'] ?? 0),
                'nodes' => (int) ($lab['nodes'] ?? 0),
                'networks' => (int) ($lab['networks'] ?? 0),
                'tags' => is_array($lab['tags'] ?? null) ? array_values(array_filter($lab['tags'], 'is_string')) : [],
                'updated_at' => $lab['updated_at'] ?? null,
                'warnings' => is_array($lab['warnings'] ?? null) ? $lab['warnings'] : [],
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));
        $page = Paginator::page($items, $limit, $cursor);

        return McpResponder::success(
            'Found ' . count($page['items']) . ' lab' . (count($page['items']) === 1 ? '' : 's') . ($page['hasMore'] ? ' (more available).' : '.'),
            $page['items'],
            [],
            $page['cursor'],
            $page['hasMore'],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolGetLab(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}', ['id' => $labId]);
        $lab = self::requireDataArray($response, 'lab');
        $project = null;
        try {
            $projectResponse = $context->gateway->request('GET', '/api/v2/labs/{id}/project', ['id' => $labId]);
            $projectData = $projectResponse->data();
            if (is_array($projectData)) {
                $project = self::projectSummary($projectData);
            }
        } catch (GatewayException $exception) {
            if ($exception->httpStatus !== 404) {
                throw $exception;
            }
        }
        $nodes = is_array($lab['node_list'] ?? null) ? $lab['node_list'] : [];
        $networks = is_array($lab['network_list'] ?? null) ? $lab['network_list'] : [];
        $compose = is_array($lab['extensions']['compose'] ?? null) ? $lab['extensions']['compose'] : [];
        $source = is_array($lab['extensions']['source'] ?? null) ? $lab['extensions']['source'] : [];
        $data = [
            'id' => (string) ($lab['id'] ?? $labId),
            'name' => (string) ($lab['name'] ?? ''),
            'author' => $lab['author'] ?? null,
            'description' => self::boundedString((string) ($lab['description'] ?? ''), McpLimits::MAX_DESCRIPTION_BYTES),
            'revision' => (int) ($lab['revision'] ?? 0),
            'format' => (string) ($lab['format'] ?? 'legacy'),
            'source' => [
                'format' => (string) ($lab['format'] ?? 'legacy'),
                'yaml_kind' => $compose !== []
                    ? 'composed'
                    : (($source['kind'] ?? null) === 'yaml' ? 'simple' : null),
                'composed' => $compose !== [],
                'project' => $project !== null,
            ],
            'tags' => is_array($lab['tags'] ?? null) ? $lab['tags'] : [],
            'created_at' => $lab['created_at'] ?? null,
            'updated_at' => $lab['updated_at'] ?? null,
            'warnings' => is_array($lab['warnings'] ?? null) ? $lab['warnings'] : [],
            'lock' => $lab['lock'] ?? null,
            'counts' => ['nodes' => count($nodes), 'networks' => count($networks)],
            'workflows' => [
                'topology_inspect' => true,
                'runtime_inspect' => true,
                'start' => true,
                'stop' => true,
                'wipe' => true,
                'project_upload' => true,
                'project_validate' => true,
                'project_import' => true,
                'project_apply' => true,
                'console' => false,
                'link_impairment' => false,
                'granular_topology_edit' => false,
            ],
            'project' => $project,
        ];

        return McpResponder::success(
            'Lab ' . $data['name'] . ' is at revision ' . $data['revision'] . ' with ' . $data['counts']['nodes'] . ' node(s) and ' . $data['counts']['networks'] . ' network(s).',
            $data,
            self::stringList($data['warnings']),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolDeleteLab(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $confirm = McpValidation::requiredString($arguments, 'confirm_name', McpLimits::MAX_CONFIRM_BYTES);
        $revision = McpValidation::integer($arguments, 'revision', false, 1);
        $lab = self::fetchLab($context, $labId);
        $name = (string) ($lab['name'] ?? '');
        McpValidation::confirm($arguments, 'confirm_name', $name, 'lab name');
        if ($revision !== null && $revision !== (int) ($lab['revision'] ?? 0)) {
            throw new McpException('stale_revision', 'The lab revision has changed.', 409, false, ['revision' => (int) ($lab['revision'] ?? 0)]);
        }
        $context->gateway->request('DELETE', '/api/v2/labs/{id}', ['id' => $labId]);

        return McpResponder::success(
            'Lab ' . $name . ' moved to the trash. It is not permanently purged.',
            ['lab_id' => $labId, 'name' => $name, 'deleted' => true, 'permanent' => false],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolStartLab(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/start', ['id' => $labId]);
        $data = self::sanitizeLifecycleData($response->data());
        $jobId = $response->jobId();
        $started = is_array($data['nodes'] ?? null) ? count($data['nodes']) : 0;

        return McpResponder::success(
            'Start requested for lab ' . $labId . '; ' . $started . ' node(s) started. The call is synchronous.',
            $data,
            [],
            null,
            false,
            [],
            self::operation($jobId, 'completed', false),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolStopLab(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/stop', ['id' => $labId]);
        $data = self::sanitizeLifecycleData($response->data());

        return McpResponder::success(
            'Stop requested for lab ' . $labId . '; running nodes were stopped. The call is synchronous.',
            $data,
            [],
            null,
            false,
            [],
            self::operation($response->jobId(), 'completed', false),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolWipeLab(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $lab = self::fetchLab($context, $labId);
        $name = (string) ($lab['name'] ?? '');
        McpValidation::confirm($arguments, 'confirm_name', $name, 'lab name');
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/wipe', ['id' => $labId]);
        $data = self::sanitizeLifecycleData($response->data());

        return McpResponder::success(
            'Wipe requested for lab ' . $name . '; runtime state was erased while definitions and snapshots remain.',
            $data,
            [],
            null,
            false,
            [],
            self::operation($response->jobId(), 'completed', false),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolGetLabTopology(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $includeConfig = McpValidation::boolean($arguments, 'include_config', false);
        $limit = McpValidation::limit($arguments);
        $cursor = McpValidation::cursor($arguments);
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}', ['id' => $labId]);
        $lab = self::requireDataArray($response, 'lab');
        $nodes = is_array($lab['node_list'] ?? null) ? $lab['node_list'] : [];
        $networks = is_array($lab['network_list'] ?? null) ? $lab['network_list'] : [];
        $entries = [];
        $nodeNames = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $nodeId = (string) ($node['id'] ?? '');
            $nodeName = (string) ($node['name'] ?? $nodeId);
            $nodeNames[$nodeId] = $nodeName;
            $interfaces = [];
            foreach (($node['interfaces'] ?? []) as $interface) {
                if (!is_array($interface)) {
                    continue;
                }
                $interfaces[] = [
                    'id' => (string) ($interface['id'] ?? ''),
                    'name' => (string) ($interface['name'] ?? ''),
                    'network_id' => (string) ($interface['network_id'] ?? ''),
                ];
            }
            $entry = [
                'kind' => 'node',
                'id' => $nodeId,
                'name' => $nodeName,
                'type' => (string) ($node['type'] ?? ''),
                'template' => $node['template'] ?? null,
                'interfaces' => $interfaces,
            ];
            if ($includeConfig) {
                $config = is_string($node['config'] ?? null) ? $node['config'] : '';
                if (strlen($config) > McpLimits::MAX_CONFIG_BYTES) {
                    $slice = McpResponder::sliceBytes($config, 0, McpLimits::MAX_CONFIG_BYTES);
                    $entry['config'] = $slice['text'];
                    $entry['config_truncated'] = true;
                    $entry['config_original_bytes'] = $slice['originalBytes'];
                } else {
                    $entry['config'] = $config;
                    $entry['config_truncated'] = false;
                }
            }
            $entries[] = $entry;
        }
        foreach ($networks as $network) {
            if (!is_array($network)) {
                continue;
            }
            $entries[] = [
                'kind' => 'network',
                'id' => (string) ($network['id'] ?? ''),
                'name' => (string) ($network['name'] ?? ''),
                'type' => (string) ($network['type'] ?? ''),
                'uplink' => $network['uplink'] ?? null,
            ];
        }
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $nodeId = (string) ($node['id'] ?? '');
            foreach (($node['interfaces'] ?? []) as $interface) {
                if (!is_array($interface)) {
                    continue;
                }
                $networkId = (string) ($interface['network_id'] ?? '');
                if ($networkId === '') {
                    continue;
                }
                $entries[] = [
                    'kind' => 'link',
                    'network_id' => $networkId,
                    'node_id' => $nodeId,
                    'node_name' => $nodeNames[$nodeId] ?? $nodeId,
                    'interface_id' => (string) ($interface['id'] ?? ''),
                    'interface_name' => (string) ($interface['name'] ?? ''),
                ];
            }
        }
        $total = count($entries);
        $page = Paginator::page($entries, $limit, $cursor);
        $grouped = ['nodes' => [], 'networks' => [], 'links' => []];
        foreach ($page['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = (string) ($item['kind'] ?? '');
            if (in_array($kind, ['node', 'network', 'link'], true)) {
                $grouped[$kind === 'node' ? 'nodes' : ($kind === 'network' ? 'networks' : 'links')][] = $item;
            }
        }
        $data = [
            'lab_id' => (string) ($lab['id'] ?? $labId),
            'revision' => (int) ($lab['revision'] ?? 0),
            'nodes' => $grouped['nodes'],
            'networks' => $grouped['networks'],
            'links' => $grouped['links'],
            'counts' => [
                'nodes' => count($nodes),
                'networks' => count($networks),
                'links' => count(array_filter($entries, static fn (array $entry): bool => $entry['kind'] === 'link')),
                'entries' => $total,
            ],
        ];

        return McpResponder::success(
            'Topology for lab ' . $labId . ': ' . count($nodes) . ' node(s), ' . count($networks) . ' network(s).',
            $data,
            [],
            $page['cursor'],
            $page['hasMore'],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolGetLabRuntime(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}/nodes', ['id' => $labId]);
        $data = self::requireDataArray($response, 'lab runtime');
        $rows = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
        $nodes = [];
        $running = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $state = (string) ($row['state'] ?? 'unknown');
            if ($state === 'running') {
                $running++;
            }
            $nodes[] = [
                'node_id' => (string) ($row['node_id'] ?? ''),
                'name' => (string) ($row['name'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'state' => $state,
                'ready' => ($row['ready'] ?? false) === true,
                'last_activity' => $row['last_activity'] ?? null,
                'usage' => self::sanitizeUsage($row['usage'] ?? null),
                'warnings' => is_array($row['warnings'] ?? null) ? self::stringList($row['warnings']) : [],
            ];
        }

        return McpResponder::success(
            'Lab ' . $labId . ' has ' . count($nodes) . ' node(s); ' . $running . ' running.',
            ['lab_id' => (string) ($data['lab_id'] ?? $labId), 'nodes' => $nodes],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolGetNodeStatus(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $nodeId = McpValidation::requiredId($arguments, 'node_id');
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}/nodes/{node}/status', ['id' => $labId, 'node' => $nodeId]);
        $raw = self::requireDataArray($response, 'node status');
        $status = [
            'lab_id' => $labId,
            'node_id' => $nodeId,
            'state' => (string) ($raw['state'] ?? 'unknown'),
            'ready' => ($raw['ready'] ?? false) === true,
            'last_activity' => $raw['last_activity'] ?? null,
        ];
        foreach (['usage', 'error', 'error_code', 'message', 'warnings', 'progress'] as $key) {
            if (array_key_exists($key, $raw)) {
                $status[$key] = $key === 'usage' ? self::sanitizeUsage($raw[$key]) : self::sanitizeValue($raw[$key]);
            }
        }

        return McpResponder::success(
            'Node ' . $nodeId . ' in lab ' . $labId . ' is ' . $status['state'] . ($status['ready'] ? ' and ready.' : '.'),
            $status,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolStartNode(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $nodeId = McpValidation::requiredId($arguments, 'node_id');
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/nodes/{node}/start', ['id' => $labId, 'node' => $nodeId]);
        $data = self::sanitizeLifecycleData($response->data());

        return McpResponder::success(
            'Start requested for node ' . $nodeId . ' in lab ' . $labId . '. Readiness may lag the request.',
            $data,
            [],
            null,
            false,
            [],
            self::operation($response->jobId(), 'completed', false),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolStopNode(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $nodeId = McpValidation::requiredId($arguments, 'node_id');
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/nodes/{node}/stop', ['id' => $labId, 'node' => $nodeId]);
        $data = self::sanitizeLifecycleData($response->data());

        return McpResponder::success(
            'Stop requested for node ' . $nodeId . ' in lab ' . $labId . '.',
            $data,
            [],
            null,
            false,
            [],
            self::operation($response->jobId(), 'completed', false),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolWipeNode(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $nodeId = McpValidation::requiredId($arguments, 'node_id');
        $lab = self::fetchLab($context, $labId);
        $node = self::findNode($lab, $nodeId);
        if ($node === null) {
            throw new McpException('not_found', 'Node not found.', 404);
        }
        $name = (string) ($node['name'] ?? $nodeId);
        $confirm = McpValidation::string($arguments, 'confirm_node', true, McpLimits::MAX_CONFIRM_BYTES);
        if ($confirm !== $name && $confirm !== $nodeId) {
            throw new McpException('confirmation_mismatch', 'The confirm_node value does not match the current node name or id.', 422, false, ['field' => 'confirm_node']);
        }
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/nodes/{node}/wipe', ['id' => $labId, 'node' => $nodeId]);
        $data = self::sanitizeLifecycleData($response->data());

        return McpResponder::success(
            'Wipe requested for node ' . $name . ' in lab ' . $labId . '.',
            $data,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolGetJob(array $arguments, McpContext $context): CallToolResult
    {
        $jobId = McpValidation::requiredId($arguments, 'job_id');
        $response = $context->gateway->request('GET', '/api/v2/jobs/{id}', ['id' => $jobId]);
        $job = self::requireDataArray($response, 'job');
        $data = [
            'id' => (string) ($job['id'] ?? $jobId),
            'type' => (string) ($job['type'] ?? ''),
            'state' => (string) ($job['state'] ?? ''),
            'progress' => (int) ($job['progress'] ?? 0),
            'result' => self::sanitizeValue($job['result'] ?? null),
            'error' => is_string($job['error'] ?? null) ? $job['error'] : null,
            'created_at' => $job['created_at'] ?? null,
            'started_at' => $job['started_at'] ?? null,
            'finished_at' => $job['finished_at'] ?? null,
        ];

        return McpResponder::success(
            'Job ' . $data['id'] . ' is ' . $data['state'] . '. Synchronous operations are already complete; this record is not a background progress source.',
            $data,
            [],
            null,
            false,
            [],
            self::operation($data['id'], $data['state'], false),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectUploadBegin(array $arguments, McpContext $context): CallToolResult
    {
        $label = McpValidation::string($arguments, 'label', false, 128);
        $response = $context->gateway->request('POST', '/api/v2/project-uploads');
        $data = self::requireDataArray($response, 'project upload');
        $uploadId = (string) ($data['id'] ?? '');
        if ($uploadId === '') {
            throw new McpException('internal_error', 'The upload session response is incomplete.', 502);
        }
        $result = [
            'upload_id' => $uploadId,
            'completed' => ($data['completed'] ?? false) === true,
            'expires_at' => $data['expires_at'] ?? null,
            'expiresAt' => $data['expiresAt'] ?? null,
            'created_at' => $data['created_at'] ?? null,
            'limits' => is_array($data['limits'] ?? null) ? $data['limits'] : [],
        ];
        if ($label !== null && $label !== '') {
            $result['label'] = $label;
        }

        return McpResponder::success(
            'Upload session ' . $uploadId . ' created. Upload one file per call, then complete the session.',
            $result,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectUploadFile(array $arguments, McpContext $context): CallToolResult
    {
        $uploadId = McpValidation::requiredId($arguments, 'upload_id');
        $path = McpValidation::projectPath($arguments);
        $content = McpValidation::requiredString($arguments, 'content', McpLimits::MAX_READ_BYTES);
        if (strlen($content) > $context->config->mcpMaxFileBytes) {
            throw new McpException(
                'file_too_large',
                'The project file exceeds the MCP per-file cap of ' . $context->config->mcpMaxFileBytes . ' bytes.',
                413,
                false,
                ['limit_bytes' => $context->config->mcpMaxFileBytes, 'actual_bytes' => strlen($content)],
            );
        }
        if (preg_match('//u', $content) !== 1) {
            throw new McpException('invalid_arguments', 'content must be valid UTF-8.', 422);
        }
        $sha = McpValidation::sha256($arguments);
        $headers = ['Content-Type' => 'application/octet-stream'];
        if ($sha !== null) {
            $headers['X-Content-SHA256'] = $sha;
        }
        $response = $context->gateway->request(
            'PUT',
            '/api/v2/project-uploads/{id}/files',
            ['id' => $uploadId],
            ['path' => $path],
            $content,
            $headers,
        );
        $data = self::requireDataArray($response, 'uploaded file');

        return McpResponder::success(
            'Stored ' . $path . ' (' . (int) ($data['bytes'] ?? strlen($content)) . ' bytes).',
            [
                'upload_id' => $uploadId,
                'path' => (string) ($data['path'] ?? $path),
                'sha256' => (string) ($data['sha256'] ?? hash('sha256', $content)),
                'bytes' => (int) ($data['bytes'] ?? strlen($content)),
                'file_count' => $data['file_count'] ?? null,
                'total_bytes' => $data['total_bytes'] ?? null,
                'idempotent' => ($data['idempotent'] ?? false) === true,
            ],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectUploadComplete(array $arguments, McpContext $context): CallToolResult
    {
        $uploadId = McpValidation::requiredId($arguments, 'upload_id');
        $response = $context->gateway->request('POST', '/api/v2/project-uploads/{id}/complete', ['id' => $uploadId]);
        $data = self::requireDataArray($response, 'completed upload');

        return McpResponder::success(
            'Upload session ' . $uploadId . ' is complete and frozen with ' . (int) ($data['file_count'] ?? 0) . ' file(s).',
            [
                'upload_id' => $uploadId,
                'completed' => ($data['completed'] ?? true) === true,
                'frozen' => ($data['frozen'] ?? true) === true,
                'file_count' => (int) ($data['file_count'] ?? 0),
                'bytes' => (int) ($data['bytes'] ?? 0),
                'files' => is_array($data['files'] ?? null) ? $data['files'] : [],
                'rootCandidates' => is_array($data['rootCandidates'] ?? null) ? $data['rootCandidates'] : [],
                'manifest_hash' => $data['manifest_hash'] ?? null,
            ],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectUploadAbort(array $arguments, McpContext $context): CallToolResult
    {
        $uploadId = McpValidation::requiredId($arguments, 'upload_id');
        $context->gateway->request('DELETE', '/api/v2/project-uploads/{id}', ['id' => $uploadId]);

        return McpResponder::success(
            'Upload session ' . $uploadId . ' aborted and deleted.',
            ['upload_id' => $uploadId, 'deleted' => true],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectValidate(array $arguments, McpContext $context): CallToolResult
    {
        $uploadId = McpValidation::id($arguments, 'upload_id', false);
        $labId = McpValidation::id($arguments, 'lab_id', false);
        $projectRevision = McpValidation::integer($arguments, 'project_revision', false, 1);
        $includeResolved = McpValidation::boolean($arguments, 'include_resolved', false);
        $hasUpload = $uploadId !== null;
        $hasSaved = $labId !== null || $projectRevision !== null;
        if ($hasUpload && $hasSaved) {
            throw new McpException('invalid_arguments', 'Provide exactly one of upload_id or lab_id+project_revision.', 422);
        }
        if (!$hasUpload && (!$hasSaved || $labId === null || $projectRevision === null)) {
            throw new McpException('invalid_arguments', 'Provide exactly one of upload_id or lab_id+project_revision.', 422);
        }
        $body = ['includeResolved' => $includeResolved];
        if ($uploadId !== null) {
            $body['uploadId'] = $uploadId;
        } else {
            $body['labId'] = $labId;
            $body['projectRevision'] = $projectRevision;
        }
        $response = $context->gateway->request('POST', '/api/v2/projects/plan', [], [], $body);
        $data = self::requireDataArray($response, 'project plan');
        $warnings = [];
        if ($includeResolved) {
            $data = self::boundResolved($data, $warnings);
        }
        $valid = ($data['valid'] ?? false) === true;
        $counts = is_array($data['counts'] ?? null) ? $data['counts'] : [];
        $diagnostics = is_array($data['diagnostics'] ?? null) ? $data['diagnostics'] : [];

        return McpResponder::success(
            ($valid ? 'Project is valid' : 'Project has validation errors')
                . ': ' . (int) ($counts['nodes'] ?? 0) . ' node(s), '
                . (int) ($counts['networks'] ?? 0) . ' network(s), '
                . (int) ($counts['links'] ?? 0) . ' link(s); '
                . count($diagnostics) . ' diagnostic(s).',
            $data,
            $warnings,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectImport(array $arguments, McpContext $context): CallToolResult
    {
        $uploadId = McpValidation::requiredId($arguments, 'upload_id');
        $root = McpValidation::string($arguments, 'root', false, McpLimits::MAX_PATH_BYTES);
        $body = ['uploadId' => $uploadId];
        if ($root !== null && $root !== '') {
            $body['root'] = $root;
        }
        $response = $context->gateway->request('POST', '/api/v2/labs/import', [], [], $body);
        $lab = self::requireDataArray($response, 'imported lab');
        $labId = (string) ($lab['id'] ?? '');
        if ($labId === '') {
            throw new McpException('internal_error', 'The import response has no lab id.', 502);
        }
        $warnings = $response->warnings();
        if (is_array($lab['warnings'] ?? null)) {
            foreach ($lab['warnings'] as $warning) {
                if (is_string($warning)) {
                    $warnings[] = $warning;
                }
            }
        }
        $composition = self::fetchComposition($context, $labId);
        $data = [
            'lab_id' => $labId,
            'name' => (string) ($lab['name'] ?? ''),
            'revision' => (int) ($lab['revision'] ?? 0),
            'format' => (string) ($lab['format'] ?? ''),
            'allocations' => is_array($composition['allocations'] ?? null) ? $composition['allocations'] : [],
        ];

        return McpResponder::success(
            'Lab ' . $data['name'] . ' (' . $labId . ') imported at revision ' . $data['revision'] . '.',
            $data,
            array_values(array_unique($warnings)),
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectGet(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}/project', ['id' => $labId]);
        $data = self::requireDataArray($response, 'stored project');
        $summary = self::projectSummary($data);

        return McpResponder::success(
            'Stored project for lab ' . $labId . ' is at revision ' . (int) $summary['projectRevision'] . ' with ' . count($summary['files']) . ' file(s).',
            $summary,
            [],
            null,
            false,
            [],
            null,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectReadFile(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $path = McpValidation::projectPath($arguments);
        $byteOffset = McpValidation::integer($arguments, 'byte_offset', false, 0);
        $byteLimit = McpValidation::integer($arguments, 'byte_limit', false, 1, McpLimits::MAX_READ_BYTES);
        $lineStart = McpValidation::integer($arguments, 'line_start', false, 1);
        $lineEnd = McpValidation::integer($arguments, 'line_end', false, 1);
        $lineByteOffset = McpValidation::integer($arguments, 'line_byte_offset', false, 0);
        if (($lineStart !== null || $lineEnd !== null || $lineByteOffset !== null)
            && ($byteOffset !== null || $byteLimit !== null)
        ) {
            throw new McpException('invalid_arguments', 'Use either a byte range or a line range, not both.', 422);
        }
        if ($lineByteOffset !== null && $lineStart === null && $lineEnd === null) {
            throw new McpException('invalid_arguments', 'line_byte_offset requires a line range.', 422);
        }
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}/project/files', ['id' => $labId], ['path' => $path]);
        $file = self::requireDataArray($response, 'project file');
        $content = (string) ($file['content'] ?? '');
        $originalBytes = strlen($content);
        $sha = (string) ($file['sha256'] ?? hash('sha256', $content));
        $data = [
            'lab_id' => $labId,
            'path' => (string) ($file['path'] ?? $path),
            'sha256' => $sha,
            'bytes' => (int) ($file['bytes'] ?? $originalBytes),
            'projectRevision' => (int) ($file['projectRevision'] ?? 0),
            'root' => $file['root'] ?? null,
        ];
        if ($lineStart !== null || $lineEnd !== null || $lineByteOffset !== null) {
            $lines = explode("\n", $content);
            $totalLines = count($lines);
            $start = max(1, $lineStart ?? 1);
            $end = min($totalLines, $lineEnd ?? $totalLines);
            if ($start > $totalLines || $end < $start) {
                throw new McpException('invalid_arguments', 'line range is outside the file.', 422);
            }
            $lineOffset = $lineByteOffset ?? 0;
            $firstLine = $lines[$start - 1] ?? '';
            if ($lineOffset > strlen($firstLine)) {
                throw new McpException('invalid_arguments', 'line_byte_offset is outside the first selected line.', 422);
            }
            if ($lineOffset > 0 && preg_match('//u', substr($firstLine, $lineOffset)) !== 1) {
                throw new McpException('invalid_arguments', 'line_byte_offset must be on a UTF-8 character boundary.', 422);
            }
            $selected = array_slice($lines, $start - 1, $end - $start + 1);
            if ($lineOffset > 0) {
                $selected[0] = substr($selected[0], $lineOffset);
            }
            $text = implode("\n", $selected);
            $slice = McpResponder::sliceBytes($text, 0, McpLimits::MAX_READ_BYTES);
            $continuation = $slice['truncated']
                ? self::lineRangeContinuation($lines, $start, $end, $lineOffset, $slice['returnedBytes'])
                : null;
            $data['content'] = $slice['text'];
            $data['truncation'] = [
                'truncated' => $slice['truncated'],
                'originalBytes' => $originalBytes,
                'returnedBytes' => $slice['returnedBytes'],
                'totalLines' => $totalLines,
                'lineStart' => $start,
                'lineEnd' => $end,
                'nextLine' => $continuation['line'] ?? null,
                'nextLineByteOffset' => $continuation['byteOffset'] ?? null,
            ];
        } else {
            $offset = $byteOffset ?? 0;
            $limit = $byteLimit ?? McpLimits::DEFAULT_READ_BYTES;
            $slice = McpResponder::sliceBytes($content, $offset, $limit);
            $data['content'] = $slice['text'];
            $next = $offset + $slice['returnedBytes'];
            $data['truncation'] = [
                'truncated' => $slice['truncated'],
                'originalBytes' => $originalBytes,
                'returnedBytes' => $slice['returnedBytes'],
                'byteOffset' => $offset,
                'byteLimit' => $limit,
                'nextByteOffset' => $slice['truncated'] && $next < $originalBytes ? $next : null,
            ];
        }

        return McpResponder::success(
            'Read ' . $path . ' (' . $data['truncation']['returnedBytes'] . ' of ' . $originalBytes . ' bytes).',
            $data,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectSaveFile(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $path = McpValidation::projectPath($arguments);
        $content = McpValidation::requiredString($arguments, 'content', McpLimits::MAX_READ_BYTES);
        if (strlen($content) > $context->config->mcpMaxFileBytes) {
            throw new McpException('file_too_large', 'The project file exceeds the MCP per-file cap of ' . $context->config->mcpMaxFileBytes . ' bytes.', 413);
        }
        if (preg_match('//u', $content) !== 1) {
            throw new McpException('invalid_arguments', 'content must be valid UTF-8.', 422);
        }
        $revision = McpValidation::requiredInteger($arguments, 'project_revision', 1);
        $response = $context->gateway->request(
            'PUT',
            '/api/v2/labs/{id}/project/files',
            ['id' => $labId],
            ['path' => $path],
            ['content' => $content, 'projectRevision' => $revision],
        );
        $data = self::requireDataArray($response, 'saved project file');
        $summary = self::projectSummary($data);

        return McpResponder::success(
            'Saved draft path ' . $path . ' at project revision ' . (int) $summary['projectRevision'] . '. The lab was not compiled.',
            [
                'lab_id' => $labId,
                'path' => $path,
                'projectRevision' => (int) $summary['projectRevision'],
                'projectHash' => (string) $summary['projectHash'],
                'file' => is_array($data['file'] ?? null) ? $data['file'] : null,
                'staleness' => $summary['staleness'],
            ],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectDeleteFile(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $path = McpValidation::projectPath($arguments);
        McpValidation::confirm($arguments, 'confirm_path', $path, 'path');
        $revision = McpValidation::requiredInteger($arguments, 'project_revision', 1);
        $response = $context->gateway->request(
            'DELETE',
            '/api/v2/labs/{id}/project/files',
            ['id' => $labId],
            ['path' => $path],
            ['projectRevision' => $revision],
        );
        $data = self::requireDataArray($response, 'deleted project file');
        $summary = self::projectSummary($data);

        return McpResponder::success(
            'Deleted draft path ' . $path . '; project revision is now ' . (int) $summary['projectRevision'] . '.',
            [
                'lab_id' => $labId,
                'path' => $path,
                'deleted' => true,
                'projectRevision' => (int) $summary['projectRevision'],
                'projectHash' => (string) $summary['projectHash'],
                'staleness' => $summary['staleness'],
            ],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectReplace(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $uploadId = McpValidation::requiredId($arguments, 'upload_id');
        $revision = McpValidation::requiredInteger($arguments, 'project_revision', 1);
        $lab = self::fetchLab($context, $labId);
        self::confirmLab($arguments, 'confirm_replace', $lab);
        $response = $context->gateway->request(
            'POST',
            '/api/v2/labs/{id}/project/replace',
            ['id' => $labId],
            [],
            ['uploadId' => $uploadId, 'projectRevision' => $revision],
        );
        $data = self::requireDataArray($response, 'replaced project');
        $summary = self::projectSummary($data);

        return McpResponder::success(
            'Replaced the working copy of lab ' . $labId . ' at project revision ' . (int) $summary['projectRevision'] . '. The lab was not compiled.',
            [
                'lab_id' => $labId,
                'projectRevision' => (int) $summary['projectRevision'],
                'projectHash' => (string) $summary['projectHash'],
                'root' => $summary['root'],
                'files' => $summary['files'],
                'fileTree' => $summary['fileTree'],
                'staleness' => $summary['staleness'],
            ],
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function toolProjectApply(array $arguments, McpContext $context): CallToolResult
    {
        $labId = McpValidation::requiredId($arguments, 'lab_id');
        $revision = McpValidation::requiredInteger($arguments, 'revision', 1);
        $projectRevision = McpValidation::integer($arguments, 'project_revision', false, 1);
        $uploadId = McpValidation::id($arguments, 'upload_id', false);
        if (($projectRevision === null) === ($uploadId === null)) {
            throw new McpException('invalid_arguments', 'Provide exactly one of project_revision or upload_id.', 422);
        }
        $lab = self::fetchLab($context, $labId);
        self::confirmLab($arguments, 'confirm_apply', $lab);
        $body = ['revision' => $revision];
        if ($projectRevision !== null) {
            $body['projectRevision'] = $projectRevision;
        } else {
            $body['uploadId'] = $uploadId;
        }
        $response = $context->gateway->request('POST', '/api/v2/labs/{id}/apply', ['id' => $labId], [], $body);
        $applied = self::requireDataArray($response, 'applied lab');
        $warnings = $response->warnings();
        if (is_array($applied['warnings'] ?? null)) {
            foreach ($applied['warnings'] as $warning) {
                if (is_string($warning)) {
                    $warnings[] = $warning;
                }
            }
        }
        $labRevision = is_int($applied['revision'] ?? null) ? $applied['revision'] : null;
        $composition = self::fetchComposition($context, $labId);
        $data = [
            'lab_id' => $labId,
            'revision' => $labRevision,
            'projectRevision' => $composition['project_revision'] ?? $composition['projectRevision'] ?? null,
            'projectHash' => $composition['project_hash'] ?? $composition['projectHash'] ?? null,
            'allocations' => is_array($composition['allocations'] ?? null) ? $composition['allocations'] : [],
            'warnings' => array_values(array_unique($warnings)),
        ];

        return McpResponder::success(
            'Applied project snapshot to lab ' . $labId . ($labRevision !== null ? ' at lab revision ' . $labRevision : '') . '.',
            $data,
            $data['warnings'],
        );
    }

    // ------------------------------------------------------------------
    // Resource handlers
    // ------------------------------------------------------------------

    public static function resourceServerInfo(string $uri, McpContext $context): string
    {
        $info = [
            'name' => 'TeraLab',
            'version' => $context->config->version(),
            'mcpProtocolVersion' => McpLimits::PROTOCOL_VERSION,
            'transport' => 'streamable-http-json',
            'authentication' => 'bearer-api-token',
            'features' => [
                'labs' => true,
                'templates' => true,
                'runtime' => true,
                'projects' => true,
                'linkImpairment' => false,
                'granularTopology' => false,
                'console' => false,
                'oauth' => false,
                'asyncOperations' => false,
            ],
            'limits' => [
                'pageLimitMax' => McpLimits::MAX_PAGE_LIMIT,
                'maxFileBytes' => $context->config->mcpMaxFileBytes,
                'maxBodyBytes' => $context->config->mcpMaxBodyBytes,
                'maxResponseBytes' => McpLimits::MAX_RESPONSE_BYTES,
                'maxResolvedBytes' => McpLimits::MAX_RESOLVED_BYTES,
            ],
            'linkImpairmentAvailable' => false,
            'guideResources' => [
                'teralab://guides/lifecycle',
                'teralab://guides/projects',
                'teralab://guides/errors',
            ],
        ];

        return json_encode($info, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function resourceLifecycleGuide(string $uri, McpContext $context): string
    {
        return <<<'MD'
# TeraLab lifecycle guide

- Applying a project requires the lab to be stopped. Stop the lab before `project_apply`.
- Stop releases running node processes; wipe erases runtime state while keeping definitions and snapshots.
- `start_lab` and `start_node` call the engine synchronously and may take time. A returned job id is a record of a completed call, not a background queue handle; do not poll for progress. Inspect runtime state after a timeout rather than retrying a mutation blindly.
- Destructive calls require exact confirmation arguments generated from trusted server state: `confirm_name` for a lab, `confirm_node` for a node, `confirm_path` for a file, and `confirm_replace`/`confirm_apply` for the lab working copy.
- Read-only tools require a token with the `read` scope; mutations require `write`, and the existing user and per-lab roles still apply.
MD;
    }

    public static function resourceProjectsGuide(string $uri, McpContext $context): string
    {
        return <<<'MD'
# TeraLab projects guide

Projects are flat `teralab.io/v2` Lab/Topology source trees stored with the lab. There is no ZIP/archive upload.

1. `project_upload_begin`, then one `project_upload_file` per logical path, then `project_upload_complete`.
2. `project_validate` checks the immutable snapshot without writing a lab. Resolved output is summary-first; request `include_resolved` only when needed and respect truncation metadata.
3. `project_import` creates the lab and stores its working copy.
4. `project_get`, `project_read_file`, `project_save_file`, `project_delete_file` and `project_replace` manage saved drafts with optimistic `projectRevision` checks.
5. Stop the lab, then `project_apply` with an exact `projectRevision` or a completed upload id and the expected lab `revision`.

Variables, explicit IDs, allocations, template policy and stopped-lab rules are owned by the REST API and surfaced as structured errors. Use `project_get`/`project_read_file` instead of dumping every resolved file into context.
MD;
    }

    public static function resourceErrorsGuide(string $uri, McpContext $context): string
    {
        return <<<'MD'
# TeraLab MCP error guide

- Protocol errors are JSON-RPC errors: malformed JSON, unknown methods, invalid tool names and `MCP-Protocol-Version`/`Mcp-Method`/`Mcp-Name` header mismatches.
- Tool/domain failures use `isError: true` with a JSON envelope containing `error.code`, `message`, `http_status`, `retryable`, `details` and suggested `actions`.
- `invalid_arguments` means the request shape or bounds need correction; inspect the tool input schema.
- `confirmation_mismatch` means a destructive confirmation does not match current server state.
- `lab_must_be_stopped` means stop the lab before `project_apply`.
- `conflict` (HTTP 409) on project edits or apply means the lab/project revision is stale; re-read `project_get` or `get_lab` and retry deliberately.
- `rate_limited` means wait for the retry window; retrying immediately will not help.
- Synchronous timeouts leave the outcome unknown: inspect lab/node state before deciding whether to retry.
MD;
    }

    public static function resourceTemplates(string $uri, McpContext $context): string
    {
        $response = $context->gateway->request('GET', '/api/v2/templates');
        $data = self::requireData($response, 'template catalogue');
        $rows = self::listData($data);
        $items = [];
        foreach ($rows as $template) {
            if (!is_array($template)) {
                continue;
            }
            $items[] = [
                'id' => (string) ($template['id'] ?? ''),
                'name' => (string) ($template['name'] ?? ''),
                'kind' => (string) ($template['kind'] ?? ''),
                'defaults' => self::templateDefaults($template),
                'capabilities' => self::templateCapabilitySummary((string) ($template['kind'] ?? '')),
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));

        return json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, string> $variables
     */
    public static function resourceTemplateDetail(string $uri, array $variables, McpContext $context): string
    {
        $templateId = $variables['templateId'] ?? '';
        if ($templateId === '' || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $templateId) === 1) {
            throw new McpException('not_found', 'Template not found.', 404);
        }
        $response = $context->gateway->request('GET', '/api/v2/templates/{id}', ['id' => $templateId]);
        $template = self::requireDataArray($response, 'template');

        return json_encode(self::templateDetail($template), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, string> $variables
     */
    public static function resourceLabProject(string $uri, array $variables, McpContext $context): string
    {
        $labId = $variables['labId'] ?? '';
        if ($labId === '' || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $labId) === 1) {
            throw new McpException('not_found', 'Lab project not found.', 404);
        }
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}/project', ['id' => $labId]);
        $data = self::requireDataArray($response, 'stored project');

        return json_encode(self::projectSummary($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringProperty(string $description, ?int $maxLength = null): array
    {
        $property = ['type' => 'string', 'description' => $description];
        if ($maxLength !== null) {
            $property['maxLength'] = $maxLength;
        }

        return $property;
    }

    /**
     * @return array<string, mixed>
     */
    private static function idProperty(string $description): array
    {
        return [
            'type' => 'string',
            'description' => $description,
            'minLength' => 1,
            'maxLength' => McpLimits::MAX_ID_BYTES,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function intProperty(string $description, ?int $minimum = null, ?int $maximum = null): array
    {
        $property = ['type' => 'integer', 'description' => $description];
        if ($minimum !== null) {
            $property['minimum'] = $minimum;
        }
        if ($maximum !== null) {
            $property['maximum'] = $maximum;
        }

        return $property;
    }

    /**
     * @return array<string, mixed>
     */
    private static function boolProperty(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function enumProperty(array $values): array
    {
        return ['type' => 'string', 'enum' => $values];
    }

    private static function requireData(GatewayResponse $response, string $label): mixed
    {
        if (!array_key_exists('data', $response->body)) {
            throw new McpException('invalid_api_response', 'The API returned no ' . $label . '.', 502);
        }

        return $response->body['data'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function requireDataArray(GatewayResponse $response, string $label): array
    {
        $data = self::requireData($response, $label);
        if (!is_array($data)) {
            throw new McpException('invalid_api_response', 'The API returned an invalid ' . $label . '.', 502);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return list<mixed>
     */
    private static function listData(mixed $data): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new McpException('invalid_api_response', 'The API returned an invalid list.', 502);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fetchLab(McpContext $context, string $labId): array
    {
        $response = $context->gateway->request('GET', '/api/v2/labs/{id}', ['id' => $labId]);

        return self::requireDataArray($response, 'lab');
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $lab
     */
    private static function confirmLab(array $arguments, string $key, array $lab): void
    {
        $name = (string) ($lab['name'] ?? '');
        $labId = (string) ($lab['id'] ?? '');
        $value = McpValidation::string($arguments, $key, true, McpLimits::MAX_CONFIRM_BYTES);
        if ($value !== $name && ($labId === '' || $value !== $labId)) {
            throw new McpException(
                'confirmation_mismatch',
                'The ' . $key . ' value does not match the current lab name or id.',
                422,
                false,
                ['field' => $key],
            );
        }
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, mixed>|null
     */
    private static function findNode(array $lab, string $nodeId): ?array
    {
        $nodes = is_array($lab['node_list'] ?? null) ? $lab['node_list'] : [];
        foreach ($nodes as $node) {
            if (is_array($node) && (string) ($node['id'] ?? '') === $nodeId) {
                return $node;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function operation(?string $jobId, string $state, bool $pollable): array
    {
        return [
            'job_id' => $jobId,
            'state' => $state,
            'pollable' => $pollable,
            'synchronous' => !$pollable,
        ];
    }

    /**
     * @param array<string, mixed> $template
     * @return array<string, mixed>
     */
    private static function templateDefaults(array $template): array
    {
        $defaults = is_array($template['defaults'] ?? null) ? $template['defaults'] : [];
        $out = [];
        foreach (['cpu', 'ram', 'ethernet', 'serial', 'console'] as $key) {
            if (array_key_exists($key, $defaults) && (is_int($defaults[$key]) || is_string($defaults[$key]))) {
                $out[$key] = $defaults[$key];
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private static function templateCapabilitySummary(string $kind): array
    {
        return match ($kind) {
            'qemu' => [
                'engine' => 'qemu',
                'interfaces' => ['ethernet', 'serial'],
                'features' => ['cpu', 'ram', 'disks', 'startup_config', 'readiness'],
                'summary' => 'Full VM engine; image/disk options depend on the template.',
            ],
            'vpcs' => [
                'engine' => 'vpcs',
                'interfaces' => ['ethernet'],
                'features' => ['startup_config'],
                'summary' => 'Lightweight PC simulator with ethernet interfaces.',
            ],
            'iol' => [
                'engine' => 'iol',
                'interfaces' => ['ethernet', 'serial'],
                'features' => ['cpu', 'ram', 'startup_config', 'readiness'],
                'summary' => 'IOS-on-Linux router engine; requires a user-supplied image.',
            ],
            'dynamips' => [
                'engine' => 'dynamips',
                'interfaces' => ['ethernet', 'serial'],
                'features' => ['cpu', 'ram', 'slot', 'startup_config'],
                'summary' => 'Classic Cisco emulator; uses template-defined slots.',
            ],
            'docker' => [
                'engine' => 'docker',
                'interfaces' => ['ethernet'],
                'features' => ['cpu', 'ram', 'startup_config', 'readiness_probe'],
                'summary' => 'Container engine; template defines the image and capabilities.',
            ],
            default => ['engine' => 'unknown', 'interfaces' => [], 'features' => [], 'summary' => 'Unknown template kind.'],
        };
    }

    /**
     * @param array<string, mixed> $template
     * @return array<string, mixed>
     */
    private static function templateDetail(array $template): array
    {
        $kind = (string) ($template['kind'] ?? '');
        $options = is_array($template['options'] ?? null) ? $template['options'] : [];
        $imageRequirements = [
            'required' => in_array($kind, ['qemu', 'iol', 'dynamips', 'docker'], true),
            'kind' => $kind,
            'notes' => 'Supply images through the existing TeraLab image catalogue; host paths are never exposed.',
        ];
        if ($kind === 'docker' && is_array($options['docker'] ?? null) && is_string($options['docker']['image'] ?? null)) {
            $imageRequirements['container_image'] = $options['docker']['image'];
        }
        if (is_array($options['qemu_disks'] ?? null)) {
            $imageRequirements['disks'] = $options['qemu_disks'];
        }
        $configDelivery = [
            'startup_config' => true,
            'source_references' => true,
            'notes' => 'Device configs are delivered as node startup config; project configs may reference stored source files.',
        ];
        $readiness = [
            'immediate' => $kind === 'vpcs',
            'probe_supported' => $kind === 'docker',
            'notes' => 'Readiness is reported by the agent; a started node is not necessarily ready yet.',
        ];
        $out = [
            'id' => (string) ($template['id'] ?? ''),
            'name' => (string) ($template['name'] ?? ''),
            'kind' => $kind,
            'defaults' => self::templateDefaults($template),
            'options' => $options,
            'capabilities' => self::templateCapabilitySummary($kind),
            'image_requirements' => $imageRequirements,
            'config_delivery' => $configDelivery,
            'readiness' => $readiness,
        ];
        if (is_string($template['license'] ?? null)) {
            $out['license'] = $template['license'];
        }
        if (is_string($template['source'] ?? null)) {
            $out['source'] = $template['source'];
        }
        if (is_string($template['icon'] ?? null)) {
            $out['icon'] = $template['icon'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function projectSummary(array $data): array
    {
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        $fileTree = is_array($data['file_tree'] ?? null)
            ? $data['file_tree']
            : (is_array($data['fileTree'] ?? null) ? $data['fileTree'] : []);

        return [
            'labId' => (string) ($data['labId'] ?? ''),
            'root' => $data['root'] ?? null,
            'projectRevision' => (int) ($data['projectRevision'] ?? 0),
            'projectHash' => (string) ($data['projectHash'] ?? ($data['hash'] ?? '')),
            'files' => $files,
            'fileTree' => $fileTree,
            'fileCount' => (int) ($data['fileCount'] ?? count($files)),
            'totalBytes' => (int) ($data['totalBytes'] ?? 0),
            'applied' => is_array($data['applied'] ?? null) ? $data['applied'] : [],
            'labRevision' => (int) ($data['labRevision'] ?? 0),
            'staleness' => is_array($data['staleness'] ?? null) ? $data['staleness'] : [],
            'canEdit' => ($data['canEdit'] ?? false) === true,
            'permissions' => is_array($data['permissions'] ?? null) ? $data['permissions'] : [],
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $warnings
     * @return array<string, mixed>
     */
    private static function boundResolved(array $data, array &$warnings): array
    {
        if (!is_array($data['resolved'] ?? null)) {
            return $data;
        }
        $encoded = json_encode($data['resolved'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $bytes = is_string($encoded) ? strlen($encoded) : 0;
        if ($bytes <= McpLimits::MAX_RESOLVED_BYTES) {
            return $data;
        }
        $format = is_string($data['resolved']['format'] ?? null) ? $data['resolved']['format'] : null;
        $kind = is_string($data['resolved']['kind'] ?? null) ? $data['resolved']['kind'] : null;
        $data['resolved'] = [
            'truncated' => true,
            'kind' => $kind,
            'resolved' => true,
            'format' => $format,
            'original_bytes' => $bytes,
            'limit_bytes' => McpLimits::MAX_RESOLVED_BYTES,
            'strategy' => 'Use project_get and project_read_file with line/byte ranges on saved sources, or request include_resolved only for small projects.',
        ];
        $warnings[] = 'Resolved representation exceeded the '.McpLimits::MAX_RESOLVED_BYTES.'-byte cap and was omitted; read saved files with project_read_file instead.';

        return $data;
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array<string, mixed>|null
     */
    private static function sanitizeLifecycleData(mixed $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $data = self::sanitizeValue($data);
        if (!is_array($data)) {
            return null;
        }

        return $data;
    }

    private static function sanitizeUsage(mixed $usage): mixed
    {
        if (!is_array($usage)) {
            return null;
        }

        return self::sanitizeValue($usage);
    }

    private static function sanitizeValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return null;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && in_array(strtolower($key), [
                    'agent_id', 'path', 'filename', 'host_path', 'socket', 'pid',
                    'container_id', 'secret', 'token', 'password',
                ], true)) {
                    continue;
                }
                $out[$key] = self::sanitizeValue($item, $depth + 1);
            }

            return $out;
        }
        if (is_string($value)) {
            return self::boundedString($value, McpLimits::MAX_CONFIG_BYTES);
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fetchComposition(McpContext $context, string $labId): array
    {
        try {
            $response = $context->gateway->request('GET', '/api/v2/labs/{id}/composition', ['id' => $labId]);
            $data = $response->data();

            return is_array($data) ? $data : [];
        } catch (GatewayException $exception) {
            if ($exception->httpStatus === 404) {
                return [];
            }
            throw $exception;
        }
    }

    /**
     * Locate the next unreturned byte in a line-range response. The returned
     * line may be the current line with a byte offset (including the newline
     * boundary at the line end), so concatenating continuation calls is
     * lossless and nextLine never leaves the requested range.
     *
     * @param list<string> $lines
     * @return array{line: int, byteOffset: int}
     */
    private static function lineRangeContinuation(
        array $lines,
        int $start,
        int $end,
        int $lineOffset,
        int $returnedBytes,
    ): array {
        $remaining = $returnedBytes;
        for ($lineNo = $start; $lineNo <= $end; $lineNo++) {
            $line = $lines[$lineNo - 1] ?? '';
            $offset = $lineNo === $start ? $lineOffset : 0;
            $lineBytes = strlen($line) - $offset;
            if ($remaining < $lineBytes) {
                return ['line' => $lineNo, 'byteOffset' => $offset + $remaining];
            }
            $remaining -= $lineBytes;
            if ($lineNo < $end) {
                if ($remaining === 0) {
                    return ['line' => $lineNo, 'byteOffset' => strlen($line)];
                }
                $remaining -= 1;
                if ($remaining === 0) {
                    return ['line' => $lineNo + 1, 'byteOffset' => 0];
                }
            }
        }

        return ['line' => $end, 'byteOffset' => strlen($lines[$end - 1] ?? '')];
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }

    private static function boundedString(string $value, int $limit): string
    {
        if (strlen($value) <= $limit) {
            return $value;
        }
        $slice = McpResponder::sliceBytes($value, 0, $limit);

        return $slice['text'] . '…';
    }
}
