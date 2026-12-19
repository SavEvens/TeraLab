<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabYamlLayout;

/**
 * Shared layout option parsing, root validation and deterministic placement.
 */
final class LayoutPlanner
{
    public const LAYOUT_FIELDS = ['mode', 'root', 'spacing'];

    private readonly YamlReader $reader;

    public function __construct(
        private readonly LabYamlLayout $layout = new LabYamlLayout(),
        ?YamlReader $reader = null,
    ) {
        $this->reader = $reader ?? new YamlReader();
    }

    /**
     * @return array{mode: string, root: ?string, spacing: int}
     */
    public function options(mixed $value): array
    {
        $options = ['mode' => 'tree', 'root' => null, 'spacing' => 240];
        if ($value === null) {
            return $options;
        }
        $map = $this->reader->mapping($value, 'layout');
        $this->reader->assertKnownFields($map, self::LAYOUT_FIELDS, 'layout');

        if (array_key_exists('mode', $map) && $map['mode'] !== null) {
            if (!is_string($map['mode']) || !in_array($map['mode'], ['grid', 'tree'], true)) {
                throw new HttpException(422, 'layout.mode must be "grid" or "tree".');
            }
            $options['mode'] = $map['mode'];
        }
        if (array_key_exists('root', $map) && $map['root'] !== null) {
            if (!is_string($map['root']) || trim($map['root']) === '') {
                throw new HttpException(422, 'layout.root must be a node name.');
            }
            $this->reader->assertXmlSafe(trim($map['root']), 'layout.root');
            $options['root'] = trim($map['root']);
        }
        if (array_key_exists('spacing', $map) && $map['spacing'] !== null) {
            if (!is_int($map['spacing']) || $map['spacing'] < 1 || $map['spacing'] > 10000) {
                throw new HttpException(422, 'layout.spacing must be an integer between 1 and 10000.');
            }
            $options['spacing'] = $map['spacing'];
        }

        return $options;
    }

    /**
     * @param array{mode: string, root: ?string, spacing: int} $layout
     * @param array<string, mixed> $nodeSpecs
     */
    public function assertSchema1Root(array $layout, array $nodeSpecs): void
    {
        if ($layout['root'] !== null && !isset($nodeSpecs[$layout['root']])) {
            throw new HttpException(422, 'The layout root "' . $layout['root'] . '" is not a declared node.');
        }
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $networks
     * @param array{mode: string, root: ?string, spacing: int} $layout
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    public function apply(array $nodes, array $networks, array $layout): array
    {
        return $this->layout->apply($nodes, $networks, $layout);
    }
}
