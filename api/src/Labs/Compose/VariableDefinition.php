<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * One effective variable node. Selectors may replace the declaration default
 * with a value whose expression resolves lexically in the assigning authority.
 */
final class VariableDefinition
{
    public mixed $effectiveRaw;
    public VariableScope $effectiveExpressionScope;
    public string $effectiveSourceFile;
    public string $effectiveFieldPath;
    public string $effectiveResourceId;
    public ?int $effectiveLine = null;

    public ?TemplateValue $resolved = null;
    public int $state = 0; // 0 = unsettled, 1 = visiting, 2 = resolved

    public function __construct(
        public readonly string $name,
        public readonly VariableScope $scope,
        public readonly string $declarationSourceFile,
        public readonly string $declarationFieldPath,
        public readonly string $declarationResourceId,
        mixed $declarationRaw,
        public readonly bool $readOnly = false,
    ) {
        $this->effectiveRaw = $declarationRaw;
        $this->effectiveExpressionScope = $scope;
        $this->effectiveSourceFile = $declarationSourceFile;
        $this->effectiveFieldPath = $declarationFieldPath;
        $this->effectiveResourceId = $declarationResourceId;
    }

    /**
     * @return list<string>
     */
    public function addressSegments(): array
    {
        return $this->scope->addressSegments($this->name);
    }

    public function label(): string
    {
        return implode('.', $this->addressSegments());
    }

    public function setEffective(
        mixed $raw,
        VariableScope $expressionScope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $line = null,
    ): void {
        $this->effectiveRaw = $raw;
        $this->effectiveExpressionScope = $expressionScope;
        $this->effectiveSourceFile = $sourceFile;
        $this->effectiveFieldPath = $fieldPath;
        $this->effectiveResourceId = $resourceId;
        $this->effectiveLine = $line;
    }
}
