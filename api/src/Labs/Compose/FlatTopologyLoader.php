<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;

/**
 * Strict loader for flat v2 project documents: a Lab envelope referencing one
 * root Topology source, or a root Topology document, with inline or
 * Device-file-backed devices, local networks, structured links and config
 * fragments. Variable blocks are loaded raw for PlanService to resolve; nested
 * topologies and IPAM are rejected until their milestones.
 */
final class FlatTopologyLoader
{
    private const LAB_FIELDS = ['apiVersion', 'kind', 'metadata', 'layout', 'topology', 'variables'];
    private const TOPOLOGY_FIELDS = ['apiVersion', 'kind', 'metadata', 'devices', 'networks', 'links', 'variables'];
    private const TOPOLOGY_SOURCE_FIELDS = ['source'];

    private const UNSUPPORTED_FIELDS = [
        'address_pools' => 'IP address pools are not supported in this milestone.',
        'address_allocations' => 'Address allocations are not supported in this milestone.',
        'topologies' => 'Nested topologies are not supported in this milestone.',
    ];

    private const OVERRIDE_FIELDS = [
        'image', 'ram', 'cpu', 'ports', 'console', 'serial', 'nvram', 'delay', 'icon',
        'iso', 'kernel', 'initrd', 'append', 'platform', 'nic', 'machine', 'uuid', 'sat',
        'position', 'config',
    ];

    private readonly YamlReader $reader;
    private readonly LayoutPlanner $layoutPlanner;
    private readonly DeviceLoader $devices;
    private readonly NetworkOptionsResolver $networks;
    private readonly InterfaceGrammar $interfaces;
    private readonly ConfigResolver $configResolver;

    /** @var array<string, array<string, mixed>> device definition path => loaded result */
    private array $deviceCache = [];

    public function __construct(
        NodeSpecResolver $nodes,
        ?LayoutPlanner $layoutPlanner = null,
        ?NetworkOptionsResolver $networks = null,
        ?InterfaceGrammar $interfaces = null,
        ?ConfigResolver $configResolver = null,
    ) {
        $this->reader = new YamlReader();
        $this->layoutPlanner = $layoutPlanner ?? new LayoutPlanner(new \TeraLab\Api\Labs\LabYamlLayout(), $this->reader);
        $this->configResolver = $configResolver ?? new ConfigResolver();
        $this->devices = new DeviceLoader($nodes, $this->configResolver);
        if ($networks !== null) {
            $this->networks = $networks;
        } else {
            $this->networks = new NetworkOptionsResolver(
                new \TeraLab\Api\Policy\IconPolicy($nodes->root()),
            );
        }
        $this->interfaces = $interfaces ?? new InterfaceGrammar();
    }

    /**
     * Backwards-compatible single-file entry point used by M1 callers/tests.
     *
     * @return array<string, mixed>
     */
    public function load(string $yaml, string $sourceFile = 'lab.yaml'): array
    {
        $snapshot = ProjectSnapshot::fromSingleYaml($yaml, $sourceFile);
        $manifest = new ProjectManifest($snapshot);

        return $this->loadProject($snapshot, (string) $snapshot->root(), $manifest);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadProject(ProjectSnapshot $snapshot, string $rootFile, ProjectManifest $manifest): array
    {
        $this->deviceCache = [];
        $manifest->mark($rootFile);
        $yaml = $snapshot->content($rootFile);
        if ($yaml === null) {
            throw ComposeException::error(
                'root_not_found',
                'Project root "' . $rootFile . '" is not present in the project.',
                $rootFile,
            );
        }
        $this->assertUniqueDefinitionIds($snapshot);
        $document = V2Document::parseYaml($yaml, $rootFile);
        $envelope = V2Document::envelope($document, $rootFile);
        $kind = $envelope['kind'];
        if ($kind === 'Device') {
            throw ComposeException::error(
                'unsupported_root_kind',
                'A Device document cannot be planned or imported as a lab.',
                $rootFile,
                'kind',
            );
        }
        if ($kind === 'Lab') {
            return $this->loadLab($document, $rootFile, $snapshot, $manifest);
        }

        $loaded = $this->loadTopologyDocument($document, $rootFile, $snapshot, $manifest);
        $loaded['rootFile'] = $rootFile;
        $loaded['topologyMetadata'] = $loaded['metadata'];
        $loaded['topologySource'] = ['path' => $rootFile, 'sha256' => $snapshot->sha256($rootFile)];
        $loaded['topology_variables'] = $loaded['variables'] ?? null;
        $loaded['topology_variables_source_file'] = $rootFile;
        $loaded['topology_variables_field_path'] = 'variables';
        $loaded['lab_variables'] = null;
        $loaded['lab_variables_source_file'] = null;
        $loaded['lab_variables_field_path'] = 'variables';

        return $loaded;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function loadLab(
        array $document,
        string $sourceFile,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        foreach (self::UNSUPPORTED_FIELDS as $field => $message) {
            if (array_key_exists($field, $document)) {
                V2Document::unsupportedField($field, $sourceFile, $field, null, $message);
            }
        }
        V2Document::assertKnownFields($document, self::LAB_FIELDS, $sourceFile, '', null, 'Document');
        $metadata = V2Document::metadata($document, 'Lab', $sourceFile);
        $resourceId = (string) $metadata['id'];
        $layout = ['mode' => 'tree', 'root' => null, 'spacing' => 240];
        try {
            $layout = $this->layoutPlanner->options($document['layout'] ?? null);
        } catch (HttpException $exception) {
            throw ComposeException::error(
                'invalid_layout',
                $exception->getMessage(),
                $sourceFile,
                'layout',
                $resourceId,
            );
        }
        if (!array_key_exists('topology', $document)) {
            throw ComposeException::error(
                'missing_field',
                'topology is required for a Lab document.',
                $sourceFile,
                'topology',
                $resourceId,
            );
        }
        $topologyRef = V2Document::requireMapping(
            $document['topology'],
            'topology must be a mapping with a source path.',
            $sourceFile,
            'topology',
            $resourceId,
        );
        V2Document::assertKnownFields($topologyRef, self::TOPOLOGY_SOURCE_FIELDS, $sourceFile, 'topology', $resourceId, 'topology');
        $source = $topologyRef['source'] ?? null;
        if (!is_string($source) || trim($source) === '') {
            throw ComposeException::error(
                'missing_field',
                'topology.source must be a relative path to a Topology document.',
                $sourceFile,
                'topology.source',
                $resourceId,
            );
        }
        $topologyPath = $snapshot->resolveReference($sourceFile, $source, 'topology.source', $resourceId);
        $manifest->mark($topologyPath);
        $topologyYaml = $snapshot->content($topologyPath);
        if ($topologyYaml === null) {
            throw ComposeException::error(
                'file_not_found',
                'Referenced topology file "' . $source . '" was not found.',
                $sourceFile,
                'topology.source',
                $resourceId,
            );
        }
        $topologyDocument = V2Document::parseYaml($topologyYaml, $topologyPath);
        $topologyEnvelope = V2Document::envelope($topologyDocument, $topologyPath);
        if ($topologyEnvelope['kind'] !== 'Topology') {
            throw ComposeException::error(
                'wrong_kind',
                'topology.source must reference a Topology document.',
                $sourceFile,
                'topology.source',
                $resourceId,
            );
        }
        $loaded = $this->loadTopologyDocument($topologyDocument, $topologyPath, $snapshot, $manifest);
        $topologyMetadata = $loaded['metadata'];
        $loaded['topology_variables'] = $loaded['variables'] ?? null;
        $loaded['topology_variables_source_file'] = $topologyPath;
        $loaded['topology_variables_field_path'] = 'variables';
        $loaded['lab_variables'] = $document['variables'] ?? null;
        $loaded['lab_variables_source_file'] = $sourceFile;
        $loaded['lab_variables_field_path'] = 'variables';
        $loaded['kind'] = 'Lab';
        $loaded['metadata'] = $metadata;
        $loaded['layout'] = $layout;
        $loaded['rootFile'] = $sourceFile;
        $loaded['sourceFile'] = $topologyPath;
        $loaded['definitionId'] = $resourceId;
        $loaded['topologyMetadata'] = $topologyMetadata;
        $loaded['topologySource'] = ['path' => $topologyPath, 'sha256' => $snapshot->sha256($topologyPath)];
        $loaded['apiVersion'] = V2Document::API_VERSION;

        return $loaded;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function loadTopologyDocument(
        array $document,
        string $sourceFile,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        foreach (self::UNSUPPORTED_FIELDS as $field => $message) {
            if (array_key_exists($field, $document)) {
                V2Document::unsupportedField($field, $sourceFile, $field, null, $message);
            }
        }
        if (array_key_exists('topology', $document)) {
            V2Document::unsupportedField(
                'topology',
                $sourceFile,
                'topology',
                null,
                'External topology sources are only valid in a Lab envelope.',
            );
        }
        V2Document::assertKnownFields($document, self::TOPOLOGY_FIELDS, $sourceFile, '', null, 'Document');
        $envelope = V2Document::envelope($document, $sourceFile);
        if ($envelope['kind'] !== 'Topology') {
            throw ComposeException::error(
                'wrong_kind',
                'Expected a Topology document.',
                $sourceFile,
                'kind',
            );
        }
        $metadata = V2Document::metadata($document, 'Topology', $sourceFile);
        $resourceId = (string) $metadata['id'];
        $devices = $this->parseDevices($document['devices'] ?? null, $sourceFile, $resourceId, $snapshot, $manifest);
        $deviceIds = [];
        foreach ($devices as $device) {
            $deviceIds[$device['id']] = true;
        }
        $networks = $this->parseNetworks($document['networks'] ?? null, $sourceFile, $resourceId);
        $links = $this->parseLinks(
            $document['links'] ?? null,
            $deviceIds,
            array_fill_keys(array_keys($networks), true),
            $sourceFile,
            $resourceId,
        );

        return [
            'apiVersion' => $envelope['apiVersion'],
            'kind' => 'Topology',
            'sourceFile' => $sourceFile,
            'metadata' => $metadata,
            'layout' => ['mode' => 'tree', 'root' => null, 'spacing' => 240],
            'devices' => $devices,
            'networks' => $networks,
            'links' => $links,
            'topologyMetadata' => $metadata,
            'definitionId' => $resourceId,
            'topologySource' => ['path' => $sourceFile, 'sha256' => $snapshot->sha256($sourceFile)],
            'variables' => $document['variables'] ?? null,
        ];
    }

    private function assertUniqueDefinitionIds(ProjectSnapshot $snapshot): void
    {
        $seen = [];
        foreach ($snapshot->paths() as $path) {
            $lower = strtolower($path);
            if (!str_ends_with($lower, '.yaml') && !str_ends_with($lower, '.yml')) {
                continue;
            }
            $contents = $snapshot->content($path);
            if ($contents === null) {
                continue;
            }
            try {
                $document = $this->reader->parse($contents);
            } catch (\Throwable) {
                continue;
            }
            if (($document['apiVersion'] ?? null) !== V2Document::API_VERSION) {
                continue;
            }
            $kind = $document['kind'] ?? null;
            if (!is_string($kind) || !in_array($kind, ['Device', 'Topology'], true)) {
                continue;
            }
            $metadata = $document['metadata'] ?? null;
            $id = is_array($metadata) ? ($metadata['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $key = $kind . ':' . $id;
            if (isset($seen[$key])) {
                throw ComposeException::error(
                    'duplicate_id',
                    'Duplicate ' . $kind . ' definition id "' . $id . '" in "' . $seen[$key] . '" and "' . $path . '".',
                    $path,
                    'metadata.id',
                    $id,
                );
            }
            $seen[$key] = $path;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDeviceDefinition(
        string $path,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        if (isset($this->deviceCache[$path])) {
            return $this->deviceCache[$path];
        }
        $manifest->mark($path);
        $yaml = $snapshot->content($path);
        if ($yaml === null) {
            throw ComposeException::error('file_not_found', 'Device definition "' . $path . '" was not found.', $path);
        }
        $loaded = $this->devices->load($yaml, $path, false);
        $this->deviceCache[$path] = $loaded;

        return $loaded;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseDevices(
        mixed $value,
        string $sourceFile,
        string $resourceId,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        if ($value === null) {
            throw ComposeException::error('missing_field', 'devices is required.', $sourceFile, 'devices', $resourceId);
        }
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw ComposeException::error(
                'invalid_type',
                'devices must be a non-empty list of device entries.',
                $sourceFile,
                'devices',
                $resourceId,
            );
        }
        $devices = [];
        $seen = [];
        foreach ($value as $index => $entry) {
            $basePath = 'devices[' . $index . ']';
            $entry = V2Document::requireMapping(
                $entry,
                'Each device entry must be a mapping.',
                $sourceFile,
                $basePath,
                $resourceId,
            );
            $id = $entry['id'] ?? null;
            if (!ComposeIdentifier::isValid($id)) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Device id must be a short identifier using letters, digits, "_" and "-".',
                    $sourceFile,
                    $basePath . '.id',
                    $resourceId,
                );
            }
            /** @var string $id */
            if (isset($seen[$id])) {
                throw ComposeException::error(
                    'duplicate_id',
                    'Duplicate device id "' . $id . '".',
                    $sourceFile,
                    $basePath . '.id',
                    $id,
                );
            }
            $seen[$id] = true;
            if (array_key_exists('source', $entry)) {
                $devices[] = $this->parseSourcedDevice(
                    $id,
                    $entry,
                    $basePath,
                    $index,
                    $sourceFile,
                    $resourceId,
                    $snapshot,
                    $manifest,
                );
                continue;
            }
            if (array_key_exists('overrides', $entry)) {
                throw ComposeException::error(
                    'invalid_device_entry',
                    'Device "' . $id . '": overrides is only valid with source.',
                    $sourceFile,
                    $basePath . '.overrides',
                    $id,
                );
            }
            $devices[] = $this->parseInlineDevice($id, $entry, $basePath, $sourceFile, $snapshot, $manifest);
        }

        return $devices;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function parseSourcedDevice(
        string $id,
        array $entry,
        string $basePath,
        int $index,
        string $sourceFile,
        string $resourceId,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        $directKeys = array_diff(array_keys($entry), ['id', 'source', 'overrides']);
        if ($directKeys !== []) {
            $field = (string) reset($directKeys);
            throw ComposeException::error(
                'invalid_device_entry',
                'Device "' . $id . '": source cannot be combined with direct device properties.',
                $sourceFile,
                $basePath . '.' . $field,
                $id,
            );
        }
        $source = $entry['source'];
        if (!is_string($source) || trim($source) === '') {
            throw ComposeException::error(
                'invalid_type',
                'Device "' . $id . '": source must be a relative device file path.',
                $sourceFile,
                $basePath . '.source',
                $id,
            );
        }
        $devicePath = $snapshot->resolveReference($sourceFile, $source, $basePath . '.source', $id);
        $definition = $this->loadDeviceDefinition($devicePath, $snapshot, $manifest);
        $definitionId = (string) ($definition['id'] ?? '');
        $definitionMetadata = is_array($definition['metadata'] ?? null) ? $definition['metadata'] : [];
        $name = is_string($definitionMetadata['name'] ?? null) && $definitionMetadata['name'] !== ''
            ? (string) $definitionMetadata['name']
            : $definitionId;
        $rawBody = is_array($definition['raw_properties'] ?? null) ? $definition['raw_properties'] : [];
        $propertySources = [];
        foreach (array_keys($rawBody) as $field) {
            $propertySources[(string) $field] = [
                'sourceFile' => $devicePath,
                'fieldPath' => (string) $field,
                'resourceId' => $definitionId,
            ];
        }
        $rawVariables = $definition['variables'] ?? null;
        $variablesSourceFile = $devicePath;
        $variablesFieldPath = 'variables';
        $baseConfigSpec = is_array($definition['config'] ?? null)
            ? $definition['config']
            : ['startup' => []];
        $position = [];
        $configSpec = $baseConfigSpec;
        $configDeclaringFile = $devicePath;
        $configFieldPath = 'config';
        if (array_key_exists('overrides', $entry) && $entry['overrides'] !== null) {
            $overrides = V2Document::requireMapping(
                $entry['overrides'],
                'Device "' . $id . '": overrides must be a mapping.',
                $sourceFile,
                $basePath . '.overrides',
                $id,
            );
            if (array_key_exists('template', $overrides)) {
                throw ComposeException::error(
                    'override_not_allowed',
                    'Device "' . $id . '": template cannot be overridden.',
                    $sourceFile,
                    $basePath . '.overrides.template',
                    $id,
                );
            }
            foreach (array_keys($overrides) as $field) {
                if (!in_array((string) $field, self::OVERRIDE_FIELDS, true)) {
                    throw ComposeException::error(
                        'unknown_field',
                        'Device "' . $id . '": unknown override field "' . (string) $field . '".',
                        $sourceFile,
                        $basePath . '.overrides.' . (string) $field,
                        $id,
                    );
                }
            }
            if (array_key_exists('position', $overrides)) {
                try {
                    $position = $this->reader->position($overrides['position'], 'Device "' . $id . '"');
                } catch (HttpException $exception) {
                    throw ComposeException::error(
                        'invalid_override',
                        $exception->getMessage(),
                        $sourceFile,
                        $basePath . '.overrides.position',
                        $id,
                    );
                }
            }
            if (array_key_exists('config', $overrides)) {
                $configSpec = $this->configResolver->normalize(
                    $overrides['config'],
                    $sourceFile,
                    $basePath . '.overrides.config',
                    $id,
                );
                $configDeclaringFile = $sourceFile;
                $configFieldPath = $basePath . '.overrides.config';
            }
            $overrideProps = $overrides;
            unset($overrideProps['position'], $overrideProps['config']);
            foreach ($overrideProps as $field => $value) {
                $rawBody[$field] = $value;
                $propertySources[(string) $field] = [
                    'sourceFile' => $sourceFile,
                    'fieldPath' => $basePath . '.overrides.' . (string) $field,
                    'resourceId' => $id,
                ];
            }
        }
        $loadedFragments = $this->configResolver->loadFragments(
            $configSpec,
            $configDeclaringFile,
            $configFieldPath,
            $id,
            $snapshot,
            $manifest,
        );

        return [
            'id' => $id,
            'name' => $name,
            'name_source' => [
                'sourceFile' => $devicePath,
                'fieldPath' => 'metadata.name',
                'resourceId' => $definitionId,
            ],
            'path' => ResourcePath::rootDevice($id),
            'raw_properties' => $rawBody,
            'property_sources' => $propertySources,
            'raw_variables' => $rawVariables,
            'variables_source_file' => $variablesSourceFile,
            'variables_field_path' => $variablesFieldPath,
            'raw_metadata' => $definitionMetadata,
            'config_spec' => $configSpec,
            'config_declaring_file' => $configDeclaringFile,
            'config_field_path' => $configFieldPath,
            'config_loaded' => $loadedFragments,
            'position' => $position,
            'sourceFile' => $sourceFile,
            'definitionSource' => $devicePath,
            'definitionId' => $definitionId,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function parseInlineDevice(
        string $id,
        array $entry,
        string $basePath,
        string $sourceFile,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        $name = $id;
        if (array_key_exists('name', $entry) && $entry['name'] !== null) {
            if (!is_string($entry['name'])) {
                throw ComposeException::error(
                    'invalid_type',
                    'Device name must be text.',
                    $sourceFile,
                    $basePath . '.name',
                    $id,
                );
            }
            $trimmed = trim($entry['name']);
            if ($trimmed !== '') {
                $name = $trimmed;
                $this->assertDisplayName($name, $sourceFile, $basePath . '.name', $id);
            }
        }
        $rawConfig = $entry['config'] ?? null;
        $configSpec = $this->configResolver->normalize(
            $rawConfig,
            $sourceFile,
            $basePath . '.config',
            $id,
        );
        $rawVariables = $entry['variables'] ?? null;
        $body = $entry;
        unset($body['id'], $body['name'], $body['config'], $body['variables']);
        $propertySources = [];
        foreach (array_keys($body) as $field) {
            $propertySources[(string) $field] = [
                'sourceFile' => $sourceFile,
                'fieldPath' => $basePath . '.' . (string) $field,
                'resourceId' => $id,
            ];
        }
        $loadedFragments = $this->configResolver->loadFragments(
            $configSpec,
            $sourceFile,
            $basePath . '.config',
            $id,
            $snapshot,
            $manifest,
        );

        return [
            'id' => $id,
            'name' => $name,
            'name_source' => [
                'sourceFile' => $sourceFile,
                'fieldPath' => $basePath . '.name',
                'resourceId' => $id,
            ],
            'path' => ResourcePath::rootDevice($id),
            'raw_properties' => $body,
            'property_sources' => $propertySources,
            'raw_variables' => $rawVariables,
            'variables_source_file' => $sourceFile,
            'variables_field_path' => $basePath . '.variables',
            'raw_metadata' => ['id' => $id, 'name' => $name, 'description' => ''],
            'config_spec' => $configSpec,
            'config_declaring_file' => $sourceFile,
            'config_field_path' => $basePath . '.config',
            'config_loaded' => $loadedFragments,
            'position' => [],
            'sourceFile' => $sourceFile,
            'definitionSource' => null,
            'definitionId' => null,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function parseNetworks(mixed $value, string $sourceFile, string $resourceId): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw ComposeException::error(
                'invalid_type',
                'networks must be a mapping of local network ids.',
                $sourceFile,
                'networks',
                $resourceId,
            );
        }
        $networks = [];
        foreach ($value as $key => $body) {
            $fieldPath = 'networks.' . (string) $key;
            if (!ComposeIdentifier::isValid($key)) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Network id must be a short identifier using letters, digits, "_" and "-".',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            /** @var string $key */
            try {
                $networks[$key] = $this->networks->options($key, $body);
            } catch (HttpException $exception) {
                $field = null;
                if (preg_match('/^Network "[^"]+": unknown field "([^"]+)"/', $exception->getMessage(), $match) === 1) {
                    $field = $match[1];
                } elseif (preg_match('/^Network "[^"]+": ([A-Za-z0-9_]+)/', $exception->getMessage(), $match) === 1) {
                    $field = $match[1];
                }
                $code = $field !== null && str_contains($exception->getMessage(), 'unknown field')
                    ? 'unknown_field'
                    : 'invalid_network';
                throw ComposeException::error(
                    $code,
                    $exception->getMessage(),
                    $sourceFile,
                    $field === null ? $fieldPath : $fieldPath . '.' . $field,
                    (string) $key,
                );
            }
        }

        return $networks;
    }

    /**
     * @param array<string, bool> $deviceIds
     * @param array<string, bool> $networkIds
     * @return list<array{endpoints: list<array<string, mixed>>, name: ?string}>
     */
    private function parseLinks(
        mixed $value,
        array $deviceIds,
        array $networkIds,
        string $sourceFile,
        string $resourceId,
    ): array {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw ComposeException::error(
                'invalid_type',
                'links must be a list of link entries.',
                $sourceFile,
                'links',
                $resourceId,
            );
        }
        $links = [];
        foreach ($value as $index => $entry) {
            $ordinal = $index + 1;
            $basePath = 'links[' . $index . ']';
            $entry = V2Document::requireMapping(
                $entry,
                'Each link entry must be a mapping.',
                $sourceFile,
                $basePath,
                $resourceId,
            );
            V2Document::assertKnownFields($entry, ['endpoints', 'name'], $sourceFile, $basePath, $resourceId, 'Link ' . $ordinal);
            $endpoints = $entry['endpoints'] ?? null;
            if (!is_array($endpoints) || !array_is_list($endpoints) || count($endpoints) !== 2) {
                throw ComposeException::error(
                    'invalid_value',
                    'Link ' . $ordinal . ': endpoints must list exactly two endpoints.',
                    $sourceFile,
                    $basePath . '.endpoints',
                    $resourceId,
                );
            }
            $name = null;
            if (array_key_exists('name', $entry) && $entry['name'] !== null) {
                $name = V2Document::requireString(
                    $entry['name'],
                    'Link ' . $ordinal . ': name must be text.',
                    $sourceFile,
                    $basePath . '.name',
                    $resourceId,
                    LabLimits::MAX_NAME_BYTES,
                );
                if (trim($name) === '') {
                    $name = null;
                } else {
                    $name = trim($name);
                    V2Document::guardHttp(
                        static fn () => (new YamlReader())->assertXmlSafe($name, 'Link ' . $ordinal . ': name'),
                        'invalid_value',
                        $sourceFile,
                        $basePath . '.name',
                        $resourceId,
                    );
                }
            }
            $resolved = [];
            foreach ($endpoints as $endpointIndex => $endpoint) {
                $resolved[] = $this->parseEndpoint(
                    $endpoint,
                    $ordinal,
                    $basePath . '.endpoints[' . $endpointIndex . ']',
                    $deviceIds,
                    $networkIds,
                    $sourceFile,
                    $resourceId,
                );
            }
            if ($resolved[0]['kind'] === 'network' && $resolved[1]['kind'] === 'network') {
                throw ComposeException::error(
                    'invalid_link',
                    'Link ' . $ordinal . ': network-to-network links are not supported.',
                    $sourceFile,
                    $basePath . '.endpoints',
                    $resourceId,
                );
            }
            if ($resolved[0]['kind'] === 'device'
                && $resolved[1]['kind'] === 'device'
                && $resolved[0]['device'] === $resolved[1]['device']
            ) {
                throw ComposeException::error(
                    'self_link',
                    'Link ' . $ordinal . ': a device cannot link to itself.',
                    $sourceFile,
                    $basePath . '.endpoints',
                    (string) $resolved[0]['device'],
                );
            }
            $links[] = ['endpoints' => $resolved, 'name' => $name];
        }

        return $links;
    }

    /**
     * @param array<string, bool> $deviceIds
     * @param array<string, bool> $networkIds
     * @return array<string, mixed>
     */
    private function parseEndpoint(
        mixed $endpoint,
        int $ordinal,
        string $fieldPath,
        array $deviceIds,
        array $networkIds,
        string $sourceFile,
        string $resourceId,
    ): array {
        if (is_string($endpoint)) {
            $colon = strpos($endpoint, ':');
            if ($colon === false || $colon === 0 || $colon === strlen($endpoint) - 1
                || strpos($endpoint, ':', $colon + 1) !== false
            ) {
                throw ComposeException::error(
                    'invalid_link_endpoint',
                    'Link ' . $ordinal . ': endpoint "' . $endpoint . '" must be written as "device:interface".',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $endpoint = [
                'device' => substr($endpoint, 0, $colon),
                'interface' => substr($endpoint, $colon + 1),
            ];
        }
        $endpoint = V2Document::requireMapping(
            $endpoint,
            'Link ' . $ordinal . ': endpoint must be a mapping.',
            $sourceFile,
            $fieldPath,
            $resourceId,
        );
        if (array_key_exists('network', $endpoint)) {
            V2Document::assertKnownFields($endpoint, ['network'], $sourceFile, $fieldPath, $resourceId, 'Link ' . $ordinal . ' endpoint');
            $network = $endpoint['network'];
            if (!is_string($network) || !ComposeIdentifier::isValid($network)) {
                throw ComposeException::error(
                    'invalid_link_endpoint',
                    'Link ' . $ordinal . ': network endpoint must name a declared local network.',
                    $sourceFile,
                    $fieldPath . '.network',
                    $resourceId,
                );
            }
            if (!isset($networkIds[$network])) {
                throw ComposeException::error(
                    'unknown_reference',
                    'Link ' . $ordinal . ': network "' . $network . '" is not declared.',
                    $sourceFile,
                    $fieldPath . '.network',
                    $network,
                );
            }

            return ['kind' => 'network', 'network' => $network];
        }
        V2Document::assertKnownFields(
            $endpoint,
            ['device', 'interface'],
            $sourceFile,
            $fieldPath,
            $resourceId,
            'Link ' . $ordinal . ' endpoint',
        );
        $device = $endpoint['device'] ?? null;
        if (!is_string($device) || !ComposeIdentifier::isValid($device)) {
            throw ComposeException::error(
                'invalid_link_endpoint',
                'Link ' . $ordinal . ': device endpoint needs a valid device id and interface.',
                $sourceFile,
                $fieldPath . '.device',
                $resourceId,
            );
        }
        if (!isset($deviceIds[$device])) {
            throw ComposeException::error(
                'unknown_reference',
                'Link ' . $ordinal . ': device "' . $device . '" is not declared.',
                $sourceFile,
                $fieldPath . '.device',
                $device,
            );
        }
        $interface = $endpoint['interface'] ?? null;
        if (!is_string($interface) || trim($interface) === '') {
            throw ComposeException::error(
                'invalid_interface',
                'Link ' . $ordinal . ': interface must be text.',
                $sourceFile,
                $fieldPath . '.interface',
                $device,
            );
        }
        $port = $this->interfaces->portIndex($interface);
        if ($port === null) {
            throw ComposeException::error(
                'invalid_interface',
                'Link ' . $ordinal . ': Device "' . $device . '": interface "' . $interface . '" cannot be parsed.',
                $sourceFile,
                $fieldPath . '.interface',
                $device,
            );
        }

        return [
            'kind' => 'device',
            'device' => $device,
            'interface' => $interface,
            'port' => $port,
            'portName' => $interface,
        ];
    }

    private function assertDisplayName(string $name, string $sourceFile, string $fieldPath, string $resourceId): void
    {
        if (strlen($name) > LabLimits::MAX_NAME_BYTES
            || preg_match('//u', $name) !== 1
            || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $name) === 1
        ) {
            throw ComposeException::error(
                'invalid_value',
                'Device name is invalid.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }
}
