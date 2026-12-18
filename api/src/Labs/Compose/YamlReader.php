<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use TeraLab\Api\Http\HttpException;

/**
 * Shared YAML parsing settings, limits and primitive field validation.
 *
 * The schema 1 compiler and the v2 compose loaders use the same parser bounds
 * and leaf checks so both envelopes reject the same hostile inputs with the
 * same wording where schema 1 already defined it.
 */
final class YamlReader
{
    public const MAX_YAML_BYTES = 10485760;
    public const MAX_YAML_DEPTH = 32;
    public const MAX_YAML_ALIASES = 128;

    /**
     * @return array<string, mixed>
     */
    public function parse(string $yaml, int $maxBytes = self::MAX_YAML_BYTES): array
    {
        if (strlen($yaml) > $maxBytes) {
            throw new HttpException(422, 'The YAML document is larger than 10 MB.');
        }
        if (trim($yaml) === '') {
            throw new HttpException(422, 'The YAML document is empty.');
        }
        try {
            $parsed = Yaml::parse($yaml, 0, self::MAX_YAML_DEPTH, self::MAX_YAML_ALIASES);
        } catch (ParseException $exception) {
            $line = $exception->getParsedLine();
            $prefix = $line > 0 ? 'Invalid YAML at line ' . $line . ': ' : 'Invalid YAML: ';
            throw new HttpException(422, $prefix . $exception->getMessage());
        }
        if (!is_array($parsed) || ($parsed !== [] && array_is_list($parsed))) {
            throw new HttpException(422, 'The YAML document must be a mapping.');
        }

        /** @var array<string, mixed> $parsed */
        return $parsed;
    }

    /**
     * @param array<string, mixed> $document
     */
    public function optionalText(array $document, string $key, string $label): ?string
    {
        if (!array_key_exists($key, $document) || $document[$key] === null) {
            return null;
        }
        if (!is_string($document[$key])) {
            throw new HttpException(422, ucfirst($label) . ' must be text.');
        }

        return $document[$key];
    }

    /**
     * @param array<string, mixed> $document
     */
    public function boundedText(array $document, string $key, string $label, int $maxBytes): ?string
    {
        $value = $this->optionalText($document, $key, $label);
        if ($value !== null && strlen($value) > $maxBytes) {
            throw new HttpException(
                422,
                ucfirst($label) . ' is larger than ' . intdiv($maxBytes, 1024) . ' KiB.',
            );
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    public function tagList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new HttpException(422, 'tags must be a list of strings.');
        }
        $tags = [];
        foreach ($value as $tag) {
            if (!is_string($tag)) {
                throw new HttpException(422, 'tags must be a list of strings.');
            }
            if (trim($tag) !== '') {
                $this->assertXmlSafe($tag, 'tags');
                $tags[] = trim($tag);
            }
        }

        return $tags;
    }

    /**
     * @return array<string, int>
     */
    public function position(mixed $value, string $context): array
    {
        if ($value === null) {
            return [];
        }
        $map = $this->mapping($value, $context . ': position');
        $this->assertKnownFields($map, ['left', 'top'], $context . ': position');
        $position = [];
        foreach (['left', 'top'] as $axis) {
            if (!array_key_exists($axis, $map) || $map[$axis] === null) {
                continue;
            }
            if (!is_int($map[$axis])) {
                throw new HttpException(422, $context . ': position.' . $axis . ' must be an integer.');
            }
            $position[$axis] = max(0, $map[$axis]);
        }

        return $position;
    }

    /**
     * @return array<string, mixed>
     */
    public function mapping(mixed $value, string $context): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new HttpException(422, $context . ' must be a mapping.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $known
     */
    public function assertKnownFields(array $body, array $known, string $context): void
    {
        foreach (array_keys($body) as $field) {
            if (!in_array($field, $known, true)) {
                throw new HttpException(422, $context . ': unknown field "' . (string) $field . '".');
            }
        }
    }

    /**
     * The filename is stored verbatim in the extensions JSON, so it must not
     * carry bytes that json_encode/DOMDocument cannot represent.
     */
    public function sourceName(string $filename): string
    {
        $name = basename($filename);
        if ($name === '' || $name === '.' || $name === '..') {
            return 'lab.yaml';
        }
        if (preg_match('//u', $name) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            || str_contains($name, "\u{FFFE}")
            || str_contains($name, "\u{FFFF}")
        ) {
            return 'lab.yaml';
        }

        return $name;
    }

    /**
     * Values that reach the XML writer must be consumable by DOMDocument.
     *
     * Symfony YAML already rejects most malformed byte sequences, but aliases
     * and binary tags can still smuggle invalid UTF-8 or XML control
     * characters into a string; catching it here keeps a compile failure a
     * clean 422 instead of an unhandled writer error.
     */
    public function assertXmlSafe(string $value, string $context): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw new HttpException(422, $context . ' must be valid UTF-8.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new HttpException(
                422,
                $context . ' contains control characters that cannot be stored in the lab file.'
            );
        }
        if (str_contains($value, "\u{FFFE}") || str_contains($value, "\u{FFFF}")) {
            throw new HttpException(
                422,
                $context . ' contains Unicode non-characters that cannot be stored in the lab file.'
            );
        }
    }

    public function validKey(string $key): bool
    {
        return trim($key) !== ''
            && strlen($key) <= 64
            && preg_match('/[\x00-\x1f\x7f]/', $key) !== 1
            && $key === trim($key);
    }
}
