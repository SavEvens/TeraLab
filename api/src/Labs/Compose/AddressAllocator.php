<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Scoped IPv4/IPv6 address pool resolver, deterministic first-fit allocator,
 * ledger reconciler and lock consumer. CIDR arithmetic stays in CidrValue.
 */
final class AddressAllocator
{
    private const VARIABLE_NAME = '/^[A-Za-z_][A-Za-z0-9_-]*\z/';

    /** @var array<string, array{scopeSegments: list<string>, parent: ?string, kind: string, label: string}> */
    private array $owners = [];

    /** @var list<AddressPool> */
    private array $pools = [];

    /** @var array<string, array<string, AddressPool>> */
    private array $poolsByOwner = [];

    /** @var array<string, AddressPool> */
    private array $poolsByIdentity = [];

    /** @var list<AddressRequest> */
    private array $requests = [];

    /** @var array<string, array<string, mixed>> */
    private array $assignments = [];

    public function __construct(private readonly CompositionBudget $budget)
    {
    }

    /**
     * @param array{address_pools: mixed, source_file: string, resource_id: string}|null $labPoolContext
     * @param array<array-key, mixed>|null $previousLedger
     * @param list<array<string, mixed>>|null $lockRecords
     * @return array{
     *   allocations: list<array<string, mixed>>,
     *   ledger: list<array<string, mixed>>,
     *   diagnostics: list<Diagnostic>,
     *   bindings: list<array{scope_segments: list<string>, name: string, cidr: CidrValue, source_file: string, field_path: string, resource_id: string}>
     * }
     */
    public function plan(
        TopologyInstance $rootInstance,
        ?array $labPoolContext,
        ?array $previousLedger,
        ?array $lockRecords,
        string $lockPath,
        string $ledgerSourceFile,
    ): array {
        $this->owners = [];
        $this->pools = [];
        $this->poolsByOwner = [];
        $this->poolsByIdentity = [];
        $this->requests = [];
        $this->assignments = [];

        if ($labPoolContext !== null) {
            $this->owners['lab'] = [
                'scopeSegments' => [],
                'parent' => null,
                'kind' => 'Lab',
                'label' => '(lab)',
            ];
            $this->collectPools(
                $labPoolContext['address_pools'],
                [],
                'Lab',
                'lab',
                $labPoolContext['source_file'],
                'address_pools',
                $labPoolContext['resource_id'],
            );
        }
        $labOwnerKey = $labPoolContext !== null ? 'lab' : null;
        $this->collectInstance($rootInstance, $labOwnerKey);

        $this->validatePoolOverlaps();
        $requestInfos = $this->resolveRequestInfos();
        $previous = $this->normalizePreviousLedger($previousLedger, $ledgerSourceFile);
        $lock = $this->normalizeLockRecords($lockRecords, $lockPath, $requestInfos);
        $this->validateLockAgainstRequestsAndLedger($lock, $requestInfos, $previous, $lockPath);

        return $this->reconcile($requestInfos, $previous, $lock, $lockPath);
    }

    private function collectInstance(TopologyInstance $instance, ?string $parentOwner): void
    {
        $ownerKey = 'inst:' . spl_object_id($instance);
        $label = $instance->pathSegments === [] ? '(root)' : implode('.', $instance->pathSegments);
        $this->owners[$ownerKey] = [
            'scopeSegments' => $instance->pathSegments,
            'parent' => $parentOwner,
            'kind' => 'Topology',
            'label' => $label,
        ];
        $this->collectPools(
            $instance->addressPools,
            $instance->pathSegments,
            'Topology',
            $ownerKey,
            $instance->sourceFile,
            'address_pools',
            $instance->definitionId,
        );
        $this->collectRequests($instance, $ownerKey);
        $this->collectAssignments($instance);
        foreach ($instance->children as $child) {
            $this->collectInstance($child, $ownerKey);
        }
    }

    /**
     * @param list<string> $scopeSegments
     */
    private function collectPools(
        mixed $rawPools,
        array $scopeSegments,
        string $scopeKind,
        string $ownerKey,
        string $sourceFile,
        string $fieldPathBase,
        string $resourceId,
    ): void {
        if ($rawPools === null) {
            return;
        }
        if (!is_array($rawPools) || ($rawPools !== [] && array_is_list($rawPools))) {
            throw ComposeException::error(
                'invalid_type',
                'address_pools must be a mapping of pool names.',
                $sourceFile,
                $fieldPathBase,
                $resourceId,
            );
        }
        $this->poolsByOwner[$ownerKey] ??= [];
        foreach ($rawPools as $name => $rawPool) {
            $fieldPath = $fieldPathBase . '.' . (string) $name;
            if (!is_string($name) || preg_match(self::VARIABLE_NAME, $name) !== 1) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Address pool names must start with a letter or underscore and use letters, digits, "_" or "-".',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            if (!is_array($rawPool) || ($rawPool !== [] && array_is_list($rawPool))) {
                throw ComposeException::error(
                    'invalid_type',
                    'Each address pool must be a mapping.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            V2Document::assertKnownFields(
                $rawPool,
                ['cidr', 'default_prefix'],
                $sourceFile,
                $fieldPath,
                $resourceId,
                'Address pool "' . $name . '"',
            );
            if (!array_key_exists('cidr', $rawPool)) {
                throw ComposeException::error(
                    'missing_field',
                    'Address pool "' . $name . '" requires cidr.',
                    $sourceFile,
                    $fieldPath . '.cidr',
                    $resourceId,
                );
            }
            if (!is_string($rawPool['cidr']) || trim($rawPool['cidr']) === '') {
                throw ComposeException::error(
                    'invalid_type',
                    'Address pool "' . $name . '": cidr must be CIDR text.',
                    $sourceFile,
                    $fieldPath . '.cidr',
                    $resourceId,
                );
            }
            try {
                $cidr = CidrValue::parse(trim($rawPool['cidr']));
            } catch (ComposeException $exception) {
                throw ComposeException::error(
                    $exception->diagnostic()->code,
                    'Address pool "' . $name . '": ' . $exception->diagnostic()->message,
                    $sourceFile,
                    $fieldPath . '.cidr',
                    $resourceId,
                );
            }
            $defaultPrefix = null;
            if (array_key_exists('default_prefix', $rawPool) && $rawPool['default_prefix'] !== null) {
                if (!is_int($rawPool['default_prefix'])) {
                    throw ComposeException::error(
                        'invalid_type',
                        'Address pool "' . $name . '": default_prefix must be an integer.',
                        $sourceFile,
                        $fieldPath . '.default_prefix',
                        $resourceId,
                    );
                }
                $defaultPrefix = $rawPool['default_prefix'];
                if ($defaultPrefix < $cidr->prefixLength() || $defaultPrefix > $cidr->addressBits()) {
                    throw ComposeException::error(
                        'invalid_prefix',
                        'Address pool "' . $name . '": default_prefix /' . $defaultPrefix
                            . ' must be between /' . $cidr->prefixLength() . ' and /' . $cidr->addressBits() . '.',
                        $sourceFile,
                        $fieldPath . '.default_prefix',
                        $resourceId,
                    );
                }
            }
            $this->budget->addObject('address pool', $sourceFile, $fieldPath, $resourceId);
            $pool = new AddressPool(
                $scopeSegments,
                $scopeKind,
                $name,
                $cidr,
                $defaultPrefix,
                $ownerKey,
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
            $identity = $pool->identityKey();
            if (isset($this->poolsByIdentity[$identity])) {
                throw ComposeException::error(
                    'duplicate_pool',
                    'Address pool "' . $pool->displayName() . '" is declared more than once in the same scope path.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $this->poolsByIdentity[$identity] = $pool;
            $this->poolsByOwner[$ownerKey][$name] = $pool;
            $this->pools[] = $pool;
        }
    }

    private function collectRequests(TopologyInstance $instance, string $ownerKey): void
    {
        $rawRequests = $instance->addressAllocations;
        if ($rawRequests === null) {
            return;
        }
        if (!is_array($rawRequests) || ($rawRequests !== [] && array_is_list($rawRequests))) {
            throw ComposeException::error(
                'invalid_type',
                'address_allocations must be a mapping of allocation names.',
                $instance->sourceFile,
                'address_allocations',
                $instance->definitionId,
            );
        }
        foreach ($rawRequests as $name => $rawRequest) {
            $fieldPath = 'address_allocations.' . (string) $name;
            if (!is_string($name) || preg_match(self::VARIABLE_NAME, $name) !== 1) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Allocation names must start with a letter or underscore and use letters, digits, "_" or "-".',
                    $instance->sourceFile,
                    $fieldPath,
                    $instance->definitionId,
                );
            }
            if (!is_array($rawRequest) || ($rawRequest !== [] && array_is_list($rawRequest))) {
                throw ComposeException::error(
                    'invalid_type',
                    'Each address allocation request must be a mapping.',
                    $instance->sourceFile,
                    $fieldPath,
                    $instance->definitionId,
                );
            }
            V2Document::assertKnownFields(
                $rawRequest,
                ['pool', 'prefix', 'cidr'],
                $instance->sourceFile,
                $fieldPath,
                $instance->definitionId,
                'Address allocation "' . $name . '"',
            );
            $poolName = $rawRequest['pool'] ?? null;
            if (!is_string($poolName) || trim($poolName) === '') {
                throw ComposeException::error(
                    'missing_field',
                    'Address allocation "' . $name . '" requires pool.',
                    $instance->sourceFile,
                    $fieldPath . '.pool',
                    $instance->definitionId,
                );
            }
            if (preg_match(self::VARIABLE_NAME, $poolName) !== 1) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Address allocation pool name must be a pool identifier.',
                    $instance->sourceFile,
                    $fieldPath . '.pool',
                    $instance->definitionId,
                );
            }
            $prefix = null;
            if (array_key_exists('prefix', $rawRequest) && $rawRequest['prefix'] !== null) {
                if (!is_int($rawRequest['prefix'])) {
                    throw ComposeException::error(
                        'invalid_type',
                        'Address allocation "' . $name . '": prefix must be an integer.',
                        $instance->sourceFile,
                        $fieldPath . '.prefix',
                        $instance->definitionId,
                    );
                }
                $prefix = $rawRequest['prefix'];
            }
            $pinned = null;
            if (array_key_exists('cidr', $rawRequest) && $rawRequest['cidr'] !== null) {
                if (!is_string($rawRequest['cidr']) || trim($rawRequest['cidr']) === '') {
                    throw ComposeException::error(
                        'invalid_type',
                        'Address allocation "' . $name . '": cidr must be CIDR text.',
                        $instance->sourceFile,
                        $fieldPath . '.cidr',
                        $instance->definitionId,
                    );
                }
                try {
                    $pinned = CidrValue::parse(trim($rawRequest['cidr']));
                } catch (ComposeException $exception) {
                    throw ComposeException::error(
                        $exception->diagnostic()->code,
                        'Address allocation "' . $name . '": ' . $exception->diagnostic()->message,
                        $instance->sourceFile,
                        $fieldPath . '.cidr',
                        $instance->definitionId,
                    );
                }
            }
            $this->budget->addAllocationHook(
                $instance->sourceFile,
                $fieldPath,
                $instance->definitionId,
            );
            $this->requests[] = new AddressRequest(
                $instance->pathSegments,
                $name,
                $poolName,
                $prefix,
                $pinned,
                $ownerKey,
                $instance->sourceFile,
                $fieldPath,
                $instance->definitionId,
            );
        }
    }

    private function collectAssignments(TopologyInstance $instance): void
    {
        $raw = $instance->instanceAddressAssignments;
        if ($raw === null) {
            return;
        }
        $sourceFile = $instance->instanceAddressAssignmentsSourceFile
            ?? $instance->parentSourceFile
            ?? $instance->sourceFile;
        $basePath = $instance->instanceAddressAssignmentsFieldPath ?? 'address_assignments';
        $resourceId = $instance->instanceAddressAssignmentsResourceId ?? $instance->definitionId;
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw ComposeException::error(
                'invalid_type',
                'address_assignments must be a mapping of allocation names to CIDRs.',
                $sourceFile,
                $basePath,
                $resourceId,
            );
        }
        foreach ($raw as $key => $value) {
            $fieldPath = $basePath . '.' . (string) $key;
            if (!is_string($key) || $key === '' || str_contains($key, '*')) {
                throw ComposeException::error(
                    'invalid_selector',
                    'Allocation assignments do not support wildcard targets.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $segments = explode('.', $key);
            if (in_array('', $segments, true)) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Allocation assignment paths must be dotted allocation names.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $allocationName = array_pop($segments);
            if (preg_match(self::VARIABLE_NAME, $allocationName) !== 1) {
                throw ComposeException::error(
                    'invalid_identifier',
                    'Allocation assignment name must be a variable name.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            foreach ($segments as $segment) {
                if (!ComposeIdentifier::isValid($segment)) {
                    throw ComposeException::error(
                        'invalid_identifier',
                        'Allocation assignment scope segments must be topology instance identifiers.',
                        $sourceFile,
                        $fieldPath,
                        $resourceId,
                    );
                }
            }
            if (!is_string($value) || trim($value) === '') {
                throw ComposeException::error(
                    'invalid_type',
                    'Allocation assignment "' . $key . '" must be CIDR text.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            try {
                $cidr = CidrValue::parse(trim($value));
            } catch (ComposeException $exception) {
                throw ComposeException::error(
                    $exception->diagnostic()->code,
                    'Allocation assignment "' . $key . '": ' . $exception->diagnostic()->message,
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $targetScope = array_merge($instance->pathSegments, $segments);
            $identity = AddressRequest::key($targetScope, $allocationName);
            if (isset($this->assignments[$identity])) {
                throw ComposeException::error(
                    'duplicate_allocation_assignment',
                    'Allocation assignment "' . $key . '" targets the same allocation more than once.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $this->assignments[$identity] = [
                'cidr' => $cidr,
                'sourceFile' => $sourceFile,
                'fieldPath' => $fieldPath,
                'resourceId' => $resourceId,
                'targetScope' => $targetScope,
                'targetName' => $allocationName,
            ];
        }
    }

    private function validatePoolOverlaps(): void
    {
        $count = count($this->pools);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $left = $this->pools[$i];
                $right = $this->pools[$j];
                if ($this->overlaps(
                    $left->cidr,
                    $right->cidr,
                    $right->sourceFile,
                    $right->fieldPath,
                    $right->resourceId,
                )) {
                    throw ComposeException::error(
                        'overlapping_pools',
                        'Address pools "' . $left->displayName() . '" (' . $left->cidr
                            . ') and "' . $right->displayName() . '" (' . $right->cidr . ') overlap.',
                        $right->sourceFile,
                        $right->fieldPath,
                        $right->resourceId,
                    );
                }
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function resolveRequestInfos(): array
    {
        $infos = [];
        foreach ($this->requests as $request) {
            $identity = $request->identityKey();
            if (isset($infos[$identity])) {
                throw ComposeException::error(
                    'duplicate_allocation',
                    'Allocation "' . $request->displayName() . '" is declared more than once.',
                    $request->sourceFile,
                    $request->fieldPath,
                    $request->resourceId,
                );
            }
            $pool = $this->resolvePool($request->ownerKey, $request->poolName);
            if ($pool === null) {
                $searched = [];
                $cursor = $request->ownerKey;
                while ($cursor !== null) {
                    $searched[] = $this->owners[$cursor]['label'];
                    $cursor = $this->owners[$cursor]['parent'];
                }
                throw ComposeException::error(
                    'pool_not_found',
                    'Allocation "' . $request->displayName() . '" (prefix '
                        . ($request->prefix === null ? 'default' : '/' . $request->prefix)
                        . ') references unknown address pool "' . $request->poolName
                        . '" (searched scopes: ' . implode(', ', $searched) . ').',
                    $request->sourceFile,
                    $request->fieldPath . '.pool',
                    $request->resourceId,
                );
            }
            $assignment = $this->assignments[$identity] ?? null;
            /** @var CidrValue|null $effectivePin */
            $effectivePin = $assignment !== null
                ? $assignment['cidr']
                : $request->pinnedCidr;
            $effectivePrefix = $request->prefix;
            if ($effectivePrefix === null) {
                $effectivePrefix = $pool->defaultPrefix;
            }
            if ($effectivePrefix === null && $effectivePin !== null) {
                $effectivePrefix = $effectivePin->prefixLength();
            }
            if ($effectivePrefix === null) {
                throw ComposeException::error(
                    'invalid_allocation',
                    'Allocation "' . $request->displayName()
                        . '" requires a prefix or a pool default_prefix.',
                    $request->sourceFile,
                    $request->fieldPath . '.prefix',
                    $request->resourceId,
                );
            }
            if ($effectivePrefix < $pool->cidr->prefixLength()
                || $effectivePrefix > $pool->cidr->addressBits()
            ) {
                throw ComposeException::error(
                    'invalid_prefix',
                    'Allocation "' . $request->displayName() . '": requested prefix /' . $effectivePrefix
                        . ' is outside pool "' . $pool->displayName() . '" (' . $pool->cidr . ').',
                    $request->sourceFile,
                    $request->fieldPath . '.prefix',
                    $request->resourceId,
                );
            }
            if ($request->pinnedCidr !== null) {
                $this->assertPinValidForRequest(
                    $request->pinnedCidr,
                    $effectivePrefix,
                    $pool,
                    $request,
                    $request->sourceFile,
                    $request->fieldPath . '.cidr',
                    $request->resourceId,
                    'request pin',
                );
            }
            if ($effectivePin !== null) {
                $pinSource = $assignment !== null ? $assignment['sourceFile'] : $request->sourceFile;
                $pinField = $assignment !== null ? $assignment['fieldPath'] : $request->fieldPath . '.cidr';
                $pinResource = $assignment !== null ? $assignment['resourceId'] : $request->resourceId;
                $this->assertPinValidForRequest(
                    $effectivePin,
                    $effectivePrefix,
                    $pool,
                    $request,
                    $pinSource,
                    $pinField,
                    $pinResource,
                    $assignment !== null ? 'instance assignment' : 'request pin',
                );
            }
            $infos[$identity] = [
                'identityKey' => $identity,
                'sortKey' => $this->sortKey($request->scopeSegments, $request->name),
                'request' => $request,
                'pool' => $pool,
                'prefix' => $effectivePrefix,
                'effective_pin' => $effectivePin,
                'assignment' => $assignment,
                'pin_source_file' => $assignment['sourceFile'] ?? $request->sourceFile,
                'pin_field_path' => $assignment['fieldPath'] ?? ($request->fieldPath . '.cidr'),
                'pin_resource_id' => $assignment['resourceId'] ?? $request->resourceId,
            ];
        }
        foreach ($this->assignments as $identity => $assignment) {
            if (!isset($infos[$identity])) {
                $label = $assignment['targetScope'] === []
                    ? '(root)'
                    : implode('.', $assignment['targetScope']);
                throw ComposeException::error(
                    'unknown_allocation',
                    'Allocation assignment "' . $label . ':' . $assignment['targetName']
                        . '" targets an undeclared allocation.',
                    $assignment['sourceFile'],
                    $assignment['fieldPath'],
                    $assignment['resourceId'],
                );
            }
        }

        return $infos;
    }

    private function assertPinValidForRequest(
        CidrValue $pin,
        int $effectivePrefix,
        AddressPool $pool,
        AddressRequest $request,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        string $label,
    ): void {
        if ($pin->prefixLength() !== $effectivePrefix) {
            throw ComposeException::error(
                'invalid_allocation',
                'Allocation "' . $request->displayName() . '": ' . $label . ' prefix /'
                    . $pin->prefixLength() . ' does not match requested prefix /' . $effectivePrefix . '.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (!$pool->cidr->contains($pin)) {
            throw ComposeException::error(
                'invalid_allocation',
                'Allocation "' . $request->displayName() . '": ' . $label . ' ' . $pin
                    . ' is not contained in pool "' . $pool->displayName() . '" (' . $pool->cidr . ').',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    private function resolvePool(string $ownerKey, string $poolName): ?AddressPool
    {
        $cursor = $ownerKey;
        while ($cursor !== null) {
            $pool = $this->poolsByOwner[$cursor][$poolName] ?? null;
            if ($pool instanceof AddressPool) {
                return $pool;
            }
            $cursor = $this->owners[$cursor]['parent'] ?? null;
        }

        return null;
    }

    /**
     * @param array<array-key, mixed>|null $raw
     * @return array<string, array<string, mixed>>
     */
    private function normalizePreviousLedger(?array $raw, string $sourceFile): array
    {
        if ($raw === null) {
            return [];
        }
        $records = [];
        $index = 0;
        foreach ($raw as $record) {
            $fieldPath = 'extensions.compose.allocations[' . $index . ']';
            $index++;
            if (!is_array($record) || ($record !== [] && array_is_list($record))) {
                throw ComposeException::error(
                    'invalid_ledger',
                    'Existing allocation ledger record must be a mapping.',
                    $sourceFile,
                    $fieldPath,
                );
            }
            $normalized = $this->normalizeStoredRecord($record, $sourceFile, $fieldPath, 'invalid_ledger');
            $identity = AddressRequest::key($normalized['scope_segments'], $normalized['name']);
            if (isset($records[$identity])) {
                throw ComposeException::error(
                    'invalid_ledger',
                    'Existing allocation ledger contains duplicate identity "' . $normalized['name'] . '".',
                    $sourceFile,
                    $fieldPath,
                );
            }
            $normalized['identityKey'] = $identity;
            $normalized['fieldPath'] = $fieldPath;
            $records[$identity] = $normalized;
        }
        $list = array_values($records);
        $count = count($list);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($this->overlaps(
                    $list[$i]['cidr'],
                    $list[$j]['cidr'],
                    $sourceFile,
                    (string) $list[$j]['fieldPath'],
                )) {
                    throw ComposeException::error(
                        'invalid_ledger',
                        'Existing allocation ledger contains overlapping CIDRs.',
                        $sourceFile,
                        $list[$j]['fieldPath'],
                    );
                }
            }
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function normalizeStoredRecord(
        array $record,
        string $sourceFile,
        string $fieldPath,
        string $code,
    ): array {
        $scope = $record['scope_segments'] ?? null;
        if (!is_array($scope) || !array_is_list($scope) || !$this->validSegments($scope)) {
            throw ComposeException::error(
                $code,
                'Allocation scope_segments must be a list of topology identifiers.',
                $sourceFile,
                $fieldPath . '.scope_segments',
            );
        }
        $name = $record['name'] ?? null;
        if (!is_string($name) || preg_match(self::VARIABLE_NAME, $name) !== 1) {
            throw ComposeException::error(
                $code,
                'Allocation name must be a variable name.',
                $sourceFile,
                $fieldPath . '.name',
            );
        }
        $poolScope = $record['pool_scope_segments'] ?? null;
        if (!is_array($poolScope) || !array_is_list($poolScope) || !$this->validSegments($poolScope)) {
            throw ComposeException::error(
                $code,
                'Allocation pool_scope_segments must be a list of topology identifiers.',
                $sourceFile,
                $fieldPath . '.pool_scope_segments',
            );
        }
        $poolName = $record['pool_name'] ?? null;
        if (!is_string($poolName) || preg_match(self::VARIABLE_NAME, $poolName) !== 1) {
            throw ComposeException::error(
                $code,
                'Allocation pool_name must be a pool name.',
                $sourceFile,
                $fieldPath . '.pool_name',
            );
        }
        $prefix = $record['prefix'] ?? null;
        if (!is_int($prefix) || $prefix < 0) {
            throw ComposeException::error(
                $code,
                'Allocation prefix must be a non-negative integer.',
                $sourceFile,
                $fieldPath . '.prefix',
            );
        }
        $cidrText = $record['cidr'] ?? null;
        if (!is_string($cidrText) || trim($cidrText) === '') {
            throw ComposeException::error(
                $code,
                'Allocation cidr must be CIDR text.',
                $sourceFile,
                $fieldPath . '.cidr',
            );
        }
        try {
            $cidr = CidrValue::parse(trim($cidrText));
        } catch (ComposeException $exception) {
            throw ComposeException::error(
                $code,
                'Allocation cidr is invalid: ' . $exception->diagnostic()->message,
                $sourceFile,
                $fieldPath . '.cidr',
            );
        }
        if ($cidr->prefixLength() !== $prefix) {
            throw ComposeException::error(
                $code,
                'Allocation prefix /' . $prefix . ' does not match cidr prefix /' . $cidr->prefixLength() . '.',
                $sourceFile,
                $fieldPath . '.prefix',
            );
        }

        return [
            'scope_segments' => $scope,
            'name' => $name,
            'pool_scope_segments' => $poolScope,
            'pool_name' => $poolName,
            'prefix' => $prefix,
            'cidr' => $cidr,
            'cidr_text' => (string) $cidr,
            'pool_key' => AddressPool::key($poolScope, $poolName),
        ];
    }

    /**
     * @param list<array<string, mixed>>|null $raw
     * @param array<string, array<string, mixed>> $requestInfos
     * @return array<string, array<string, mixed>>
     */
    private function normalizeLockRecords(?array $raw, string $lockPath, array $requestInfos): array
    {
        if ($raw === null) {
            return [];
        }
        $records = [];
        $list = [];
        foreach ($raw as $index => $record) {
            $fieldPath = 'allocations[' . $index . ']';
            $normalized = $this->normalizeStoredRecord($record, $lockPath, $fieldPath, 'lock_conflict');
            $identity = AddressRequest::key($normalized['scope_segments'], $normalized['name']);
            if (isset($records[$identity])) {
                throw ComposeException::error(
                    'lock_conflict',
                    'Lock contains duplicate allocation identity "' . $normalized['name'] . '".',
                    $lockPath,
                    $fieldPath,
                );
            }
            $pool = $this->poolsByIdentity[$normalized['pool_key']] ?? null;
            if (!$pool instanceof AddressPool) {
                throw ComposeException::error(
                    'lock_conflict',
                    'Lock allocation "' . (($normalized['scope_segments'] === []) ? '(root)' : implode('.', $normalized['scope_segments']))
                        . ':' . $normalized['name'] . '" references unknown pool scope/name.',
                    $lockPath,
                    $fieldPath . '.pool_name',
                );
            }
            if (!$pool->cidr->contains($normalized['cidr'])) {
                throw ComposeException::error(
                    'lock_conflict',
                    'Lock allocation "' . $normalized['name'] . '" CIDR is not contained in pool "'
                        . $pool->displayName() . '".',
                    $lockPath,
                    $fieldPath . '.cidr',
                );
            }
            foreach ($list as $prior) {
                if ($this->overlaps(
                    $prior['cidr'],
                    $normalized['cidr'],
                    $lockPath,
                    $fieldPath . '.cidr',
                )) {
                    throw ComposeException::error(
                        'lock_conflict',
                        'Lock allocation "' . $normalized['name'] . '" overlaps another lock entry.',
                        $lockPath,
                        $fieldPath . '.cidr',
                    );
                }
            }
            if (isset($requestInfos[$identity])) {
                $info = $requestInfos[$identity];
                /** @var AddressPool $requestPool */
                $requestPool = $info['pool'];
                if ($normalized['pool_key'] !== $requestPool->identityKey()) {
                    throw ComposeException::error(
                        'lock_conflict',
                        'Lock allocation "' . $normalized['name'] . '" pool does not match the requested pool.',
                        $lockPath,
                        $fieldPath . '.pool_name',
                    );
                }
                if ($normalized['prefix'] !== $info['prefix']) {
                    throw ComposeException::error(
                        'lock_conflict',
                        'Lock allocation "' . $normalized['name'] . '" prefix /' . $normalized['prefix']
                            . ' does not match requested prefix /' . $info['prefix'] . '.',
                        $lockPath,
                        $fieldPath . '.prefix',
                    );
                }
                /** @var CidrValue|null $explicitPin */
                $explicitPin = $info['effective_pin'];
                if ($explicitPin !== null && !$explicitPin->equals($normalized['cidr'])) {
                    throw ComposeException::error(
                        'lock_conflict',
                        'Lock allocation "' . $normalized['name'] . '" disagrees with the explicit allocation pin.',
                        $lockPath,
                        $fieldPath . '.cidr',
                    );
                }
            }
            $normalized['identityKey'] = $identity;
            $normalized['fieldPath'] = $fieldPath;
            $normalized['pool'] = $pool;
            $records[$identity] = $normalized;
            $list[] = $normalized;
        }

        return $records;
    }

    /**
     * @param array<string, array<string, mixed>> $lock
     * @param array<string, array<string, mixed>> $requestInfos
     * @param array<string, array<string, mixed>> $previous
     */
    private function validateLockAgainstRequestsAndLedger(
        array $lock,
        array $requestInfos,
        array $previous,
        string $lockPath,
    ): void {
        foreach ($previous as $identity => $prev) {
            if (!isset($requestInfos[$identity]) || !isset($lock[$identity])) {
                continue;
            }
            $lockRecord = $lock[$identity];
            if (!$prev['cidr']->equals($lockRecord['cidr'])
                || $prev['prefix'] !== $lockRecord['prefix']
                || $prev['pool_key'] !== $lockRecord['pool_key']
            ) {
                throw ComposeException::error(
                    'lock_conflict',
                    'Lock allocation "' . $prev['name'] . '" disagrees with the retained ledger allocation.',
                    $lockPath,
                    (string) $lockRecord['fieldPath'],
                );
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $requestInfos
     * @param array<string, array<string, mixed>> $previous
     * @param array<string, array<string, mixed>> $lock
     * @return array{
     *   allocations: list<array<string, mixed>>,
     *   ledger: list<array<string, mixed>>,
     *   diagnostics: list<Diagnostic>,
     *   bindings: list<array{scope_segments: list<string>, name: string, cidr: CidrValue, source_file: string, field_path: string, resource_id: string}>
     * }
     */
    private function reconcile(array $requestInfos, array $previous, array $lock, string $lockPath): array
    {
        uasort(
            $requestInfos,
            static fn (array $left, array $right): int => strcmp($left['sortKey'], $right['sortKey']),
        );
        $selected = [];
        /** @var list<array{cidr: CidrValue, owner: string, label: string}> $blocked */
        $blocked = [];
        foreach ($previous as $identity => $prev) {
            if (!isset($requestInfos[$identity])) {
                $blocked[] = [
                    'cidr' => $prev['cidr'],
                    'owner' => $identity,
                    'label' => 'removed allocation ' . $prev['name'],
                ];
            }
        }

        // Explicit request/instance pins are fixed and processed in stable identity order.
        foreach ($requestInfos as $identity => $info) {
            /** @var CidrValue|null $pin */
            $pin = $info['effective_pin'];
            if ($pin === null) {
                continue;
            }
            $request = $info['request'];
            $prev = $previous[$identity] ?? null;
            foreach ($previous as $otherIdentity => $otherPrev) {
                if ($otherIdentity !== $identity
                    && $this->overlaps(
                        $otherPrev['cidr'],
                        $pin,
                        $info['pin_source_file'],
                        $info['pin_field_path'],
                        $info['pin_resource_id'],
                    )
                ) {
                    throw ComposeException::error(
                        'allocation_conflict',
                        'Explicit allocation "' . $request->displayName() . '" (' . $pin
                            . ') overlaps existing ledger allocation "' . $otherPrev['name'] . '".',
                        $info['pin_source_file'],
                        $info['pin_field_path'],
                        $info['pin_resource_id'],
                    );
                }
            }
            $this->assertNoSelectedOrBlockedConflict(
                $pin,
                $identity,
                $selected,
                $blocked,
                $info['pin_source_file'],
                $info['pin_field_path'],
                $info['pin_resource_id'],
                'allocation_conflict',
                'Explicit allocation "' . $request->displayName() . '" (' . $pin . ') overlaps another allocation.',
            );
            $retained = $prev !== null
                && $prev['cidr']->equals($pin)
                && $prev['pool_key'] === $info['pool']->identityKey()
                && $prev['prefix'] === $info['prefix'];
            $changed = $prev !== null && !$retained;
            $reason = null;
            if ($changed) {
                if ($prev['pool_key'] !== $info['pool']->identityKey()) {
                    $reason = 'pool_changed';
                } elseif ($prev['prefix'] !== $info['prefix']) {
                    $reason = 'prefix_changed';
                } else {
                    $reason = 'explicit_pin_changed';
                }
            }
            $selected[$identity] = [
                'cidr' => $pin,
                'pool' => $info['pool'],
                'prefix' => $info['prefix'],
                'retained' => $retained,
                'new' => $prev === null,
                'changed' => $changed,
                'explicit' => true,
                'from_lock' => false,
                'source' => 'explicit',
                'reason' => $reason,
                'previous_cidr' => $prev['cidr_text'] ?? null,
                'previous_pool_key' => $prev['pool_key'] ?? null,
            ];
            if ($prev !== null && !$prev['cidr']->equals($pin)) {
                $blocked[] = [
                    'cidr' => $prev['cidr'],
                    'owner' => $identity,
                    'label' => 'previous allocation ' . $prev['name'],
                ];
            }
        }

        // Lock entries seed new identities only; retained identities stay authoritative.
        foreach ($requestInfos as $identity => $info) {
            if (isset($selected[$identity]) || isset($previous[$identity]) || !isset($lock[$identity])) {
                continue;
            }
            $lockRecord = $lock[$identity];
            $cidr = $lockRecord['cidr'];
            foreach ($previous as $otherIdentity => $otherPrev) {
                if ($this->overlaps(
                    $otherPrev['cidr'],
                    $cidr,
                    $lockPath,
                    (string) $lockRecord['fieldPath'] . '.cidr',
                )) {
                    throw ComposeException::error(
                        'lock_conflict',
                        'Lock allocation "' . $lockRecord['name'] . '" overlaps an existing ledger allocation.',
                        $lockPath,
                        (string) $lockRecord['fieldPath'] . '.cidr',
                    );
                }
            }
            $this->assertNoSelectedOrBlockedConflict(
                $cidr,
                $identity,
                $selected,
                $blocked,
                $lockPath,
                (string) $lockRecord['fieldPath'] . '.cidr',
                '',
                'lock_conflict',
                'Lock allocation "' . $lockRecord['name'] . '" overlaps another allocation.',
            );
            $selected[$identity] = [
                'cidr' => $cidr,
                'pool' => $info['pool'],
                'prefix' => $info['prefix'],
                'retained' => false,
                'new' => true,
                'changed' => false,
                'explicit' => false,
                'from_lock' => true,
                'source' => 'lock',
                'reason' => null,
                'previous_cidr' => null,
                'previous_pool_key' => null,
            ];
        }

        // Reconcile existing ledger records for remaining identities.
        /** @var array<string, string> $pendingReason */
        $pendingReason = [];
        foreach ($requestInfos as $identity => $info) {
            if (isset($selected[$identity])) {
                continue;
            }
            $prev = $previous[$identity] ?? null;
            if ($prev === null) {
                continue;
            }
            $request = $info['request'];
            $conflict = $this->findConflict(
                $prev['cidr'],
                $identity,
                $selected,
                $blocked,
                $request->sourceFile,
                $request->fieldPath,
                $request->resourceId,
            );
            $samePool = $prev['pool_key'] === $info['pool']->identityKey();
            $samePrefix = $prev['prefix'] === $info['prefix'];
            $contained = $info['pool']->cidr->contains($prev['cidr']);
            if ($samePrefix && $contained && $conflict === null) {
                $selected[$identity] = [
                    'cidr' => $prev['cidr'],
                    'pool' => $info['pool'],
                    'prefix' => $info['prefix'],
                    'retained' => $samePool,
                    'new' => false,
                    'changed' => !$samePool,
                    'explicit' => false,
                    'from_lock' => false,
                    'source' => 'ledger',
                    'reason' => $samePool ? null : 'pool_changed',
                    'previous_cidr' => $prev['cidr_text'],
                    'previous_pool_key' => $prev['pool_key'],
                ];
                continue;
            }
            if (!$samePrefix) {
                $reason = 'prefix_changed';
            } elseif (!$contained) {
                $reason = 'pool_changed';
            } elseif ($conflict !== null) {
                $reason = 'conflict';
            } else {
                $reason = 'changed';
            }
            $pendingReason[$identity] = $reason;
            $blocked[] = [
                'cidr' => $prev['cidr'],
                'owner' => $identity,
                'label' => 'previous allocation ' . $prev['name'],
            ];
        }

        // New automatic allocations use first-fit in stable identity order.
        foreach ($requestInfos as $identity => $info) {
            if (isset($selected[$identity])) {
                continue;
            }
            $request = $info['request'];
            $pool = $info['pool'];
            $used = [];
            foreach ($selected as $allocation) {
                $used[] = $allocation['cidr'];
            }
            foreach ($blocked as $blockedRange) {
                if ($blockedRange['owner'] !== $identity) {
                    $used[] = $blockedRange['cidr'];
                }
            }
            $cidr = $pool->cidr->findFreeSubnet(
                $info['prefix'],
                $used,
                function () use ($request): void {
                    $this->budget->addAddressOverlapCheck(
                        $request->sourceFile,
                        $request->fieldPath,
                        $request->resourceId,
                    );
                },
            );
            if ($cidr === null) {
                $existing = [];
                foreach ($used as $usedCidr) {
                    if ($this->overlaps(
                        $pool->cidr,
                        $usedCidr,
                        $request->sourceFile,
                        $request->fieldPath,
                        $request->resourceId,
                    )) {
                        $existing[] = (string) $usedCidr;
                    }
                }
                $existing = array_values(array_unique($existing));
                sort($existing, SORT_STRING);
                throw ComposeException::error(
                    'pool_exhausted',
                    'Address pool "' . $pool->displayName() . '" exhausted for prefix /' . $info['prefix']
                        . ' requested by allocation "' . $request->displayName() . '"; existing allocations: '
                        . ($existing === [] ? 'none' : implode(', ', $existing)) . '.',
                    $request->sourceFile,
                    $request->fieldPath,
                    $request->resourceId,
                );
            }
            $prev = $previous[$identity] ?? null;
            $selected[$identity] = [
                'cidr' => $cidr,
                'pool' => $pool,
                'prefix' => $info['prefix'],
                'retained' => false,
                'new' => $prev === null,
                'changed' => $prev !== null,
                'explicit' => false,
                'from_lock' => false,
                'source' => 'allocated',
                'reason' => $prev === null ? null : ($pendingReason[$identity] ?? 'changed'),
                'previous_cidr' => $prev['cidr_text'] ?? null,
                'previous_pool_key' => $prev['pool_key'] ?? null,
            ];
        }

        $allocations = [];
        $ledger = [];
        $diagnostics = [];
        $bindings = [];
        foreach ($requestInfos as $identity => $info) {
            $allocation = $selected[$identity];
            /** @var CidrValue $cidr */
            $cidr = $allocation['cidr'];
            /** @var AddressPool $pool */
            $pool = $allocation['pool'];
            $request = $info['request'];
            $prev = $previous[$identity] ?? null;
            $changed = (bool) $allocation['changed'];
            $retained = (bool) $allocation['retained'];
            $new = (bool) $allocation['new'];
            $explicit = (bool) $allocation['explicit'];
            $fromLock = (bool) $allocation['from_lock'];
            $reason = is_string($allocation['reason']) ? $allocation['reason'] : null;
            $status = $explicit
                ? 'explicit'
                : ($changed ? 'changed' : ($retained ? 'retained' : ($fromLock ? 'lock' : 'new')));
            $entry = [
                'identity' => [
                    'scope_segments' => $request->scopeSegments,
                    'name' => $request->name,
                ],
                'scope_segments' => $request->scopeSegments,
                'scope' => $request->scopeSegments === [] ? '' : implode('.', $request->scopeSegments),
                'name' => $request->name,
                'pool' => [
                    'scope_segments' => $pool->scopeSegments,
                    'scope' => $pool->scopeSegments === [] ? '' : implode('.', $pool->scopeSegments),
                    'name' => $pool->name,
                    'display' => $pool->displayName(),
                ],
                'pool_scope_segments' => $pool->scopeSegments,
                'pool_name' => $pool->name,
                'prefix' => $info['prefix'],
                'cidr' => (string) $cidr,
                'status' => $status,
                'retained' => $retained,
                'new' => $new,
                'changed' => $changed,
                'explicit' => $explicit,
                'lock' => $fromLock,
                'allocated' => $allocation['source'] === 'allocated',
                'source' => (string) $allocation['source'],
                'previous_cidr' => $allocation['previous_cidr'],
                'change_reason' => $reason,
            ];
            $allocations[] = $entry;
            $ledger[] = [
                'scope_segments' => $request->scopeSegments,
                'name' => $request->name,
                'pool_scope_segments' => $pool->scopeSegments,
                'pool_name' => $pool->name,
                'prefix' => $info['prefix'],
                'cidr' => (string) $cidr,
            ];
            $bindings[] = [
                'scope_segments' => $request->scopeSegments,
                'name' => $request->name,
                'cidr' => $cidr,
                'source_file' => $request->sourceFile,
                'field_path' => $request->fieldPath,
                'resource_id' => $request->resourceId,
            ];
            if ($changed && $prev !== null) {
                $message = 'Allocation "' . $request->displayName() . '" changed';
                if ($prev['cidr_text'] !== (string) $cidr) {
                    $message .= ' from ' . $prev['cidr_text'] . ' to ' . (string) $cidr;
                } else {
                    $message .= ' pool/prefix to "' . $pool->displayName() . '" /' . $info['prefix'];
                }
                if ($reason !== null) {
                    $message .= ' (' . $reason . ')';
                }
                $message .= '.';
                $diagnostics[] = Diagnostic::warning(
                    'allocation_changed',
                    $message,
                    $request->sourceFile,
                    $request->fieldPath,
                    $request->resourceId,
                );
            }
        }

        return [
            'allocations' => $allocations,
            'ledger' => $ledger,
            'diagnostics' => $diagnostics,
            'bindings' => $bindings,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $selected
     * @param list<array{cidr: CidrValue, owner: string, label: string}> $blocked
     */
    private function assertNoSelectedOrBlockedConflict(
        CidrValue $cidr,
        string $identity,
        array $selected,
        array $blocked,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        string $code,
        string $message,
    ): void {
        foreach ($selected as $selectedIdentity => $allocation) {
            if ($selectedIdentity !== $identity
                && $this->overlaps($allocation['cidr'], $cidr, $sourceFile, $fieldPath, $resourceId)
            ) {
                throw ComposeException::error($code, $message, $sourceFile, $fieldPath, $resourceId);
            }
        }
        foreach ($blocked as $range) {
            if ($range['owner'] !== $identity
                && $this->overlaps($range['cidr'], $cidr, $sourceFile, $fieldPath, $resourceId)
            ) {
                throw ComposeException::error($code, $message, $sourceFile, $fieldPath, $resourceId);
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $selected
     * @param list<array{cidr: CidrValue, owner: string, label: string}> $blocked
     */
    private function findConflict(
        CidrValue $cidr,
        string $identity,
        array $selected,
        array $blocked,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): ?string {
        foreach ($selected as $selectedIdentity => $allocation) {
            if ($selectedIdentity !== $identity
                && $this->overlaps($allocation['cidr'], $cidr, $sourceFile, $fieldPath, $resourceId)
            ) {
                return 'selected:' . $selectedIdentity;
            }
        }
        foreach ($blocked as $range) {
            if ($range['owner'] !== $identity
                && $this->overlaps($range['cidr'], $cidr, $sourceFile, $fieldPath, $resourceId)
            ) {
                return 'blocked:' . $range['label'];
            }
        }

        return null;
    }

    private function overlaps(
        CidrValue $left,
        CidrValue $right,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): bool {
        $this->budget->addAddressOverlapCheck($sourceFile, $fieldPath, $resourceId);

        return $left->overlaps($right);
    }

    /**
     * @param list<mixed> $segments
     */
    private function validSegments(array $segments): bool
    {
        foreach ($segments as $segment) {
            if (!ComposeIdentifier::isValid($segment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $scopeSegments
     */
    private function sortKey(array $scopeSegments, string $name): string
    {
        return implode("\0", $scopeSegments) . "\0\0" . $name;
    }
}
