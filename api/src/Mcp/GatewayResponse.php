<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

final class GatewayResponse
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
    ) {
    }

    public function data(): mixed
    {
        return $this->body['data'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function meta(): array
    {
        $meta = $this->body['meta'] ?? null;

        return is_array($meta) ? $meta : [];
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        $warnings = $this->meta()['warnings'] ?? [];
        if (!is_array($warnings)) {
            return [];
        }

        return array_values(array_filter($warnings, 'is_string'));
    }

    public function jobId(): ?string
    {
        $jobId = $this->body['job_id'] ?? null;

        return is_string($jobId) && $jobId !== '' ? $jobId : null;
    }
}
