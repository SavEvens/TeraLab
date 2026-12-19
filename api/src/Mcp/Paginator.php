<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

final class Paginator
{
    /**
     * @param list<mixed> $items
     * @return array{items: list<mixed>, cursor: ?string, hasMore: bool}
     */
    public static function page(array $items, int $limit, ?string $cursor, int $maxLimit = McpLimits::MAX_PAGE_LIMIT): array
    {
        if ($limit < 1 || $limit > $maxLimit) {
            throw new McpException('invalid_arguments', 'limit must be between 1 and ' . $maxLimit . '.', 422);
        }
        $offset = $cursor === null || $cursor === '' ? 0 : self::decodeCursor($cursor);
        if ($offset > count($items)) {
            throw new McpException('invalid_cursor', 'Invalid pagination cursor.', 422);
        }
        $page = array_slice($items, $offset, $limit);
        $next = $offset + count($page);
        $hasMore = $next < count($items);

        return [
            'items' => $page,
            'cursor' => $hasMore ? self::encodeCursor($next) : null,
            'hasMore' => $hasMore,
        ];
    }

    public static function encodeCursor(int $offset): string
    {
        $json = json_encode(['o' => $offset], JSON_THROW_ON_ERROR);
        $encoded = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return $encoded;
    }

    public static function decodeCursor(string $cursor): int
    {
        if (strlen($cursor) > 256) {
            throw new McpException('invalid_cursor', 'Invalid pagination cursor.', 422);
        }
        $padding = strlen($cursor) % 4;
        $padded = $cursor . ($padding === 0 ? '' : str_repeat('=', 4 - $padding));
        $raw = base64_decode(strtr($padded, '-_', '+/'), true);
        if ($raw === false) {
            throw new McpException('invalid_cursor', 'Invalid pagination cursor.', 422);
        }
        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new McpException('invalid_cursor', 'Invalid pagination cursor.', 422);
        }
        $offset = is_array($decoded) ? ($decoded['o'] ?? null) : null;
        if (!is_int($offset) || $offset < 0) {
            throw new McpException('invalid_cursor', 'Invalid pagination cursor.', 422);
        }

        return $offset;
    }
}
