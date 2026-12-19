<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Config;

final class McpContext
{
    public function __construct(
        public readonly Config $config,
        public readonly McpCaller $caller,
        public readonly TeraLabGateway $gateway,
        private readonly AuditLogger $audit,
        public readonly string $requestId,
        public readonly string $clientIp,
    ) {
    }

    /**
     * Record one redacted outer audit row for a tool call. Never include tool
     * arguments, configs, file contents, tokens or raw error messages.
     *
     * @param array<string, mixed> $arguments
     */
    public function auditTool(
        string $tool,
        array $arguments,
        string $outcome,
        int $durationMs,
        ?string $errorCode = null,
    ): void {
        $labId = isset($arguments['lab_id']) && is_string($arguments['lab_id']) ? $arguments['lab_id'] : null;
        $details = [
            'tool' => $tool,
            'outcome' => $outcome,
            'duration_ms' => max(0, $durationMs),
            'request_id' => $this->requestId,
        ];
        if ($labId !== null && $labId !== '') {
            $details['lab_id'] = $labId;
        }
        if (isset($arguments['project_revision']) && is_int($arguments['project_revision'])) {
            $details['project_revision'] = $arguments['project_revision'];
        }
        if ($errorCode !== null && $errorCode !== '') {
            $details['error_code'] = $errorCode;
        }
        $target = $labId !== null && $labId !== '' ? $labId : null;
        try {
            $this->audit->log($this->caller->userId(), $this->clientIp, 'mcp.tool', $target, $outcome, $details);
        } catch (\Throwable) {
            // A telemetry write must never break an already-authorized tool call.
        }
    }

    public function auditRateLimit(): void
    {
        try {
            $this->audit->log(
                $this->caller->userId(),
                $this->clientIp,
                'mcp.rate_limit',
                null,
                'rate_limited',
                ['request_id' => $this->requestId],
            );
        } catch (\Throwable) {
        }
    }
}
