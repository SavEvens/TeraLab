<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;
use TeraLab\Api\Labs\NodeResourcePolicy;
use TeraLab\Api\Policy\IconPolicy;
use TeraLab\Api\Policy\PicturePolicy;
use TeraLab\Api\Templates\TemplateRepository;

/**
 * Template-backed node/device property resolution shared by schema 1 and the
 * flat v2 loaders. Schema 1 keeps its exact precedence and error wording while
 * v2 uses the same engine/template/policy rules for direct device entries.
 */
final class NodeSpecResolver
{
    public const MAX_CONFIG_BYTES = LabLimits::MAX_CONFIG_BYTES;

    public const NODE_FIELDS = [
        'template', 'image', 'ram', 'cpu', 'ports', 'console', 'serial',
        'nvram', 'delay', 'icon', 'position', 'config', 'links',
    ];

    public const DEVICE_FIELDS = [
        'template', 'image', 'ram', 'cpu', 'ports', 'console', 'serial',
        'nvram', 'delay', 'icon', 'iso', 'kernel', 'initrd', 'append',
        'platform', 'nic', 'machine', 'uuid', 'sat',
    ];

    private readonly IconPolicy $icons;
    private readonly PicturePolicy $pictures;

    public function __construct(
        private readonly TemplateRepository $templates,
        ?IconPolicy $icons = null,
        ?PicturePolicy $pictures = null,
    ) {
        $this->icons = $icons ?? new IconPolicy($templates->root());
        $this->pictures = $pictures ?? new PicturePolicy($templates->root());
    }

    public function root(): string
    {
        return $this->templates->root();
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $defaults
     * @return array{
     *   template: string,
     *   kind: string,
     *   icon: string,
     *   image: string,
     *   console: string,
     *   cpu: int,
     *   ram: int,
     *   serial: int,
     *   nvram: int,
     *   delay: int,
     *   ports: int,
     *   config: string,
     *   position: array<string, int>,
     *   links: array<string, string>
     * }
     */
    public function resolveSchema1(string $key, array $body, array $defaults): array
    {
        $context = 'Node "' . $key . '"';
        $this->assertKnownFields($body, self::NODE_FIELDS, $context);

        return $this->resolve($context, $key, $body, $defaults, false, true);
    }

    /**
     * Resolve a flat v2 Device document body or inline device entry properties.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function resolveV2Device(string $id, array $body): array
    {
        $context = 'Device "' . $id . '"';
        $this->assertKnownFields($body, self::DEVICE_FIELDS, $context);

        return $this->resolve($context, $id, $body, [], true, false);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $defaults
     * @return array<string, mixed>
     */
    private function resolve(
        string $context,
        string $key,
        array $body,
        array $defaults,
        bool $extended,
        bool $withReferenceFields,
    ): array {
        $templateID = null;
        foreach ([[$context, $body], ['defaults', $defaults]] as [$owner, $source]) {
            if (!array_key_exists('template', $source) || $source['template'] === null) {
                continue;
            }
            if (!is_string($source['template']) || trim($source['template']) === '') {
                throw new HttpException(422, $owner . ': template must be a template id.');
            }
            $templateID = trim($source['template']);
            break;
        }
        if ($templateID === null) {
            $message = $extended
                ? $context . ': template is required.'
                : $context . ': template is required (set "template" on the node or in "defaults").';
            throw new HttpException(422, $message);
        }
        $this->assertXmlSafe($templateID, 'template id');
        $template = $this->templates->find($templateID);
        if ($template === null) {
            throw new HttpException(422, $context . ': template "' . $templateID . '" was not found.');
        }
        $templateDefaults = is_array($template['defaults'] ?? null) ? $template['defaults'] : [];
        $kind = is_string($template['kind'] ?? null) ? $template['kind'] : 'qemu';

        $templateContext = 'template "' . $templateID . '"';
        $cpu = $this->intChain('cpu', [
            [$context, $body, 'cpu'],
            ['defaults', $defaults, 'cpu'],
            [$templateContext, $templateDefaults, 'cpu'],
        ], 1);
        $ram = $this->ramChain([
            [$context, $body, 'ram'],
            ['defaults', $defaults, 'ram'],
            [$templateContext, $templateDefaults, 'ram'],
        ], $kind, $key);
        $serial = $this->intChain('serial', [
            [$context, $body, 'serial'],
            ['defaults', $defaults, 'serial'],
            [$templateContext, $templateDefaults, 'serial'],
        ], 0);
        $nvram = $this->intChain('nvram', [
            [$context, $body, 'nvram'],
            ['defaults', $defaults, 'nvram'],
        ], 0);
        $delay = $this->intChain('delay', [
            [$context, $body, 'delay'],
            ['defaults', $defaults, 'delay'],
        ], 0);
        $ports = $this->intChain('ports', [
            [$context, $body, 'ports'],
            ['defaults', $defaults, 'ports'],
            [$templateContext, $templateDefaults, 'ethernet'],
        ], 0);
        if ($ports < 0) {
            throw new HttpException(422, $context . ': ports must be 0 or more.');
        }

        $image = $this->stringChain('image', [
            [$context, $body],
            ['defaults', $defaults],
        ], '');
        $console = $this->stringChain('console', [
            [$context, $body],
            ['defaults', $defaults],
            [$templateContext, $templateDefaults],
        ], 'telnet');
        $icon = $this->stringChain('icon', [
            [$context, $body],
            ['defaults', $defaults],
            [$templateContext, $templateDefaults],
        ], '');
        if ($icon === '' && is_string($template['icon'] ?? null)) {
            $icon = (string) $template['icon'];
        }
        $this->assertXmlSafe($image, $context . ': image');
        $this->assertXmlSafe($console, $context . ': console');
        $this->assertXmlSafe($icon, $context . ': icon');
        $icon = $this->icons->validate($icon, $context . ': icon');
        if ($kind === 'picture') {
            $image = $this->pictures->validate($image, $context . ': image');
        }

        $config = '';
        if ($withReferenceFields && array_key_exists('config', $body) && $body['config'] !== null) {
            if (!is_string($body['config'])) {
                throw new HttpException(422, $context . ': config must be text.');
            }
            $config = $body['config'];
            if (strlen($config) > self::MAX_CONFIG_BYTES) {
                throw new HttpException(
                    422,
                    $context . ': config is larger than ' . intdiv(self::MAX_CONFIG_BYTES, 1024) . ' KiB.',
                );
            }
            if ($config !== '' && preg_match('//u', $config) !== 1) {
                throw new HttpException(422, $context . ': config must be UTF-8 text.');
            }
            if ($config !== '') {
                $this->assertXmlSafe($config, $context . ': config');
            }
        }

        $links = [];
        if ($withReferenceFields && array_key_exists('links', $body) && $body['links'] !== null) {
            $map = $this->mapping($body['links'], $context . ': links');
            foreach ($map as $portName => $network) {
                $portName = (string) $portName;
                if (!is_string($network)) {
                    throw new HttpException(422, $context . ': links must map interface names to network keys.');
                }
                if (trim($portName) === '' || trim($network) === '') {
                    throw new HttpException(422, $context . ': links must map interface names to network keys.');
                }
                $links[trim($portName)] = trim($network);
            }
        }

        $spec = [
            'template' => $templateID,
            'kind' => $kind,
            'icon' => $icon,
            'image' => $image,
            'console' => $console,
            'cpu' => max(1, $cpu),
            'ram' => $ram,
            'serial' => max(0, min(8, $serial)),
            'nvram' => max(0, min(4096, $nvram)),
            'delay' => max(0, min(3600, $delay)),
            'ports' => $ports,
            'config' => $config,
            'position' => $withReferenceFields
                ? $this->position($body['position'] ?? null, $context)
                : [],
            'links' => $links,
        ];

        if ($extended) {
            foreach ([
                'iso' => LabLimits::MAX_FIELD_BYTES,
                'kernel' => LabLimits::MAX_FIELD_BYTES,
                'initrd' => LabLimits::MAX_FIELD_BYTES,
                'append' => LabLimits::MAX_APPEND_BYTES,
                'platform' => LabLimits::MAX_TYPE_BYTES,
                'nic' => LabLimits::MAX_TYPE_BYTES,
                'machine' => LabLimits::MAX_TYPE_BYTES,
                'uuid' => 64,
            ] as $field => $maxBytes) {
                $value = $this->stringChain($field, [[$context, $body]], '');
                if ($value !== '' && strlen($value) > $maxBytes) {
                    throw new HttpException(422, $context . ': ' . $field . ' is too long.');
                }
                if ($value !== '') {
                    $this->assertXmlSafe($value, $context . ': ' . $field);
                }
                $spec[$field] = $value;
            }
            if (array_key_exists('sat', $body) && $body['sat'] !== null) {
                if (!is_int($body['sat'])) {
                    throw new HttpException(422, $context . ': sat must be an integer.');
                }
                $spec['sat'] = max(-1, min(1024, $body['sat']));
            } else {
                $spec['sat'] = -1;
            }
        }

        return $spec;
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>, 2: string}> $sources
     */
    private function intChain(string $field, array $sources, int $default): int
    {
        foreach ($sources as [$owner, $map, $key]) {
            if (!array_key_exists($key, $map) || $map[$key] === null) {
                continue;
            }
            if (!is_int($map[$key])) {
                throw new HttpException(422, $owner . ': ' . $field . ' must be an integer.');
            }

            return $map[$key];
        }

        return $default;
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>, 2: string}> $sources
     */
    private function ramChain(array $sources, string $kind, string $nodeKey): int
    {
        foreach ($sources as [, $map, $key]) {
            if (!array_key_exists($key, $map) || $map[$key] === null) {
                continue;
            }

            return NodeResourcePolicy::ram($map[$key], $nodeKey, $kind);
        }

        return NodeResourcePolicy::ram(null, $nodeKey, $kind);
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $sources
     */
    private function stringChain(string $field, array $sources, string $default): string
    {
        foreach ($sources as [$owner, $map]) {
            if (!array_key_exists($field, $map) || $map[$field] === null) {
                continue;
            }
            if (!is_string($map[$field])) {
                throw new HttpException(422, $owner . ': ' . $field . ' must be text.');
            }

            return $map[$field];
        }

        return $default;
    }

    /**
     * @return array<string, int>
     */
    private function position(mixed $value, string $context): array
    {
        if ($value === null) {
            return [];
        }
        $map = $this->mapping($value, $context . ': position');
        $this->assertKnownFields($map, ['left', 'top'], $context . ': position');
        $position = [];
        foreach (['left', 'top'] as $axis) {
            if (!array_key_exists($axis, $map) || $map[$axis] === null) {
                continue;
            }
            if (!is_int($map[$axis])) {
                throw new HttpException(422, $context . ': position.' . $axis . ' must be an integer.');
            }
            $position[$axis] = max(0, $map[$axis]);
        }

        return $position;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapping(mixed $value, string $context): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new HttpException(422, $context . ' must be a mapping.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $known
     */
    private function assertKnownFields(array $body, array $known, string $context): void
    {
        foreach (array_keys($body) as $field) {
            if (!in_array($field, $known, true)) {
                throw new HttpException(422, $context . ': unknown field "' . (string) $field . '".');
            }
        }
    }

    private function assertXmlSafe(string $value, string $context): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw new HttpException(422, $context . ' must be valid UTF-8.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new HttpException(
                422,
                $context . ' contains control characters that cannot be stored in the lab file.'
            );
        }
        if (str_contains($value, "\u{FFFE}") || str_contains($value, "\u{FFFF}")) {
            throw new HttpException(
                422,
                $context . ' contains Unicode non-characters that cannot be stored in the lab file.'
            );
        }
    }
}
