<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

final class McpCaller
{
    /**
     * @param array<string, mixed> $user
     * @param list<string> $scopes
     */
    public function __construct(
        public readonly array $user,
        public readonly array $scopes,
        public readonly string $tokenId,
    ) {
    }

    public function userId(): string
    {
        return (string) ($this->user['id'] ?? '');
    }

    public function username(): string
    {
        return (string) ($this->user['username'] ?? '');
    }

    public function isReadOnly(): bool
    {
        return !in_array('write', $this->scopes, true);
    }

    public function canRead(): bool
    {
        return in_array('read', $this->scopes, true);
    }

    public function canWrite(): bool
    {
        return in_array('write', $this->scopes, true);
    }
}
