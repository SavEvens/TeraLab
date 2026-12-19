<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;

/**
 * Strict loader for flat `apiVersion: teralab.io/v2`, `kind: Device` documents
 * and for direct inline device entries in a topology.
 */
final class DeviceLoader
{
    private const TOP_LEVEL = [
        'apiVersion', 'kind', 'metadata',
        'template', 'image', 'ram', 'cpu', 'ports', 'console', 'serial',
        'nvram', 'delay', 'icon', 'iso', 'kernel', 'initrd', 'append',
        'platform', 'nic', 'machine', 'uuid', 'sat', 'config', 'variables',
    ];

    private const UNSUPPORTED_TOP_LEVEL = ['source', 'overrides'];

    private readonly ConfigResolver $configResolver;

    public function __construct(
        private readonly NodeSpecResolver $nodes,
        ?ConfigResolver $configResolver = null,
    ) {
        $this->configResolver = $configResolver ?? new ConfigResolver();
    }

    /**
     * @return array{
     *   apiVersion: string,
     *   kind: string,
     *   sourceFile: string,
     *   metadata: array<string, mixed>,
     *   id: string,
     *   raw_properties: array<string, mixed>,
     *   variables: mixed,
     *   config: array{startup: list<array{kind: string, value: string}>},
     *   properties: array<string, mixed>
     * }
     */
    public function load(string $yaml, string $sourceFile = 'device.yaml', bool $resolveProperties = true): array
    {
        $document = V2Document::parseYaml($yaml, $sourceFile);
        $envelope = V2Document::envelope($document, $sourceFile);
        if ($envelope['kind'] !== 'Device') {
            throw ComposeException::error(
                'wrong_kind',
                'A Device document must declare kind: Device.',
                $sourceFile,
                'kind',
            );
        }
        foreach (self::UNSUPPORTED_TOP_LEVEL as $field) {
            if (array_key_exists($field, $document)) {
                V2Document::unsupportedField($field, $sourceFile, $field, null, $this->unsupportedMessage($field));
            }
        }
        V2Document::assertKnownFields(
            $document,
            self::TOP_LEVEL,
            $sourceFile,
            '',
            null,
            'Document',
        );
        $metadata = V2Document::metadata($document, 'Device', $sourceFile);
        $body = $document;
        unset($body['apiVersion'], $body['kind'], $body['metadata']);
        $resourceId = (string) $metadata['id'];
        $rawConfig = $body['config'] ?? null;
        $variables = $body['variables'] ?? null;
        unset($body['config'], $body['variables']);
        $configSpec = $this->configResolver->normalize($rawConfig, $sourceFile, 'config', $resourceId);
        $properties = [];
        if ($resolveProperties) {
            $properties = $this->resolveProperties(
                $resourceId,
                $body,
                $sourceFile,
                'device',
                $resourceId,
            );
        }

        return [
            'apiVersion' => $envelope['apiVersion'],
            'kind' => 'Device',
            'sourceFile' => $sourceFile,
            'metadata' => $metadata,
            'id' => $resourceId,
            'raw_properties' => $body,
            'variables' => $variables,
            'config' => $configSpec,
            'properties' => $properties,
        ];
    }

    /**
     * Validate and resolve direct device keys from an inline topology entry.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function resolveProperties(
        string $id,
        array $body,
        string $sourceFile,
        string $fieldPathBase,
        ?string $resourceId = null,
    ): array {
        foreach (self::UNSUPPORTED_TOP_LEVEL as $field) {
            if (array_key_exists($field, $body)) {
                V2Document::unsupportedField(
                    $field,
                    $sourceFile,
                    $fieldPathBase . '.' . $field,
                    $resourceId ?? $id,
                    $this->unsupportedMessage($field),
                );
            }
        }
        try {
            return $this->nodes->resolveV2Device($id, $body);
        } catch (HttpException $exception) {
            $message = $exception->getMessage();
            $code = 'invalid_property';
            if (str_contains($message, 'unknown field')) {
                $code = 'unknown_field';
            } elseif (preg_match('/template ".*" was not found/', $message) === 1) {
                $code = 'unknown_template';
            } elseif (str_contains($message, 'template is required')) {
                $code = 'missing_template';
            }
            $field = null;
            if (preg_match('/^Device "[^"]+": unknown field "([^"]+)"/', $message, $match) === 1) {
                $field = $match[1];
            } elseif (preg_match('/^Device "[^"]+": ([A-Za-z0-9_]+)/', $message, $match) === 1) {
                $field = $match[1];
            } elseif (str_contains($message, 'template')) {
                $field = 'template';
            }
            $fieldPath = $field === null ? $fieldPathBase : $fieldPathBase . '.' . $field;
            throw ComposeException::error($code, $message, $sourceFile, $fieldPath, $resourceId ?? $id);
        }
    }

    private function unsupportedMessage(string $field): string
    {
        return match ($field) {
            'config' => 'Startup config fragments are not supported in this milestone.',
            'source', 'overrides' => 'External device references are not supported in this milestone.',
            default => 'Field "' . $field . '" is not supported in this milestone.',
        };
    }
}
