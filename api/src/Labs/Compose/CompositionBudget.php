<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Labs\LabLimits;

/**
 * Plan-level expansion and rendering budgets derived from the existing input
 * limits. Budgets are checked while the instance tree is built and rendered,
 * before the flattened lab payload is materialized.
 */
final class CompositionBudget
{
    public const MAX_OBJECTS = ProjectSnapshot::MAX_FILES * 32;
    public const MAX_TOPOLOGY_INSTANCES = ProjectSnapshot::MAX_FILES * 16;
    public const MAX_DEVICE_INSTANCES = ProjectSnapshot::MAX_FILES * 16;
    public const MAX_VARIABLE_OPERATIONS = ProjectSnapshot::MAX_FILES * 256;
    public const MAX_RENDERED_CONFIG_BYTES = ProjectSnapshot::MAX_TOTAL_BYTES >> 1;
    public const MAX_ALLOCATION_HOOKS = ProjectSnapshot::MAX_FILES * 8;
    public const MAX_ADDRESS_OVERLAP_CHECKS = ProjectSnapshot::MAX_FILES * 4096;

    private int $objects = 0;
    private int $topologyInstances = 0;
    private int $deviceInstances = 0;
    private int $variableOperations = 0;
    private int $renderedConfigBytes = 0;
    private int $allocationHooks = 0;
    private int $generatedInterfaces = 0;
    private int $addressOverlapChecks = 0;
    private readonly int $maxAddressOverlapChecks;

    public function __construct(
        private readonly int $maxGeneratedInterfaces = PHP_INT_MAX,
        ?int $maxAddressOverlapChecks = null,
    ) {
        $this->maxAddressOverlapChecks = $maxAddressOverlapChecks ?? self::MAX_ADDRESS_OVERLAP_CHECKS;
    }

    public static function default(): self
    {
        return new self(LabLimits::maxGeneratedInterfaces(YamlReader::MAX_YAML_BYTES));
    }

    public function addObject(
        string $kind,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->objects++;
        if ($this->objects > self::MAX_OBJECTS) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum resource object count (' . self::MAX_OBJECTS . ') reached while adding ' . $kind . '.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    public function addTopologyInstance(
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->topologyInstances++;
        if ($this->topologyInstances > self::MAX_TOPOLOGY_INSTANCES) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum topology instances (' . self::MAX_TOPOLOGY_INSTANCES . ') reached.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        $this->addObject('topology instance', $sourceFile, $fieldPath, $resourceId);
    }

    public function addDeviceInstance(
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->deviceInstances++;
        if ($this->deviceInstances > self::MAX_DEVICE_INSTANCES) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum device instances (' . self::MAX_DEVICE_INSTANCES . ') reached.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        $this->addObject('device instance', $sourceFile, $fieldPath, $resourceId);
    }

    public function addVariableOperation(
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $line = null,
    ): void {
        $this->variableOperations++;
        if ($this->variableOperations > self::MAX_VARIABLE_OPERATIONS) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum variable operations (' . self::MAX_VARIABLE_OPERATIONS . ') reached.',
                $sourceFile,
                $fieldPath,
                $resourceId,
                $line,
            );
        }
    }

    public function addRenderedConfigBytes(
        int $bytes,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->renderedConfigBytes += $bytes;
        if ($this->renderedConfigBytes > self::MAX_RENDERED_CONFIG_BYTES) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum rendered config bytes (' . self::MAX_RENDERED_CONFIG_BYTES . ') reached.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    public function addAllocationHook(
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->allocationHooks++;
        if ($this->allocationHooks > self::MAX_ALLOCATION_HOOKS) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum allocation requests (' . self::MAX_ALLOCATION_HOOKS . ') reached.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        $this->addObject('allocation request', $sourceFile, $fieldPath, $resourceId);
    }

    public function addGeneratedInterfaces(
        int $count,
        string $deviceKey,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->generatedInterfaces += $count;
        if ($count > $this->maxGeneratedInterfaces
            || $this->generatedInterfaces > $this->maxGeneratedInterfaces
        ) {
            throw ComposeException::error(
                'interface_limit',
                'Device "' . $deviceKey . '": too many interfaces to generate from ports/links.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    public function addAddressOverlapCheck(
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): void {
        $this->addressOverlapChecks++;
        if ($this->addressOverlapChecks > $this->maxAddressOverlapChecks) {
            throw ComposeException::error(
                'budget_exceeded',
                'Plan budget exceeded: maximum address overlap checks ('
                    . $this->maxAddressOverlapChecks . ') reached.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }
}
