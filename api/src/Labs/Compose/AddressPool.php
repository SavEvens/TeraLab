<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * One scoped IPv4/IPv6 address pool. Identity is scope path + pool name.
 */
final class AddressPool
{
    /**
     * @param list<string> $scopeSegments
     */
    public function __construct(
        public readonly array $scopeSegments,
        public readonly string $scopeKind,
        public readonly string $name,
        public readonly CidrValue $cidr,
        public readonly ?int $defaultPrefix,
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
        if ($this->scopeKind === 'Lab') {
            return '(lab)';
        }

        return $this->scopeSegments === [] ? '(root)' : implode('.', $this->scopeSegments);
    }

    public function displayName(): string
    {
        return $this->scopeLabel() . ':' . $this->name;
    }
}
