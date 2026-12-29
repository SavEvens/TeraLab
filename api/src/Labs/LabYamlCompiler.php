<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\Compose\AttachmentChecker;
use TeraLab\Api\Labs\Compose\InterfaceGrammar;
use TeraLab\Api\Labs\Compose\LayoutPlanner;
use TeraLab\Api\Labs\Compose\NetworkOptionsResolver;
use TeraLab\Api\Labs\Compose\NodeSpecResolver;
use TeraLab\Api\Labs\Compose\YamlReader;
use TeraLab\Api\Policy\IconPolicy;
use TeraLab\Api\Policy\PicturePolicy;
use TeraLab\Api\Templates\TemplateRepository;

/**
 * Pure YAML -> `LabService::create()` payload compiler for schema 1.
 *
 * One YAML document describes one lab. Node and network keys are the identity;
 * numeric ids are assigned deterministically (declared networks in declaration
 * order, then one auto network per p2p link entry, then nodes in declaration
 * order). The compiler writes nothing and does no image-store lookup: unknown
 * image references stay portable strings and surface later as warnings.
 *
 * Reusable leaves (YAML parsing, template-backed node resolution, interface
 * grammar, network options, link attachment checks and layout) live under
 * Compose so the flat v2 pipeline shares them; schema 1 remains a thin adapter
 * with unchanged output and messages.
 */
final class LabYamlCompiler
{
    public const MAX_YAML_BYTES = YamlReader::MAX_YAML_BYTES;
    public const MAX_CONFIG_BYTES = NodeSpecResolver::MAX_CONFIG_BYTES;

    /** Bounds for anchors/aliases and nesting in authored YAML. */
    public const MAX_YAML_DEPTH = YamlReader::MAX_YAML_DEPTH;
    public const MAX_YAML_ALIASES = YamlReader::MAX_YAML_ALIASES;

    private const TOP_LEVEL = [
        'schema', 'name', 'author', 'description', 'body', 'tags',
        'layout', 'defaults', 'networks', 'links', 'nodes',
    ];

    private const DEFAULT_FIELDS = [
        'template', 'image', 'ram', 'cpu', 'ports', 'console', 'serial',
        'nvram', 'delay', 'icon',
    ];

    private const LINK_FIELDS = ['endpoints', 'name'];

    private readonly YamlReader $reader;
    private readonly NodeSpecResolver $nodes;
    private readonly NetworkOptionsResolver $networks;
    private readonly LayoutPlanner $layoutPlanner;
    private readonly InterfaceGrammar $interfaces;
    private readonly AttachmentChecker $attachments;

    /** @var list<array{type: string, node: string, value: string, message: string}> */
    private array $warnings = [];

    public function __construct(
        TemplateRepository $templates,
        LabYamlLayout $layout = new LabYamlLayout(),
        ?IconPolicy $icons = null,
        ?PicturePolicy $pictures = null,
    ) {
        $resolvedIcons = $icons ?? new IconPolicy($templates->root());
        $resolvedPictures = $pictures ?? new PicturePolicy($templates->root());
        $this->reader = new YamlReader();
        $this->nodes = new NodeSpecResolver($templates, $resolvedIcons, $resolvedPictures);
        $this->networks = new NetworkOptionsResolver($resolvedIcons);
        $this->layoutPlanner = new LayoutPlanner($layout, $this->reader);
        $this->interfaces = new InterfaceGrammar();
        $this->attachments = new AttachmentChecker();
    }

    /**
     * @return array{
     *   payload: array<string, mixed>,
     *   source: array{kind: string, name: string, sha256: string, text: string},
     *   counts: array{nodes: int, networks: int, links: int},
     *   warnings: list<array{type: string, node: string, value: string, message: string}>
     * }
     */
    public function compile(string $yaml, string $filename = 'lab.yaml'): array
    {
        $this->warnings = [];
        $document = $this->reader->parse($yaml);
        foreach (array_keys($document) as $key) {
            if (!in_array($key, self::TOP_LEVEL, true)) {
                throw new HttpException(422, 'Unknown top-level field "' . (string) $key . '".');
            }
        }
        if (($document['schema'] ?? null) !== 1) {
            throw new HttpException(422, 'The YAML document must declare schema: 1.');
        }

        $name = LabService::labName($document['name'] ?? null);
        $author = $this->reader->optionalText($document, 'author', 'author');
        $description = $this->reader->boundedText(
            $document,
            'description',
            'description',
            LabLimits::MAX_DESCRIPTION_BYTES,
        ) ?? '';
        $body = $this->reader->boundedText($document, 'body', 'body', LabLimits::MAX_BODY_BYTES) ?? '';
        $tags = $this->reader->tagList($document['tags'] ?? null);

        // Every one of these values ends up in an XML attribute or text node.
        $this->reader->assertXmlSafe($name, 'Lab name');
        if ($author !== null) {
            $this->reader->assertXmlSafe($author, 'author');
        }
        $this->reader->assertXmlSafe($description, 'description');
        $this->reader->assertXmlSafe($body, 'body');

        $layout = $this->layoutPlanner->options($document['layout'] ?? null);
        $defaults = $this->defaultsOptions($document['defaults'] ?? null);
        $declared = $this->declaredNetworks($document['networks'] ?? null);
        $nodeSpecs = $this->nodeSpecs($document['nodes'] ?? null, $defaults);

        $links = $this->linkEntries($document['links'] ?? null, $nodeSpecs);

        $this->layoutPlanner->assertSchema1Root($layout, $nodeSpecs);

        $networks = $this->networkPayload($declared, $links);
        $networkIDs = [];
        $networkNumber = 0;
        foreach (array_keys($declared) as $key) {
            $networkNumber++;
            $networkIDs[$key] = (string) $networkNumber;
        }

        $nodeIDs = [];
        foreach (array_keys($nodeSpecs) as $index => $key) {
            $nodeIDs[$key] = (string) ($index + 1);
        }

        $attachments = $this->attachments($nodeSpecs, $links, $networkIDs, count($declared));

        $nodes = [];
        $linkCount = 0;
        $generatedTotal = 0;
        $generatedBound = LabLimits::maxGeneratedInterfaces(self::MAX_YAML_BYTES);
        foreach ($nodeSpecs as $key => $spec) {
            $ports = $attachments[$key] ?? [];
            $linkCount += count($ports);
            $highest = $ports === [] ? -1 : max(array_keys($ports));
            $count = max($spec['ports'], $highest + 1);
            // `ports` and linked indexes are integer shortcuts: a few input
            // bytes could otherwise name an astronomical interface count and
            // force unbounded generation below. Bound the lab-total
            // generated count (per node and cumulative, overflow-safe) by
            // the YAML input budget before the loop runs; many nodes each
            // under the per-node bound must not amplify in aggregate.
            if ($count > $generatedBound || $count > $generatedBound - $generatedTotal) {
                throw new HttpException(422, 'Node "' . $key . '": too many interfaces to generate from ports/links.');
            }
            $generatedTotal += (int) $count;
            $interfaces = [];
            for ($index = 0; $index < $count; $index++) {
                $interfaces[] = [
                    'id' => $index,
                    'name' => $this->interfaces->interfaceName($spec['kind'], $index),
                    'type' => 'ethernet',
                    'network_id' => $ports[$index] ?? '',
                ];
            }
            $node = [
                'id' => $nodeIDs[$key],
                'name' => $key,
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
                'config' => $spec['config'],
                'interfaces' => $interfaces,
                'attributes' => [],
            ];
            foreach (['left', 'top'] as $axis) {
                if (isset($spec['position'][$axis])) {
                    $node[$axis] = $spec['position'][$axis];
                }
            }
            $nodes[] = $node;
        }

        [$nodes, $networks] = $this->layoutPlanner->apply($nodes, $networks, $layout);

        // The full source is stored in the extensions marker, so it must be
        // representable in XML even when a control character sits in a comment.
        // Field-specific checks above already name the offending field.
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $yaml) === 1
            || str_contains($yaml, "\u{FFFE}")
            || str_contains($yaml, "\u{FFFF}")
        ) {
            throw new HttpException(422, 'The YAML document contains characters that cannot be stored in the lab file.');
        }

        $payload = [
            'name' => $name,
            'description' => $description,
            'body' => $body,
            'tags' => $tags,
            'nodes' => $nodes,
            'networks' => $networks,
        ];
        if ($author !== null && $author !== '') {
            $payload['author'] = $author;
        }

        $sourceName = $this->reader->sourceName($filename);

        return [
            'payload' => $payload,
            'source' => [
                'kind' => 'yaml',
                'name' => $sourceName,
                'sha256' => hash('sha256', $yaml),
                'text' => $yaml,
            ],
            'counts' => [
                'nodes' => count($nodes),
                'networks' => count($networks),
                'links' => $linkCount,
            ],
            'warnings' => $this->warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultsOptions(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        $map = $this->reader->mapping($value, 'defaults');
        $this->reader->assertKnownFields($map, self::DEFAULT_FIELDS, 'defaults');
        $defaults = [];
        foreach ($map as $key => $default) {
            if ($default === null) {
                continue;
            }
            if (in_array($key, ['cpu', 'ram', 'ports', 'serial', 'nvram', 'delay'], true)) {
                if (!is_int($default)) {
                    throw new HttpException(422, 'defaults.' . $key . ' must be an integer.');
                }
            } elseif (!is_string($default)) {
                throw new HttpException(422, 'defaults.' . $key . ' must be text.');
            }
            $defaults[$key] = $default;
        }

        return $defaults;
    }

    /**
     * @return array<string, array{name: string, type: string, attributes: array<string, string>, position: array<string, int>, uplink?: string}>
     */
    private function declaredNetworks(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new HttpException(422, 'networks must be a mapping of network keys.');
        }
        $networks = [];
        foreach ($value as $key => $body) {
            if (!is_string($key) || !$this->reader->validKey($key)) {
                throw new HttpException(422, 'Network keys must be non-empty text without control characters.');
            }
            if (array_key_exists($key, $networks)) {
                throw new HttpException(422, 'Duplicate network key "' . $key . '".');
            }
            // The key is the default network name, so it reaches XML too.
            $this->reader->assertXmlSafe($key, 'Network name');
            $networks[$key] = $this->networks->options($key, $body);
        }
        return $networks;
    }

    /**
     * @param array<string, mixed> $defaults
     * @return array<string, array<string, mixed>>
     */
    private function nodeSpecs(mixed $value, array $defaults): array
    {
        if ($value === null) {
            throw new HttpException(422, 'nodes is required.');
        }
        if (!is_array($value) || $value === [] || array_is_list($value)) {
            throw new HttpException(422, 'nodes must be a mapping of node keys.');
        }

        $nodes = [];
        foreach ($value as $key => $body) {
            if (!is_string($key) || !$this->reader->validKey($key)) {
                throw new HttpException(422, 'Node keys must be non-empty text without control characters.');
            }
            if (array_key_exists($key, $nodes)) {
                throw new HttpException(422, 'Duplicate node key "' . $key . '".');
            }
            // The key is the node name written to the .unl file.
            $this->reader->assertXmlSafe($key, 'Node name');
            $context = 'Node "' . $key . '"';
            $map = $body === null ? [] : $this->reader->mapping($body, $context);
            $nodes[$key] = $this->nodes->resolveSchema1($key, $map, $defaults);
        }

        return $nodes;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @return list<array{endpoints: list<array{node: string, port: int, port_name: string}>, name: ?string}>
     */
    private function linkEntries(mixed $value, array $nodes): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new HttpException(422, 'links must be a list of point-to-point entries.');
        }
        $links = [];
        foreach ($value as $index => $entry) {
            $links[] = $this->linkEntry($index + 1, $entry, $nodes);
        }

        return $links;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @return array{endpoints: list<array{node: string, port: int, port_name: string}>, name: ?string}
     */
    private function linkEntry(int $ordinal, mixed $value, array $nodes): array
    {
        $context = 'Link ' . $ordinal;
        if (!is_array($value)) {
            throw new HttpException(422, $context . ': expected a two-endpoint list or a mapping with "endpoints".');
        }

        $name = null;
        if (array_is_list($value)) {
            if (count($value) !== 2) {
                throw new HttpException(422, $context . ': a point-to-point link needs exactly two endpoints.');
            }
            $endpoints = $value;
        } else {
            $this->reader->assertKnownFields($value, self::LINK_FIELDS, $context);
            $endpoints = $value['endpoints'] ?? null;
            if (!is_array($endpoints) || !array_is_list($endpoints) || count($endpoints) !== 2) {
                throw new HttpException(422, $context . ': endpoints must list exactly two interfaces.');
            }
            if (array_key_exists('name', $value) && $value['name'] !== null) {
                if (!is_string($value['name'])) {
                    throw new HttpException(422, $context . ': name must be text.');
                }
                if (trim($value['name']) !== '') {
                    $name = trim($value['name']);
                }
            }
        }

        if ($name !== null) {
            $this->reader->assertXmlSafe($name, $context . ': name');
        }

        $resolved = [];
        foreach ($endpoints as $endpoint) {
            if (!is_string($endpoint)) {
                throw new HttpException(422, $context . ': endpoints must be "node.interface" strings.');
            }
            $this->reader->assertXmlSafe($endpoint, $context . ': endpoint');
            $dot = strrpos($endpoint, '.');
            if ($dot === false || $dot === 0 || $dot === strlen($endpoint) - 1) {
                throw new HttpException(
                    422,
                    $context . ': endpoint "' . $endpoint . '" must be written as "node.interface".'
                );
            }
            $nodeKey = substr($endpoint, 0, $dot);
            $portName = substr($endpoint, $dot + 1);
            if (!isset($nodes[$nodeKey])) {
                throw new HttpException(422, $context . ': node "' . $nodeKey . '" is not declared.');
            }
            $resolved[] = [
                'node' => $nodeKey,
                'port' => $this->interfaces->resolvePort($nodeKey, $portName),
                'port_name' => $portName,
            ];
        }
        if ($resolved[0]['node'] === $resolved[1]['node']) {
            throw new HttpException(422, $context . ': a node cannot link to itself.');
        }

        return ['endpoints' => $resolved, 'name' => $name];
    }

    /**
     * @param array<string, array{name: string, type: string, attributes: array<string, string>, position: array<string, int>, uplink?: string}> $declared
     * @param list<array{endpoints: list<array{node: string, port: int, port_name: string}>, name: ?string}> $links
     * @return list<array<string, mixed>>
     */
    private function networkPayload(array $declared, array $links): array
    {
        $networks = [];
        foreach ($declared as $options) {
            $network = [
                'id' => (string) (count($networks) + 1),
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
            $networks[] = $network;
        }
        foreach ($links as $index => $link) {
            $networks[] = [
                'id' => (string) (count($networks) + 1),
                'name' => $link['name'] ?? ('link-' . ($index + 1)),
                'type' => 'bridge',
                'attributes' => [],
            ];
        }

        return $networks;
    }

    /**
     * Resolve every authored link to a concrete interface index and network id.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param list<array{endpoints: list<array{node: string, port: int, port_name: string}>, name: ?string}> $links
     * @param array<string, string> $networkIDs
     * @return array<string, array<int, string>>
     */
    private function attachments(array $nodes, array $links, array $networkIDs, int $declaredCount): array
    {
        $attachments = [];
        foreach ($nodes as $key => $spec) {
            /** @var array<string, string> $nodeLinks */
            $nodeLinks = $spec['links'];
            foreach ($nodeLinks as $portName => $networkKey) {
                $portName = (string) $portName;
                if (!isset($networkIDs[$networkKey])) {
                    throw new HttpException(422, 'Node "' . $key . '": network "' . $networkKey . '" is not declared.');
                }
                $port = $this->interfaces->resolvePort($key, $portName);
                $this->attachments->assertFreePort($attachments, $key, $port, $portName);
                $attachments[$key][$port] = $networkIDs[$networkKey];
                $this->warnIfNormalized($key, (string) ($spec['kind'] ?? 'qemu'), $portName, $port);
            }
        }
        foreach ($links as $index => $link) {
            $networkID = (string) ($declaredCount + $index + 1);
            foreach ($link['endpoints'] as $endpoint) {
                $this->attachments->assertFreePort(
                    $attachments,
                    $endpoint['node'],
                    $endpoint['port'],
                    $endpoint['port_name'],
                );
                $attachments[$endpoint['node']][$endpoint['port']] = $networkID;
                $this->warnIfNormalized(
                    $endpoint['node'],
                    (string) ($nodes[$endpoint['node']]['kind'] ?? 'qemu'),
                    $endpoint['port_name'],
                    $endpoint['port'],
                );
            }
        }

        return $attachments;
    }

    private function warnIfNormalized(string $nodeKey, string $kind, string $portName, int $port): void
    {
        if ($this->interfaces->normalizedSlottedAliasIndex($portName) === null) {
            return;
        }
        $canonical = $this->interfaces->interfaceName($kind, $port);
        $this->warnings[] = [
            'type' => 'interface_normalized',
            'node' => $nodeKey,
            'value' => $portName,
            'message' => 'Node "' . $nodeKey . '": interface "' . $portName
                . '" was normalized to "' . $canonical . '".',
        ];
    }
}
