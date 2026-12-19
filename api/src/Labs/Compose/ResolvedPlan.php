<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use Symfony\Component\Yaml\Yaml;

/**
 * First-class plan result designed to carry later milestones (variables,
 * allocations, nested instances, working-copy provenance) without changing
 * the existing LabService payload contract.
 */
final class ResolvedPlan
{
    /**
     * @param list<Diagnostic> $diagnostics
     * @param array<string, mixed> $metadata
     * @param array{nodes: int, networks: int, links: int} $counts
     * @param list<array<string, mixed>> $instances
     * @param list<array<string, mixed>> $links
     * @param array<string, mixed> $payload
     * @param array<string, string> $nodeIds
     * @param array<string, mixed> $composition
     * @param list<array<string, mixed>> $manifest
     * @param list<array<string, mixed>> $allocations
     * @param array<string, string|int|bool> $variables
     * @param array<string, mixed> $instanceTree
     * @param array<string, mixed> $lock
     */
    private function __construct(
        public readonly bool $valid,
        public readonly array $diagnostics,
        public readonly string $kind,
        public readonly array $metadata,
        public readonly array $counts,
        public readonly array $instances,
        public readonly array $links,
        public readonly array $payload,
        public readonly array $nodeIds,
        public readonly array $composition,
        public readonly array $manifest,
        public readonly array $allocations,
        public readonly array $variables,
        public readonly array $instanceTree,
        public readonly array $lock,
    ) {
    }

    /**
     * @param list<Diagnostic> $diagnostics
     */
    public static function invalid(array $diagnostics): self
    {
        return new self(
            false,
            $diagnostics,
            '',
            [],
            ['nodes' => 0, 'networks' => 0, 'links' => 0],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
        );
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array{nodes: int, networks: int, links: int} $counts
     * @param list<array<string, mixed>> $instances
     * @param list<array<string, mixed>> $links
     * @param array<string, mixed> $payload
     * @param array<string, string> $nodeIds
     * @param array<string, mixed> $composition
     * @param list<array<string, mixed>> $manifest
     * @param list<array<string, mixed>> $allocations
     * @param list<Diagnostic> $diagnostics
     * @param array<string, string|int|bool> $variables
     * @param array<string, mixed> $instanceTree
     * @param array<string, mixed> $lock
     */
    public static function valid(
        string $kind,
        array $metadata,
        array $counts,
        array $instances,
        array $links,
        array $payload,
        array $nodeIds,
        array $composition,
        array $manifest,
        array $allocations = [],
        array $diagnostics = [],
        array $variables = [],
        array $instanceTree = [],
        array $lock = [],
    ): self {
        return new self(
            true,
            $diagnostics,
            $kind,
            $metadata,
            $counts,
            $instances,
            $links,
            $payload,
            $nodeIds,
            $composition,
            $manifest,
            $allocations,
            $variables,
            $instanceTree,
            $lock,
        );
    }

    public function firstError(): ?Diagnostic
    {
        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->isError()) {
                return $diagnostic;
            }
        }
        return null;
    }

    /**
     * Canonical single-file resolved YAML export for inspection/download only.
     * Its kind/marker are intentionally not accepted as authored source input.
     */
    public function resolvedYaml(): string
    {
        $document = [
            'apiVersion' => V2Document::API_VERSION,
            'kind' => 'ResolvedPlan',
            'resolved' => true,
            'format' => 'teralab-resolved-v1',
            'metadata' => $this->metadata,
            'counts' => $this->counts,
            'composition' => $this->compositionOutput(),
            'variables' => $this->variables,
            'allocations' => $this->allocations,
            'links' => $this->links,
            'instances' => $this->instances,
            'instance_tree' => $this->instanceTree,
            'manifest' => $this->manifest,
            'lock' => $this->lock,
            'payload' => $this->payload,
        ];

        return Yaml::dump(
            $document,
            6,
            2,
            Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_OBJECT_AS_MAP,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function compositionOutput(): array
    {
        $composition = $this->composition;
        if (is_array($composition['node_ids'] ?? null)) {
            $composition['node_ids'] = NodeIdAllocator::forOutput($composition['node_ids']);
        }

        return $composition;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $includeResolved = false): array
    {
        $data = [
            'valid' => $this->valid,
            'diagnostics' => array_map(
                static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                $this->diagnostics,
            ),
            'counts' => $this->counts,
            'summary' => [
                'kind' => $this->kind !== '' ? $this->kind : null,
                'id' => $this->metadata['id'] ?? null,
                'name' => $this->metadata['name'] ?? null,
                'nodes' => $this->counts['nodes'],
                'networks' => $this->counts['networks'],
                'links' => $this->counts['links'],
                'instances' => count($this->instances),
                'allocations' => count($this->allocations),
                'variables' => count($this->variables),
            ],
            'composition' => $this->compositionOutput(),
            'instances' => $this->instances,
            'allocations' => $this->allocations,
            'variables' => $this->variables,
            'instance_tree' => $this->instanceTree,
            'lock' => $this->lock,
            'manifest' => $this->manifest,
        ];
        if ($includeResolved && $this->valid) {
            $data['resolved'] = [
                'kind' => $this->kind,
                'resolved' => true,
                'format' => 'teralab-resolved-v1',
                'metadata' => $this->metadata,
                'payload' => $this->payload,
                'nodes' => $this->payload['nodes'] ?? [],
                'networks' => $this->payload['networks'] ?? [],
                'links' => $this->links,
                'node_ids' => NodeIdAllocator::forOutput($this->nodeIds),
                'instances' => $this->instances,
                'allocations' => $this->allocations,
                'variables' => $this->variables,
                'instance_tree' => $this->instanceTree,
                'lock' => $this->lock,
                'manifest' => $this->manifest,
                'yaml' => $this->resolvedYaml(),
            ];
        }

        return $data;
    }
}
