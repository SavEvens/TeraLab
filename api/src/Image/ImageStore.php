<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Image;

use Closure;
use PDO;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\System\SettingsService;

/**
 * Content-addressed image store.
 *
 * Uploads are streamed to a temporary file, validated by magic and by the
 * agent's qemu-img inspection, hashed, and only then moved into place.
 */
final class ImageStore
{
    public const KINDS = ['qemu', 'iso', 'iol', 'dynamips'];

    /** Shared with teralab-vm so qemu-img and IOLtools can read the store. */
    private const IMAGE_GROUP = 'teralab-images';

    private const EXTENSIONS = [
        'qemu' => 'qcow2',
        'iso' => 'iso',
        'iol' => 'bin',
        'dynamips' => 'bin',
    ];

    /** @var Closure(string): array<string, mixed> */
    private readonly Closure $inspector;

    private bool $groupWarningLogged = false;

    /**
     * @param (Closure(string): array<string, mixed>)|null $inspector
     */
    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        ?Closure $inspector = null,
        private readonly ?TemplateRepository $templates = null,
        private readonly ?SettingsService $settings = null,
    ) {
        $this->inspector = $inspector ?? static fn (string $path): array => [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $statement = $this->pdo->query(
            'SELECT id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, notes, template, external, created_at '
            . 'FROM images ORDER BY created_at DESC, name'
        );
        if ($statement === false) {
            return [];
        }

        $rows = [];
        foreach ($statement->fetchAll() as $row) {
            if (is_array($row)) {
                $rows[] = $this->publicRow($row);
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, notes, template, external, created_at '
            . 'FROM images WHERE id = :id'
        );
        $statement->execute([':id' => $id]);
        $row = $statement->fetch();

        return is_array($row) ? $this->publicRow($row) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function store(
        UploadedFileInterface $file,
        string $kind,
        ?string $name,
        ?string $userId,
    ): array {
        if (!in_array($kind, self::KINDS, true)) {
            throw new HttpException(422, 'Unsupported image kind.');
        }
        $error = $file->getError();
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpException(413, 'The upload exceeds the server limit.');
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpException(400, 'The upload did not complete.');
        }

        $clientName = $this->safeName($file->getClientFilename() ?? '');
        $displayName = $this->displayName($name);
        $extension = self::EXTENSIONS[$kind];
        if (!str_ends_with(strtolower($clientName), '.' . $extension)) {
            throw new HttpException(422, 'The file extension does not match the image kind.');
        }

        $size = $file->getSize();
        if ($size !== null && $size > $this->maxUploadBytes()) {
            throw new HttpException(413, 'The image exceeds the configured size limit.');
        }

        $temporary = $this->writeTemporary($file);
        try {
            $this->validateMagic($temporary, $extension);

            $inspected = [];
            if ($kind === 'qemu') {
                $inspected = ($this->inspector)($temporary);
                $format = $inspected['format'] ?? '';
                if ($format !== 'qcow2') {
                    throw new HttpException(422, 'The agent could not confirm a qcow2 image.');
                }
                if (($inspected['backing_file'] ?? '') !== '') {
                    throw new HttpException(422, 'Base images must not have a backing file.');
                }
            }

            $sha256 = (string) hash_file('sha256', $temporary);
            if ($this->config->imageQuotaBytes > 0) {
                $used = (int) $this->pdo->query('SELECT COALESCE(SUM(size), 0) FROM images WHERE external = 0')->fetchColumn();
                if ($used + (filesize($temporary) ?: 0) > $this->config->imageQuotaBytes) {
                    throw new HttpException(507, 'The image store quota is exhausted.');
                }
            }
            $existing = $this->findByChecksum($sha256);
            if ($existing !== null) {
                return $existing;
            }

            $id = $kind . '-' . substr($sha256, 0, 16);
            $kindDir = $this->config->imagesDir . '/' . $kind;
            $createdKindDir = !is_dir($kindDir);
            $finalDir = $kindDir . '/' . $id;
            if (!is_dir($finalDir) && !mkdir($finalDir, 0755, true) && !is_dir($finalDir)) {
                throw new RuntimeException('Cannot create the image directory.');
            }
            // mkdir() is filtered by the process umask; FPM runs with 0077,
            // which would leave the store untraversable for the per-lab
            // engine user. writeTemporary() has already pinned the store root.
            if (!is_link($finalDir)) {
                @chmod($finalDir, 0755);
            }
            if ($createdKindDir && !is_link($kindDir)) {
                @chmod($kindDir, 0755);
            }

            $path = $finalDir . '/' . $clientName;
            if (!rename($temporary, $path)) {
                throw new RuntimeException('Cannot move the image into place.');
            }
            $this->restrictImageFile($path, $kind);

            $row = [
                'id' => $id,
                'kind' => $kind,
                'name' => $displayName ?? $clientName,
                'reference' => $this->uniqueReference(ImageReference::portable($clientName)),
                'path' => $path,
                'sha256' => $sha256,
                'size' => filesize($path) ?: 0,
                'virtual_size' => (int) ($inspected['virtual_size'] ?? (filesize($path) ?: 0)),
                'format' => $kind === 'qemu' ? 'qcow2' : $extension,
                'backing_file' => $inspected['backing_file'] ?? null,
                'notes' => null,
                'created_by' => $userId,
                'created_at' => time(),
            ];

            $this->writeMetadata($finalDir, $row);
            $this->insert($row);
        } catch (\Throwable $exception) {
            @unlink($temporary);
            throw $exception;
        }

        return $this->find($row['id']) ?? throw new RuntimeException('Image row was not stored.');
    }

    /**
     * @return array<string, mixed>
     */
    public function mapTemplate(string $id, string $template): array
    {
        $image = $this->find($id);
        if ($image === null) {
            throw new HttpException(404, 'Image not found.');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/', $template) !== 1) {
            throw new HttpException(422, 'Invalid template id.');
        }
        if ($this->templates !== null) {
            if ($this->templates->find($template) === null) {
                throw new HttpException(404, 'Template not found.');
            }
        } else {
            $file = $this->config->root . '/html/templates/' . $template . '.php';
            if (!is_file($file)) {
                throw new HttpException(404, 'Template not found.');
            }
        }
        $statement = $this->pdo->prepare('UPDATE images SET template = :template WHERE id = :id');
        $statement->execute([':template' => $template, ':id' => $id]);

        return $this->find($id) ?? throw new HttpException(404, 'Image not found.');
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function templates(): array
    {
        $directory = $this->config->root . '/html/templates';
        $templates = [];
        foreach (glob($directory . '/*.php') ?: [] as $file) {
            $id = basename($file, '.php');
            $templates[] = ['id' => $id, 'name' => $id];
        }
        usort($templates, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        return $templates;
    }

    /**
     * @return array<string, mixed>
     */
    public function rename(string $id, string $name, ?string $reference = null): array
    {
        $name = $this->displayName($name);
        if ($name === null) {
            throw new HttpException(422, 'Invalid image name.');
        }
        $current = $this->find($id);
        if ($current === null) {
            throw new HttpException(404, 'Image not found.');
        }
        if ($reference !== null) {
            $reference = trim($reference);
            if (!ImageReference::isPortable($reference) || $reference === '') {
                throw new HttpException(422, 'Invalid image reference.');
            }
            if (($current['reference'] ?? '') !== $reference && $this->referenceExists($reference)) {
                throw new HttpException(409, 'Another image already uses that reference.');
            }
        }
        $statement = $this->pdo->prepare('UPDATE images SET name = :name, reference = :reference WHERE id = :id');
        $statement->execute([
            ':name' => $name,
            ':reference' => $reference ?? (string) ($current['reference'] ?? ''),
            ':id' => $id,
        ]);
        $this->restrictImageFile(
            (string) ($current['path'] ?? ''),
            (string) ($current['kind'] ?? ''),
        );

        return $this->find($id) ?? throw new HttpException(404, 'Image not found.');
    }

    /**
     * Rename the portable reference used by lab files. References are unique
     * because labs identify images by them.
     *
     * @return array<string, mixed>
     */
    public function setReference(string $id, string $reference): array
    {
        $reference = trim($reference);
        if (!ImageReference::isPortable($reference) || $reference === '') {
            throw new HttpException(422, 'Invalid image reference.');
        }
        $current = $this->find($id);
        if ($current === null) {
            throw new HttpException(404, 'Image not found.');
        }
        if (($current['reference'] ?? '') !== $reference && $this->referenceExists($reference)) {
            throw new HttpException(409, 'Another image already uses that reference.');
        }
        $statement = $this->pdo->prepare('UPDATE images SET reference = :reference WHERE id = :id');
        $statement->execute([':reference' => $reference, ':id' => $id]);
        $this->restrictImageFile(
            (string) ($current['path'] ?? ''),
            (string) ($current['kind'] ?? ''),
        );

        return $this->find($id) ?? throw new HttpException(404, 'Image not found.');
    }

    /** Resolve a portable reference (or a legacy path) to an absolute path. */
    public function resolveReference(string $value): ?string
    {
        return (new ImageReferences($this->pdo, $this->config))->resolve($value);
    }

    /** The reference belonging to the image stored at an absolute path. */
    public function referenceForPath(string $path): ?string
    {
        return (new ImageReferences($this->pdo, $this->config))->referenceForPath($path);
    }

    private function referenceExists(string $reference): bool
    {
        return (new ImageReferences($this->pdo, $this->config))->exists($reference);
    }

    private function uniqueReference(string $candidate): string
    {
        return (new ImageReferences($this->pdo, $this->config))->unique($candidate);
    }

    /**
     * @param list<string> $activePaths
     */
    public function delete(string $id, array $activePaths = []): void
    {
        $image = $this->find($id);
        if ($image === null) {
            throw new HttpException(404, 'Image not found.');
        }
        $path = is_string($image['path'] ?? null) ? $image['path'] : '';
        foreach ($activePaths as $active) {
            if ($active !== '' && $this->samePath($active, $path)) {
                throw new HttpException(409, 'The image is in use by a running node.');
            }
        }

        $root = realpath($this->config->imagesDir);
        $root = $root === false ? null : $root;
        $kind = is_string($image['kind'] ?? null) ? $image['kind'] : '';
        $managedDirectory = $this->managedImageDirectory($root, $id, $kind, $path);
        if ($managedDirectory !== null) {
            // A managed image owns exactly <images>/<kind>/<id>/. Recursive
            // removal is limited to that validated directory and never follows
            // a symlink inside it.
            $this->removeDirectory($managedDirectory);
        } else {
            // Flat-layout rows only own their single file; adopt external rows
            // only unlink a link inside the store and never touch the target.
            $this->removeUnmanagedPath($root, $path);
        }

        $statement = $this->pdo->prepare('DELETE FROM images WHERE id = :id');
        $statement->execute([':id' => $id]);
    }

    private function managedImageDirectory(?string $root, string $id, string $kind, string $path): ?string
    {
        if ($root === null || $path === '' || !in_array($kind, self::KINDS, true)) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\z/', $id) !== 1 || str_contains($id, '..')) {
            return null;
        }
        $expected = $root . DIRECTORY_SEPARATOR . $kind . DIRECTORY_SEPARATOR . $id;
        if (is_link($expected) || !is_dir($expected)) {
            return null;
        }
        $expectedReal = realpath($expected);
        if ($expectedReal === false || $expectedReal !== $expected) {
            return null;
        }
        $directory = dirname($path);
        if (is_link($directory)) {
            return null;
        }
        $resolved = realpath($directory);
        if ($resolved === false || $resolved !== $expectedReal) {
            return null;
        }

        return $expectedReal;
    }

    private function removeUnmanagedPath(?string $root, string $path): void
    {
        if ($path === '') {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            throw new HttpException(409, 'Refusing to delete an unmanaged image directory.');
        }
        if (!is_link($path) && !file_exists($path)) {
            return;
        }
        if ($root === null) {
            return;
        }
        $parent = realpath(dirname($path));
        if ($parent === false || ($parent !== $root && !str_starts_with($parent, $root . DIRECTORY_SEPARATOR))) {
            return;
        }
        if (!@unlink($path) && (is_link($path) || file_exists($path))) {
            throw new RuntimeException('Cannot remove the image file.');
        }
    }

    private function samePath(string $left, string $right): bool
    {
        if ($left === '' || $right === '') {
            return false;
        }
        $leftReal = realpath($left);
        $rightReal = realpath($right);
        if ($leftReal !== false && $rightReal !== false) {
            return $leftReal === $rightReal;
        }

        return rtrim($left, '/\\') === rtrim($right, '/\\');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insert(array $row): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO images '
            . '(id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, notes, created_by, created_at) '
            . 'VALUES (:id, :kind, :name, :reference, :path, :sha256, :size, :virtual_size, :format, :backing_file, :notes, :created_by, :created_at)'
        );
        $statement->execute([
            ':id' => $row['id'],
            ':kind' => $row['kind'],
            ':name' => $row['name'],
            ':reference' => $row['reference'],
            ':path' => $row['path'],
            ':sha256' => $row['sha256'],
            ':size' => $row['size'],
            ':virtual_size' => $row['virtual_size'],
            ':format' => $row['format'],
            ':backing_file' => $row['backing_file'],
            ':notes' => $row['notes'],
            ':created_by' => $row['created_by'],
            ':created_at' => $row['created_at'],
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByChecksum(string $sha256): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, notes, template, external, created_at '
            . 'FROM images WHERE sha256 = :sha256'
        );
        $statement->execute([':sha256' => $sha256]);
        $row = $statement->fetch();

        return is_array($row) ? $this->publicRow($row) : null;
    }

    private function maxUploadBytes(): int
    {
        return $this->settings?->int('max_upload_bytes', $this->config->maxUploadBytes) ?? $this->config->maxUploadBytes;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function publicRow(array $row): array
    {
        $row['size'] = (int) $row['size'];
        $row['virtual_size'] = (int) $row['virtual_size'];
        $row['external'] = (int) ($row['external'] ?? 0);
        $row['created_at'] = (int) $row['created_at'];

        return $row;
    }

    private function writeTemporary(UploadedFileInterface $file): string
    {
        $imagesRoot = $this->config->imagesDir;
        $createdImagesRoot = !is_dir($imagesRoot);
        $directory = $imagesRoot . '/tmp';
        if (!is_dir($directory) && !mkdir($directory, 02770, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the upload directory.');
        }
        // Setgid keeps the group on the staged files that teralab-vm reads
        // with qemu-img; explicit chmod stops a permissive umask from making
        // the directory world-writable.
        @chmod($directory, 02770);
        if ($createdImagesRoot && !is_link($imagesRoot)) {
            // Recursive mkdir() also created the store root under the umask.
            @chmod($imagesRoot, 0755);
        }
        $temporary = tempnam($directory, 'upload-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary file.');
        }
        @chmod($temporary, 0600);

        $stream = $file->getStream();
        $stream->rewind();
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            @unlink($temporary);
            throw new RuntimeException('Cannot open the temporary file.');
        }

        $written = 0;
        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(1048576);
                if ($chunk === '') {
                    break;
                }
                $written += strlen($chunk);
                if ($written > $this->maxUploadBytes()) {
                    throw new HttpException(413, 'The image exceeds the configured size limit.');
                }
                if (fwrite($handle, $chunk) === false) {
                    throw new RuntimeException('Cannot write the uploaded image.');
                }
            }
        } finally {
            fclose($handle);
        }

        if ($written === 0) {
            @unlink($temporary);
            throw new HttpException(422, 'The uploaded file is empty.');
        }

        return $temporary;
    }

    private function validateMagic(string $path, string $extension): void
    {
        try {
            $valid = ImageMagic::matches($path, $extension);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Cannot read the uploaded image.', 0, $exception);
        }
        if ($valid) {
            return;
        }

        throw new HttpException(422, match ($extension) {
            'qcow2' => 'The file is not a qcow2 image.',
            'iso' => 'The file is not an ISO 9660 image.',
            'bin' => 'The file is not an ELF binary.',
            default => 'The file does not match its image kind.',
        });
    }

    /**
     * @param array<string, mixed> $row
     */
    private function writeMetadata(string $directory, array $row): void
    {
        $metadata = $directory . '/meta.json';
        @file_put_contents(
            $metadata,
            json_encode($row, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
        // Metadata never needs group or world write, whatever the umask is.
        @chmod($metadata, 0640);
        $this->applyImageGroup($metadata);
    }

    /**
     * Image files are group-readable for teralab-vm and group-owned by
     * teralab-images; IOL/Dynamips binaries stay executable for that group.
     * Adopted images are symlinks into the legacy tree: their target belongs
     * to another tool and is never modified.
     */
    private function restrictImageFile(string $path, string $kind): void
    {
        if ($path === '' || is_link($path) || !file_exists($path)) {
            return;
        }
        $executable = in_array($kind, ['iol', 'dynamips'], true)
            || str_ends_with(strtolower($path), '.bin');
        @chmod($path, $executable ? 0750 : 0640);
        $this->applyImageGroup($path);
    }

    /**
     * Group changes are best-effort: the installer creates teralab-images and
     * adds the API user to it, but a store without that group must keep
     * working (the file is still owner-only plus group read). A missing group
     * or a rejected chgrp silently breaks VM reads, so report it once.
     */
    private function applyImageGroup(string $path): void
    {
        if (function_exists('posix_getgrnam') && @posix_getgrnam(self::IMAGE_GROUP) === false) {
            $this->warnImageGroup('the ' . self::IMAGE_GROUP . ' group does not exist');

            return;
        }
        if (!@chgrp($path, self::IMAGE_GROUP)) {
            $this->warnImageGroup('cannot change the image group to ' . self::IMAGE_GROUP
                . ' (is the API user a member?)');
        }
    }

    private function warnImageGroup(string $reason): void
    {
        if ($this->groupWarningLogged) {
            return;
        }
        $this->groupWarningLogged = true;
        error_log('TeraLab image store: ' . $reason . '; engine users may be unable to read images.');
    }

    private function safeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $base);
        $base = ltrim($base, '.');
        if ($base === '') {
            $base = 'image';
        }

        return substr($base, 0, 128);
    }

    private function displayName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = trim($name);
        if ($name === '' || strlen($name) > 128 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new HttpException(422, 'Invalid image name.');
        }

        return $name;
    }

    private function removeDirectory(string $directory): void
    {
        $entries = @scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Cannot read the image directory.');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || !is_dir($path)) {
                if (!@unlink($path)) {
                    throw new RuntimeException('Cannot remove the image file.');
                }
                continue;
            }
            $this->removeDirectory($path);
        }
        if (!@rmdir($directory)) {
            throw new RuntimeException('Cannot remove the image directory.');
        }
    }
}
