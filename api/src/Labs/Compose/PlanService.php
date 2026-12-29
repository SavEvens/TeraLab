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
 * M4 expands nested topology instances, resolves cross-topology links,
 * applies full-tree variables/selectors, renders typed fields and configs,
 * and flattens the result into the ordinary LabService payload plus
 * composition metadata.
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
     * @param array<array-key, mixed>|null $previousAllocations
     */
    public function planYaml(
        string $yaml,
        string $filename = 'lab.yaml',
        ?array $previousNodeIds = null,
        bool $trustPreviousIds = false,
        ?array $previousAllocations = null,
    ): ResolvedPlan {
        return $this->plan(
            ProjectSnapshot::fromSingleYaml($yaml, $filename),
            null,
            $previousNodeIds,
            $trustPreviousIds,
            $previousAllocations,
        );
    }

    /**
     * @param array<string, string>|null $previousNodeIds logical path => stored id
     * @param array<array-key, mixed>|null $previousAllocations
     */
    public function plan(
        ProjectSnapshot $snapshot,
        ?string $root = null,
        ?array $previousNodeIds = null,
        bool $trustPreviousIds = false,
        ?array $previousAllocations = null,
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
            $budget = CompositionBudget::default();
            $loaded = $this->loader->loadProject($snapshot, $rootPath, $manifest, $budget);

            return $this->flatten(
                $snapshot,
                $rootPath,
                $loaded,
                $manifest,
                $previousNodeIds,
                $trustPreviousIds,
                $previousAllocations,
                $budget,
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
     * @param array<array-key, mixed>|null $previousAllocations
     */
    private function flatten(
        ProjectSnapshot $snapshot,
        string $rootPath,
        array $loaded,
        ProjectManifest $manifestTracker,
        ?array $previousNodeIds,
        bool $trustPreviousIds,
        ?array $previousAllocations,
        CompositionBudget $budget,
    ): ResolvedPlan {
        $sourceFile = (string) $loaded['sourceFile'];
        $rootFile = (string) ($loaded['rootFile'] ?? $rootPath);
        $metadataRaw = $loaded['metadata'];
        $resourceId = (string) $metadataRaw['id'];
        $rootInstance = $loaded['rootInstance'] ?? null;
        if (!$rootInstance instanceof TopologyInstance) {
            throw ComposeException::error('invalid_plan', 'The project did not produce a root topology instance.', $rootFile);
        }
        $layoutOptions = $loaded['layout'];

        $deviceMaps = [];
        $childMaps = [];
        $this->indexTree($rootInstance, $deviceMaps, $childMaps);

        $engine = new VariableEngine(null, $budget);
        $labScope = null;
        if ($loaded['kind'] === 'Lab') {
            $labScope = $engine->addScope('Lab', [], $resourceId, $rootFile, null);
            if (isset($loaded['lab_variables_source_file']) && is_string($loaded['lab_variables_source_file'])) {
                $engine->addVariables(
                    $labScope,
                    $loaded['lab_variables'] ?? null,
                    (string) ($loaded['lab_variables_field_path'] ?? 'variables'),
                    $loaded['lab_variables_source_file'],
                    $resourceId,
                );
            }
        }
        /** @var array<int, VariableScope> $topologyScopes */
        $topologyScopes = [];
        /** @var array<array-key, VariableScope> $deviceScopes */
        $deviceScopes = [];
        $rootScope = $this->buildScopes($rootInstance, $labScope, $engine, $topologyScopes, $deviceScopes);

        $lockPath = AllocationLock::pathForRoot($rootFile);
        $lockRecords = null;
        if ($snapshot->has($lockPath)) {
            $lockText = $snapshot->content($lockPath);
            if ($lockText !== null) {
                $manifestTracker->mark($lockPath);
                $lockRecords = AllocationLock::parse($lockText, $lockPath);
            }
        }
        $labPoolContext = $loaded['kind'] === 'Lab'
            ? [
                'address_pools' => $loaded['lab_address_pools'] ?? null,
                'source_file' => $rootFile,
                'resource_id' => $resourceId,
            ]
            : null;
        $allocator = new AddressAllocator($budget);
        $allocationPlan = $allocator->plan(
            $rootInstance,
            $labPoolContext,
            $previousAllocations,
            $lockRecords,
            $lockPath,
            $rootFile,
        );
        $topologyScopesByLabel = [];
        $this->mapTopologyScopesByLabel($rootInstance, $topologyScopes, $topologyScopesByLabel);
        foreach ($allocationPlan['bindings'] as $binding) {
            $label = $binding['scope_segments'] === [] ? '' : implode('.', $binding['scope_segments']);
            $scope = $topologyScopesByLabel[$label] ?? null;
            if (!$scope instanceof VariableScope) {
                throw ComposeException::error(
                    'invalid_plan',
                    'Allocation target topology scope "' . $label . '" was not found.',
                    $binding['source_file'],
                    $binding['field_path'],
                    $binding['resource_id'],
                );
            }
            $engine->bindReadOnly(
                $scope,
                $binding['name'],
                TemplateValue::cidr($binding['cidr']),
                $binding['source_file'],
                $binding['field_path'],
                $binding['resource_id'],
            );
        }
        $engine->resolve();
        $resolvedVariables = $engine->resolvedValueMap();
        $allocationLedger = $allocationPlan['ledger'];
        $lockContent = AllocationLock::emit($allocationLedger);
        $lock = [
            'path' => $lockPath,
            'content' => $lockContent,
            'sha256' => hash('sha256', $lockContent),
            'records' => $allocationLedger,
        ];

        $renderedTopologyMetadata = [];
        $this->renderTopologyMetadataTree($rootInstance, $engine, $topologyScopes, $renderedTopologyMetadata);
        if ($loaded['kind'] === 'Lab') {
            $metadata = $this->renderMetadata(
                $metadataRaw,
                'Lab',
                $labScope,
                $engine,
                $rootFile,
                $resourceId,
                [],
            );
        } else {
            $metadata = $renderedTopologyMetadata[spl_object_id($rootInstance)];
        }

        $renderedNetworks = [];
        $renderedLinks = [];
        $this->renderNetworksTree($rootInstance, $engine, $topologyScopes, $renderedNetworks);
        $this->renderLinksTree($rootInstance, $engine, $topologyScopes, $renderedLinks);

        $deviceRecords = [];
        $this->renderDevicesTree(
            $rootInstance,
            $engine,
            $deviceScopes,
            $sourceFile,
            $budget,
            $deviceRecords,
        );

        $networksPayload = [];
        $networkIdsByInstance = [];
        $instanceNetworks = [];
        $attachments = [];
        $resolvedLinks = [];
        $linkCount = 0;
        $generatedNetworks = 0;
        $globalLinkOrdinal = 0;
        $this->processInstanceGraph(
            $rootInstance,
            $renderedNetworks,
            $renderedLinks,
            $deviceMaps,
            $childMaps,
            $networksPayload,
            $networkIdsByInstance,
            $instanceNetworks,
            $attachments,
            $resolvedLinks,
            $linkCount,
            $generatedNetworks,
            $globalLinkOrdinal,
        );

        $deviceKinds = [];
        foreach ($deviceRecords as $record) {
            $deviceKinds[(string) $record['pathKey']] = (string) ($record['properties']['kind'] ?? 'qemu');
        }
        $interfaceWarnings = [];
        foreach ($resolvedLinks as $resolvedLink) {
            $ordinal = (int) ($resolvedLink['localOrdinal'] ?? 1);
            $linkSource = (string) (($resolvedLink['declaringSourceFile'] ?? null) ?: $sourceFile);
            $linkResource = (string) (($resolvedLink['declaringDefinitionId'] ?? null) ?: $resourceId);
            foreach (($resolvedLink['endpoints'] ?? []) as $endpointIndex => $endpoint) {
                if (!is_array($endpoint) || ($endpoint['kind'] ?? null) !== 'device') {
                    continue;
                }
                $interface = (string) ($endpoint['interface'] ?? '');
                if ($this->interfaces->normalizedSlottedAliasIndex($interface) === null) {
                    continue;
                }
                $device = (string) ($endpoint['device'] ?? '');
                $kind = $deviceKinds[$device] ?? 'qemu';
                $port = (int) ($endpoint['port'] ?? 0);
                $canonical = $this->interfaces->interfaceName($kind, $port);
                $interfaceWarnings[] = Diagnostic::warning(
                    'interface_normalized',
                    'Device "' . $device . '": interface "' . $interface . '" was normalized to "' . $canonical . '".',
                    $linkSource,
                    'links[' . ($ordinal - 1) . '].endpoints[' . $endpointIndex . '].interface',
                    $linkResource,
                );
            }
        }
        $planDiagnostics = array_merge($interfaceWarnings, $allocationPlan['diagnostics']);

        $logicalIds = [];
        foreach ($deviceRecords as $record) {
            $logicalIds[] = $record['pathKey'];
        }
        $nodeIds = $this->ids->assign(
            $logicalIds,
            $trustPreviousIds ? $previousNodeIds : null,
        );

        // Check generated interface budgets before materializing any nodes.
        $interfaceCounts = [];
        foreach ($deviceRecords as $record) {
            $pathKey = (string) $record['pathKey'];
            $ports = $attachments[$pathKey] ?? [];
            $highest = $ports === [] ? -1 : max(array_keys($ports));
            $count = max((int) $record['properties']['ports'], $highest + 1);
            $budget->addGeneratedInterfaces(
                $count,
                $pathKey,
                (string) $record['sourceFile'],
                (string) ($record['entryFieldPath'] ?? 'devices'),
                $pathKey,
            );
            $interfaceCounts[$pathKey] = $count;
        }

        $nodes = [];
        $instances = [];
        foreach ($deviceRecords as $record) {
            $path = $record['path'];
            $pathKey = (string) $record['pathKey'];
            $spec = $record['properties'];
            $count = (int) $interfaceCounts[$pathKey];
            $ports = $attachments[$pathKey] ?? [];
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
                'name' => $record['name'],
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
                'config' => $record['config'],
                'interfaces' => $interfaces,
                'attributes' => [],
            ];
            $position = is_array($record['position']) ? $record['position'] : [];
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
            $topology = $record['topology'];
            $instances[] = [
                'id' => $record['id'],
                'path' => $pathKey,
                'pathSegments' => $path->segments(),
                'topologyPath' => $topology->pathLabel(),
                'topologyPathSegments' => $topology->pathSegments,
                'topologyDefinitionId' => $topology->definitionId,
                'name' => $record['name'],
                'template' => $spec['template'],
                'type' => $spec['kind'],
                'storedNodeId' => $nodeIds[$pathKey],
                'sourceFile' => $record['sourceFile'],
                'definitionSource' => $record['definitionSource'],
                'definitionId' => $record['definitionId'],
                'metadata' => $record['metadata'],
                'properties' => $spec,
                'configFragments' => $record['config_fragments'],
            ];
        }

        if ($layoutOptions['root'] !== null) {
            $rootName = null;
            foreach ($deviceRecords as $record) {
                if ((string) $record['pathKey'] === $layoutOptions['root']) {
                    $rootName = $record['name'];
                    break;
                }
            }
            if ($rootName === null) {
                foreach ($deviceRecords as $record) {
                    if ($record['id'] === $layoutOptions['root'] || $record['name'] === $layoutOptions['root']) {
                        $rootName = $record['name'];
                        break;
                    }
                }
            }
            if ($rootName === null) {
                throw ComposeException::error(
                    'unknown_layout_root',
                    'The layout root "' . $layoutOptions['root'] . '" is not a declared device.',
                    $loaded['kind'] === 'Lab' ? $rootFile : $sourceFile,
                    'layout.root',
                    $resourceId,
                );
            }
            $layoutOptions['root'] = $rootName;
        }
        [$nodes, $networksPayload] = $this->layout->apply($nodes, $networksPayload, $layoutOptions);

        $deviceSummariesByInstance = [];
        foreach ($deviceRecords as $record) {
            $recordTopology = $record['topology'];
            $oid = spl_object_id($recordTopology);
            $deviceSummariesByInstance[$oid][] = [
                'id' => $record['id'],
                'path' => (string) $record['pathKey'],
                'pathSegments' => $record['path']->segments(),
                'topologyPath' => $recordTopology->pathLabel(),
                'definitionId' => $record['definitionId'],
                'definitionSource' => $record['definitionSource'],
                'sourceFile' => $record['sourceFile'],
                'storedNodeId' => $nodeIds[(string) $record['pathKey']],
            ];
        }
        $instanceTree = $this->buildInstanceTree(
            $rootInstance,
            $renderedTopologyMetadata,
            $deviceSummariesByInstance,
            $instanceNetworks,
            $snapshot,
        );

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
            'topology_definition_id' => $rootInstance->definitionId,
            'topology_source' => $loaded['topologySource'] ?? null,
            'source' => [
                'kind' => 'yaml',
                'name' => basename($rootFile),
                'path' => $rootFile,
                'sha256' => $rootSha,
            ],
            'manifest' => $manifest,
            'node_ids' => $nodeIds,
            'allocations' => $allocationLedger,
            'instance_tree' => $instanceTree,
            'counts' => $counts,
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
            allocations: $allocationPlan['allocations'],
            diagnostics: $planDiagnostics,
            variables: $resolvedVariables,
            instanceTree: $instanceTree,
            lock: $lock,
        );
    }

    /**
     * @param array<int, array<string, array<string, mixed>>> $deviceMaps
     * @param array<int, array<string, TopologyInstance>> $childMaps
     */
    private function indexTree(TopologyInstance $instance, array &$deviceMaps, array &$childMaps): void
    {
        $oid = spl_object_id($instance);
        $deviceMaps[$oid] = [];
        foreach ($instance->devices as $device) {
            $deviceMaps[$oid][(string) $device['id']] = $device;
        }
        $childMaps[$oid] = [];
        foreach ($instance->children as $child) {
            if ($child->instanceId !== null) {
                $childMaps[$oid][$child->instanceId] = $child;
            }
        }
        foreach ($instance->children as $child) {
            $this->indexTree($child, $deviceMaps, $childMaps);
        }
    }

    /**
     * @param array<int, VariableScope> $topologyScopes
     * @param array<array-key, VariableScope> $deviceScopes
     */
    private function buildScopes(
        TopologyInstance $instance,
        ?VariableScope $parent,
        VariableEngine $engine,
        array &$topologyScopes,
        array &$deviceScopes,
    ): VariableScope {
        $scope = $engine->addScope(
            'Topology',
            $instance->pathSegments,
            $instance->definitionId,
            $instance->sourceFile,
            $parent,
        );
        $oid = spl_object_id($instance);
        $topologyScopes[$oid] = $scope;

        if ($parent !== null && $instance->instanceId !== null) {
            $engine->registerResourceId(
                $parent,
                $instance->instanceId,
                'Topology',
                $instance->parentSourceFile ?? $parent->sourceFile,
                $instance->instanceFieldPath ?? 'topologies',
            );
            $engine->addInstanceVariables(
                $parent,
                $instance->instanceId,
                $instance->instanceVariables,
                $instance->instanceVariablesFieldPath ?? 'variables',
                $instance->instanceVariablesSourceFile ?? $parent->sourceFile,
                $instance->instanceVariablesResourceId ?? $parent->resourceId,
            );
        }

        foreach ($instance->devices as $device) {
            $engine->registerResourceId(
                $scope,
                (string) $device['id'],
                'Device',
                (string) ($device['sourceFile'] ?? $instance->sourceFile),
                (string) ($device['entry_field_path'] ?? 'devices'),
            );
        }
        foreach (array_keys($instance->networks) as $key) {
            $engine->registerResourceId(
                $scope,
                (string) $key,
                'Network',
                $instance->sourceFile,
                'networks.' . (string) $key,
            );
        }

        $engine->addVariables(
            $scope,
            $instance->rawVariables,
            $instance->variablesFieldPath,
            $instance->variablesSourceFile,
            $instance->definitionId,
        );

        foreach ($instance->devices as $device) {
            $devicePath = $device['path'];
            $label = $devicePath->render();
            $deviceScope = $engine->addScope(
                'Device',
                $devicePath->segments(),
                (string) $device['id'],
                (string) ($device['variables_source_file'] ?? $device['sourceFile']),
                $scope,
            );
            $engine->addVariables(
                $deviceScope,
                $device['raw_variables'] ?? null,
                (string) ($device['variables_field_path'] ?? ('devices.' . (string) $device['id'] . '.variables')),
                (string) ($device['variables_source_file'] ?? $device['sourceFile']),
                (string) $device['id'],
            );
            $deviceScopes[$label] = $deviceScope;
        }

        foreach ($instance->children as $child) {
            $this->buildScopes($child, $scope, $engine, $topologyScopes, $deviceScopes);
        }

        return $scope;
    }

    /**
     * @param array<int, VariableScope> $topologyScopes
     * @param array<string, VariableScope> $byLabel
     */
    private function mapTopologyScopesByLabel(
        TopologyInstance $instance,
        array $topologyScopes,
        array &$byLabel,
    ): void {
        $byLabel[$instance->pathLabel()] = $topologyScopes[spl_object_id($instance)];
        foreach ($instance->children as $child) {
            $this->mapTopologyScopesByLabel($child, $topologyScopes, $byLabel);
        }
    }

    /**
     * @param array<int, VariableScope> $topologyScopes
     * @param array<int, array<string, mixed>> $rendered
     */
    private function renderTopologyMetadataTree(
        TopologyInstance $instance,
        VariableEngine $engine,
        array $topologyScopes,
        array &$rendered,
    ): void {
        $oid = spl_object_id($instance);
        $rendered[$oid] = $this->renderMetadata(
            $instance->metadataRaw,
            'Topology',
            $topologyScopes[$oid],
            $engine,
            $instance->sourceFile,
            $instance->definitionId,
            [],
        );
        foreach ($instance->children as $child) {
            $this->renderTopologyMetadataTree($child, $engine, $topologyScopes, $rendered);
        }
    }

    /**
     * @param array<int, VariableScope> $topologyScopes
     * @param array<int, array<string, array<string, mixed>>> $rendered
     */
    private function renderNetworksTree(
        TopologyInstance $instance,
        VariableEngine $engine,
        array $topologyScopes,
        array &$rendered,
    ): void {
        $oid = spl_object_id($instance);
        $scope = $topologyScopes[$oid];
        $networks = [];
        foreach ($instance->networks as $key => $options) {
            $options = $options;
            if (is_string($options['name'] ?? null) && str_contains((string) $options['name'], '{{')) {
                $fieldPath = 'networks.' . (string) $key . '.name';
                $renderedName = trim($engine->renderText(
                    (string) $options['name'],
                    $scope,
                    $instance->sourceFile,
                    $fieldPath,
                    (string) $key,
                ));
                if ($renderedName === '') {
                    $renderedName = (string) $key;
                }
                $this->assertRenderedText(
                    $renderedName,
                    'Network "' . $key . '" name',
                    $instance->sourceFile,
                    $fieldPath,
                    (string) $key,
                    LabLimits::MAX_NAME_BYTES,
                );
                $options['name'] = $renderedName;
            }
            $networks[(string) $key] = $options;
        }
        $rendered[$oid] = $networks;
        foreach ($instance->children as $child) {
            $this->renderNetworksTree($child, $engine, $topologyScopes, $rendered);
        }
    }

    /**
     * @param array<int, VariableScope> $topologyScopes
     * @param array<int, list<array<string, mixed>>> $rendered
     */
    private function renderLinksTree(
        TopologyInstance $instance,
        VariableEngine $engine,
        array $topologyScopes,
        array &$rendered,
    ): void {
        $oid = spl_object_id($instance);
        $scope = $topologyScopes[$oid];
        $links = [];
        foreach ($instance->links as $index => $link) {
            $copy = $link;
            if (is_string($copy['name'] ?? null) && str_contains((string) $copy['name'], '{{')) {
                $fieldPath = 'links[' . $index . '].name';
                $renderedName = trim($engine->renderText(
                    (string) $copy['name'],
                    $scope,
                    $instance->sourceFile,
                    $fieldPath,
                    $instance->definitionId,
                ));
                if ($renderedName === '') {
                    $copy['name'] = null;
                } else {
                    $this->assertRenderedText(
                        $renderedName,
                        'Link ' . ($index + 1) . ' name',
                        $instance->sourceFile,
                        $fieldPath,
                        $instance->definitionId,
                        LabLimits::MAX_NAME_BYTES,
                    );
                    $copy['name'] = $renderedName;
                }
            }
            $links[] = $copy;
        }
        $rendered[$oid] = $links;
        foreach ($instance->children as $child) {
            $this->renderLinksTree($child, $engine, $topologyScopes, $rendered);
        }
    }

    /**
     * @param array<array-key, VariableScope> $deviceScopes
     * @param list<array<string, mixed>> $records
     */
    private function renderDevicesTree(
        TopologyInstance $instance,
        VariableEngine $engine,
        array $deviceScopes,
        string $rootSourceFile,
        CompositionBudget $budget,
        array &$records,
    ): void {
        foreach ($instance->devices as $index => $device) {
            $deviceId = (string) $device['id'];
            $path = $device['path'];
            $pathKey = $path->render();
            $deviceScope = $deviceScopes[$pathKey];
            $entryFieldPath = (string) ($device['entry_field_path'] ?? ('devices[' . $index . ']'));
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
                    'fieldPath' => $entryFieldPath . '.' . $field,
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
                : $entryFieldPath;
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
                (string) ($device['config_declaring_file'] ?? $rootSourceFile),
                (string) ($device['config_field_path'] ?? 'config'),
                $deviceId,
            );
            $budget->addRenderedConfigBytes(
                strlen((string) $renderedConfig['config']),
                (string) ($device['config_declaring_file'] ?? $rootSourceFile),
                (string) ($device['config_field_path'] ?? 'config'),
                $pathKey,
            );

            $records[] = [
                'id' => $deviceId,
                'name' => (string) $deviceMetadata['name'],
                'metadata' => $deviceMetadata,
                'path' => $path,
                'pathKey' => $pathKey,
                'topology' => $instance,
                'properties' => $spec,
                'config' => $renderedConfig['config'],
                'config_fragments' => $renderedConfig['fragments'],
                'position' => $device['position'] ?? [],
                'sourceFile' => $device['sourceFile'],
                'entryFieldPath' => $entryFieldPath,
                'definitionSource' => $device['definitionSource'] ?? null,
                'definitionId' => $device['definitionId'] ?? null,
            ];
        }
        foreach ($instance->children as $child) {
            $this->renderDevicesTree($child, $engine, $deviceScopes, $rootSourceFile, $budget, $records);
        }
    }

    /**
     * Process a topology instance depth-first: declared networks, its own
     * generated link networks in declaration order, then child instances.
     *
     * @param array<int, array<string, array<string, mixed>>> $renderedNetworks
     * @param array<int, list<array<string, mixed>>> $renderedLinks
     * @param array<int, array<string, array<string, mixed>>> $deviceMaps
     * @param array<int, array<string, TopologyInstance>> $childMaps
     * @param list<array<string, mixed>> $networksPayload
     * @param array<int, array<string, string>> $networkIdsByInstance
     * @param array<int, list<array<string, mixed>>> $instanceNetworks
     * @param array<string, array<int, string>> $attachments
     * @param list<array<string, mixed>> $resolvedLinks
     */
    private function processInstanceGraph(
        TopologyInstance $instance,
        array $renderedNetworks,
        array $renderedLinks,
        array $deviceMaps,
        array $childMaps,
        array &$networksPayload,
        array &$networkIdsByInstance,
        array &$instanceNetworks,
        array &$attachments,
        array &$resolvedLinks,
        int &$linkCount,
        int &$generatedNetworks,
        int &$globalLinkOrdinal,
    ): void {
        $oid = spl_object_id($instance);
        $scopeLabel = $instance->pathLabel();
        $instanceNetworks[$oid] = [];
        foreach (($renderedNetworks[$oid] ?? []) as $key => $options) {
            $flatId = (string) (count($networksPayload) + 1);
            $networkIdsByInstance[$oid][(string) $key] = $flatId;
            $network = [
                'id' => $flatId,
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
            $instanceNetworks[$oid][] = [
                'key' => (string) $key,
                'flatNetworkId' => $flatId,
                'kind' => 'declared',
                'name' => (string) $options['name'],
            ];
        }

        foreach (($renderedLinks[$oid] ?? []) as $index => $link) {
            $globalLinkOrdinal++;
            $ordinal = $globalLinkOrdinal;
            $endpoints = [];
            foreach (($link['endpoints'] ?? []) as $endpointIndex => $endpoint) {
                $endpoints[] = $this->resolveLinkEndpoint(
                    $instance,
                    $endpoint,
                    $index,
                    (int) $endpointIndex,
                    $networkIdsByInstance,
                    $deviceMaps,
                    $childMaps,
                );
            }
            $first = $endpoints[0] ?? null;
            $second = $endpoints[1] ?? null;
            if (!is_array($first) || !is_array($second)) {
                throw ComposeException::error(
                    'invalid_link',
                    'Link ' . ($index + 1) . ': endpoints must resolve to two endpoints.',
                    $instance->sourceFile,
                    'links[' . $index . '].endpoints',
                    $instance->definitionId,
                );
            }
            if ($first['kind'] === 'network' && $second['kind'] === 'network') {
                throw ComposeException::error(
                    'invalid_link',
                    'Link ' . ($index + 1) . ': network-to-network links are not supported.',
                    $instance->sourceFile,
                    'links[' . $index . '].endpoints',
                    $instance->definitionId,
                );
            }
            if ($first['kind'] === 'device'
                && $second['kind'] === 'device'
                && $first['device'] === $second['device']
            ) {
                throw ComposeException::error(
                    'self_link',
                    'Link ' . ($index + 1) . ': a device cannot link to itself.',
                    $instance->sourceFile,
                    'links[' . $index . '].endpoints',
                    (string) $first['device'],
                );
            }
            $originalEndpoints = [];
            foreach (($link['endpoints'] ?? []) as $rawEndpoint) {
                $originalEndpoints[] = $this->originalLinkEndpoint($rawEndpoint);
            }
            if ($first['kind'] === 'device' && $second['kind'] === 'device') {
                $generatedNetworks++;
                $flatId = (string) (count($networksPayload) + 1);
                $generatedName = is_string($link['name'] ?? null) && $link['name'] !== ''
                    ? $link['name']
                    : 'link-' . $generatedNetworks;
                $networksPayload[] = [
                    'id' => $flatId,
                    'name' => $generatedName,
                    'type' => 'bridge',
                    'attributes' => [],
                ];
                $instanceNetworks[$oid][] = [
                    'key' => null,
                    'flatNetworkId' => $flatId,
                    'kind' => 'generated',
                    'name' => $generatedName,
                    'linkOrdinal' => $ordinal,
                ];
                $this->attach(
                    $attachments,
                    $first,
                    $flatId,
                    $instance->sourceFile,
                    'links[' . $index . ']',
                    $instance->definitionId,
                );
                $this->attach(
                    $attachments,
                    $second,
                    $flatId,
                    $instance->sourceFile,
                    'links[' . $index . ']',
                    $instance->definitionId,
                );
                $linkCount += 2;
                $resolvedLinks[] = [
                    'ordinal' => $ordinal,
                    'localOrdinal' => $index + 1,
                    'scope' => $scopeLabel,
                    'scopeSegments' => $instance->pathSegments,
                    'declaringDefinitionId' => $instance->definitionId,
                    'declaringSourceFile' => $instance->sourceFile,
                    'kind' => 'device-device',
                    'flatNetworkId' => $flatId,
                    'networkOwnerScope' => $scopeLabel,
                    'generatedNetwork' => true,
                    'endpoints' => [
                        $this->resolvedLinkEndpoint($first),
                        $this->resolvedLinkEndpoint($second),
                    ],
                    'originalEndpoints' => $originalEndpoints,
                ];
                continue;
            }
            $deviceEndpoint = $first['kind'] === 'device' ? $first : $second;
            $networkEndpoint = $first['kind'] === 'network' ? $first : $second;
            $flatId = (string) $networkEndpoint['flatNetworkId'];
            $this->attach(
                $attachments,
                $deviceEndpoint,
                $flatId,
                $instance->sourceFile,
                'links[' . $index . ']',
                $instance->definitionId,
            );
            $linkCount++;
            $resolvedLinks[] = [
                'ordinal' => $ordinal,
                'localOrdinal' => $index + 1,
                'scope' => $scopeLabel,
                'scopeSegments' => $instance->pathSegments,
                'declaringDefinitionId' => $instance->definitionId,
                'declaringSourceFile' => $instance->sourceFile,
                'kind' => 'device-network',
                'flatNetworkId' => $flatId,
                'networkOwnerScope' => $scopeLabel,
                'generatedNetwork' => false,
                'endpoints' => [
                    $this->resolvedLinkEndpoint($first),
                    $this->resolvedLinkEndpoint($second),
                ],
                'originalEndpoints' => $originalEndpoints,
            ];
        }

        foreach ($instance->children as $child) {
            $this->processInstanceGraph(
                $child,
                $renderedNetworks,
                $renderedLinks,
                $deviceMaps,
                $childMaps,
                $networksPayload,
                $networkIdsByInstance,
                $instanceNetworks,
                $attachments,
                $resolvedLinks,
                $linkCount,
                $generatedNetworks,
                $globalLinkOrdinal,
            );
        }
    }

    /**
     * @param array<string, mixed> $endpoint
     * @param array<int, array<string, string>> $networkIdsByInstance
     * @param array<int, array<string, array<string, mixed>>> $deviceMaps
     * @param array<int, array<string, TopologyInstance>> $childMaps
     * @return array<string, mixed>
     */
    private function resolveLinkEndpoint(
        TopologyInstance $instance,
        array $endpoint,
        int $linkIndex,
        int $endpointIndex,
        array $networkIdsByInstance,
        array $deviceMaps,
        array $childMaps,
    ): array {
        if (($endpoint['kind'] ?? null) === 'network') {
            $key = (string) $endpoint['network'];
            $flatId = $networkIdsByInstance[spl_object_id($instance)][$key] ?? null;
            if ($flatId === null) {
                throw ComposeException::error(
                    'unknown_reference',
                    'Link ' . ($linkIndex + 1) . ': network "' . $key . '" is not declared in this topology instance.',
                    $instance->sourceFile,
                    (string) ($endpoint['fieldPath'] ?? ('links[' . $linkIndex . '].endpoints[' . $endpointIndex . '].network')),
                    $key,
                );
            }

            return [
                'kind' => 'network',
                'network' => $key,
                'flatNetworkId' => $flatId,
                'scope' => $instance->pathLabel(),
                'scopeSegments' => $instance->pathSegments,
            ];
        }
        $segments = is_array($endpoint['deviceSegments'] ?? null) ? $endpoint['deviceSegments'] : [];
        $deviceRef = (string) ($endpoint['deviceRef'] ?? implode('.', $segments));
        $fieldPath = (string) ($endpoint['deviceFieldPath'] ?? ($endpoint['fieldPath'] ?? ('links[' . $linkIndex . '].endpoints[' . $endpointIndex . ']')));
        $current = $instance;
        $count = count($segments);
        for ($i = 0; $i < $count - 1; $i++) {
            $child = $childMaps[spl_object_id($current)][$segments[$i]] ?? null;
            if (!$child instanceof TopologyInstance) {
                throw ComposeException::error(
                    'unknown_reference',
                    'Link ' . ($linkIndex + 1) . ': device "' . $deviceRef
                        . '" is not declared below topology instance "' . $instance->pathLabel() . '".',
                    $instance->sourceFile,
                    $fieldPath,
                    $deviceRef,
                );
            }
            $current = $child;
        }
        $localId = $count > 0 ? (string) $segments[$count - 1] : '';
        $device = $deviceMaps[spl_object_id($current)][$localId] ?? null;
        if (!is_array($device)) {
            throw ComposeException::error(
                'unknown_reference',
                'Link ' . ($linkIndex + 1) . ': device "' . $deviceRef
                    . '" is not declared below topology instance "' . $instance->pathLabel() . '".',
                $instance->sourceFile,
                $fieldPath,
                $deviceRef,
            );
        }
        $path = $device['path'];
        /** @var ResourcePath $path */
        $full = $path->render();

        return [
            'kind' => 'device',
            'device' => $full,
            'devicePathSegments' => $path->segments(),
            'interface' => (string) $endpoint['interface'],
            'port' => (int) $endpoint['port'],
            'portName' => (string) ($endpoint['portName'] ?? $endpoint['interface']),
            'declaredDevice' => $deviceRef,
            'declaredScope' => $instance->pathLabel(),
        ];
    }

    /**
     * @param array<string, mixed> $endpoint
     * @return array<string, mixed>
     */
    private function originalLinkEndpoint(array $endpoint): array
    {
        if (($endpoint['kind'] ?? null) === 'network') {
            return ['kind' => 'network', 'network' => $endpoint['network']];
        }

        return [
            'kind' => 'device',
            'device' => (string) ($endpoint['deviceRef'] ?? ''),
            'interface' => (string) ($endpoint['interface'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $endpoint
     * @return array<string, mixed>
     */
    private function resolvedLinkEndpoint(array $endpoint): array
    {
        if ($endpoint['kind'] === 'network') {
            return [
                'kind' => 'network',
                'network' => $endpoint['network'],
                'flatNetworkId' => $endpoint['flatNetworkId'],
                'scope' => $endpoint['scope'],
                'scopeSegments' => $endpoint['scopeSegments'],
            ];
        }

        return [
            'kind' => 'device',
            'device' => $endpoint['device'],
            'devicePathSegments' => $endpoint['devicePathSegments'],
            'interface' => $endpoint['interface'],
            'port' => $endpoint['port'],
            'declaredDevice' => $endpoint['declaredDevice'],
            'declaredScope' => $endpoint['declaredScope'],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $renderedMetadata
     * @param array<int, list<array<string, mixed>>> $deviceSummariesByInstance
     * @param array<int, list<array<string, mixed>>> $instanceNetworks
     * @return array<string, mixed>
     */
    private function buildInstanceTree(
        TopologyInstance $instance,
        array $renderedMetadata,
        array $deviceSummariesByInstance,
        array $instanceNetworks,
        ProjectSnapshot $snapshot,
    ): array {
        $oid = spl_object_id($instance);
        $children = [];
        foreach ($instance->children as $child) {
            $children[] = $this->buildInstanceTree(
                $child,
                $renderedMetadata,
                $deviceSummariesByInstance,
                $instanceNetworks,
                $snapshot,
            );
        }

        return [
            'id' => $instance->instanceId,
            'instanceId' => $instance->instanceId,
            'path' => $instance->pathLabel(),
            'pathSegments' => $instance->pathSegments,
            'kind' => 'Topology',
            'definitionId' => $instance->definitionId,
            'sourceFile' => $instance->sourceFile,
            'sourceSha256' => $snapshot->sha256($instance->sourceFile),
            'parentSourceFile' => $instance->parentSourceFile,
            'instanceFieldPath' => $instance->instanceFieldPath,
            'metadata' => $renderedMetadata[$oid],
            'devices' => $deviceSummariesByInstance[$oid] ?? [],
            'networks' => $instanceNetworks[$oid] ?? [],
            'children' => $children,
        ];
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
            $this->assertRenderedText(
                $name,
                'metadata.name',
                $nameOrigin['sourceFile'],
                $nameOrigin['fieldPath'],
                $nameOrigin['resourceId'],
            );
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
        $this->assertRenderedText($name, 'metadata.name', $sourceFile, $fieldPath, $resourceId);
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
}
