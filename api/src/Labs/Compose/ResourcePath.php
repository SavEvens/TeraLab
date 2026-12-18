<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Structured resource path. Paths are tuples internally and only rendered to
 * dotted text for JSON/extensions output and diagnostics.
 */
final class ResourcePath
{
    /**
     * @param list<string> $segments
     */
    private function __construct(private readonly array $segments)
    {
    }

    /**
     * @param array<array-key, mixed> $segments
     */
    public static function of(array $segments): self
    {
        $clean = [];
        foreach ($segments as $segment) {
            if (!is_string($segment) || $segment === '') {
                throw new \InvalidArgumentException('Resource path segments must be non-empty strings.');
            }
            $clean[] = $segment;
        }

        return new self($clean);
    }

    public static function rootDevice(string $deviceId): self
    {
        return self::of([$deviceId]);
    }

    /**
     * @return list<string>
     */
    public function segments(): array
    {
        return $this->segments;
    }

    public function render(): string
    {
        return implode('.', $this->segments);
    }

    public function equals(self $other): bool
    {
        return $this->segments === $other->segments;
    }
}
