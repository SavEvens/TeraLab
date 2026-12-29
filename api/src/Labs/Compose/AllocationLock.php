<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use Symfony\Component\Yaml\Yaml;

/**
 * Parser and deterministic emitter for the optional project-root
 * `teralab.lock.yaml` allocation lock document.
 *
 * Canonical records use:
 *   scope_segments, name, pool_scope_segments, pool_name, prefix, cidr
 */
final class AllocationLock
{
    public const FILENAME = 'teralab.lock.yaml';
    public const VERSION = 1;

    public static function pathForRoot(string $rootFile): string
    {
        $directory = dirname($rootFile);

        return $directory === '.' || $directory === '' ? self::FILENAME : $directory . '/' . self::FILENAME;
    }

    /**
     * @return list<array{
     *   scope_segments: list<string>,
     *   name: string,
     *   pool_scope_segments: list<string>,
     *   pool_name: string,
     *   prefix: int,
     *   cidr: string
     * }>
     */
    public static function parse(string $content, string $path): array
    {
        $document = V2Document::parseYaml($content, $path);
        V2Document::assertKnownFields($document, ['version', 'allocations', 'records'], $path, '', null, 'Allocation lock');
        if (array_key_exists('version', $document) && $document['version'] !== self::VERSION) {
            throw ComposeException::error(
                'invalid_lock',
                'teralab.lock.yaml must declare version: 1.',
                $path,
                'version',
            );
        }
        if (!array_key_exists('allocations', $document) && !array_key_exists('records', $document)) {
            throw ComposeException::error(
                'missing_field',
                'teralab.lock.yaml must declare an allocations list.',
                $path,
                'allocations',
            );
        }
        $rawRecords = $document['allocations'] ?? $document['records'];
        if (!is_array($rawRecords) || !array_is_list($rawRecords)) {
            throw ComposeException::error(
                'invalid_lock',
                'Lock allocations must be a list of allocation records.',
                $path,
                'allocations',
            );
        }
        $records = [];
        foreach ($rawRecords as $index => $record) {
            $basePath = 'allocations[' . $index . ']';
            if (!is_array($record) || ($record !== [] && array_is_list($record))) {
                throw ComposeException::error(
                    'invalid_lock',
                    'Each lock allocation record must be a mapping.',
                    $path,
                    $basePath,
                );
            }
            $records[] = self::normalizeRecord($record, $path, $basePath);
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{
     *   scope_segments: list<string>,
     *   name: string,
     *   pool_scope_segments: list<string>,
     *   pool_name: string,
     *   prefix: int,
     *   cidr: string
     * }
     */
    private static function normalizeRecord(array $record, string $path, string $basePath): array
    {
        $scopeRaw = $record['scope_segments'] ?? $record['scopeSegments'] ?? $record['scope']
            ?? $record['scope_path'] ?? $record['scopePath'] ?? null;
        $scopeSegments = self::parseSegments($scopeRaw, $path, $basePath . '.scope_segments');
        $name = $record['name'] ?? null;
        if (!is_string($name) || !self::isVariableName($name)) {
            throw ComposeException::error(
                'invalid_lock',
                'Lock allocation name must be a variable name.',
                $path,
                $basePath . '.name',
            );
        }
        $poolRaw = $record['pool'] ?? null;
        $poolOwner = $record['pool_owner'] ?? null;
        $poolScopeRaw = $record['pool_scope_segments'] ?? $record['poolScopeSegments']
            ?? $record['pool_scope'] ?? $record['pool_owner_segments'] ?? $record['pool_owner_scope']
            ?? $record['poolOwnerSegments'] ?? $record['poolOwnerScope'] ?? null;
        $poolName = $record['pool_name'] ?? $record['poolName']
            ?? $record['pool_owner_name'] ?? $record['poolOwnerName'] ?? null;
        if (is_array($poolRaw)) {
            $poolScopeRaw = $poolRaw['scope_segments'] ?? $poolRaw['scopeSegments'] ?? $poolRaw['scope'] ?? [];
            $poolName = $poolRaw['name'] ?? $poolName;
        } elseif (is_string($poolRaw) && $poolName === null) {
            $poolName = $poolRaw;
        }
        if (is_array($poolOwner)) {
            $poolScopeRaw = $poolOwner['scope_segments'] ?? $poolOwner['scopeSegments'] ?? $poolOwner['scope'] ?? [];
            $poolName = $poolOwner['name'] ?? $poolName;
        } elseif ($poolOwner !== null && $poolScopeRaw === null) {
            $poolScopeRaw = $poolOwner;
        }
        $poolScopeSegments = self::parseSegments($poolScopeRaw ?? [], $path, $basePath . '.pool_scope_segments');
        if (!is_string($poolName) || !self::isVariableName($poolName)) {
            throw ComposeException::error(
                'invalid_lock',
                'Lock allocation record must name its pool.',
                $path,
                $basePath . '.pool_name',
            );
        }
        $prefix = $record['prefix'] ?? $record['prefix_length'] ?? $record['prefixLength'] ?? null;
        if (!is_int($prefix) || $prefix < 0) {
            throw ComposeException::error(
                'invalid_lock',
                'Lock allocation prefix must be a non-negative integer.',
                $path,
                $basePath . '.prefix',
            );
        }
        $cidr = $record['cidr'] ?? null;
        if (!is_string($cidr) || trim($cidr) === '') {
            throw ComposeException::error(
                'invalid_lock',
                'Lock allocation cidr must be CIDR text.',
                $path,
                $basePath . '.cidr',
            );
        }
        foreach (array_keys($record) as $key) {
            if (!in_array($key, [
                'scope_segments', 'scopeSegments', 'scope', 'scope_path', 'scopePath',
                'name', 'pool', 'pool_owner', 'pool_owner_segments', 'pool_owner_scope',
                'poolOwnerSegments', 'poolOwnerScope', 'pool_scope_segments',
                'poolScopeSegments', 'pool_scope', 'pool_name', 'poolName',
                'pool_owner_name', 'poolOwnerName', 'prefix', 'prefix_length',
                'prefixLength', 'cidr',
            ], true)) {
                throw ComposeException::error(
                    'unknown_field',
                    'Lock allocation record: unknown field "' . (string) $key . '".',
                    $path,
                    $basePath . '.' . (string) $key,
                );
            }
        }

        return [
            'scope_segments' => $scopeSegments,
            'name' => $name,
            'pool_scope_segments' => $poolScopeSegments,
            'pool_name' => $poolName,
            'prefix' => $prefix,
            'cidr' => trim($cidr),
        ];
    }

    /**
     * @return list<string>
     */
    private static function parseSegments(mixed $value, string $path, string $fieldPath): array
    {
        if (is_string($value)) {
            if ($value === '') {
                return [];
            }
            $value = explode('.', $value);
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw ComposeException::error(
                'invalid_lock',
                'Lock scope segments must be a list of identifiers.',
                $path,
                $fieldPath,
            );
        }
        $segments = [];
        foreach ($value as $segment) {
            if (!ComposeIdentifier::isValid($segment)) {
                throw ComposeException::error(
                    'invalid_lock',
                    'Lock scope segments must be valid identifiers.',
                    $path,
                    $fieldPath,
                );
            }
            $segments[] = $segment;
        }

        return $segments;
    }

    private static function isVariableName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_-]*\z/', $name) === 1;
    }

    /**
     * @param list<array{
     *   scope_segments: list<string>,
     *   name: string,
     *   pool_scope_segments: list<string>,
     *   pool_name: string,
     *   prefix: int,
     *   cidr: string
     * }> $records
     */
    public static function emit(array $records): string
    {
        $lines = ['version: ' . self::VERSION];
        if ($records === []) {
            $lines[] = 'allocations: []';
        } else {
            $lines[] = 'allocations:';
            foreach ($records as $record) {
                $lines[] = '  - scope_segments: ' . self::flowList($record['scope_segments']);
                $lines[] = '    name: ' . self::yamlScalar($record['name']);
                $lines[] = '    pool_scope_segments: ' . self::flowList($record['pool_scope_segments']);
                $lines[] = '    pool_name: ' . self::yamlScalar($record['pool_name']);
                $lines[] = '    prefix: ' . $record['prefix'];
                $lines[] = '    cidr: ' . self::yamlScalar($record['cidr']);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $values
     */
    private static function flowList(array $values): string
    {
        $scalars = [];
        foreach ($values as $value) {
            $scalars[] = self::yamlScalar((string) $value);
        }

        return '[' . implode(', ', $scalars) . ']';
    }

    /**
     * Quote reserved/numeric scalar spellings so parse/emit stays reversible.
     */
    private static function yamlScalar(string $value): string
    {
        return rtrim(Yaml::dump($value), "\n");
    }
}
