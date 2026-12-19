<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

/**
 * Transport-neutral boundary used by MCP tool and resource handlers.
 *
 * The remote v1.7 adapter implements this with an allowlisted in-process REST
 * dispatcher. A future local adapter can implement the same contract without
 * changing tool definitions or presentation.
 */
interface TeraLabGateway
{
    /**
     * @param array<string, string> $parameters
     * @param array<string, string|int|bool> $query
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     */
    public function request(
        string $method,
        string $template,
        array $parameters = [],
        array $query = [],
        array|string|null $body = null,
        array $headers = [],
    ): GatewayResponse;
}
