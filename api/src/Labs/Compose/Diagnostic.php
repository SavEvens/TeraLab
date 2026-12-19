<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Stable structured diagnostic for composition loading and planning.
 *
 * Every diagnostic carries the same keys; source file, field path, resource
 * id and line are null when not applicable. Codes are stable API values.
 */
final class Diagnostic
{
    public const SEVERITY_ERROR = 'error';
    public const SEVERITY_WARNING = 'warning';

    public function __construct(
        public readonly string $severity,
        public readonly string $code,
        public readonly string $message,
        public readonly ?string $sourceFile = null,
        public readonly ?string $fieldPath = null,
        public readonly ?string $resourceId = null,
        public readonly ?int $line = null,
    ) {
    }

    public static function error(
        string $code,
        string $message,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
        ?int $line = null,
    ): self {
        return new self(
            self::SEVERITY_ERROR,
            $code,
            $message,
            $sourceFile,
            $fieldPath,
            $resourceId,
            $line,
        );
    }

    public static function warning(
        string $code,
        string $message,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
        ?int $line = null,
    ): self {
        return new self(
            self::SEVERITY_WARNING,
            $code,
            $message,
            $sourceFile,
            $fieldPath,
            $resourceId,
            $line,
        );
    }

    public function isError(): bool
    {
        return $this->severity === self::SEVERITY_ERROR;
    }

    /**
     * @return array{
     *   severity: string,
     *   code: string,
     *   message: string,
     *   sourceFile: ?string,
     *   fieldPath: ?string,
     *   resourceId: ?string,
     *   line: ?int
     * }
     */
    public function toArray(): array
    {
        return [
            'severity' => $this->severity,
            'code' => $this->code,
            'message' => $this->message,
            'sourceFile' => $this->sourceFile,
            'fieldPath' => $this->fieldPath,
            'resourceId' => $this->resourceId,
            'line' => $this->line,
        ];
    }
}
