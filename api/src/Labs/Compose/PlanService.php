<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\LabYamlLayout;
use TeraLab\Api\Policy\IconPolicy;
use TeraLab\Api\Policy\PicturePolicy;
use TeraLab\Api\Templates\TemplateRepository;

/**
 * Transport-neutral composition planner for the flat v2 envelope.
 *
 * M3 adds scoped variables, authority selectors, derived typed values,
 * restricted interpolation and config rendering before the ordinary LabService
 * payload plus composition metadata is produced.
 */
final class PlanService
{
    private readonly NodeSpecResolver $nodes;
    private readonly NetworkOptionsResolver $networks;
    private readonly LayoutPlanner $layout;
    private readonly FlatTopologyLoader $loader;
    private readonly InterfaceGrammar $interfaces;
    private readonly AttachmentChecker $attachments;
    private readonly NodeIdAllocator $ids;
    private readonly ConfigResolver $configResolver;
    private readonly DeviceLoader $deviceResolver;

    public function __construct(
        TemplateRepository $templates,
        ?IconPolicy $icons = null,
        ?PicturePolicy $pictures = null,
        ?LabYamlLayout $layout = null,
    ) {
        $resolvedIcons = $icons ?? new IconPolicy($templates->root());
        $resolvedPictures = $pictures ?? new PicturePolicy($templates->root());
        $this->nodes = new NodeSpecResolver($templates, $resolvedIcons, $resolvedPictures);
        $this->networks = new NetworkOptionsResolver($resolvedIcons);
        $this->layout = new LayoutPlanner($layout ?? new LabYamlLayout());
        $this->configResolver = new ConfigResolver();
        $this->loader = new FlatTopologyLoader($this->nodes, $this->layout, $this->networks, null, $this->configResolver);
        $this->interfaces = new InterfaceGrammar();
        $this->attachments = new AttachmentChecker();
        $this->ids = new NodeIdAllocator();
        $this->deviceResolver = new DeviceLoader($this->nodes, $this->configResolver);
    }

    /**
     * @param array<string, string>|null $previousNodeIds logical path => stored id
     */
    public function planYaml(
        string $yaml,
        string $filename = 'lab.yaml',
        ?array $previousNodeIds = null,
        bool $trustPreviousIds = false,
    ): ResolvedPlan {
        return $this->plan(
            ProjectSnapshot::fromSingleYaml($yaml, $filename),
            null,
            $previousNodeIds,
            $trustPreviousIds,
        );
    }

    /**
     * @param array<string, string>|null $previousNodeIds logical path => stored id
     */
    public function plan(
        ProjectSnapshot $snapshot,
        ?string $root = null,
        ?array $previousNodeIds = null,
        bool $trustPreviousIds = false,
    ): ResolvedPlan {
        try {
            $rootPath = $snapshot->findRoot($root);
            $yaml = $snapshot->content($rootPath);
            if ($yaml === null) {
                throw ComposeException::error(
                    'root_not_found',
                    'Project root "' . $rootPath . '" is not present in the project.',
                    $rootPath,
                );
            }
            $manifest = new ProjectManifest($snapshot);
            $loaded = $this->loader->loadProject($snapshot, $rootPath, $manifest);

            return $this->flatten(
                $snapshot,
                $rootPath,
                $loaded,
                $manifest,
                $previousNodeIds,
                $trustPreviousIds,
            );
        } catch (ComposeException $exception) {
            return ResolvedPlan::invalid($exception->diagnostics);
        } catch (HttpException $exception) {
            return ResolvedPlan::invalid([
                Diagnostic::error('invalid_plan', $exception->getMessage()),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $loaded
     * @param array<string, string>|null $previousNodeIds
     */
    private function flatten(
        ProjectSnapshot $snapshot,
        string $rootPath,
        array $loaded,
        ProjectManifest $manifestTracker,
        ?array $previousNodeIds,
        bool $trustPreviousIds,
    ): ResolvedPlan {
        $sourceFile = (string) $loaded['sourceFile'];
        $rootFile = (string) ($loaded['rootFile'] ?? $rootPath);
        $metadataRaw = $loaded['metadata'];
        $resourceId = (string) $metadataRaw['id'];
        $devicesRaw = $loaded['devices'];
        $links = $loaded['links'];
        $networksRaw = $loaded['networks'];
        $topologyMetadataRaw = is_array($loaded['topologyMetadata'] ?? null)
            ? $loaded['topologyMetadata']
            : $metadataRaw;
        $topologyResourceId = (string) ($topologyMetadataRaw['id'] ?? $resourceId);

        $engine = new VariableEngine();
        $labScope = null;
        if ($loaded['kind'] === 'Lab') {
            $labScope = $engine->addScope('Lab', [], $resourceId, $rootFile, null);
            $topologyScope = $engine->addScope('Topology', [], $topologyResourceId, $sourceFile, $labScope);
        } else {
            $topologyScope = $engine->addScope('Topology', [], $topologyResourceId, $sourceFile, null);
        }
        foreach ($devicesRaw as $index => $device) {
            $engine->registerResourceId(
                $topologyScope,
                (string) $device['id'],
                'Device',
                (string) $device['sourceFile'],
                'devices[' . $index . ']',
            );
        }
        foreach (array_keys($networksRaw) as $networkKey) {
            $engine->registerResourceId(
                $topologyScope,
                (string) $networkKey,
                'Network',
                $sourceFile,
                'networks.' . (string) $networkKey,
            );
        }
        if ($labScope !== null) {
            $engine->addVariables(
                $labScope,
                $loaded['lab_variables'] ?? null,
                (string) ($loaded['lab_variables_field_path'] ?? 'variables'),
                (string) ($loaded['lab_variables_source_file'] ?? $rootFile),
                $resourceId,
            );
        }
        $engine->addVariables(
            $topologyScope,
            $loaded['topology_variables'] ?? null,
            (string) ($loaded['topology_variables_field_path'] ?? 'variables'),
            (string) ($loaded['topology_variables_source_file'] ?? $sourceFile),
            $topologyResourceId,
        );
        $deviceScopes = [];
        foreach ($devicesRaw as $index => $device) {
            $deviceId = (string) $device['id'];
            $deviceScope = $engine->addScope(
                'Device',
                array_merge($topologyScope->pathSegments, [$deviceId]),
                $deviceId,
                (string) ($device['variables_source_file'] ?? $device['sourceFile']),
                $topologyScope,
            );
            $engine->addVariables(
                $deviceScope,
                $device['raw_variables'] ?? null,
                (string) ($device['variables_field_path'] ?? ('devices[' . $index . '].variables')),
                (string) ($device['variables_source_file'] ?? $device['sourceFile']),
                $deviceId,
            );
            $deviceScopes[$deviceId] = $deviceScope;
        }
        $engine->resolve();
        $resolvedVariables = $engine->resolvedValueMap();

        $metadata = $this->renderMetadata(
            $metadataRaw,
            (string) $loaded['kind'],
            $labScope ?? $topologyScope,
            $engine,
            $rootFile,
            $resourceId,
            [],
        );
        if (is_array($loaded['topologyMetadata'] ?? null)) {
            $this->renderMetadata(
                $topologyMetadataRaw,
                'Topology',
                $topologyScope,
                $engine,
                $sourceFile,
                $topologyResourceId,
                [],
            );
        }

        $networks = $networksRaw;
        foreach ($networks as $key => &$options) {
            if (!is_array($options) || !is_string($options['name'] ?? null) || !str_contains((string) $options['name'], '{{')) {
                continue;
            }
            $renderedName = $engine->renderText(
                (string) $options['name'],
                $topologyScope,
                $sourceFile,
                'networks.' . (string) $key . '.name',
                (string) $key,
            );
            $renderedName = trim($renderedName);
            if ($renderedName === '') {
                $renderedName = (string) $key;
            }
            $this->assertRenderedText(
                $renderedName,
                'Network "' . $key . '" name',
                $sourceFile,
                'networks.' . (string) $key . '.name',
                (string) $key,
                LabLimits::MAX_NAME_BYTES,
            );
            $options['name'] = $renderedName;
        }
        unset($options);

        foreach ($links as $index => &$link) {
            if (!is_array($link) || !is_string($link['name'] ?? null) || !str_contains((string) $link['name'], '{{')) {
                continue;
            }
            $renderedName = trim($engine->renderText(
                (string) $link['name'],
                $topologyScope,
                $sourceFile,
                'links[' . $index . '].name',
                $topologyResourceId,
            ));
            if ($renderedName === '') {
                $link['name'] = null;
                continue;
            }
            $this->assertRenderedText(
                $renderedName,
                'Link ' . ($index + 1) . ' name',
                $sourceFile,
                'links[' . $index . '].name',
                $topologyResourceId,
                LabLimits::MAX_NAME_BYTES,
            );
            $link['name'] = $renderedName;
        }
        unset($link);

        $renderedDevices = [];
        foreach ($devicesRaw as $index => $device) {
            $deviceId = (string) $device['id'];
            $deviceScope = $deviceScopes[$deviceId];
            $metadataSourceFile = is_string($device['definitionSource'] ?? null)
                ? (string) $device['definitionSource']
                : (string) $device['sourceFile'];
            $metadataResourceId = (string) ($device['definitionId'] ?? $deviceId);
            $nameSource = is_array($device['name_source'] ?? null) ? $device['name_source'] : [];
            $origins = [
                'name' => [
                    'sourceFile' => (string) ($nameSource['sourceFile'] ?? $metadataSourceFile),
                    'fieldPath' => (string) ($nameSource['fieldPath'] ?? 'metadata.name'),
                    'resourceId' => (string) ($nameSource['resourceId'] ?? $metadataResourceId),
                ],
            ];
            $rawMetadata = is_array($device['raw_metadata'] ?? null) ? $device['raw_metadata'] : [];
            $rawMetadata['name'] = (string) $device['name'];
            $deviceMetadata = $this->renderMetadata(
                $rawMetadata,
                'Device',
                $deviceScope,
                $engine,
                $metadataSourceFile,
                $metadataResourceId,
                $origins,
            );

            $propertySources = is_array($device['property_sources'] ?? null) ? $device['property_sources'] : [];
            $renderedBody = [];
            foreach (($device['raw_properties'] ?? []) as $field => $rawValue) {
                $field = (string) $field;
                $origin = $propertySources[$field] ?? [
                    'sourceFile' => (string) $device['sourceFile'],
                    'fieldPath' => 'devices[' . $index . '].' . $field,
                    'resourceId' => $deviceId,
                ];
                if ($field === 'template') {
                    $renderedBody[$field] = $rawValue;
                    continue;
                }
                $renderedValue = $engine->renderField(
                    $rawValue,
                    $deviceScope,
                    (string) $origin['sourceFile'],
                    (string) $origin['fieldPath'],
                    (string) $origin['resourceId'],
                );
                $stringLimits = [
                    'image' => LabLimits::MAX_FIELD_BYTES,
                    'iso' => LabLimits::MAX_FIELD_BYTES,
                    'kernel' => LabLimits::MAX_FIELD_BYTES,
                    'initrd' => LabLimits::MAX_FIELD_BYTES,
                    'console' => LabLimits::MAX_TYPE_BYTES,
                    'platform' => LabLimits::MAX_TYPE_BYTES,
                    'nic' => LabLimits::MAX_TYPE_BYTES,
                    'machine' => LabLimits::MAX_TYPE_BYTES,
                    'uuid' => 64,
                    'append' => LabLimits::MAX_APPEND_BYTES,
                    'icon' => LabLimits::MAX_FIELD_BYTES,
                ];
                if (is_string($renderedValue) && isset($stringLimits[$field])
                    && strlen($renderedValue) > $stringLimits[$field]
                ) {
                    throw ComposeException::error(
                        'invalid_rendered_value',
                        'Device "' . $deviceId . '": ' . $field . ' is too long.',
                        (string) $origin['sourceFile'],
                        (string) $origin['fieldPath'],
                        (string) $origin['resourceId'],
                    );
                }
                $renderedBody[$field] = $renderedValue;
            }
            $resolveSource = is_string($device['definitionSource'] ?? null)
                ? (string) $device['definitionSource']
                : (string) $device['sourceFile'];
            $resolveBasePath = is_string($device['definitionSource'] ?? null)
                ? 'device'
                : 'devices[' . $index . ']';
            try {
                $spec = $this->deviceResolver->resolveProperties(
                    $deviceId,
                    $renderedBody,
                    $resolveSource,
                    $resolveBasePath,
                    $deviceId,
                );
            } catch (ComposeException $exception) {
                $diagnostic = $exception->diagnostic();
                $field = null;
                if (is_string($diagnostic->fieldPath)
                    && preg_match('/\.([A-Za-z0-9_]+)\z/', $diagnostic->fieldPath, $match) === 1
                ) {
                    $field = $match[1];
                }
                if ($field !== null && isset($propertySources[$field])) {
                    $origin = $propertySources[$field];
                    throw ComposeException::error(
                        $diagnostic->code,
                        $diagnostic->message,
                        (string) $origin['sourceFile'],
                        (string) $origin['fieldPath'],
                        (string) $origin['resourceId'],
                        $diagnostic->line,
                    );
                }
                throw $exception;
            }

            $configLoaded = is_array($device['config_loaded'] ?? null) ? $device['config_loaded'] : [];
            $renderedConfig = $this->configResolver->renderFragments(
                $configLoaded,
                function (array $fragment) use ($engine, $deviceScope, $deviceId): string {
                    return $engine->renderText(
                        (string) $fragment['content'],
                        $deviceScope,
                        (string) $fragment['sourceFile'],
                        (string) $fragment['fragmentFieldPath'],
                        (string) ($fragment['resourceId'] ?? $deviceId),
                        1,
                    );
                },
                (string) ($device['config_declaring_file'] ?? $sourceFile),
                (string) ($device['config_field_path'] ?? 'config'),
                $deviceId,
            );

            $renderedDevices[] = [
                'id' => $deviceId,
                'name' => (string) $deviceMetadata['name'],
                'metadata' => $deviceMetadata,
                'path' => $device['path'],
                'properties' => $spec,
                'config' => $renderedConfig['config'],
                'config_fragments' => $renderedConfig['fragments'],
                'position' => $device['position'] ?? [],
                'sourceFile' => $device['sourceFile'],
                'definitionSource' => $device['definitionSource'] ?? null,
                'definitionId' => $device['definitionId'] ?? null,
            ];
        }

        $networksPayload = [];
        $networkIds = [];
        foreach ($networks as $key => $options) {
            $id = (string) (count($networksPayload) + 1);
            $networkIds[(string) $key] = $id;
            $network = [
                'id' => $id,
                'name' => $options['name'],
                'type' => $options['type'],
                'attributes' => $options['attributes'],
            ];
            if (isset($options['uplink'])) {
                $network['uplink'] = $options['uplink'];
            }
            if (isset($options['attributes']['visibility'])) {
                $network['visibility'] = (int) $options['attributes']['visibility'];
            }
            if (isset($options['attributes']['icon'])) {
                $network['icon'] = $options['attributes']['icon'];
            }
            foreach (['left', 'top'] as $axis) {
                if (isset($options['position'][$axis])) {
                    $network[$axis] = $options['position'][$axis];
                }
            }
            $networksPayload[] = $network;
        }

        $attachments = [];
        $linkCount = 0;
        $generatedNetworks = 0;
        $resolvedLinks = [];
        foreach ($links as $index => $link) {
            $ordinal = $index + 1;
            $endpoints = $link['endpoints'];
            $first = $endpoints[0];
            $second = $endpoints[1];
            if ($first['kind'] === 'device' && $second['kind'] === 'device') {
                $generatedNetworks++;
                $flatId = (string) (count($networkIds) + $generatedNetworks);
                $networksPayload[] = [
                    'id' => $flatId,
                    'name' => $link['name'] ?? ('link-' . $generatedNetworks),
                    'type' => 'bridge',
                    'attributes' => [],
                ];
                $this->attach($attachments, $first, $flatId, $sourceFile, 'links[' . $index . ']', $resourceId);
                $this->attach($attachments, $second, $flatId, $sourceFile, 'links[' . $index . ']', $resourceId);
                $linkCount += 2;
                $resolvedLinks[] = [
                    'ordinal' => $ordinal,
                    'scope' => '',
                    'kind' => 'device-device',
                    'flatNetworkId' => $flatId,
                    'endpoints' => [$this->linkEndpoint($first), $this->linkEndpoint($second)],
                ];
                continue;
            }
            $deviceEndpoint = $first['kind'] === 'device' ? $first : $second;
            $networkEndpoint = $first['kind'] === 'network' ? $first : $second;
            $flatId = $networkIds[$networkEndpoint['network']];
            $this->attach($attachments, $deviceEndpoint, $flatId, $sourceFile, 'links[' . $index . ']', $resourceId);
            $linkCount++;
            $resolvedLinks[] = [
                'ordinal' => $ordinal,
                'scope' => '',
                'kind' => 'device-network',
                'flatNetworkId' => $flatId,
                'endpoints' => [$this->linkEndpoint($first), $this->linkEndpoint($second)],
            ];
        }

        $logicalIds = [];
        foreach ($renderedDevices as $device) {
            $logicalIds[] = $device['path']->render();
        }
        $nodeIds = $this->ids->assign(
            $logicalIds,
            $trustPreviousIds ? $previousNodeIds : null,
        );

        $nodes = [];
        $instances = [];
        $generatedTotal = 0;
        $generatedBound = LabLimits::maxGeneratedInterfaces(YamlReader::MAX_YAML_BYTES);
        foreach ($renderedDevices as $device) {
            $deviceId = (string) $device['id'];
            $path = $device['path'];
            $pathKey = $path->render();
            $spec = $device['properties'];
            $ports = $attachments[$deviceId] ?? [];
            $highest = $ports === [] ? -1 : max(array_keys($ports));
            $count = max((int) $spec['ports'], $highest + 1);
            if ($count > $generatedBound || $count > $generatedBound - $generatedTotal) {
                throw ComposeException::error(
                    'interface_limit',
                    'Device "' . $deviceId . '": too many interfaces to generate from ports/links.',
                    $sourceFile,
                    'devices',
                    $deviceId,
                );
            }
            $generatedTotal += (int) $count;
            $interfaces = [];
            for ($index = 0; $index < $count; $index++) {
                $interfaces[] = [
                    'id' => $index,
                    'name' => $this->interfaces->interfaceName((string) $spec['kind'], $index),
                    'type' => 'ethernet',
                    'network_id' => $ports[$index] ?? '',
                ];
            }
            $node = [
                'id' => $nodeIds[$pathKey],
                'name' => $device['name'],
                'type' => $spec['kind'],
                'template' => $spec['template'],
                'icon' => $spec['icon'],
                'image' => $spec['image'],
                'console' => $spec['console'],
                'cpu' => $spec['cpu'],
                'ram' => $spec['ram'],
                'serial' => $spec['serial'],
                'nvram' => $spec['nvram'],
                'delay' => $spec['delay'],
                'config' => $device['config'],
                'interfaces' => $interfaces,
                'attributes' => [],
            ];
            $position = is_array($device['position']) ? $device['position'] : [];
            foreach (['left', 'top'] as $axis) {
                if (isset($position[$axis])) {
                    $node[$axis] = $position[$axis];
                }
            }
            foreach (['iso', 'kernel', 'initrd', 'append', 'platform', 'nic', 'machine', 'uuid'] as $field) {
                if (isset($spec[$field]) && is_string($spec[$field]) && $spec[$field] !== '') {
                    $node[$field] = $spec[$field];
                }
            }
            if (isset($spec['sat']) && is_int($spec['sat']) && $spec['sat'] !== -1) {
                $node['sat'] = $spec['sat'];
            }
            $nodes[] = $node;
            $instances[] = [
                'id' => $deviceId,
                'path' => $pathKey,
                'pathSegments' => $path->segments(),
                'name' => $device['name'],
                'template' => $spec['template'],
                'type' => $spec['kind'],
                'storedNodeId' => $nodeIds[$pathKey],
                'sourceFile' => $device['sourceFile'],
                'definitionSource' => $device['definitionSource'],
                'definitionId' => $device['definitionId'],
                'metadata' => $device['metadata'],
                'configFragments' => $device['config_fragments'],
            ];
        }

        $layoutOptions = $loaded['layout'];
        if ($layoutOptions['root'] !== null) {
            $rootName = null;
            foreach ($renderedDevices as $device) {
                if ($device['id'] === $layoutOptions['root'] || $device['name'] === $layoutOptions['root']) {
                    $rootName = $device['name'];
                    break;
                }
            }
            if ($rootName === null) {
                throw ComposeException::error(
                    'unknown_layout_root',
                    'The layout root "' . $layoutOptions['root'] . '" is not a declared device.',
                    $sourceFile,
                    'layout.root',
                    $resourceId,
                );
            }
            $layoutOptions['root'] = $rootName;
        }
        [$nodes, $networksPayload] = $this->layout->apply($nodes, $networksPayload, $layoutOptions);

        $payload = [
            'name' => $metadata['name'],
            'description' => $metadata['description'] ?? '',
            'body' => '',
            'tags' => $metadata['tags'] ?? [],
            'nodes' => $nodes,
            'networks' => $networksPayload,
        ];
        $author = $metadata['author'] ?? null;
        if (is_string($author) && $author !== '') {
            $payload['author'] = $author;
        }
        $counts = [
            'nodes' => count($nodes),
            'networks' => count($networksPayload),
            'links' => $linkCount,
        ];
        $rootSha = $snapshot->sha256($rootFile) ?? hash('sha256', (string) $snapshot->content($rootFile));
        $manifest = $manifestTracker->entries();
        $composition = [
            'version' => 1,
            'api_version' => V2Document::API_VERSION,
            'kind' => $loaded['kind'],
            'definition_id' => $resourceId,
            'root' => $rootFile,
            'topology_definition_id' => $topologyMetadataRaw['id'] ?? null,
            'topology_source' => $loaded['topologySource'] ?? null,
            'source' => [
                'kind' => 'yaml',
                'name' => basename($rootFile),
                'path' => $rootFile,
                'sha256' => $rootSha,
            ],
            'manifest' => $manifest,
            'node_ids' => $nodeIds,
        ];

        return ResolvedPlan::valid(
            (string) $loaded['kind'],
            $metadata,
            $counts,
            $instances,
            $resolvedLinks,
            $payload,
            $nodeIds,
            $composition,
            $manifest,
            allocations: [],
            diagnostics: [],
            variables: $resolvedVariables,
        );
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, array{sourceFile: string, fieldPath: string, resourceId: string}> $origins
     * @return array<string, mixed>
     */
    private function renderMetadata(
        array $metadata,
        string $kind,
        VariableScope $scope,
        VariableEngine $engine,
        string $sourceFile,
        string $resourceId,
        array $origins,
    ): array {
        $rendered = $metadata;
        $nameOrigin = $origins['name'] ?? [
            'sourceFile' => $sourceFile,
            'fieldPath' => 'metadata.name',
            'resourceId' => $resourceId,
        ];
        $name = $metadata['name'] ?? $metadata['id'] ?? '';
        if (is_string($name)) {
            $name = $engine->renderText(
                $name,
                $scope,
                $nameOrigin['sourceFile'],
                $nameOrigin['fieldPath'],
                $nameOrigin['resourceId'],
            );
        }
        $name = trim((string) $name);
        if ($kind === 'Lab' || $kind === 'Topology') {
            try {
                $name = LabService::labName($name);
            } catch (HttpException $exception) {
                throw ComposeException::error(
                    'invalid_rendered_value',
                    $exception->getMessage(),
                    $nameOrigin['sourceFile'],
                    $nameOrigin['fieldPath'],
                    $nameOrigin['resourceId'],
                );
            }
        } else {
            $this->assertDisplayName(
                $name,
                $nameOrigin['sourceFile'],
                $nameOrigin['fieldPath'],
                $nameOrigin['resourceId'],
            );
        }
        $rendered['name'] = $name;

        if (array_key_exists('description', $metadata) && is_string($metadata['description'])) {
            $rendered['description'] = $this->renderMetadataText(
                $metadata['description'],
                'description',
                LabLimits::MAX_DESCRIPTION_BYTES,
                $scope,
                $engine,
                $sourceFile,
                $resourceId,
                $origins,
            );
        }
        if (array_key_exists('author', $metadata) && is_string($metadata['author'])) {
            $rendered['author'] = $this->renderMetadataText(
                $metadata['author'],
                'author',
                LabLimits::MAX_FIELD_BYTES,
                $scope,
                $engine,
                $sourceFile,
                $resourceId,
                $origins,
            );
        }
        if (array_key_exists('tags', $metadata) && is_array($metadata['tags'])) {
            $tags = [];
            foreach ($metadata['tags'] as $index => $tag) {
                if (!is_string($tag)) {
                    continue;
                }
                $tagOrigin = $origins['tags'] ?? [
                    'sourceFile' => $sourceFile,
                    'fieldPath' => 'metadata.tags[' . $index . ']',
                    'resourceId' => $resourceId,
                ];
                $value = trim($engine->renderText(
                    $tag,
                    $scope,
                    $tagOrigin['sourceFile'],
                    $tagOrigin['fieldPath'],
                    $tagOrigin['resourceId'],
                ));
                if ($value === '') {
                    continue;
                }
                $this->assertRenderedText(
                    $value,
                    'metadata.tags',
                    $tagOrigin['sourceFile'],
                    $tagOrigin['fieldPath'],
                    $tagOrigin['resourceId'],
                );
                $tags[] = $value;
            }
            $rendered['tags'] = $tags;
        }
        foreach (['annotations', 'provenance'] as $mapField) {
            if (!array_key_exists($mapField, $metadata) || !is_array($metadata[$mapField])) {
                continue;
            }
            $values = [];
            foreach ($metadata[$mapField] as $key => $value) {
                if (!is_string($value)) {
                    continue;
                }
                $fieldPath = 'metadata.' . $mapField . '.' . (string) $key;
                $renderedValue = $engine->renderText(
                    $value,
                    $scope,
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
                $this->assertRenderedText(
                    $renderedValue,
                    'metadata.' . $mapField . '.' . (string) $key,
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
                $values[(string) $key] = $renderedValue;
            }
            $rendered[$mapField] = $values;
        }

        return $rendered;
    }

    /**
     * @param array<string, array{sourceFile: string, fieldPath: string, resourceId: string}> $origins
     */
    private function renderMetadataText(
        string $raw,
        string $field,
        int $maxBytes,
        VariableScope $scope,
        VariableEngine $engine,
        string $sourceFile,
        string $resourceId,
        array $origins,
    ): string {
        $origin = $origins[$field] ?? [
            'sourceFile' => $sourceFile,
            'fieldPath' => 'metadata.' . $field,
            'resourceId' => $resourceId,
        ];
        $value = $engine->renderText(
            $raw,
            $scope,
            $origin['sourceFile'],
            $origin['fieldPath'],
            $origin['resourceId'],
        );
        $this->assertRenderedText(
            $value,
            'metadata.' . $field,
            $origin['sourceFile'],
            $origin['fieldPath'],
            $origin['resourceId'],
            $maxBytes,
        );

        return $value;
    }

    private function assertRenderedText(
        string $value,
        string $context,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $maxBytes = null,
    ): void {
        try {
            (new YamlReader())->assertXmlSafe($value, $context);
        } catch (HttpException $exception) {
            throw ComposeException::error(
                'invalid_rendered_value',
                $exception->getMessage(),
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if ($maxBytes !== null && strlen($value) > $maxBytes) {
            $limitLabel = $maxBytes < 1024 ? $maxBytes . ' bytes' : intdiv($maxBytes, 1024) . ' KiB';
            throw ComposeException::error(
                'invalid_rendered_value',
                $context . ' is larger than ' . $limitLabel . '.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    private function assertDisplayName(string $name, string $sourceFile, string $fieldPath, string $resourceId): void
    {
        if ($name === ''
            || strlen($name) > LabLimits::MAX_NAME_BYTES
            || preg_match('//u', $name) !== 1
            || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $name) === 1
        ) {
            throw ComposeException::error(
                'invalid_rendered_value',
                'Device name is invalid.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    /**
     * @param array<string, array<int, string>> $attachments
     * @param array<string, mixed> $endpoint
     */
    private function attach(
        array &$attachments,
        array $endpoint,
        string $networkId,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
    ): void {
        $deviceId = (string) $endpoint['device'];
        $port = (int) $endpoint['port'];
        try {
            $this->attachments->assertFreePort(
                $attachments,
                $deviceId,
                $port,
                (string) $endpoint['interface'],
            );
        } catch (HttpException $exception) {
            throw ComposeException::error(
                'duplicate_attachment',
                $exception->getMessage(),
                $sourceFile,
                $fieldPath,
                $deviceId,
            );
        }
        $attachments[$deviceId][$port] = $networkId;
    }

    /**
     * @param array<string, mixed> $endpoint
     * @return array<string, mixed>
     */
    private function linkEndpoint(array $endpoint): array
    {
        if ($endpoint['kind'] === 'network') {
            return ['kind' => 'network', 'network' => $endpoint['network']];
        }

        return [
            'kind' => 'device',
            'device' => $endpoint['device'],
            'interface' => $endpoint['interface'],
            'port' => $endpoint['port'],
        ];
    }
}
