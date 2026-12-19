<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\NetworkUplinkPolicy;
use TeraLab\Api\Policy\IconPolicy;

/**
 * Shared network option validation (schema 1 keys and v2 local network ids).
 */
final class NetworkOptionsResolver
{
    public const NETWORK_FIELDS = ['name', 'type', 'uplink', 'visibility', 'icon', 'position'];

    private readonly YamlReader $reader;
    private readonly NetworkUplinkPolicy $uplinks;

    public function __construct(
        private readonly IconPolicy $icons,
        ?NetworkUplinkPolicy $uplinks = null,
        ?YamlReader $reader = null,
    ) {
        $this->uplinks = $uplinks ?? new NetworkUplinkPolicy();
        $this->reader = $reader ?? new YamlReader();
    }

    /**
     * @return array{name: string, type: string, attributes: array<string, string>, position: array<string, int>, uplink?: string}
     */
    public function options(string $key, mixed $value): array
    {
        $context = 'Network "' . $key . '"';
        if ($value !== null && (!is_array($value) || ($value !== [] && array_is_list($value)))) {
            throw new HttpException(422, $context . ' must be a mapping.');
        }
        $body = $value === null ? [] : $this->reader->mapping($value, $context);
        $this->reader->assertKnownFields($body, self::NETWORK_FIELDS, $context);

        $name = $key;
        if (array_key_exists('name', $body) && $body['name'] !== null) {
            if (!is_string($body['name'])) {
                throw new HttpException(422, $context . ': name must be text.');
            }
            if (trim($body['name']) !== '') {
                $name = trim($body['name']);
            }
        }
        $this->reader->assertXmlSafe($name, 'Network "' . $key . '" name');
        $type = 'bridge';
        if (array_key_exists('type', $body) && $body['type'] !== null) {
            if (!is_string($body['type']) || trim($body['type']) === '') {
                throw new HttpException(422, $context . ': type must be text.');
            }
            $type = strtolower(trim($body['type']));
        }
        $this->reader->assertXmlSafe($type, 'Network "' . $key . '" type');
        $uplink = '';
        if (array_key_exists('uplink', $body) && $body['uplink'] !== null) {
            if (!is_string($body['uplink'])) {
                throw new HttpException(422, $context . ': uplink must be text.');
            }
            $uplink = $body['uplink'];
        }
        if ($type === 'host' || $uplink !== '') {
            $this->uplinks->assertNetwork([
                'id' => $key,
                'name' => $name,
                'type' => $type,
                'uplink' => $uplink,
            ]);
        }
        $attributes = [];
        if (array_key_exists('visibility', $body) && $body['visibility'] !== null) {
            $visibility = $body['visibility'];
            if (is_bool($visibility)) {
                $visibility = $visibility ? 1 : 0;
            }
            if (!is_int($visibility) || !in_array($visibility, [0, 1], true)) {
                throw new HttpException(422, $context . ': visibility must be 0 or 1.');
            }
            $attributes['visibility'] = (string) $visibility;
        }
        if (array_key_exists('icon', $body) && $body['icon'] !== null) {
            if (!is_string($body['icon'])) {
                throw new HttpException(422, $context . ': icon must be text.');
            }
            $icon = $this->icons->validate($body['icon'], $context . ' icon');
            if ($icon !== '') {
                $this->reader->assertXmlSafe($icon, $context . ' icon');
                $attributes['icon'] = $icon;
            }
        }

        $options = [
            'name' => $name,
            'type' => $type,
            'attributes' => $attributes,
            'position' => $this->reader->position($body['position'] ?? null, $context),
        ];
        if ($type === 'host') {
            $options['uplink'] = $uplink;
        }

        return $options;
    }
}
