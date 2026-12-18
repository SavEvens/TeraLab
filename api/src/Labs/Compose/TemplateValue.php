<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Typed variable/template value: string, integer, boolean or CIDR.
 */
final class TemplateValue
{
    public const TYPE_STRING = 'string';
    public const TYPE_INTEGER = 'integer';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_CIDR = 'cidr';

    private function __construct(
        public readonly string $type,
        private readonly string|int|bool|CidrValue $value,
    ) {
    }

    public static function string(string $value): self
    {
        return new self(self::TYPE_STRING, $value);
    }

    public static function integer(int $value): self
    {
        return new self(self::TYPE_INTEGER, $value);
    }

    public static function boolean(bool $value): self
    {
        return new self(self::TYPE_BOOLEAN, $value);
    }

    public static function cidr(CidrValue $value): self
    {
        return new self(self::TYPE_CIDR, $value);
    }

    public static function fromYamlScalar(
        mixed $raw,
        string $sourceFile,
        string $fieldPath,
        ?string $resourceId = null,
    ): self {
        if ($raw === null) {
            throw ComposeException::error(
                'invalid_variable_value',
                'Variable declarations require a usable value.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (is_array($raw)) {
            throw ComposeException::error(
                'unsupported_value_type',
                'Structured list/map variable values are not supported.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (is_int($raw)) {
            return self::integer($raw);
        }
        if (is_bool($raw)) {
            return self::boolean($raw);
        }
        if (is_string($raw)) {
            if ($raw === '') {
                throw ComposeException::error(
                    'invalid_variable_value',
                    'Variable declarations require a usable value.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            if (preg_match('//u', $raw) !== 1) {
                throw ComposeException::error(
                    'invalid_variable_value',
                    'Variable values must be valid UTF-8 text.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $cidr = CidrValue::tryParse($raw);
            if ($cidr !== null) {
                return self::cidr($cidr);
            }

            return self::string($raw);
        }
        throw ComposeException::error(
            'unsupported_value_type',
            'Variable values must be string, integer, boolean, or CIDR.',
            $sourceFile,
            $fieldPath,
            $resourceId,
        );
    }

    public function cidrValue(): CidrValue
    {
        if ($this->type !== self::TYPE_CIDR || !$this->value instanceof CidrValue) {
            throw ComposeException::error(
                'invalid_cidr_operation',
                'CIDR operations require a CIDR value.',
            );
        }

        return $this->value;
    }

    public function toFieldValue(): string|int|bool
    {
        if ($this->value instanceof CidrValue) {
            return (string) $this->value;
        }

        return $this->value;
    }

    public function toResolved(): string|int|bool
    {
        return $this->toFieldValue();
    }

    public function stringify(): string
    {
        if ($this->value instanceof CidrValue) {
            return (string) $this->value;
        }
        if (is_bool($this->value)) {
            return $this->value ? 'true' : 'false';
        }

        return (string) $this->value;
    }
}
