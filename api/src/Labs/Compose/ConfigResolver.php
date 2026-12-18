<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Labs\LabLimits;

/**
 * Validates config fragment shapes, loads fragment text/provenance and renders
 * concatenated startup strings through a variable callback.
 */
final class ConfigResolver
{
    private const FRAGMENT_FIELDS = ['source', 'inline'];

    /**
     * Validate the shape of a `config` value and return normalized fragments
     * without reading any external file.
     *
     * @return array{startup: list<array{kind: string, value: string}>}
     */
    public function normalize(
        mixed $config,
        string $sourceFile,
        string $fieldPath,
        ?string $resourceId = null,
    ): array {
        if ($config === null) {
            return ['startup' => []];
        }
        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            throw ComposeException::error(
                'invalid_config',
                'config must be a mapping with a startup list.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (array_key_exists('postStart', $config)) {
            throw ComposeException::error(
                'unsupported_feature',
                'Post-start configurations are not supported.',
                $sourceFile,
                $fieldPath . '.postStart',
                $resourceId,
            );
        }
        V2Document::assertKnownFields($config, ['startup'], $sourceFile, $fieldPath, $resourceId, 'Config');
        $startup = $config['startup'] ?? [];
        if ($startup === []) {
            $rawFragments = [];
        } elseif (is_array($startup) && array_is_list($startup)) {
            $rawFragments = $startup;
        } elseif (is_array($startup)) {
            // A single mapping fragment is accepted as a one-item list.
            $rawFragments = [$startup];
        } else {
            throw ComposeException::error(
                'invalid_config',
                'config.startup must be a fragment or a list of fragments.',
                $sourceFile,
                $fieldPath . '.startup',
                $resourceId,
            );
        }
        $fragments = [];
        foreach ($rawFragments as $index => $fragment) {
            $fragmentPath = $fieldPath . '.startup[' . $index . ']';
            if (!is_array($fragment) || ($fragment !== [] && array_is_list($fragment))) {
                throw ComposeException::error(
                    'invalid_config',
                    'Each config fragment must be a mapping with source or inline.',
                    $sourceFile,
                    $fragmentPath,
                    $resourceId,
                );
            }
            V2Document::assertKnownFields($fragment, self::FRAGMENT_FIELDS, $sourceFile, $fragmentPath, $resourceId, 'Config fragment');
            $hasSource = array_key_exists('source', $fragment);
            $hasInline = array_key_exists('inline', $fragment);
            if ($hasSource === $hasInline) {
                throw ComposeException::error(
                    'invalid_config',
                    'A config fragment must set exactly one of source or inline.',
                    $sourceFile,
                    $fragmentPath,
                    $resourceId,
                );
            }
            if ($hasSource) {
                $source = $fragment['source'];
                if (!is_string($source) || trim($source) === '') {
                    throw ComposeException::error(
                        'invalid_config',
                        'Config fragment source must be a non-empty relative path.',
                        $sourceFile,
                        $fragmentPath . '.source',
                        $resourceId,
                    );
                }
                $fragments[] = ['kind' => 'source', 'value' => $source];
            } else {
                $inline = $fragment['inline'];
                if (!is_string($inline)) {
                    throw ComposeException::error(
                        'invalid_config',
                        'Config fragment inline must be text.',
                        $sourceFile,
                        $fragmentPath . '.inline',
                        $resourceId,
                    );
                }
                if (preg_match('//u', $inline) !== 1) {
                    throw ComposeException::error(
                        'invalid_config',
                        'Config fragment inline must be valid UTF-8 text.',
                        $sourceFile,
                        $fragmentPath . '.inline',
                        $resourceId,
                    );
                }
                $fragments[] = ['kind' => 'inline', 'value' => $inline];
            }
        }

        return ['startup' => $fragments];
    }

    /**
     * Load normalized fragments from the snapshot and return both content and
     * provenance metadata. Rendering is a separate step so variables can be
     * resolved with the owning device scope first.
     *
     * @param array{startup: list<array{kind: string, value: string}>} $spec
     * @return list<array{
     *   kind: string,
     *   path: ?string,
     *   source: ?string,
     *   sha256: string,
     *   bytes: int,
     *   content: string,
     *   sourceFile: string,
     *   fieldPath: string,
     *   fragmentFieldPath: string,
     *   declaringFile: string,
     *   resourceId: ?string
     * }>
     */
    public function loadFragments(
        array $spec,
        string $declaringFile,
        string $fieldPath,
        ?string $resourceId,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        $loaded = [];
        foreach ($spec['startup'] as $index => $fragment) {
            $fragmentPath = $fieldPath . '.startup[' . $index . ']';
            if ($fragment['kind'] === 'source') {
                $path = $snapshot->resolveReference(
                    $declaringFile,
                    $fragment['value'],
                    $fragmentPath . '.source',
                    $resourceId,
                );
                $manifest->mark($path);
                $content = $snapshot->content($path);
                if ($content === null) {
                    throw ComposeException::error(
                        'file_not_found',
                        'Referenced config file "' . $fragment['value'] . '" was not found.',
                        $declaringFile,
                        $fragmentPath . '.source',
                        $resourceId,
                    );
                }
                ProjectFilePolicy::assertTextFile($path, $content, $declaringFile, $fragmentPath . '.source');
                $loaded[] = [
                    'kind' => 'source',
                    'path' => $path,
                    'source' => $fragment['value'],
                    'sha256' => hash('sha256', $content),
                    'bytes' => strlen($content),
                    'content' => $content,
                    'sourceFile' => $path,
                    'fieldPath' => $fragmentPath,
                    'fragmentFieldPath' => $fragmentPath . '.source',
                    'declaringFile' => $declaringFile,
                    'resourceId' => $resourceId,
                ];
                continue;
            }
            $content = $fragment['value'];
            $loaded[] = [
                'kind' => 'inline',
                'path' => null,
                'source' => null,
                'sha256' => hash('sha256', $content),
                'bytes' => strlen($content),
                'content' => $content,
                'sourceFile' => $declaringFile,
                'fieldPath' => $fragmentPath,
                'fragmentFieldPath' => $fragmentPath . '.inline',
                'declaringFile' => $declaringFile,
                'resourceId' => $resourceId,
            ];
        }

        return $loaded;
    }

    /**
     * Render loaded fragments through the callback, concatenate with one
     * newline separator, enforce the final 64 KiB cap and report metadata with
     * both original and rendered hashes.
     *
     * @param list<array{
     *   kind: string,
     *   path: ?string,
     *   source: ?string,
     *   sha256: string,
     *   bytes: int,
     *   content: string,
     *   sourceFile: string,
     *   fieldPath: string,
     *   fragmentFieldPath: string,
     *   declaringFile: string,
     *   resourceId: ?string
     * }> $fragments
     * @param callable(array<string, mixed>, int): string $render
     * @return array{config: string, fragments: list<array<string, mixed>>}
     */
    public function renderFragments(
        array $fragments,
        callable $render,
        string $declaringFile,
        string $fieldPath,
        ?string $resourceId,
    ): array {
        $contents = [];
        $metadata = [];
        $reader = new YamlReader();
        foreach ($fragments as $index => $fragment) {
            $rendered = $render($fragment, $index);
            try {
                $reader->assertXmlSafe($rendered, 'Rendered config');
            } catch (\TeraLab\Api\Http\HttpException $exception) {
                throw ComposeException::error(
                    'invalid_rendered_value',
                    $exception->getMessage(),
                    $fragment['sourceFile'],
                    $fragment['fragmentFieldPath'],
                    $fragment['resourceId'],
                );
            }
            $renderedHash = hash('sha256', $rendered);
            $metadata[] = [
                'kind' => $fragment['kind'],
                'path' => $fragment['path'],
                'source' => $fragment['source'],
                'sha256' => $fragment['sha256'],
                'bytes' => $fragment['bytes'],
                'result' => [
                    'ref' => 'fragment:' . $index,
                    'sha256' => $renderedHash,
                    'bytes' => strlen($rendered),
                ],
            ];
            $contents[] = $rendered;
        }
        $config = implode("\n", $contents);
        if (strlen($config) > LabLimits::MAX_CONFIG_BYTES) {
            throw ComposeException::error(
                'config_too_large',
                'The rendered startup config is larger than ' . intdiv(LabLimits::MAX_CONFIG_BYTES, 1024) . ' KiB.',
                $declaringFile,
                $fieldPath,
                $resourceId,
            );
        }

        return ['config' => $config, 'fragments' => $metadata];
    }

    /**
     * Backwards-compatible static resolution used before M3: loads and
     * concatenates fragments without variable rendering.
     *
     * @param array{startup: list<array{kind: string, value: string}>} $spec
     * @return array{config: string, fragments: list<array<string, mixed>>}
     */
    public function resolve(
        array $spec,
        string $declaringFile,
        string $fieldPath,
        ?string $resourceId,
        ProjectSnapshot $snapshot,
        ProjectManifest $manifest,
    ): array {
        $fragments = $this->loadFragments($spec, $declaringFile, $fieldPath, $resourceId, $snapshot, $manifest);

        return $this->renderFragments(
            $fragments,
            static fn (array $fragment): string => (string) $fragment['content'],
            $declaringFile,
            $fieldPath,
            $resourceId,
        );
    }
}
