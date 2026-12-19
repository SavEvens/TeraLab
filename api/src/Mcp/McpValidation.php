<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

final class McpValidation
{
    /**
     * @param array<string, mixed> $arguments
     */
    public static function requiredString(
        array $arguments,
        string $key,
        int $maxBytes = McpLimits::MAX_ID_BYTES,
    ): string {
        $value = self::string($arguments, $key, true, $maxBytes);
        if ($value === null) {
            throw new McpException('invalid_arguments', $key . ' is required.', 422);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function requiredId(array $arguments, string $key): string
    {
        $value = self::id($arguments, $key, true);
        if ($value === null) {
            throw new McpException('invalid_arguments', $key . ' is required.', 422);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function requiredInteger(
        array $arguments,
        string $key,
        ?int $minimum = null,
        ?int $maximum = null,
    ): int {
        $value = self::integer($arguments, $key, true, $minimum, $maximum);
        if ($value === null) {
            throw new McpException('invalid_arguments', $key . ' is required.', 422);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function string(
        array $arguments,
        string $key,
        bool $required = true,
        int $maxBytes = McpLimits::MAX_ID_BYTES,
    ): ?string {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            if ($required) {
                throw new McpException('invalid_arguments', $key . ' is required.', 422);
            }

            return null;
        }
        $value = $arguments[$key];
        if (!is_string($value)) {
            throw new McpException('invalid_arguments', $key . ' must be text.', 422);
        }
        if (preg_match('//u', $value) !== 1) {
            throw new McpException('invalid_arguments', $key . ' must be valid UTF-8.', 422);
        }
        if (strlen($value) > $maxBytes) {
            throw new McpException('invalid_arguments', $key . ' exceeds the maximum allowed size.', 422);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function integer(
        array $arguments,
        string $key,
        bool $required = true,
        ?int $minimum = null,
        ?int $maximum = null,
    ): ?int {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            if ($required) {
                throw new McpException('invalid_arguments', $key . ' is required.', 422);
            }

            return null;
        }
        $value = $arguments[$key];
        if (!is_int($value)) {
            throw new McpException('invalid_arguments', $key . ' must be an integer.', 422);
        }
        if ($minimum !== null && $value < $minimum) {
            throw new McpException('invalid_arguments', $key . ' must be at least ' . $minimum . '.', 422);
        }
        if ($maximum !== null && $value > $maximum) {
            throw new McpException('invalid_arguments', $key . ' must be at most ' . $maximum . '.', 422);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function boolean(array $arguments, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return $default;
        }
        if (!is_bool($arguments[$key])) {
            throw new McpException('invalid_arguments', $key . ' must be a boolean.', 422);
        }

        return $arguments[$key];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function id(array $arguments, string $key, bool $required = true): ?string
    {
        $value = self::string($arguments, $key, $required, McpLimits::MAX_ID_BYTES);
        if ($value === null) {
            return null;
        }
        if ($value === '' || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $value) === 1 || $value === '.' || $value === '..') {
            throw new McpException('invalid_arguments', $key . ' is not a valid identifier.', 422);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function projectPath(array $arguments, string $key = 'path'): string
    {
        $path = self::requiredString($arguments, $key, McpLimits::MAX_PATH_BYTES);
        if ($path === ''
            || str_starts_with($path, '/')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $path) === 1
        ) {
            throw new McpException('invalid_arguments', $key . ' must be a relative forward-slash project path.', 422);
        }
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new McpException('invalid_arguments', $key . ' must not contain traversal or empty path segments.', 422);
            }
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function confirm(array $arguments, string $key, string $expected, string $label): void
    {
        $value = self::string($arguments, $key, true, McpLimits::MAX_CONFIRM_BYTES);
        if ($value === null || $value !== $expected) {
            throw new McpException(
                'confirmation_mismatch',
                'The ' . $key . ' value does not match the current ' . $label . '.',
                422,
                false,
                ['field' => $key],
            );
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function limit(array $arguments, int $default = McpLimits::DEFAULT_PAGE_LIMIT): int
    {
        $limit = self::integer($arguments, 'limit', false, 1, McpLimits::MAX_PAGE_LIMIT);

        return $limit ?? $default;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function cursor(array $arguments): ?string
    {
        return self::string($arguments, 'cursor', false, 512);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public static function sha256(array $arguments, string $key = 'sha256'): ?string
    {
        $value = self::string($arguments, $key, false, McpLimits::MAX_SHA256_BYTES);
        if ($value === null || $value === '') {
            return null;
        }
        if (preg_match('/^[a-fA-F0-9]{64}\z/', $value) !== 1) {
            throw new McpException('invalid_arguments', $key . ' must be 64 hexadecimal characters.', 422);
        }

        return strtolower($value);
    }

    /**
     * @param mixed $value
     * @return list<mixed>
     */
    public static function listOf(mixed $value, string $label): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new McpException('invalid_arguments', $label . ' must be a list.', 422);
        }

        return $value;
    }
}
