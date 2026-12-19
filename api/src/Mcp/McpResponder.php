<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;

final class McpResponder
{
    /**
     * @return array<string, mixed>
     */
    public static function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'ok' => ['type' => 'boolean'],
                'summary' => ['type' => 'string'],
                'data' => ['type' => ['object', 'array', 'string', 'number', 'boolean', 'null']],
                'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                'pagination' => [
                    'type' => 'object',
                    'properties' => [
                        'cursor' => ['type' => ['string', 'null']],
                        'hasMore' => ['type' => 'boolean'],
                    ],
                    'required' => ['cursor', 'hasMore'],
                    'additionalProperties' => false,
                ],
                'actions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'tool' => ['type' => 'string'],
                            'reason' => ['type' => 'string'],
                            'arguments' => ['type' => 'object'],
                        ],
                        'required' => ['tool', 'reason', 'arguments'],
                    ],
                ],
                'operation' => ['type' => ['object', 'null']],
            ],
            'required' => ['ok', 'summary', 'data', 'warnings', 'pagination', 'actions', 'operation'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param list<string> $warnings
     * @param list<array{tool: string, reason: string, arguments: array<string, mixed>}> $actions
     * @param array<string, mixed>|null $operation
     */
    public static function success(
        string $summary,
        mixed $data,
        array $warnings = [],
        ?string $cursor = null,
        bool $hasMore = false,
        array $actions = [],
        ?array $operation = null,
    ): CallToolResult {
        if (strlen($summary) > McpLimits::MAX_DESCRIPTION_BYTES) {
            $summary = substr($summary, 0, McpLimits::MAX_DESCRIPTION_BYTES) . '…';
        }
        $envelope = [
            'ok' => true,
            'summary' => $summary,
            'data' => $data,
            'warnings' => $warnings,
            'pagination' => [
                'cursor' => $cursor,
                'hasMore' => $hasMore,
            ],
            'actions' => $actions,
            'operation' => $operation,
        ];
        $encoded = self::encode($envelope);
        if (strlen($encoded) > McpLimits::MAX_RESPONSE_BYTES) {
            throw new McpException(
                'response_too_large',
                'The result exceeds the MCP response limit; request a smaller page or range.',
                413,
                false,
                ['limit_bytes' => McpLimits::MAX_RESPONSE_BYTES, 'actual_bytes' => strlen($encoded)],
            );
        }

        return new CallToolResult([new TextContent($encoded)], false, $envelope);
    }

    /**
     * @param array<string, mixed> $details
     * @param list<array{tool: string, reason: string, arguments: array<string, mixed>}> $actions
     */
    public static function error(
        string $code,
        string $message,
        int $httpStatus = 400,
        bool $retryable = false,
        array $details = [],
        array $actions = [],
    ): CallToolResult {
        $error = [
            'code' => $code,
            'message' => $message,
            'http_status' => $httpStatus,
            'retryable' => $retryable,
            'details' => $details === [] ? new \stdClass() : $details,
        ];
        $envelope = [
            'ok' => false,
            'error' => $error,
            'actions' => $actions,
        ];

        return new CallToolResult(
            [new TextContent(self::encode($envelope))],
            true,
            $envelope,
        );
    }

    /**
     * @return array{text: string, truncated: bool, originalBytes: int, returnedBytes: int}
     */
    public static function sliceBytes(string $text, int $offset, int $limit): array
    {
        $original = strlen($text);
        $offset = max(0, $offset);
        $limit = max(1, min($limit, McpLimits::MAX_READ_BYTES));
        if ($offset > $original) {
            $offset = $original;
        }
        $slice = substr($text, $offset, $limit);
        $returned = strlen($slice);
        // Keep UTF-8 valid when truncating in the middle of a multi-byte character.
        if ($returned > 0 && preg_match('//u', $slice) !== 1) {
            while ($returned > 0 && preg_match('//u', substr($slice, 0, $returned)) !== 1) {
                $returned--;
            }
            $slice = substr($slice, 0, $returned);
        }

        return [
            'text' => $slice,
            'truncated' => $offset > 0 || $offset + $returned < $original,
            'originalBytes' => $original,
            'returnedBytes' => $returned,
        ];
    }

    /**
     * @param array<string, mixed> $envelope
     */
    private static function encode(array $envelope): string
    {
        return json_encode(
            $envelope,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }
}
