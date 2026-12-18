<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;

/**
 * Strict loader for a single-file flat v2 Lab or root Topology document.
 *
 * M1 supports inline devices, local networks and structured links only;
 * external references, variables, nested topology and IPAM fields are
 * rejected explicitly rather than ignored.
 */
final class FlatTopologyLoader
{
    private const LAB_FIELDS = ['apiVersion', 'kind', 'metadata', 'layout', 'devices', 'networks', 'links'];
    private const TOPOLOGY_FIELDS = ['apiVersion', 'kind', 'metadata', 'devices', 'networks', 'links'];

    private const UNSUPPORTED_FIELDS = [
        'variables' => 'variables are not supported in this milestone.',
        'address_pools' => 'IP address pools are not supported in this milestone.',
        'address_allocations' => 'Address allocations are not supported in this milestone.',
        'topology' => 'External topology sources are not supported in this milestone.',
        'topologies' => 'Nested topologies are not supported in this milestone.',
    ];

    private readonly YamlReader $reader;
    private readonly LayoutPlanner $layoutPlanner;
    private readonly DeviceLoader $devices;
    private readonly NetworkOptionsResolver $networks;
    private readonly InterfaceGrammar $interfaces;

    public function __construct(
        NodeSpecResolver $nodes,
        ?LayoutPlanner $layoutPlanner = null,
        ?NetworkOptionsResolver $networks = null,
        ?InterfaceGrammar $interfaces = null,
    ) {
        $this->reader = new YamlReader();
        $this->layoutPlanner = $layoutPlanner ?? new LayoutPlanner(new \TeraLab\Api\Labs\LabYamlLayout(), $this->reader);
        $this->devices = new DeviceLoader($nodes);
        if ($networks !== null) {
            $this->networks = $networks;
        } else {
            // NodeSpecResolver owns the same TemplateRepository/policies.
            // Network options need IconPolicy; build from the template root.
            $this->networks = new NetworkOptionsResolver(
                new \TeraLab\Api\Policy\IconPolicy($nodes->root()),
            );
        }
        $this->interfaces = $interfaces ?? new InterfaceGrammar();
    }

    /**
     * @return array{
     *   apiVersion: string,
     *   kind: string,
     *   sourceFile: string,
     *   metadata: array<string, mixed>,
     *   layout: array{mode: string, root: ?string, spacing: int},
     *   devices: list<array{id: string, name: string, path: ResourcePath, properties: array<string, mixed>}>,
     *   networks: array<string, array<string, mixed>>,
     *   links: list<array{endpoints: list<array<string, mixed>>, name: ?string}>
     * }
     */
    public function load(string $yaml, string $sourceFile = 'lab.yaml'): array
    {
        $document = V2Document::parseYaml($yaml, $sourceFile);
        $envelope = V2Document::envelope($document, $sourceFile);
        $kind = $envelope['kind'];
        if ($kind === 'Device') {
            throw ComposeException::error(
                'unsupported_root_kind',
                'A Device document cannot be planned or imported as a lab.',
                $sourceFile,
                'kind',
            );
        }
        foreach (self::UNSUPPORTED_FIELDS as $field => $message) {
            if (array_key_exists($field, $document)) {
                V2Document::unsupportedField($field, $sourceFile, $field, null, $message);
            }
        }
        $known = $kind === 'Lab' ? self::LAB_FIELDS : self::TOPOLOGY_FIELDS;
        V2Document::assertKnownFields($document, $known, $sourceFile, '', null, 'Document');
        $metadata = V2Document::metadata($document, $kind, $sourceFile);
        $resourceId = (string) $metadata['id'];

        $layout = ['mode' => 'tree', 'root' => null, 'spacing' => 240];
        if ($kind === 'Lab') {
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
        }

        $devices = $this->parseDevices($document['devices'] ?? null, $sourceFile, $resourceId);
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
            'kind' => $kind,
            'sourceFile' => $sourceFile,
            'metadata' => $metadata,
            'layout' => $layout,
            'devices' => $devices,
            'networks' => $networks,
            'links' => $links,
        ];
    }

    /**
     * @return list<array{id: string, name: string, path: ResourcePath, properties: array<string, mixed>}>
     */
    private function parseDevices(mixed $value, string $sourceFile, string $resourceId): array
    {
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
                'Each inline device entry must be a mapping.',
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
            foreach (['source', 'overrides'] as $field) {
                if (array_key_exists($field, $entry)) {
                    V2Document::unsupportedField(
                        $field,
                        $sourceFile,
                        $basePath . '.' . $field,
                        $id,
                        'External device references are not supported in this milestone.',
                    );
                }
            }
            if (array_key_exists('variables', $entry)) {
                V2Document::unsupportedField(
                    'variables',
                    $sourceFile,
                    $basePath . '.variables',
                    $id,
                    'variables are not supported in this milestone.',
                );
            }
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
            $body = $entry;
            unset($body['id'], $body['name']);
            $properties = $this->devices->resolveProperties(
                $id,
                $body,
                $sourceFile,
                $basePath,
                $id,
            );
            $devices[] = [
                'id' => $id,
                'name' => $name,
                'path' => ResourcePath::rootDevice($id),
                'properties' => $properties,
            ];
        }

        return $devices;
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
