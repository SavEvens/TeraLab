<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

/**
 * Explicit server-only invocation context for the built-in in-process MCP
 * client. Public HTTP /mcp requests can never construct or supply this value;
 * the caller passes the already authenticated browser workflow's resolved
 * client address and request ID so protocol authorization, audit and rate
 * limiting stay true to the browser request without applying irrelevant
 * network transport checks to a no-socket call.
 */
final class InternalMcpInvocation
{
    private function __construct(
        public readonly string $clientIp,
        public readonly string $requestId,
        public readonly bool $allowInternalBuiltinCredential,
    ) {
    }

    public static function builtinReadWorkflow(string $clientIp, string $requestId): self
    {
        return new self($clientIp, $requestId, true);
    }

    public static function builtinProjectWorkflow(string $clientIp, string $requestId): self
    {
        return new self($clientIp, $requestId, false);
    }
}
