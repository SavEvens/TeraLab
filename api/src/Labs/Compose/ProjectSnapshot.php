<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Immutable in-memory project snapshot: a root path plus a logical path ->
 * UTF-8 text map. The architecture never resolves authored paths against the
 * API host filesystem; uploads, JSON file maps and future transports all
 * construct this same boundary.
 */
final class ProjectSnapshot
{
    public const MAX_FILES = 256;
    public const MAX_FILE_BYTES = 10485760;
    public const MAX_TOTAL_BYTES = 10485760;
    private const HEADER_SCAN_BYTES = 8192;
    private const HEADER_SCAN_LINES = 64;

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
        ProjectFilePolicy::assertTextFile($name, $yaml);
        return new self([$name => $yaml], $name);
    }

    /**
     * @param array<array-key, mixed> $files
     */
    public static function fromMap(array $files, ?string $root = null): self
    {
        if ($files === []) {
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
            // PHP coerces numeric-looking map keys such as "123" to int.
            $path = (string) $path;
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
            ProjectFilePolicy::assertTextFile($logical, $contents, $logical);
            $normalized[$logical] = $contents;
        }
        self::assertNoPrefixConflicts(array_keys($normalized));
        $normalizedRoot = null;
        if ($root !== null) {
            $normalizedRoot = self::normalizePath($root);
        }

        return new self($normalized, $normalizedRoot);
    }

    /**
     * @param array<array-key, mixed> $files
     */
    public static function fromFiles(array $files, ?string $root = null): self
    {
        return self::fromMap($files, $root);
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
     * Reject a file path that is also a directory prefix of another path.
     *
     * @param list<string> $paths normalized logical paths
     */
    public static function assertNoPrefixConflicts(array $paths): void
    {
        $set = [];
        foreach ($paths as $path) {
            $set[(string) $path] = true;
        }
        foreach (array_keys($set) as $path) {
            $path = (string) $path;
            $segments = explode('/', $path);
            for ($depth = 1, $count = count($segments); $depth < $count; $depth++) {
                $ancestor = implode('/', array_slice($segments, 0, $depth));
                if (isset($set[$ancestor])) {
                    throw ComposeException::error(
                        'path_conflict',
                        'Project path "' . $path . '" conflicts with file path "' . $ancestor . '".',
                        $path,
                    );
                }
            }
        }
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        $paths = [];
        foreach (array_keys($this->files) as $path) {
            $paths[] = (string) $path;
        }

        return $paths;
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
                'path' => (string) $path,
                'sha256' => hash('sha256', $contents),
                'bytes' => strlen($contents),
            ];
        }

        return $manifest;
    }

    /**
     * Resolve a relative reference from the declaring logical file without
     * touching the host filesystem. `..` is allowed only while it stays inside
     * the snapshot root; absolute paths, URL schemes, backslashes and NULs are
     * rejected.
     */
    public function resolveReference(
        string $fromFile,
        string $reference,
        string $fieldPath = '',
        ?string $resourceId = null,
    ): string {
        if ($reference === ''
            || strlen($reference) > 1024
            || str_contains($reference, '\\')
            || str_contains($reference, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1
            || str_starts_with($reference, '/')
            || preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $reference) === 1
            || str_contains($reference, '?')
            || str_contains($reference, '#')
        ) {
            throw ComposeException::error(
                'invalid_reference',
                'Project references must be relative forward-slash paths.',
                $fromFile,
                $fieldPath !== '' ? $fieldPath : null,
                $resourceId,
            );
        }
        $base = [];
        $directory = dirname($fromFile);
        if ($directory !== '.' && $directory !== '') {
            foreach (explode('/', $directory) as $segment) {
                if ($segment !== '') {
                    $base[] = $segment;
                }
            }
        }
        foreach (explode('/', $reference) as $segment) {
            if ($segment === '' || $segment === '.') {
                if ($segment === '') {
                    throw ComposeException::error(
                        'invalid_reference',
                        'Project references may not contain empty path segments.',
                        $fromFile,
                        $fieldPath !== '' ? $fieldPath : null,
                        $resourceId,
                    );
                }
                continue;
            }
            if ($segment === '..') {
                if ($base === []) {
                    throw ComposeException::error(
                        'invalid_reference',
                        'Project reference "' . $reference . '" escapes the project root.',
                        $fromFile,
                        $fieldPath !== '' ? $fieldPath : null,
                        $resourceId,
                    );
                }
                array_pop($base);
                continue;
            }
            $base[] = $segment;
        }
        if ($base === []) {
            throw ComposeException::error(
                'invalid_reference',
                'Project reference "' . $reference . '" does not name a file.',
                $fromFile,
                $fieldPath !== '' ? $fieldPath : null,
                $resourceId,
            );
        }
        $logical = implode('/', $base);
        if (!isset($this->files[$logical])) {
            throw ComposeException::error(
                'file_not_found',
                'Referenced file "' . $reference . '" was not found in the project.',
                $fromFile,
                $fieldPath !== '' ? $fieldPath : null,
                $resourceId,
            );
        }

        return $logical;
    }

    /**
     * Bounded header scan for root selection: only top-level `kind: Lab` is
     * detected, without YAML/schema/template validation.
     *
     * @return list<string>
     */
    public function labRootCandidates(): array
    {
        return self::labRootCandidatesInFiles($this->files);
    }

    /**
     * @param array<string, string> $files
     * @return list<string>
     */
    public static function labRootCandidatesInFiles(array $files): array
    {
        $candidates = [];
        foreach ($files as $path => $contents) {
            $path = (string) $path;
            $lower = strtolower($path);
            if (!str_ends_with($lower, '.yaml') && !str_ends_with($lower, '.yml')) {
                continue;
            }
            $head = substr($contents, 0, self::HEADER_SCAN_BYTES);
            $lines = preg_split('/\r\n|\n|\r/', $head) ?: [];
            foreach (array_slice($lines, 0, self::HEADER_SCAN_LINES) as $line) {
                if (preg_match('/^kind\s*:\s*["\']?Lab["\']?\s*(?:#.*)?$/D', $line) === 1) {
                    $candidates[] = $path;
                    break;
                }
            }
        }

        return $candidates;
    }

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
        $labFiles = $this->labRootCandidates();
        if (count($labFiles) === 1) {
            return $labFiles[0];
        }
        if (count($labFiles) > 1) {
            throw ComposeException::error(
                'root_ambiguous',
                'The project contains more than one Lab document; choose a root explicitly.',
            );
        }
        throw ComposeException::error(
            'root_required',
            'No Lab document was found; choose a project root explicitly.',
        );
    }
}
