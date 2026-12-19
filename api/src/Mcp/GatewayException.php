<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

final class GatewayException extends McpException
{
    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        int $httpStatus,
        string $message,
        array $details = [],
        ?string $errorCode = null,
    ) {
        $code = $errorCode
            ?? (is_string($details['code'] ?? null) && $details['code'] !== '' ? $details['code'] : null)
            ?? self::codeForStatus($httpStatus, $message);
        parent::__construct(
            $code,
            $message,
            $httpStatus,
            in_array($httpStatus, [429, 502, 503, 504], true),
            $details,
        );
    }

    private static function codeForStatus(int $status, string $message): string
    {
        $lower = strtolower($message);
        if ($status === 409 && (str_contains($lower, 'stopped') || str_contains($lower, 'stop and wipe') || str_contains($lower, 'running'))) {
            return 'lab_must_be_stopped';
        }

        return match ($status) {
            400 => 'bad_request',
            401 => 'unauthorized',
            403 => 'forbidden',
            404 => 'not_found',
            409 => 'conflict',
            413 => 'payload_too_large',
            415 => 'unsupported_media_type',
            422 => 'validation_failed',
            429 => 'rate_limited',
            502, 503, 504 => 'service_unavailable',
            default => $status >= 500 ? 'internal_error' : 'request_failed',
        };
    }
}
