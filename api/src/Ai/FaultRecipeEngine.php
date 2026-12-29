<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;

/**
 * Deterministic, allowlisted fault recipes over a flat teralab.io/v2 project.
 *
 * The model never supplies code or edits. It only selects one allowlisted
 * recipe ID and target ID discovered by this engine; the edits themselves are
 * fixed line-oriented transformations that preserve unrelated files, comments
 * and YAML structure where practical.
 */
final class FaultRecipeEngine
{
    public const CATEGORIES = ['config', 'wiring'];
    public const DIFFICULTIES = ['beginner', 'intermediate', 'advanced'];

    public const MAX_TARGETS = 64;
    private const MAX_SCAN_LINES = 4000;
    private const MAX_DIFF_LINES = 240;
    private const MAX_DIFF_BYTES = 16384;

    /** @var array<string, array{id: string, label: string, category: string, difficulties: list<string>, description: string, expected_symptom: string}> */
    private const RECIPES = [
        'wrong_gateway' => [
            'id' => 'wrong_gateway',
            'label' => 'Wrong default gateway',
            'category' => 'config',
            'difficulties' => ['beginner', 'intermediate'],
            'description' => 'Change an explicit default-gateway or default-route next hop in a device startup configuration.',
            'expected_symptom' => 'The affected node forwards off-subnet traffic to the wrong next hop, so remote destinations become unreachable.',
        ],
        'wrong_static_route' => [
            'id' => 'wrong_static_route',
            'label' => 'Misconfigured static route',
            'category' => 'config',
            'difficulties' => ['intermediate', 'advanced'],
            'description' => 'Change the next hop of one explicit static IPv4 route in a device startup configuration.',
            'expected_symptom' => 'Traffic for the affected route is sent to the wrong next hop, so one destination prefix fails while other paths may work.',
        ],
        'wrong_vlan' => [
            'id' => 'wrong_vlan',
            'label' => 'Wrong VLAN assignment',
            'category' => 'config',
            'difficulties' => ['intermediate', 'advanced'],
            'description' => 'Change one explicit interface VLAN identifier in a device startup configuration.',
            'expected_symptom' => 'Hosts or trunk traffic for the affected interface are placed on the wrong VLAN and cannot reach the expected segment.',
        ],
        'disconnect_link' => [
            'id' => 'disconnect_link',
            'label' => 'Disconnected virtual link',
            'category' => 'wiring',
            'difficulties' => ['beginner', 'intermediate'],
            'description' => 'Remove one explicit virtual link from a topology project file.',
            'expected_symptom' => 'The attached virtual interfaces are no longer linked, so traffic between their endpoints fails.',
        ],
        'swap_interfaces' => [
            'id' => 'swap_interfaces',
            'label' => 'Swapped virtual interface attachments',
            'category' => 'wiring',
            'difficulties' => ['beginner', 'intermediate', 'advanced'],
            'description' => 'Swap the interface names referenced by two linked endpoints of one device.',
            'expected_symptom' => 'The affected device now connects the wrong interfaces to the two segments, so expected paths fail while link state may still appear up.',
        ],
    ];

    /**
     * @param array<string, string> $files
     * @return array{
     *     recipes: array<string, array{id: string, label: string, category: string, difficulties: list<string>, description: string, expected_symptom: string}>,
     *     targets: array<string, array{id: string, label: string, category: string, recipes: list<string>, descriptor: array<string, mixed>}>,
     *     recipe_targets: array<string, list<string>>
     * }
     */
    public function discover(array $files): array
    {
        $this->assertFileBounds($files);
        $yamlDocs = $this->parseYamlDocs($files);

        /** @var array<string, array{id: string, label: string, category: string, recipes: list<string>, descriptor: array<string, mixed>}> $targets */
        $targets = [];
        /** @var array<string, list<string>> $recipeTargets */
        $recipeTargets = [];
        foreach (array_keys(self::RECIPES) as $recipeId) {
            $recipeTargets[$recipeId] = [];
        }

        // Collect configuration owners and sources.
        /** @var array<string, array{label: string, sources: list<array{raw_file: string, text: string, kind: string}>}> $owners */
        $owners = [];
        foreach ($yamlDocs as $path => $doc) {
            $kind = $doc['kind'] ?? null;
            if ($kind === 'Device') {
                $metadata = is_array($doc['metadata'] ?? null) ? $doc['metadata'] : [];
                $id = is_string($metadata['id'] ?? null) && trim($metadata['id']) !== ''
                    ? trim($metadata['id'])
                    : 'device';
                $name = is_string($metadata['name'] ?? null) && trim($metadata['name']) !== ''
                    ? trim($metadata['name'])
                    : $id;
                $ownerKey = 'device|' . $path . '|' . $id;
                if (is_array($doc['config'] ?? null)) {
                    $this->addOwnerSources($owners, $ownerKey, $name, $doc['config'], $path, $files);
                }
            }
            if (is_array($doc['devices'] ?? null) && array_is_list($doc['devices'])) {
                foreach ($doc['devices'] as $index => $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $id = is_string($entry['id'] ?? null) && trim($entry['id']) !== ''
                        ? trim($entry['id'])
                        : 'device-' . ($index + 1);
                    $name = is_string($entry['name'] ?? null) && trim($entry['name']) !== ''
                        ? trim($entry['name'])
                        : $id;
                    $ownerKey = 'device|' . $path . '|' . $id;
                    if (is_array($entry['config'] ?? null)) {
                        $this->addOwnerSources($owners, $ownerKey, $name, $entry['config'], $path, $files);
                    }
                    if (is_array($entry['overrides'] ?? null) && is_array($entry['overrides']['config'] ?? null)) {
                        $this->addOwnerSources($owners, $ownerKey, $name, $entry['overrides']['config'], $path, $files);
                    }
                }
            }
        }
        ksort($owners);

        // Configuration targets: one target per owner that supports at least
        // one deterministic config recipe.
        foreach ($owners as $ownerKey => $owner) {
            if ($owner['sources'] === []) {
                continue;
            }
            $supported = [];
            foreach (self::RECIPES as $recipeId => $recipe) {
                if ($recipe['category'] !== 'config') {
                    continue;
                }
                foreach ($owner['sources'] as $source) {
                    if ($this->sourceSupportsRecipe($source, $recipeId)) {
                        $supported[] = $recipeId;
                        break;
                    }
                }
            }
            if ($supported === []) {
                continue;
            }
            $targetId = 'config:' . $this->stableKey($ownerKey);
            while (isset($targets[$targetId])) {
                $targetId = 'config:' . $this->stableKey($ownerKey . '|' . count($targets));
            }
            $label = $owner['label'] . ' startup config';
            $targets[$targetId] = [
                'id' => $targetId,
                'label' => $this->boundedLabel($label),
                'category' => 'config',
                'recipes' => $supported,
                'descriptor' => [
                    'kind' => 'config',
                    'sources' => $owner['sources'],
                ],
            ];
            foreach ($supported as $recipeId) {
                $recipeTargets[$recipeId][] = $targetId;
            }
        }

        // Wiring targets: structured links for disconnect and link endpoint
        // interface tokens grouped by device for swaps.
        /** @var array<string, list<array{file: string, line: int, col: int, length: int, raw: string, interface: string}>> $deviceEndpoints */
        $deviceEndpoints = [];
        /** @var array<string, string> $deviceLabels */
        $deviceLabels = [];
        foreach ($yamlDocs as $path => $doc) {
            if (!is_array($doc['links'] ?? null) || !array_is_list($doc['links'])) {
                continue;
            }
            if ($doc['links'] === []) {
                continue;
            }
            $raw = $files[$path];
            $links = $doc['links'];
            $block = $this->locateLinksBlock($raw, count($links));
            if ($block === null) {
                continue;
            }
            $endpoints = [];
            foreach ($links as $linkIndex => $link) {
                $endpointList = is_array($link) && is_array($link['endpoints'] ?? null)
                    ? $link['endpoints']
                    : [];
                $parts = [];
                foreach ($endpointList as $endpoint) {
                    if (!is_array($endpoint)) {
                        continue;
                    }
                    $device = is_string($endpoint['device'] ?? null) ? trim($endpoint['device']) : '';
                    $interface = is_string($endpoint['interface'] ?? null) ? trim($endpoint['interface']) : '';
                    $network = is_string($endpoint['network'] ?? null) ? trim($endpoint['network']) : '';
                    if ($device !== '' && $interface !== '') {
                        $endpoints[] = [
                            'file' => $path,
                            'link_index' => $linkIndex,
                            'device' => $device,
                            'interface' => $interface,
                        ];
                        $parts[] = $device . ' ' . $interface;
                    } elseif ($network !== '') {
                        $parts[] = 'network ' . $network;
                    } elseif ($device !== '') {
                        $parts[] = $device;
                    }
                }
                $span = $block['item_spans'][$linkIndex] ?? null;
                if (!is_array($span)) {
                    continue;
                }
                $linkTargetId = 'link:' . substr(hash('sha256', $path . '#' . (string) $linkIndex), 0, 16);
                $label = 'link #' . ($linkIndex + 1);
                if ($parts !== []) {
                    $label .= ' (' . implode(' <-> ', $parts) . ')';
                }
                $targets[$linkTargetId] = [
                    'id' => $linkTargetId,
                    'label' => $this->boundedLabel($label),
                    'category' => 'wiring',
                    'recipes' => ['disconnect_link'],
                    'descriptor' => [
                        'kind' => 'link',
                        'file' => $path,
                        'index' => $linkIndex,
                        'item_start' => $span['start'],
                        'item_end' => $span['end'],
                    ],
                ];
                $recipeTargets['disconnect_link'][] = $linkTargetId;
            }

            $tokens = $block['interface_tokens'];
            if (count($tokens) === count($endpoints)) {
                foreach ($endpoints as $index => $endpoint) {
                    $token = $tokens[$index];
                    $device = $endpoint['device'];
                    if (!isset($deviceLabels[$device])) {
                        $deviceLabels[$device] = $device;
                    }
                    $deviceEndpoints[$device][] = [
                        'file' => $endpoint['file'],
                        'line' => $token['line'],
                        'col' => $token['col'],
                        'length' => $token['length'],
                        'raw' => $token['raw'],
                        'interface' => $endpoint['interface'],
                    ];
                }
            }
        }

        ksort($deviceEndpoints);
        foreach ($deviceEndpoints as $device => $endpointRecords) {
            $names = [];
            foreach ($endpointRecords as $record) {
                $names[$record['interface']] = true;
            }
            if (count($names) < 2) {
                continue;
            }
            $safeSwap = false;
            foreach (array_keys($names) as $name) {
                if ($this->safeInterfaceName((string) $name)) {
                    $safeSwap = true;
                    break;
                }
            }
            if (!$safeSwap) {
                continue;
            }
            $targetId = 'device:' . $this->stableKey($device);
            while (isset($targets[$targetId])) {
                $targetId = 'device:' . $this->stableKey($device . '|' . count($targets));
            }
            $label = ($deviceLabels[$device] ?? $device) . ' link interfaces';
            $targets[$targetId] = [
                'id' => $targetId,
                'label' => $this->boundedLabel($label),
                'category' => 'wiring',
                'recipes' => ['swap_interfaces'],
                'descriptor' => [
                    'kind' => 'device_swap',
                    'device' => $device,
                    'endpoints' => $endpointRecords,
                ],
            ];
            $recipeTargets['swap_interfaces'][] = $targetId;
        }

        if (count($targets) > self::MAX_TARGETS) {
            throw new HttpException(
                409,
                'The source project has too many supported fault targets (limit ' . self::MAX_TARGETS . '); simplify the project before injecting a fault.',
            );
        }
        foreach ($recipeTargets as &$ids) {
            $ids = array_values(array_unique($ids));
            sort($ids);
        }
        unset($ids);
        ksort($targets);

        return [
            'recipes' => self::RECIPES,
            'targets' => $targets,
            'recipe_targets' => $recipeTargets,
        ];
    }

    /**
     * Apply one deterministic recipe to one allowlisted target. Never mutates
     * the input files array or the source lab.
     *
     * @param array<string, string> $files
     * @return array{
     *     recipe: array{id: string, label: string, category: string, difficulties: list<string>, description: string, expected_symptom: string},
     *     target: array{id: string, label: string, category: string},
     *     files: array<string, string>,
     *     changes: list<array{path: string, before_sha256: string, after_sha256: string, before_bytes: int, after_bytes: int, diff: string, truncated: bool}>,
     *     expected_symptom: string
     * }
     */
    public function apply(array $files, string $recipeId, ?string $targetId, string $difficulty): array
    {
        $recipe = self::RECIPES[$recipeId] ?? null;
        if ($recipe === null) {
            throw new HttpException(422, 'The requested fault recipe is not allowlisted.');
        }
        if (!in_array($difficulty, self::DIFFICULTIES, true)
            || !in_array($difficulty, $recipe['difficulties'], true)
        ) {
            throw new HttpException(422, 'The selected difficulty is not supported for this fault recipe.');
        }
        $discovery = $this->discover($files);
        if ($targetId === null || $targetId === '') {
            $candidates = $discovery['recipe_targets'][$recipeId] ?? [];
            if ($candidates === []) {
                throw new HttpException(422, 'No supported target exists for the selected fault recipe in this lab project.');
            }
            $targetId = $candidates[0];
        }
        $target = $discovery['targets'][$targetId] ?? null;
        if ($target === null
            || $target['category'] !== $recipe['category']
            || !in_array($recipeId, $target['recipes'], true)
        ) {
            throw new HttpException(
                422,
                'The selected fault target is not supported for the chosen fault recipe in this lab project.',
            );
        }

        $descriptor = $target['descriptor'];
        $changed = [];
        $kind = (string) ($descriptor['kind'] ?? '');
        if ($kind === 'config') {
            $sources = is_array($descriptor['sources'] ?? null) ? $descriptor['sources'] : [];
            foreach ($sources as $source) {
                $new = $this->transformConfigSource($files, $source, $recipeId);
                if ($new !== null) {
                    $changed[$source['raw_file']] = $new;
                    break;
                }
            }
        } elseif ($kind === 'link') {
            $file = (string) ($descriptor['file'] ?? '');
            $raw = $files[$file] ?? null;
            if (!is_string($raw)) {
                throw new HttpException(409, 'The source project changed while the fault was being prepared.');
            }
            $chunks = $this->splitChunks($raw);
            $start = (int) ($descriptor['item_start'] ?? -1);
            $end = (int) ($descriptor['item_end'] ?? -1);
            if ($start < 0 || $end <= $start || $end > count($chunks)) {
                throw new HttpException(409, 'The selected link target could not be edited safely.');
            }
            $newChunks = array_merge(
                array_slice($chunks, 0, $start),
                array_slice($chunks, $end),
            );
            $changed[$file] = implode('', $newChunks);
        } elseif ($kind === 'device_swap') {
            $records = is_array($descriptor['endpoints'] ?? null) ? $descriptor['endpoints'] : [];
            $pair = null;
            foreach ($records as $index => $first) {
                for ($next = $index + 1, $count = count($records); $next < $count; $next++) {
                    $second = $records[$next];
                    if ($first['interface'] !== $second['interface']) {
                        $pair = [$first, $second];
                        break 2;
                    }
                }
            }
            if ($pair === null) {
                throw new HttpException(409, 'The selected device has no two distinct linked interfaces to swap.');
            }
            [$first, $second] = $pair;
            if (!$this->safeInterfaceName($first['interface']) || !$this->safeInterfaceName($second['interface'])) {
                throw new HttpException(409, 'The selected device interface names cannot be swapped safely.');
            }
            $replacements = [];
            foreach ([[$first, $second['interface']], [$second, $first['interface']]] as [$record, $newName]) {
                $file = (string) $record['file'];
                $line = (int) $record['line'];
                $col = (int) $record['col'];
                $length = (int) $record['length'];
                $rawToken = (string) $record['raw'];
                $replacements[$file][$line][] = [
                    'col' => $col,
                    'length' => $length,
                    'raw' => $rawToken,
                    'replacement' => $this->formatInterfaceToken($rawToken, (string) $newName),
                ];
            }
            foreach ($replacements as $file => $lines) {
                $raw = $files[$file] ?? null;
                if (!is_string($raw)) {
                    throw new HttpException(409, 'The source project changed while the fault was being prepared.');
                }
                $chunks = $this->splitChunks($raw);
                foreach ($lines as $lineIndex => $edits) {
                    if (!isset($chunks[$lineIndex])) {
                        throw new HttpException(409, 'The selected interface target could not be edited safely.');
                    }
                    [$lineText, $ending] = $this->splitLineEnding($chunks[$lineIndex]);
                    usort($edits, static fn (array $a, array $b): int => $b['col'] <=> $a['col']);
                    foreach ($edits as $edit) {
                        $col = (int) $edit['col'];
                        $length = (int) $edit['length'];
                        if ($col < 0 || $length <= 0 || $col + $length > strlen($lineText)
                            || substr($lineText, $col, $length) !== $edit['raw']
                        ) {
                            throw new HttpException(409, 'The selected interface target could not be edited safely.');
                        }
                        $lineText = substr($lineText, 0, $col) . $edit['replacement'] . substr($lineText, $col + $length);
                    }
                    $chunks[$lineIndex] = $lineText . $ending;
                }
                $changed[$file] = implode('', $chunks);
            }
        } else {
            throw new HttpException(422, 'The selected fault target type is not supported.');
        }

        if ($changed === []) {
            throw new HttpException(409, 'The selected fault recipe did not change the source project; try another target.');
        }
        ksort($changed);
        $transformed = $files;
        $changes = [];
        foreach ($changed as $path => $after) {
            $before = $files[$path] ?? null;
            if (!is_string($before) || $before === $after) {
                continue;
            }
            $transformed[$path] = $after;
            $diff = $this->unifiedDiff($path, $before, $after);
            $changes[] = [
                'path' => $path,
                'before_sha256' => hash('sha256', $before),
                'after_sha256' => hash('sha256', $after),
                'before_bytes' => strlen($before),
                'after_bytes' => strlen($after),
                'diff' => $diff['diff'],
                'truncated' => $diff['truncated'],
            ];
        }
        if ($changes === []) {
            throw new HttpException(409, 'The selected fault recipe did not change the source project; try another target.');
        }

        return [
            'recipe' => $recipe,
            'target' => [
                'id' => (string) $target['id'],
                'label' => (string) $target['label'],
                'category' => (string) $target['category'],
            ],
            'files' => $transformed,
            'changes' => $changes,
            'expected_symptom' => (string) $recipe['expected_symptom'],
        ];
    }

    /**
     * @param array<string, string> $files
     * @return array<string, array<string, mixed>>
     */
    private function parseYamlDocs(array $files): array
    {
        $docs = [];
        foreach ($files as $path => $content) {
            $lower = strtolower($path);
            if (!str_ends_with($lower, '.yaml') && !str_ends_with($lower, '.yml')) {
                continue;
            }
            try {
                $doc = Yaml::parse($content, 0, 32, 128);
            } catch (ParseException) {
                throw new HttpException(409, 'The source project YAML could not be parsed for fault recipes.');
            }
            if (!is_array($doc) || ($doc !== [] && array_is_list($doc))) {
                throw new HttpException(409, 'Every source project YAML file must contain a mapping document.');
            }
            $docs[$path] = $doc;
        }

        return $docs;
    }

    /**
     * @param array<string, array{label: string, sources: list<array{raw_file: string, text: string, kind: string}>}> $owners
     * @param array<string, mixed> $config
     * @param array<string, string> $files
     */
    private function addOwnerSources(
        array &$owners,
        string $ownerKey,
        string $label,
        array $config,
        string $yamlPath,
        array $files,
    ): void {
        $startup = $config['startup'] ?? null;
        if ($startup === null || !is_array($startup)) {
            return;
        }
        $fragments = array_is_list($startup) ? $startup : [$startup];
        foreach ($fragments as $fragment) {
            if (!is_array($fragment)) {
                continue;
            }
            $inline = $fragment['inline'] ?? null;
            $source = $fragment['source'] ?? null;
            if (is_string($inline) && trim($inline) !== '') {
                $this->addOwnerSource($owners, $ownerKey, $label, $yamlPath, $inline, 'inline');
                continue;
            }
            if (is_string($source) && trim($source) !== '') {
                $resolved = $this->resolveRelativePath($yamlPath, $source);
                if ($resolved !== null && isset($files[$resolved])) {
                    $this->addOwnerSource($owners, $ownerKey, $label, $resolved, $files[$resolved], 'source');
                }
            }
        }
    }

    /**
     * @param array<string, array{label: string, sources: list<array{raw_file: string, text: string, kind: string}>}> $owners
     */
    private function addOwnerSource(
        array &$owners,
        string $ownerKey,
        string $label,
        string $rawFile,
        string $text,
        string $kind,
    ): void {
        if (!isset($owners[$ownerKey])) {
            $owners[$ownerKey] = ['label' => $label, 'sources' => []];
        }
        foreach ($owners[$ownerKey]['sources'] as $existing) {
            if ($existing['raw_file'] === $rawFile && $existing['kind'] === $kind
                && hash('sha256', $existing['text']) === hash('sha256', $text)
            ) {
                return;
            }
        }
        if (count($owners[$ownerKey]['sources']) >= 64) {
            throw new HttpException(409, 'A source device has too many startup config fragments for fault recipes.');
        }
        $owners[$ownerKey]['sources'][] = [
            'raw_file' => $rawFile,
            'text' => $text,
            'kind' => $kind,
        ];
    }

    /**
     * @param array{raw_file: string, text: string, kind: string} $source
     */
    private function sourceSupportsRecipe(array $source, string $recipeId): bool
    {
        $configLines = preg_split('/\r\n|\n|\r/', $source['text']);
        if ($configLines === false) {
            return false;
        }
        if (count($configLines) > self::MAX_SCAN_LINES) {
            throw new HttpException(409, 'A source startup configuration exceeds the fault recipe scan bound.');
        }
        foreach ($configLines as $configLine) {
            $trimmed = trim($configLine, " \t\r");
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '!')) {
                continue;
            }
            $candidate = $this->transformConfigLine($recipeId, $trimmed);
            if ($candidate !== null && $candidate !== $trimmed) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $files
     * @param array{raw_file: string, text: string, kind: string} $source
     */
    private function transformConfigSource(array $files, array $source, string $recipeId): ?string
    {
        $rawFile = $source['raw_file'];
        $raw = $files[$rawFile] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        $configText = $source['text'];
        $configLines = preg_split('/\r\n|\n|\r/', $configText);
        if ($configLines === false) {
            return null;
        }
        if (count($configLines) > self::MAX_SCAN_LINES) {
            throw new HttpException(409, 'A source startup configuration exceeds the fault recipe scan bound.');
        }
        $rawChunks = $this->splitChunks($raw);
        if ($source['kind'] === 'inline') {
            $range = $this->resolveInlineSourceRange($raw, $configText);
            if ($range === null) {
                return null;
            }
        } else {
            $range = ['start' => 0, 'end' => count($rawChunks)];
        }
        foreach ($configLines as $configLine) {
            $trimmed = trim($configLine, " \t\r");
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '!')) {
                continue;
            }
            $candidate = $this->transformConfigLine($recipeId, $trimmed);
            if ($candidate === null || $candidate === $trimmed) {
                continue;
            }
            $matches = [];
            for ($index = $range['start']; $index < $range['end']; $index++) {
                if (!isset($rawChunks[$index])) {
                    continue;
                }
                [$lineText] = $this->splitLineEnding($rawChunks[$index]);
                if (trim($lineText, " \t\r") !== $trimmed) {
                    continue;
                }
                $matches[] = $index;
            }
            if (count($matches) > 1) {
                throw new HttpException(
                    409,
                    'The selected configuration line is ambiguous within the resolved device startup configuration.',
                );
            }
            if ($matches === []) {
                continue;
            }
            $index = $matches[0];
            [$lineText, $ending] = $this->splitLineEnding($rawChunks[$index]);
            $newLine = $this->transformConfigLine($recipeId, $lineText);
            if ($newLine === null || $newLine === $lineText) {
                continue;
            }
            $rawChunks[$index] = $newLine . $ending;

            return implode('', $rawChunks);
        }

        return null;
    }

    /**
     * Resolve the raw chunk range of the inline block scalar that belongs to
     * the selected owner. Identical inline blocks in one YAML file are refused
     * rather than silently editing the first matching device.
     *
     * @return array{start: int, end: int}|null
     */
    private function resolveInlineSourceRange(string $raw, string $configText): ?array
    {
        $needle = $this->normalizeInlineText($configText);
        $matches = [];
        foreach ($this->inlineSourceRanges($raw) as $range) {
            if ($this->normalizeInlineText($range['text']) === $needle) {
                $matches[] = ['start' => $range['start'], 'end' => $range['end']];
            }
        }
        if ($matches === []) {
            return null;
        }
        if (count($matches) > 1) {
            throw new HttpException(
                409,
                'The selected device inline startup configuration is ambiguous in the source project and cannot be edited safely.',
            );
        }

        return $matches[0];
    }

    /**
     * @return list<array{start: int, end: int, text: string}>
     */
    private function inlineSourceRanges(string $raw): array
    {
        $chunks = $this->splitChunks($raw);
        $count = count($chunks);
        $ranges = [];
        for ($index = 0; $index < $count; $index++) {
            [$lineText] = $this->splitLineEnding($chunks[$index]);
            if (preg_match('/^([ \t]*)(?:-[ \t]+)?inline[ \t]*:[ \t]*(.*)$/', $lineText, $matches) !== 1) {
                continue;
            }
            $baseIndent = strlen($matches[1]);
            $header = (string) preg_replace('/\s+#.*$/', '', $matches[2]);
            $header = trim($header);
            if (preg_match('/^([|>])(.*)$/', $header, $indicator) !== 1) {
                continue;
            }
            $style = $indicator[1];
            $options = $indicator[2];
            if ($options !== '' && preg_match('/^(?:[+-][1-9]?|[1-9][+-]?)$/', $options) !== 1) {
                continue;
            }
            $chomp = str_contains($options, '-') ? 'strip' : (str_contains($options, '+') ? 'keep' : 'clip');
            $contentIndent = null;
            if (preg_match('/([1-9])/', $options, $digit) === 1) {
                $contentIndent = $baseIndent + (int) $digit[1];
            }
            $contentStart = null;
            $collected = [];
            $end = $count;
            for ($scan = $index + 1; $scan < $count; $scan++) {
                [$chunkText] = $this->splitLineEnding($chunks[$scan]);
                if (trim($chunkText, " \t\r") === '') {
                    if ($contentStart !== null) {
                        $collected[] = $chunkText;
                        $end = $scan + 1;
                    }
                    continue;
                }
                $indent = strlen($chunkText) - strlen(ltrim($chunkText, " \t"));
                if ($contentStart === null) {
                    if ($indent <= $baseIndent) {
                        break;
                    }
                    if ($contentIndent === null) {
                        $contentIndent = $indent;
                    }
                    if ($indent < $contentIndent) {
                        break;
                    }
                    $contentStart = $scan;
                } elseif ($indent < $contentIndent) {
                    break;
                }
                $collected[] = $chunkText;
                $end = $scan + 1;
            }
            if ($contentStart === null || $contentIndent === null || $collected === []) {
                continue;
            }
            $lines = [];
            foreach ($collected as $text) {
                if (trim($text, " \t\r") === '') {
                    $lines[] = '';
                    continue;
                }
                $lines[] = substr($text, min($contentIndent, strlen($text)));
            }
            $ranges[] = [
                'start' => $contentStart,
                'end' => $end,
                'text' => $this->decodeBlockScalar($style, $chomp, $lines),
            ];
        }

        return $ranges;
    }

    /**
     * @param list<string> $lines
     */
    private function decodeBlockScalar(string $style, string $chomp, array $lines): string
    {
        if ($style === '|') {
            $text = implode("\n", $lines);
        } else {
            $text = '';
            foreach ($lines as $line) {
                if ($line === '') {
                    $text .= "\n";
                    continue;
                }
                if ($text !== '' && !str_ends_with($text, "\n")) {
                    $text .= ' ';
                }
                $text .= $line;
            }
        }
        if ($chomp !== 'strip' && $lines !== []) {
            $text .= "\n";
        }

        return $text;
    }

    private function normalizeInlineText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return rtrim($text, "\n");
    }

    private function transformConfigLine(string $recipeId, string $line): ?string
    {
        $patterns = match ($recipeId) {
            'wrong_gateway' => [
                '/\b(ip\s+default-gateway\s+)(\d{1,3}(?:\.\d{1,3}){3})\b/',
                '/\b(ip\s+route\s+0\.0\.0\.0\s+0\.0\.0\.0\s+)(\d{1,3}(?:\.\d{1,3}){3})\b/',
                '/\b(default\s+via\s+)(\d{1,3}(?:\.\d{1,3}){3})\b/',
            ],
            'wrong_static_route' => [
                '/\b(ip\s+route\s+(\d{1,3}(?:\.\d{1,3}){3})\s+(\d{1,3}(?:\.\d{1,3}){3})\s+)(\d{1,3}(?:\.\d{1,3}){3})\b/',
                '/\b(ip\s+route\s+add\s+(?!default\b)\S+\s+via\s+)(\d{1,3}(?:\.\d{1,3}){3})\b/',
            ],
            'wrong_vlan' => [
                '/\b(encapsulation\s+dot1Q\s+)(\d{1,4})\b/i',
                '/\b(switchport\s+access\s+vlan\s+)(\d{1,4})\b/i',
                '/\b(switchport\s+trunk\s+native\s+vlan\s+)(\d{1,4})\b/i',
            ],
            default => [],
        };
        foreach ($patterns as $pattern) {
            $count = 0;
            $result = preg_replace_callback(
                $pattern,
                function (array $matches) use ($recipeId): string {
                    if ($recipeId === 'wrong_static_route' && count($matches) >= 5
                        && ($matches[2] === '0.0.0.0' && $matches[3] === '0.0.0.0')
                    ) {
                        return $matches[0];
                    }
                    $value = $matches[count($matches) - 1];
                    $replacement = match ($recipeId) {
                        'wrong_gateway', 'wrong_static_route' => $this->alternativeIp((string) $value),
                        'wrong_vlan' => $this->alternativeVlan((string) $value),
                        default => null,
                    };
                    if ($replacement === null) {
                        return $matches[0];
                    }
                    $prefix = (string) $matches[1];

                    return $prefix . $replacement;
                },
                $line,
                1,
                $count,
            );
            if ($count > 0 && is_string($result) && $result !== $line) {
                return $result;
            }
        }

        return null;
    }

    private function alternativeIp(string $ip): ?string
    {
        $parts = explode('.', $ip);
        if (count($parts) !== 4) {
            return null;
        }
        foreach ($parts as $part) {
            if ($part === '' || !ctype_digit($part) || (int) $part > 255) {
                return null;
            }
        }
        $last = (int) $parts[3];
        $newLast = $last === 254 ? 253 : 254;
        if ($newLast === $last) {
            return null;
        }
        $parts[3] = (string) $newLast;

        return implode('.', $parts);
    }

    private function alternativeVlan(string $value): ?string
    {
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        $vlan = (int) $value;
        if ($vlan < 0 || $vlan > 4094) {
            return null;
        }
        $candidate = $vlan + 1;
        if ($candidate < 2) {
            $candidate = 2;
        }
        if ($candidate > 4094) {
            $candidate = 4093;
        }
        if ($candidate === $vlan) {
            $candidate = 100;
        }

        return (string) $candidate;
    }

    /**
     * @return array{key_index: int, item_spans: array<int, array{start: int, end: int}>, interface_tokens: list<array{line: int, col: int, length: int, raw: string}>}|null
     */
    private function locateLinksBlock(string $raw, int $expectedLinks): ?array
    {
        $chunks = $this->splitChunks($raw);
        $topIndent = null;
        foreach ($chunks as $chunk) {
            [$text] = $this->splitLineEnding($chunk);
            $trimmed = trim($text);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || $trimmed === '---' || $trimmed === '...') {
                continue;
            }
            $topIndent = strlen($text) - strlen(ltrim($text, " \t"));
            break;
        }
        if ($topIndent === null) {
            return null;
        }
        $keyIndex = null;
        foreach ($chunks as $index => $chunk) {
            [$text] = $this->splitLineEnding($chunk);
            $trimmed = trim($text);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (strlen($text) - strlen(ltrim($text, " \t")) !== $topIndent) {
                continue;
            }
            if (preg_match('/^links\s*:(.*)$/', ltrim($text, " \t"), $matches) === 1) {
                $rest = (string) preg_replace('/(?:^|\s)#.*$/', '', (string) $matches[1]);
                if (trim($rest) !== '') {
                    return null;
                }
                if ($keyIndex !== null) {
                    return null;
                }
                $keyIndex = $index;
            }
        }
        if ($keyIndex === null) {
            return null;
        }
        $blockEnd = count($chunks);
        for ($index = $keyIndex + 1, $count = count($chunks); $index < $count; $index++) {
            [$text] = $this->splitLineEnding($chunks[$index]);
            $trimmed = trim($text);
            if ($trimmed === '') {
                continue;
            }
            $indent = strlen($text) - strlen(ltrim($text, " \t"));
            if ($indent <= $topIndent) {
                $blockEnd = $index;
                break;
            }
        }
        $itemIndent = null;
        for ($index = $keyIndex + 1; $index < $blockEnd; $index++) {
            [$text] = $this->splitLineEnding($chunks[$index]);
            $trimmed = trim($text);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $indent = strlen($text) - strlen(ltrim($text, " \t"));
            if ($itemIndent === null || $indent < $itemIndent) {
                $itemIndent = $indent;
            }
        }
        if ($itemIndent === null) {
            return null;
        }
        $itemStarts = [];
        for ($index = $keyIndex + 1; $index < $blockEnd; $index++) {
            [$text] = $this->splitLineEnding($chunks[$index]);
            $trimmed = trim($text);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $indent = strlen($text) - strlen(ltrim($text, " \t"));
            if ($indent === $itemIndent && preg_match('/^-(?:\s|$)/', ltrim($text, " \t")) === 1) {
                $itemStarts[] = $index;
            }
        }
        if (count($itemStarts) !== $expectedLinks || $itemStarts === []) {
            return null;
        }
        $itemSpans = [];
        foreach ($itemStarts as $position => $start) {
            $end = $itemStarts[$position + 1] ?? $blockEnd;
            while ($end > $start + 1) {
                [$text] = $this->splitLineEnding($chunks[$end - 1]);
                if (trim($text) !== '') {
                    break;
                }
                $end--;
            }
            $itemSpans[] = ['start' => $start, 'end' => $end];
        }
        $tokens = [];
        for ($index = $keyIndex + 1; $index < $blockEnd; $index++) {
            [$text] = $this->splitLineEnding($chunks[$index]);
            if (str_starts_with(ltrim($text, " \t"), '#')) {
                continue;
            }
            if (preg_match_all(
                '/(?<![A-Za-z0-9_-])interface[ \t]*:[ \t]*("[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\']*\'|[^\s,}\]#]+)/',
                $text,
                $matches,
                PREG_OFFSET_CAPTURE,
            ) !== false) {
                foreach ($matches[1] as $match) {
                    $rawToken = (string) $match[0];
                    $tokens[] = [
                        'line' => $index,
                        'col' => (int) $match[1],
                        'length' => strlen($rawToken),
                        'raw' => $rawToken,
                    ];
                }
            }
        }

        return [
            'key_index' => $keyIndex,
            'item_spans' => $itemSpans,
            'interface_tokens' => $tokens,
        ];
    }

    private function safeInterfaceName(string $name): bool
    {
        return $name !== ''
            && strlen($name) <= 64
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,63}$/', $name) === 1;
    }

    private function formatInterfaceToken(string $rawToken, string $newName): string
    {
        if (str_starts_with($rawToken, '"')) {
            return (string) json_encode($newName, JSON_UNESCAPED_SLASHES);
        }
        if (str_starts_with($rawToken, "'")) {
            return "'" . str_replace("'", "''", $newName) . "'";
        }

        return $newName;
    }

    /**
     * @return list<string>
     */
    private function splitChunks(string $content): array
    {
        if ($content === '') {
            return [];
        }
        $parts = preg_split('/(?<=\n)/', $content);
        if ($parts === false) {
            return [$content];
        }
        if (end($parts) === '') {
            array_pop($parts);
        }
        if ($parts === []) {
            return [];
        }

        return $parts;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitLineEnding(string $chunk): array
    {
        if (str_ends_with($chunk, "\r\n")) {
            return [substr($chunk, 0, -2), "\r\n"];
        }
        if (str_ends_with($chunk, "\n")) {
            return [substr($chunk, 0, -1), "\n"];
        }
        if (str_ends_with($chunk, "\r")) {
            return [substr($chunk, 0, -1), "\r"];
        }

        return [$chunk, ''];
    }

    /**
     * @return array{diff: string, truncated: bool}
     */
    private function unifiedDiff(string $path, string $before, string $after): array
    {
        $a = explode("\n", $before);
        $b = explode("\n", $after);
        $ops = $this->diffOperations($a, $b);
        $changeIndices = [];
        foreach ($ops as $index => $op) {
            if ($op['tag'] !== ' ') {
                $changeIndices[] = $index;
            }
        }
        if ($changeIndices === []) {
            return ['diff' => '', 'truncated' => false];
        }
        $ranges = [];
        $rangeStart = max(0, $changeIndices[0] - 2);
        $rangeEnd = min(count($ops) - 1, $changeIndices[0] + 2);
        foreach (array_slice($changeIndices, 1) as $index) {
            $nextStart = max(0, $index - 2);
            $nextEnd = min(count($ops) - 1, $index + 2);
            if ($nextStart <= $rangeEnd + 1) {
                $rangeEnd = max($rangeEnd, $nextEnd);
            } else {
                $ranges[] = [$rangeStart, $rangeEnd];
                $rangeStart = $nextStart;
                $rangeEnd = $nextEnd;
            }
        }
        $ranges[] = [$rangeStart, $rangeEnd];

        $diff = '--- a/' . $path . "\n+++ b/" . $path . "\n";
        $truncated = false;
        $lines = 0;
        foreach ($ranges as [$start, $end]) {
            $oldStart = 1;
            $newStart = 1;
            $oldCount = 0;
            $newCount = 0;
            $body = '';
            for ($index = 0; $index <= $end; $index++) {
                $op = $ops[$index];
                if ($index < $start) {
                    if ($op['tag'] !== '+') {
                        $oldStart++;
                    }
                    if ($op['tag'] !== '-') {
                        $newStart++;
                    }
                    continue;
                }
                if ($op['tag'] !== '+') {
                    $oldCount++;
                }
                if ($op['tag'] !== '-') {
                    $newCount++;
                }
                if ($index <= $end) {
                    $line = $op['tag'] . $op['text'] . "\n";
                    $body .= $line;
                    $lines++;
                    if ($lines > self::MAX_DIFF_LINES || strlen($diff) + strlen($body) > self::MAX_DIFF_BYTES) {
                        $truncated = true;
                        break 2;
                    }
                }
            }
            $diff .= '@@ -' . $oldStart . ',' . $oldCount . ' +' . $newStart . ',' . $newCount . " @@\n" . $body;
        }
        if ($truncated) {
            $diff .= "... diff truncated; reveal the full changed file for details ...\n";
        }

        return ['diff' => $diff, 'truncated' => $truncated];
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{tag: string, text: string}>
     */
    private function diffOperations(array $a, array $b): array
    {
        $m = count($a);
        $n = count($b);
        if ($m * $n <= 40000) {
            $dp = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));
            for ($i = $m - 1; $i >= 0; $i--) {
                for ($j = $n - 1; $j >= 0; $j--) {
                    if ($a[$i] === $b[$j]) {
                        $dp[$i][$j] = $dp[$i + 1][$j + 1] + 1;
                    } else {
                        $dp[$i][$j] = $dp[$i + 1][$j] >= $dp[$i][$j + 1]
                            ? $dp[$i + 1][$j]
                            : $dp[$i][$j + 1];
                    }
                }
            }
            $ops = [];
            $i = 0;
            $j = 0;
            while ($i < $m && $j < $n) {
                if ($a[$i] === $b[$j]) {
                    $ops[] = ['tag' => ' ', 'text' => $a[$i]];
                    $i++;
                    $j++;
                } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                    $ops[] = ['tag' => '-', 'text' => $a[$i]];
                    $i++;
                } else {
                    $ops[] = ['tag' => '+', 'text' => $b[$j]];
                    $j++;
                }
            }
            while ($i < $m) {
                $ops[] = ['tag' => '-', 'text' => $a[$i]];
                $i++;
            }
            while ($j < $n) {
                $ops[] = ['tag' => '+', 'text' => $b[$j]];
                $j++;
            }

            return $ops;
        }

        $prefix = 0;
        while ($prefix < $m && $prefix < $n && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < $m - $prefix && $suffix < $n - $prefix
            && $a[$m - 1 - $suffix] === $b[$n - 1 - $suffix]
        ) {
            $suffix++;
        }
        $ops = [];
        for ($i = 0; $i < $prefix; $i++) {
            $ops[] = ['tag' => ' ', 'text' => $a[$i]];
        }
        for ($i = $prefix; $i < $m - $suffix; $i++) {
            $ops[] = ['tag' => '-', 'text' => $a[$i]];
        }
        for ($j = $prefix; $j < $n - $suffix; $j++) {
            $ops[] = ['tag' => '+', 'text' => $b[$j]];
        }
        for ($i = $m - $suffix; $i < $m; $i++) {
            $ops[] = ['tag' => ' ', 'text' => $a[$i]];
        }

        return $ops;
    }

    private function resolveRelativePath(string $baseFile, string $reference): ?string
    {
        $reference = trim($reference);
        if ($reference === '' || str_contains($reference, '\\') || str_contains($reference, "\0")
            || str_starts_with($reference, '/')
            || preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $reference) === 1
        ) {
            return null;
        }
        $baseDir = dirname($baseFile);
        $segments = $baseDir === '.' || $baseDir === '' ? [] : explode('/', $baseDir);
        foreach (explode('/', $reference) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        if ($segments === []) {
            return null;
        }
        try {
            return ProjectSnapshot::normalizePath(implode('/', $segments));
        } catch (ComposeException) {
            return null;
        }
    }

    private function stableKey(string $value): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_.-]+/', '-', trim($value));
        $clean = is_string($clean) ? trim($clean, '-') : '';
        if ($clean !== '' && strlen($clean) <= 48
            && !str_contains($value, '|')
            && !str_contains($value, '/')
        ) {
            return $clean;
        }

        return substr(hash('sha256', $value), 0, 16);
    }

    private function boundedLabel(string $label): string
    {
        $label = trim($label);
        if (strlen($label) <= 160) {
            return $label;
        }
        $slice = substr($label, 0, 160);
        if (preg_match('//u', $slice) !== 1) {
            while ($slice !== '' && preg_match('//u', $slice) !== 1) {
                $slice = substr($slice, 0, -1);
            }
        }

        return $slice . '…';
    }

    /**
     * @param array<string, string> $files
     */
    private function assertFileBounds(array $files): void
    {
        if (count($files) > 256) {
            throw new HttpException(409, 'The source project exceeds the fault recipe file bound.');
        }
        $total = 0;
        foreach ($files as $content) {
            $bytes = strlen($content);
            if ($bytes > 1048576) {
                throw new HttpException(409, 'A source project file exceeds the fault recipe byte bound.');
            }
            $total += $bytes;
            if ($total > 2097152) {
                throw new HttpException(409, 'The source project exceeds the fault recipe total byte bound.');
            }
        }
    }
}
