<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * One resource variable scope in the composition tree. Addresses are structured
 * segment tuples; dotted strings are only a rendering convenience.
 */
final class VariableScope
{
    /** @var array<string, VariableDefinition> */
    private array $variables = [];

    /** @var list<array{key: string, segments: list<string>, baseSegments: list<string>, wildcard: bool, value: mixed, sourceFile: string, fieldPath: string, resourceId: string, line: ?int}> */
    private array $selectors = [];

    /** @var array<string, array{kind: string, sourceFile: string, fieldPath: string}> */
    private array $resourceIds = [];

    /**
     * @param list<string> $pathSegments
     */
    public function __construct(
        public readonly string $kind,
        public readonly array $pathSegments,
        public readonly string $resourceId,
        public readonly string $sourceFile,
        public readonly ?VariableScope $parent,
    ) {
    }

    public function parent(): ?self
    {
        return $this->parent;
    }

    public function addVariable(VariableDefinition $definition): void
    {
        $this->variables[$definition->name] = $definition;
    }

    public function variable(string $name): ?VariableDefinition
    {
        return $this->variables[$name] ?? null;
    }

    /**
     * @return array<string, VariableDefinition>
     */
    public function variables(): array
    {
        return $this->variables;
    }

    /**
     * @param array{key: string, segments: list<string>, baseSegments: list<string>, wildcard: bool, value: mixed, sourceFile: string, fieldPath: string, resourceId: string, line: ?int} $selector
     */
    public function addSelector(array $selector): void
    {
        $this->selectors[] = $selector;
    }

    /**
     * @return list<array{key: string, segments: list<string>, baseSegments: list<string>, wildcard: bool, value: mixed, sourceFile: string, fieldPath: string, resourceId: string, line: ?int}>
     */
    public function selectors(): array
    {
        return $this->selectors;
    }

    public function registerResourceId(string $id, string $kind, string $sourceFile, string $fieldPath = ''): void
    {
        if (!isset($this->resourceIds[$id])) {
            $this->resourceIds[$id] = [
                'kind' => $kind,
                'sourceFile' => $sourceFile,
                'fieldPath' => $fieldPath,
            ];
        }
    }

    /**
     * @return array<string, array{kind: string, sourceFile: string, fieldPath: string}>
     */
    public function resourceIds(): array
    {
        return $this->resourceIds;
    }

    /**
     * @return list<string>
     */
    public function addressSegments(string $variableName): array
    {
        return array_merge($this->pathSegments, [$variableName]);
    }

    public function addressLabel(string $variableName): string
    {
        return implode('.', $this->addressSegments($variableName));
    }

    public function depth(): int
    {
        return $this->parent === null ? 0 : $this->parent->depth() + 1;
    }

    public function isAncestorOrSelf(self $scope): bool
    {
        $current = $scope;
        while ($current !== null) {
            if ($current === $this) {
                return true;
            }
            $current = $current->parent;
        }

        return false;
    }
}
