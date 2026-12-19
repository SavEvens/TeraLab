<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * One allocation request declared in a topology instance scope.
 */
final class AddressRequest
{
    /**
     * @param list<string> $scopeSegments
     */
    public function __construct(
        public readonly array $scopeSegments,
        public readonly string $name,
        public readonly string $poolName,
        public readonly ?int $prefix,
        public readonly ?CidrValue $pinnedCidr,
        public readonly string $ownerKey,
        public readonly string $sourceFile,
        public readonly string $fieldPath,
        public readonly string $resourceId,
    ) {
    }

    public function identityKey(): string
    {
        return self::key($this->scopeSegments, $this->name);
    }

    /**
     * @param list<string> $scopeSegments
     */
    public static function key(array $scopeSegments, string $name): string
    {
        return json_encode([$scopeSegments, $name], JSON_THROW_ON_ERROR);
    }

    public function scopeLabel(): string
    {
        return $this->scopeSegments === [] ? '(root)' : implode('.', $this->scopeSegments);
    }

    public function displayName(): string
    {
        return $this->scopeLabel() . ':' . $this->name;
    }
}
