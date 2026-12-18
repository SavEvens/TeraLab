<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Immutable in-memory project snapshot: a root path plus a logical path ->
 * UTF-8 text map. The architecture never resolves authored paths against the
 * API host filesystem; future transports (staged uploads) construct this same
 * abstraction. M1 uses a single YAML file, but path normalization and limits
 * live here so later milestones share one boundary.
 */
final class ProjectSnapshot
{
    public const MAX_FILES = 256;
    public const MAX_FILE_BYTES = 10485760;
    public const MAX_TOTAL_BYTES = 10485760;

    /**
     * @param array<string, string> $files
     */
    private function __construct(
        private readonly array $files,
        private readonly ?string $root,
    ) {
    }

    public static function fromSingleYaml(string $yaml, string $filename = 'lab.yaml'): self
    {
        $name = (new YamlReader())->sourceName($filename);
        return new self([$name => $yaml], $name);
    }

    /**
     * @param array<array-key, mixed> $files
     */
    public static function fromMap(array $files, ?string $root = null): self
    {
        if ($files === [] || array_is_list($files)) {
            throw ComposeException::error(
                'invalid_files',
                'files must be a mapping of relative project paths to file contents.',
            );
        }
        if (count($files) > self::MAX_FILES) {
            throw ComposeException::error(
                'project_limit_exceeded',
                'A project may contain at most ' . self::MAX_FILES . ' files.',
            );
        }
        $normalized = [];
        $total = 0;
        foreach ($files as $path => $contents) {
            if (!is_string($path)) {
                throw ComposeException::error('invalid_path', 'Project file paths must be text.');
            }
            $logical = self::normalizePath($path);
            if (!is_string($contents)) {
                throw ComposeException::error(
                    'invalid_file_content',
                    'Project file "' . $logical . '" must contain UTF-8 text.',
                    $logical,
                );
            }
            if (isset($normalized[$logical])) {
                throw ComposeException::error(
                    'duplicate_path',
                    'Project path "' . $logical . '" appears more than once.',
                    $logical,
                );
            }
            $bytes = strlen($contents);
            if ($bytes > self::MAX_FILE_BYTES) {
                throw ComposeException::error(
                    'project_limit_exceeded',
                    'Project file "' . $logical . '" is larger than 10 MB.',
                    $logical,
                );
            }
            $total += $bytes;
            if ($total > self::MAX_TOTAL_BYTES) {
                throw ComposeException::error(
                    'project_limit_exceeded',
                    'The project source is larger than 10 MB.',
                    $logical,
                );
            }
            $normalized[$logical] = $contents;
        }
        $normalizedRoot = null;
        if ($root !== null) {
            $normalizedRoot = self::normalizePath($root);
        }

        return new self($normalized, $normalizedRoot);
    }

    public static function normalizePath(string $path): string
    {
        if ($path === ''
            || strlen($path) > 255
            || str_contains($path, '\\')
            || str_contains($path, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || str_starts_with($path, '/')
            || preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $path) === 1
        ) {
            throw ComposeException::error('invalid_path', 'Project paths must be relative forward-slash paths.');
        }
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw ComposeException::error('invalid_path', 'Project paths may not contain empty or traversal segments.');
            }
        }

        return implode('/', $segments);
    }

    public function root(): ?string
    {
        return $this->root;
    }

    /**
     * @return array<string, string>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_keys($this->files);
    }

    public function content(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    public function has(string $path): bool
    {
        return array_key_exists($path, $this->files);
    }

    public function sha256(string $path): ?string
    {
        $contents = $this->files[$path] ?? null;

        return $contents === null ? null : hash('sha256', $contents);
    }

    /**
     * @return list<array{path: string, sha256: string, bytes: int}>
     */
    public function manifest(): array
    {
        $manifest = [];
        foreach ($this->files as $path => $contents) {
            $manifest[] = [
                'path' => $path,
                'sha256' => hash('sha256', $contents),
                'bytes' => strlen($contents),
            ];
        }

        return $manifest;
    }

    /**
     * Bounded YAML roots discovery: exactly one Lab document becomes the root
     * when the caller did not choose one; a single YAML file also stands in as
     * a root Topology document.
     */
    public function findRoot(?string $explicitRoot = null): string
    {
        if ($explicitRoot !== null) {
            $path = self::normalizePath($explicitRoot);
            if (!isset($this->files[$path])) {
                throw ComposeException::error(
                    'root_not_found',
                    'Project root "' . $path . '" is not present in the project.',
                    $path,
                );
            }
            return $path;
        }
        if ($this->root !== null) {
            if (!isset($this->files[$this->root])) {
                throw ComposeException::error(
                    'root_not_found',
                    'Project root "' . $this->root . '" is not present in the project.',
                    $this->root,
                );
            }
            return $this->root;
        }
        $reader = new YamlReader();
        $yamlFiles = [];
        $labFiles = [];
        foreach ($this->files as $path => $contents) {
            if (!str_ends_with(strtolower($path), '.yaml') && !str_ends_with(strtolower($path), '.yml')) {
                continue;
            }
            $yamlFiles[] = $path;
            try {
                $document = $reader->parse($contents);
            } catch (\Throwable) {
                continue;
            }
            if (($document['apiVersion'] ?? null) === 'teralab.io/v2'
                && ($document['kind'] ?? null) === 'Lab'
            ) {
                $labFiles[] = $path;
            }
        }
        if (count($labFiles) === 1) {
            return $labFiles[0];
        }
        if (count($labFiles) > 1) {
            throw ComposeException::error(
                'root_ambiguous',
                'The project contains more than one Lab document; choose a root explicitly.',
            );
        }
        if (count($yamlFiles) === 1) {
            return $yamlFiles[0];
        }
        throw ComposeException::error(
            'root_required',
            'No unique Lab document was found; choose a project root explicitly.',
        );
    }
}
