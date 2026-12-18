<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;
use TeraLab\Api\Labs\LabYamlLayout;
use TeraLab\Api\Policy\IconPolicy;
use TeraLab\Api\Policy\PicturePolicy;
use TeraLab\Api\Templates\TemplateRepository;

/**
 * Transport-neutral composition planner for the flat v2 envelope.
 *
 * M1 flattens inline devices, local networks and links into the ordinary
 * LabService payload plus composition metadata and a stable node-ID mapping.
 * It reads templates and writes nothing.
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
        $metadata = $loaded['metadata'];
        $resourceId = (string) $metadata['id'];
        $devices = $loaded['devices'];
        $links = $loaded['links'];

        $networksPayload = [];
        $networkIds = [];
        foreach ($loaded['networks'] as $key => $options) {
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
        foreach ($devices as $device) {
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
        foreach ($devices as $device) {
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
                'config' => (string) ($device['config'] ?? ''),
                'interfaces' => $interfaces,
                'attributes' => [],
            ];
            $position = is_array($device['position'] ?? null) ? $device['position'] : [];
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
                'sourceFile' => $device['sourceFile'] ?? $sourceFile,
                'definitionSource' => $device['definitionSource'] ?? null,
                'definitionId' => $device['definitionId'] ?? null,
                'configFragments' => $device['config_fragments'] ?? [],
            ];
        }

        $layoutOptions = $loaded['layout'];
        if ($layoutOptions['root'] !== null) {
            $rootName = null;
            foreach ($devices as $device) {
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
        $topologyMetadata = is_array($loaded['topologyMetadata'] ?? null) ? $loaded['topologyMetadata'] : [];
        $composition = [
            'version' => 1,
            'api_version' => V2Document::API_VERSION,
            'kind' => $loaded['kind'],
            'definition_id' => $resourceId,
            'root' => $rootFile,
            'topology_definition_id' => $topologyMetadata['id'] ?? null,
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
        );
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
