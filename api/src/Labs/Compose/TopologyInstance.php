<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * One expanded topology instance in the composition tree. Definitions are
 * parsed and cached once by source path, but every instance owns its path,
 * variables, inputs, child instances and flattened devices/networks/links.
 */
final class TopologyInstance
{
    /**
     * @param list<string> $pathSegments
     * @param array<string, mixed> $metadataRaw
     * @param list<array<string, mixed>> $devices
     * @param array<string, array<string, mixed>> $networks
     * @param list<array<string, mixed>> $links
     * @param list<TopologyInstance> $children
     */
    public function __construct(
        public readonly ?string $instanceId,
        public readonly array $pathSegments,
        public readonly string $sourceFile,
        public readonly string $definitionId,
        public readonly array $metadataRaw,
        public readonly mixed $rawVariables,
        public readonly string $variablesSourceFile,
        public readonly string $variablesFieldPath,
        public readonly mixed $instanceVariables,
        public readonly ?string $instanceVariablesSourceFile,
        public readonly ?string $instanceVariablesFieldPath,
        public readonly ?string $instanceVariablesResourceId,
        public readonly array $devices,
        public readonly array $networks,
        public readonly array $links,
        public readonly array $children,
        public readonly ?string $parentSourceFile = null,
        public readonly ?string $instanceFieldPath = null,
        public readonly mixed $addressPools = null,
        public readonly mixed $addressAllocations = null,
        public readonly mixed $instanceAddressAssignments = null,
        public readonly ?string $instanceAddressAssignmentsSourceFile = null,
        public readonly ?string $instanceAddressAssignmentsFieldPath = null,
        public readonly ?string $instanceAddressAssignmentsResourceId = null,
    ) {
    }

    public function pathLabel(): string
    {
        return implode('.', $this->pathSegments);
    }

    public function depth(): int
    {
        return count($this->pathSegments);
    }
}
