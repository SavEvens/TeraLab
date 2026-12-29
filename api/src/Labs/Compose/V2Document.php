<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabLimits;

/**
 * Shared strict flat-envelope helpers for teralab.io/v2 documents.
 */
final class V2Document
{
    public const API_VERSION = 'teralab.io/v2';
    public const KINDS = ['Lab', 'Topology', 'Device'];

    /**
     * @param array<string, mixed> $document
     * @return array{apiVersion: string, kind: string}
     */
    public static function envelope(array $document, string $sourceFile): array
    {
        if (array_key_exists('spec', $document)) {
            throw ComposeException::error(
                'unsupported_wrapper',
                'The "spec" wrapper is not supported; v2 resources are flat.',
                $sourceFile,
                'spec',
            );
        }
        if (array_key_exists('schema', $document)
            && (array_key_exists('apiVersion', $document) || array_key_exists('kind', $document))
        ) {
            throw ComposeException::error(
                'mixed_envelope',
                'A document cannot mix schema: 1 and apiVersion: teralab.io/v2.',
                $sourceFile,
            );
        }
        if (!array_key_exists('apiVersion', $document) || !is_string($document['apiVersion'])) {
            throw ComposeException::error(
                'unsupported_api_version',
                'The document must declare apiVersion: teralab.io/v2.',
                $sourceFile,
                'apiVersion',
            );
        }
        if ($document['apiVersion'] !== self::API_VERSION) {
            throw ComposeException::error(
                'unsupported_api_version',
                'Unsupported apiVersion "' . $document['apiVersion'] . '"; expected "' . self::API_VERSION . '".',
                $sourceFile,
                'apiVersion',
            );
        }
        $kind = $document['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            throw ComposeException::error(
                'invalid_kind',
                'kind must be one of Lab, Topology, or Device.',
                $sourceFile,
                'kind',
            );
        }

        return ['apiVersion' => self::API_VERSION, 'kind' => $kind];
    }

    /**
     * @return array<string, mixed>
     */
    public static function parseYaml(string $yaml, string $sourceFile): array
    {
        $reader = new YamlReader();
        try {
            return $reader->parse($yaml);
        } catch (HttpException $exception) {
            $line = null;
            if (preg_match('/Invalid YAML at line (\d+):/', $exception->getMessage(), $match) === 1) {
                $line = (int) $match[1];
            }
            throw ComposeException::error(
                'invalid_yaml',
                $exception->getMessage(),
                $sourceFile,
                null,
                null,
                $line,
            );
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $knownFields
     */
    public static function assertKnownFields(
        array $document,
        array $knownFields,
        string $sourceFile,
        string $fieldPrefix = '',
        ?string $resourceId = null,
        ?string $context = null,
    ): void {
        foreach (array_keys($document) as $field) {
            if (!in_array($field, $knownFields, true)) {
                $fieldName = (string) $field;
                $fieldPath = $fieldPrefix === '' ? $fieldName : $fieldPrefix . '.' . $fieldName;
                $message = $context !== null
                    ? $context . ': unknown field "' . $fieldName . '".'
                    : 'unknown field "' . $fieldName . '".';
                throw ComposeException::error(
                    'unknown_field',
                    $message,
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
        }
    }

    public static function unsupportedField(
        string $field,
        string $sourceFile,
        string $fieldPath,
        ?string $resourceId = null,
        ?string $message = null,
    ): never {
        throw ComposeException::error(
            'unsupported_feature',
            $message ?? 'Field "' . $field . '" is not supported in this version.',
            $sourceFile,
            $fieldPath,
            $resourceId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function requireMapping(
        mixed $value,
        string $message,
        string $sourceFile,
        string $fieldPath,
        ?string $resourceId = null,
    ): array {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw ComposeException::error('invalid_type', $message, $sourceFile, $fieldPath, $resourceId);
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    public static function requireString(
        mixed $value,
        string $message,
        string $sourceFile,
        string $fieldPath,
        ?string $resourceId = null,
        ?int $maxBytes = null,
    ): string {
        if (!is_string($value)) {
            throw ComposeException::error('invalid_type', $message, $sourceFile, $fieldPath, $resourceId);
        }
        if ($maxBytes !== null && strlen($value) > $maxBytes) {
            throw ComposeException::error('invalid_value', $message, $sourceFile, $fieldPath, $resourceId);
        }
        return $value;
    }

    public static function guardHttp(
        callable $callback,
        string $code,
        string $sourceFile,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): mixed {
        try {
            return $callback();
        } catch (HttpException $exception) {
            throw ComposeException::error(
                $code,
                $exception->getMessage(),
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function metadata(
        array $document,
        string $kind,
        string $sourceFile,
        ?string $fallbackResourceId = null,
    ): array {
        if (!array_key_exists('metadata', $document)) {
            throw ComposeException::error(
                'missing_field',
                'metadata is required.',
                $sourceFile,
                'metadata',
                $fallbackResourceId,
            );
        }
        $metadata = self::requireMapping(
            $document['metadata'],
            'metadata must be a mapping.',
            $sourceFile,
            'metadata',
            $fallbackResourceId,
        );
        $known = match ($kind) {
            'Lab' => ['id', 'name', 'description', 'author', 'tags'],
            'Topology' => ['id', 'name', 'description'],
            'Device' => ['id', 'name', 'description', 'annotations', 'provenance'],
            default => [],
        };
        self::assertKnownFields($metadata, $known, $sourceFile, 'metadata', $fallbackResourceId);

        $id = $metadata['id'] ?? null;
        if (!ComposeIdentifier::isValid($id)) {
            throw ComposeException::error(
                'invalid_identifier',
                'metadata.id must be a short identifier using letters, digits, "_" and "-".',
                $sourceFile,
                'metadata.id',
                $fallbackResourceId,
            );
        }
        /** @var string $id */
        $resourceId = $id;
        $name = null;
        if (array_key_exists('name', $metadata) && $metadata['name'] !== null) {
            if (!is_string($metadata['name'])) {
                throw ComposeException::error(
                    'invalid_type',
                    'metadata.name must be text.',
                    $sourceFile,
                    'metadata.name',
                    $resourceId,
                );
            }
            $name = trim($metadata['name']);
            if ($name !== '') {
                self::guardHttp(
                    static fn () => (new YamlReader())->assertXmlSafe($name, 'metadata.name'),
                    'invalid_value',
                    $sourceFile,
                    'metadata.name',
                    $resourceId,
                );
            }
        }
        if ($kind === 'Lab') {
            if ($name === null || $name === '') {
                throw ComposeException::error(
                    'missing_field',
                    'metadata.name is required for a Lab.',
                    $sourceFile,
                    'metadata.name',
                    $resourceId,
                );
            }
            self::guardHttp(
                static fn () => \TeraLab\Api\Labs\LabService::labName($name),
                'invalid_value',
                $sourceFile,
                'metadata.name',
                $resourceId,
            );
        }
        $description = '';
        if (array_key_exists('description', $metadata) && $metadata['description'] !== null) {
            $description = self::requireString(
                $metadata['description'],
                'metadata.description must be text.',
                $sourceFile,
                'metadata.description',
                $resourceId,
                LabLimits::MAX_DESCRIPTION_BYTES,
            );
            self::guardHttp(
                static fn () => (new YamlReader())->assertXmlSafe($description, 'description'),
                'invalid_value',
                $sourceFile,
                'metadata.description',
                $resourceId,
            );
        }
        $author = '';
        if ($kind === 'Lab' && array_key_exists('author', $metadata) && $metadata['author'] !== null) {
            $author = self::requireString(
                $metadata['author'],
                'metadata.author must be text.',
                $sourceFile,
                'metadata.author',
                $resourceId,
                LabLimits::MAX_FIELD_BYTES,
            );
            self::guardHttp(
                static fn () => (new YamlReader())->assertXmlSafe($author, 'author'),
                'invalid_value',
                $sourceFile,
                'metadata.author',
                $resourceId,
            );
        }
        $tags = [];
        if ($kind === 'Lab' && array_key_exists('tags', $metadata) && $metadata['tags'] !== null) {
            $tags = self::guardHttp(
                static fn () => (new YamlReader())->tagList($metadata['tags']),
                'invalid_tags',
                $sourceFile,
                'metadata.tags',
                $resourceId,
            );
        }
        $annotations = [];
        if ($kind === 'Device' && array_key_exists('annotations', $metadata) && $metadata['annotations'] !== null) {
            $annotationValue = $metadata['annotations'];
            if (!is_array($annotationValue) || ($annotationValue !== [] && array_is_list($annotationValue))) {
                throw ComposeException::error(
                    'invalid_type',
                    'metadata.annotations must be a mapping of strings.',
                    $sourceFile,
                    'metadata.annotations',
                    $resourceId,
                );
            }
            $annotationMap = $annotationValue;
            if (count($annotationMap) > 64) {
                throw ComposeException::error(
                    'invalid_value',
                    'metadata.annotations may declare at most 64 entries.',
                    $sourceFile,
                    'metadata.annotations',
                    $resourceId,
                );
            }
            foreach ($annotationMap as $key => $value) {
                if (!is_string($key) || trim($key) === '' || !is_string($value)) {
                    throw ComposeException::error(
                        'invalid_type',
                        'metadata.annotations must map text keys to text values.',
                        $sourceFile,
                        'metadata.annotations',
                        $resourceId,
                    );
                }
                self::guardHttp(
                    static fn () => (new YamlReader())->assertXmlSafe($value, 'metadata.annotations'),
                    'invalid_value',
                    $sourceFile,
                    'metadata.annotations.' . $key,
                    $resourceId,
                );
                $annotations[$key] = $value;
            }
        }
        $provenance = [];
        if ($kind === 'Device' && array_key_exists('provenance', $metadata) && $metadata['provenance'] !== null) {
            $provenanceMap = self::requireMapping(
                $metadata['provenance'],
                'metadata.provenance must be a mapping.',
                $sourceFile,
                'metadata.provenance',
                $resourceId,
            );
            self::assertKnownFields(
                $provenanceMap,
                ['source', 'collectedAt', 'externalId', 'confidence'],
                $sourceFile,
                'metadata.provenance',
                $resourceId,
            );
            foreach ($provenanceMap as $key => $value) {
                if ($value === null) {
                    continue;
                }
                // Symfony YAML parses unquoted ISO timestamps into integer
                // Unix times; accept that scalar form for collectedAt while
                // keeping the normalized metadata text-valued.
                if (is_int($value)) {
                    $value = (string) $value;
                }
                if (!is_string($value)) {
                    throw ComposeException::error(
                        'invalid_type',
                        'metadata.provenance.' . $key . ' must be text.',
                        $sourceFile,
                        'metadata.provenance.' . $key,
                        $resourceId,
                    );
                }
                self::guardHttp(
                    static fn () => (new YamlReader())->assertXmlSafe($value, 'metadata.provenance'),
                    'invalid_value',
                    $sourceFile,
                    'metadata.provenance.' . $key,
                    $resourceId,
                );
                $provenance[$key] = $value;
            }
        }

        $result = [
            'id' => $id,
            'name' => $name !== null && $name !== '' ? $name : $id,
            'description' => $description,
        ];
        if ($kind === 'Lab') {
            $result['author'] = $author;
            $result['tags'] = $tags;
        }
        if ($kind === 'Device') {
            $result['annotations'] = $annotations;
            $result['provenance'] = $provenance;
        }

        return $result;
    }
}
