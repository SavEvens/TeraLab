<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\System;

use PDO;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use TeraLab\Api\Config;
use TeraLab\Api\Database\DatabaseFile;
use TeraLab\Api\Database\ProcessLock;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Image\ImageUsageLock;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;
use ZipArchive;

final class BackupService
{
    public const DEFAULT_MAX_ARCHIVE_BYTES = 2147483648;

    public const DEFAULT_MAX_ENTRIES = 10000;

    public const DEFAULT_MAX_UNCOMPRESSED_BYTES = 4294967296;

    public const DEFAULT_MAX_DATABASE_BYTES = 1073741824;

    private const METADATA_MAX_BYTES = 4194304;

    private const CHUNK_BYTES = 65536;

    /** Archive/compressed-container extensions that must never be nested. */
    private const NESTED_ARCHIVE_EXTENSIONS = [
        'zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz2', 'xz', 'txz', '7z', 'rar', 'jar', 'war', 'iso',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly SettingsService $settings,
    ) {
    }

    /**
     * @return array{path: string, filename: string}
     */
    public function create(): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new HttpException(500, 'The PHP zip extension is required for backups.');
        }
        $directory = $this->config->dataDir . '/backups';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the backup directory.');
        }
        @chmod($directory, 0700);
        $filename = 'teralab-backup-' . gmdate('Ymd-His') . '.zip';
        $path = $directory . '/' . $filename;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the backup archive.');
        }

        $database = $directory . '/database-' . bin2hex(random_bytes(4)) . '.sdb';
        try {
            try {
                $this->pdo->exec("VACUUM INTO '" . str_replace("'", "''", $database) . "'");
                @chmod($database, 0600);
                if (!$zip->addFile($database, 'database.sdb')) {
                    throw new RuntimeException('Cannot add the database to the backup archive.');
                }
            } catch (\Throwable) {
                // Database snapshot is best-effort; labs/templates still back up.
            }

            $this->addTree($zip, $this->config->labsDir, 'labs', '.unl');
            $this->addTree($zip, $this->config->templatesDir, 'templates', '.yaml');
            $this->addAllFiles($zip, $this->config->projectStoreDir, 'projects');
            if (!$zip->addFromString(
                'settings.json',
                json_encode($this->settings->all(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
            )) {
                throw new RuntimeException('Cannot add settings to the backup archive.');
            }
            $images = $this->pdo->query(
                'SELECT id, kind, name, reference, path, sha256, size, virtual_size, format, '
                . 'backing_file, notes, template, external, created_at FROM images'
            );
            if (!$zip->addFromString(
                'images.json',
                json_encode($images !== false ? $images->fetchAll() : [], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)
            )) {
                throw new RuntimeException('Cannot add image metadata to the backup archive.');
            }
            if (!$zip->close()) {
                throw new RuntimeException('Cannot close the backup archive.');
            }
            @chmod($path, 0600);
        } catch (\Throwable $exception) {
            @$zip->close();
            @unlink($path);
            throw $exception;
        } finally {
            @unlink($database);
        }

        return ['path' => $path, 'filename' => $filename];
    }

    /**
     * @return array<string, mixed>
     */
    public function restore(UploadedFileInterface $file): array
    {
        return $this->withImageUsageShared(
            fn (): array => $this->restoreUnderImageUsageLock($file),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreUnderImageUsageLock(UploadedFileInterface $file): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new HttpException(422, 'The PHP zip extension is required for restores.');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new HttpException(400, 'The backup upload did not complete.');
        }
        $archiveCap = $this->settings->int('backup_max_archive_bytes', self::DEFAULT_MAX_ARCHIVE_BYTES);
        $declaredSize = $file->getSize();
        if ($declaredSize !== null && $declaredSize > $archiveCap) {
            throw new HttpException(413, 'The backup archive exceeds the configured size limit.');
        }
        $root = $this->ensureRestoreRoot();
        $lock = ProcessLock::acquire(RestoreManager::restoreLockPath($this->config), true);
        $workDir = null;
        $journal = null;
        $databasePublished = false;
        $metadataCommitted = false;

        try {
            if (is_file($root . '/pending')) {
                throw new HttpException(409, 'Another restore is already pending.');
            }
            RestoreManager::recoverInterrupted($this->config);

            $operation = bin2hex(random_bytes(8));
            $workDir = RestoreJournal::createWorkDirectory($this->config, $operation);
            $archivePath = $workDir . '/archive.zip';
            $this->copyUploadToFile($file, $archivePath, $archiveCap, $declaredSize);

            $zip = new ZipArchive();
            if ($zip->open($archivePath) !== true) {
                throw new HttpException(422, 'The backup archive is not a valid zip file.');
            }
            try {
                $this->validateArchive($zip);
                $extracted = $this->extractArchive($zip, $workDir);
                if (!$zip->close()) {
                    throw new RuntimeException('Cannot close the backup archive.');
                }
            } catch (\Throwable $exception) {
                @$zip->close();
                throw $exception;
            }

            $this->validateProjectTrees($workDir);

            $databasePath = $extracted['database'];
            $stagedPdo = null;
            if ($databasePath !== null) {
                try {
                    DatabaseFile::prepare($databasePath, $this->config->migrationsDir());
                } catch (\Throwable $exception) {
                    throw new HttpException(422, $exception->getMessage());
                }
                $stagedPdo = $this->openSqlite($databasePath);
            }

            $result = [
                'labs' => $extracted['counts']['labs'],
                'templates' => $extracted['counts']['templates'],
                'projects' => $extracted['counts']['projects'],
                'images' => 0,
                'images_skipped' => 0,
                'settings' => $extracted['has_settings'],
                'database' => $databasePath !== null,
            ];

            try {
                $settingsBase = $stagedPdo !== null
                    ? new SettingsService($stagedPdo, $this->config->environment)
                    : $this->settings;
                $settingsValues = null;
                if ($extracted['has_settings']) {
                    $rawSettings = $extracted['settings'];
                    if (!is_array($rawSettings)) {
                        throw new HttpException(422, 'The backup settings metadata is invalid.');
                    }
                    $settingsValues = $rawSettings;
                    $settingsBase->validateUpdate($settingsValues);
                }
                $imageRows = null;
                $imageSkipped = 0;
                $imageSkippedIds = [];
                if ($extracted['has_images']) {
                    $imagesValues = $extracted['images'];
                    if (!is_array($imagesValues) || !array_is_list($imagesValues)) {
                        throw new HttpException(422, 'The backup image metadata is invalid.');
                    }
                    $prepared = $this->prepareImages($imagesValues);
                    $imageRows = $prepared['rows'];
                    $imageSkipped = $prepared['skipped'];
                    $imageSkippedIds = $prepared['skipped_ids'];
                    $result['images_skipped'] = $imageSkipped;
                }

                if ($stagedPdo !== null) {
                    $stagedPdo->exec('BEGIN IMMEDIATE');
                    try {
                        if ($settingsValues !== null) {
                            (new SettingsService($stagedPdo, $this->config->environment))->update($settingsValues);
                        }
                        $this->removeSkippedImages($stagedPdo, $imageSkippedIds);
                        $imageResult = ['restored' => 0, 'skipped' => $imageSkipped];
                        if ($imageRows !== null) {
                            $imageResult = $this->restoreImages($stagedPdo, $imageRows, $imageSkipped);
                        }
                        $stagedPdo->exec('COMMIT');
                    } catch (\Throwable $exception) {
                        try {
                            $stagedPdo->exec('ROLLBACK');
                        } catch (\Throwable) {
                            // Transaction is already closed.
                        }
                        throw $exception;
                    }
                    if ($imageRows !== null) {
                        $result['images'] = $imageResult['restored'];
                        $result['images_skipped'] = $imageResult['skipped'];
                    }
                    try {
                        DatabaseFile::assertCurrent($databasePath, $this->config->migrationsDir());
                    } catch (\Throwable $exception) {
                        throw new HttpException(422, $exception->getMessage());
                    }
                }

                $publications = $this->planPublications($workDir, $extracted['files']);
                $journal = new RestoreJournal($this->config, $workDir, $operation, $publications);
                $journal->prepare();

                if ($stagedPdo !== null) {
                    $stagedPdo = null;
                    $journal->publish();
                    $journal->markPhase('database');
                    $this->publishStagedDatabase($databasePath, $root . '/database.sdb');
                    $databasePublished = true;
                    @unlink($databasePath);
                    $this->publishPendingDescriptor(
                        $root . '/pending',
                        $operation,
                        $root . '/database.sdb',
                    );
                } else {
                    $journal->publish();
                    $hasDbMetadata = $settingsValues !== null || $imageRows !== null;
                    if ($hasDbMetadata) {
                        $journal->markPhase('committing');
                        $this->pdo->exec('BEGIN IMMEDIATE');
                        try {
                            if ($settingsValues !== null) {
                                $this->settings->update($settingsValues);
                            }
                            $imageResult = ['restored' => 0, 'skipped' => $imageSkipped];
                            if ($imageRows !== null) {
                                $imageResult = $this->restoreImages($this->pdo, $imageRows, $imageSkipped);
                            }
                            if ($imageRows !== null) {
                                $result['images'] = $imageResult['restored'];
                                $result['images_skipped'] = $imageResult['skipped'];
                            }
                            $statement = $this->pdo->prepare(
                                'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at) '
                                . 'ON CONFLICT(key) DO UPDATE SET value = :value, updated_at = :updated_at'
                            );
                            $statement->execute([
                                ':key' => RestoreManager::JOURNAL_COMMIT_KEY,
                                ':value' => $operation,
                                ':updated_at' => time(),
                            ]);
                            $this->pdo->exec('COMMIT');
                            $metadataCommitted = true;
                        } catch (\Throwable $exception) {
                            try {
                                $this->pdo->exec('ROLLBACK');
                            } catch (\Throwable) {
                                // Transaction is already closed.
                            }
                            throw $exception;
                        }
                    }
                    $journal->markPhase('committed');
                    RestoreJournal::removeWorkDirectory($workDir);
                    $workDir = null;
                }
            } finally {
                $stagedPdo = null;
            }

            return $result;
        } catch (\Throwable $exception) {
            if ($journal !== null && !$metadataCommitted) {
                try {
                    $journal->rollbackPublished();
                } catch (\Throwable) {
                    // Preserve the original failure; the journal remains for recovery.
                }
            }
            if ($databasePublished) {
                @unlink($root . '/database.sdb');
            }
            if ($workDir !== null) {
                RestoreJournal::removeWorkDirectory($workDir);
            }
            if ($exception instanceof HttpException || $exception instanceof RuntimeException) {
                throw $exception;
            }
            throw new RuntimeException($exception->getMessage(), 0, $exception);
        } finally {
            if ($journal !== null) {
                $journal->releaseProjectLocks();
            }
            ProcessLock::release($lock);
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withImageUsageShared(callable $callback): mixed
    {
        return (new ImageUsageLock($this->config))->withShared($callback);
    }

    private function ensureRestoreRoot(): string
    {
        $root = RestoreJournal::restoreRoot($this->config);
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Cannot create the restore staging directory.');
        }
        @chmod($root, 0700);

        return $root;
    }

    private function copyUploadToFile(
        UploadedFileInterface $file,
        string $destination,
        int $archiveCap,
        ?int $declaredSize,
    ): void {
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create a temporary restore file.');
        }
        @chmod($destination, 0600);
        $failure = null;
        $total = 0;
        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(self::CHUNK_BYTES);
                if ($chunk === '') {
                    throw new HttpException(400, 'The backup upload could not be read.');
                }
                $total += strlen($chunk);
                if ($total > $archiveCap) {
                    throw new HttpException(413, 'The backup archive exceeds the configured size limit.');
                }
                self::writeChunk($handle, $chunk);
            }
            if (!@fflush($handle)) {
                throw new RuntimeException('Cannot flush the temporary restore archive.');
            }
        } catch (\Throwable $exception) {
            $failure = $exception;
        }
        if (!@fclose($handle) && $failure === null) {
            $failure = new RuntimeException('Cannot close the temporary restore archive.');
        }
        if ($failure !== null) {
            @unlink($destination);
            throw $failure;
        }
        if ($declaredSize !== null && $total !== $declaredSize) {
            @unlink($destination);
            throw new HttpException(400, 'The backup upload did not complete.');
        }
    }

    private function validateArchive(ZipArchive $zip): void
    {
        $entryCap = $this->settings->int('backup_max_entries', self::DEFAULT_MAX_ENTRIES);
        if ($zip->numFiles > $entryCap) {
            throw new HttpException(413, 'The backup archive contains too many entries.');
        }
        $uncompressedCap = $this->settings->int(
            'backup_max_uncompressed_bytes',
            self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        );
        $databaseCap = $this->settings->int('backup_max_database_bytes', self::DEFAULT_MAX_DATABASE_BYTES);
        $total = 0;
        /** @var array<string, true> $seen */
        $seen = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name)) {
                throw new HttpException(422, 'The backup archive contains an unreadable entry.');
            }
            if ($this->unsafeEntry($name)) {
                throw new HttpException(422, 'The backup archive contains an unsafe path.');
            }
            if (isset($seen[$name])) {
                throw new HttpException(422, 'The backup archive contains duplicate entries.');
            }
            $seen[$name] = true;
            if ($this->nestedArchive($name)) {
                throw new HttpException(422, 'Nested archives are not supported in a backup restore.');
            }
            $category = $this->entryCategory($name);
            $stat = $zip->statIndex($index);
            if (!is_array($stat)) {
                throw new HttpException(422, 'The backup archive contains an unreadable entry.');
            }
            $size = $stat['size'];
            if ($size < 0) {
                throw new HttpException(422, 'The backup archive contains an invalid entry size.');
            }
            $total += $size;
            if ($total > $uncompressedCap) {
                throw new HttpException(413, 'The backup archive expands beyond the configured size limit.');
            }
            if ($category === 'database' && $size > $databaseCap) {
                throw new HttpException(413, 'The backup database exceeds the configured size limit.');
            }
            if (($category === 'settings' || $category === 'images') && $size > self::METADATA_MAX_BYTES) {
                throw new HttpException(413, 'The backup metadata exceeds the configured size limit.');
            }
        }
    }

    /**
     * @return array{
     *   settings: ?array<mixed>,
     *   has_settings: bool,
     *   images: ?array<mixed>,
     *   has_images: bool,
     *   database: ?string,
     *   files: list<array{root: string, relative: string, workPath: string}>,
     *   counts: array{labs: int, templates: int, projects: int}
     * }
     */
    private function extractArchive(ZipArchive $zip, string $workDir): array
    {
        $uncompressedCap = $this->settings->int(
            'backup_max_uncompressed_bytes',
            self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        );
        $databaseCap = $this->settings->int('backup_max_database_bytes', self::DEFAULT_MAX_DATABASE_BYTES);
        $settings = null;
        $hasSettings = false;
        $images = null;
        $hasImages = false;
        $database = null;
        $files = [];
        $counts = ['labs' => 0, 'templates' => 0, 'projects' => 0];
        $totalActual = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                throw new HttpException(422, 'The backup archive contains an unreadable entry.');
            }
            $expected = $stat['size'];
            $category = $this->entryCategory($name);
            $stream = $zip->getStreamIndex($index);
            if ($stream === false) {
                throw new HttpException(422, 'The backup archive contains an unreadable entry.');
            }
            try {
                if ($category === 'settings' || $category === 'images') {
                    $contents = $this->readEntryString($stream, $expected, self::METADATA_MAX_BYTES, $totalActual, $uncompressedCap);
                    $decoded = json_decode($contents, true, 32);
                    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                        throw new HttpException(
                            422,
                            $category === 'settings'
                                ? 'The backup settings metadata is invalid.'
                                : 'The backup image metadata is invalid.'
                        );
                    }
                    if ($category === 'settings') {
                        $settings = $decoded;
                        $hasSettings = true;
                    } else {
                        $images = $decoded;
                        $hasImages = true;
                    }
                    continue;
                }
                if ($category === 'database') {
                    $path = $workDir . '/database.sdb';
                    $this->writeEntryToFile(
                        $stream,
                        $expected,
                        $path,
                        $databaseCap,
                        $totalActual,
                        $uncompressedCap,
                    );
                    $database = $path;
                    continue;
                }
                $relative = match ($category) {
                    'labs' => substr($name, strlen('labs/')),
                    'templates' => substr($name, strlen('templates/')),
                    'projects' => substr($name, strlen('projects/')),
                    default => throw new HttpException(422, 'The backup archive contains an unsupported entry.'),
                };
                $workRoot = $workDir . '/' . $category;
                $path = $workRoot . '/' . $relative;
                $this->ensureWorkDirectory(dirname($path));
                $this->writeEntryToFile($stream, $expected, $path, null, $totalActual, $uncompressedCap);
                $files[] = ['root' => $category, 'relative' => $relative, 'workPath' => $path];
                $counts[$category]++;
            } finally {
                if (is_resource($stream)) {
                    @fclose($stream);
                }
            }
        }

        return [
            'settings' => $settings,
            'has_settings' => $hasSettings,
            'images' => $images,
            'has_images' => $hasImages,
            'database' => $database,
            'files' => $files,
            'counts' => $counts,
        ];
    }

    /**
     * @param resource $stream
     */
    private function readEntryString(
        mixed $stream,
        int $expected,
        int $entryCap,
        int &$totalActual,
        int $totalCap,
    ): string {
        $contents = '';
        $total = 0;
        while (!feof($stream)) {
            $chunk = @fread($stream, self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new HttpException(422, 'The backup archive contains an unreadable entry.');
            }
            if ($chunk === '') {
                if (!feof($stream)) {
                    throw new HttpException(422, 'The backup archive contains an unreadable entry.');
                }
                break;
            }
            $total += strlen($chunk);
            $totalActual += strlen($chunk);
            if ($total > $entryCap) {
                throw new HttpException(413, 'The backup metadata exceeds the configured size limit.');
            }
            if ($totalActual > $totalCap) {
                throw new HttpException(413, 'The backup archive expands beyond the configured size limit.');
            }
            if ($total > $expected) {
                throw new HttpException(422, 'The backup archive contains an unreadable entry.');
            }
            $contents .= $chunk;
        }
        if ($total !== $expected) {
            throw new HttpException(422, 'The backup archive contains a truncated entry.');
        }

        return $contents;
    }

    /**
     * @param resource $stream
     */
    private function writeEntryToFile(
        mixed $stream,
        int $expected,
        string $destination,
        ?int $entryCap,
        int &$totalActual,
        int $totalCap,
    ): void {
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create a restore staging file.');
        }
        @chmod($destination, 0600);
        $failure = null;
        $total = 0;
        try {
            while (!feof($stream)) {
                $chunk = @fread($stream, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new HttpException(422, 'The backup archive contains an unreadable entry.');
                }
                if ($chunk === '') {
                    if (!feof($stream)) {
                        throw new HttpException(422, 'The backup archive contains an unreadable entry.');
                    }
                    break;
                }
                $total += strlen($chunk);
                $totalActual += strlen($chunk);
                if ($entryCap !== null && $total > $entryCap) {
                    throw new HttpException(413, 'The backup database exceeds the configured size limit.');
                }
                if ($totalActual > $totalCap) {
                    throw new HttpException(413, 'The backup archive expands beyond the configured size limit.');
                }
                if ($total > $expected) {
                    throw new HttpException(422, 'The backup archive contains an unreadable entry.');
                }
                self::writeChunk($handle, $chunk);
            }
            if ($total !== $expected) {
                throw new HttpException(422, 'The backup archive contains a truncated entry.');
            }
            if (!@fflush($handle)) {
                throw new RuntimeException('Cannot flush a restore staging file.');
            }
        } catch (\Throwable $exception) {
            $failure = $exception;
        }
        if (!@fclose($handle) && $failure === null) {
            $failure = new RuntimeException('Cannot close a restore staging file.');
        }
        if ($failure !== null) {
            @unlink($destination);
            throw $failure;
        }
    }

    private function validateProjectTrees(string $workDir): void
    {
        $root = $workDir . '/projects';
        if (!is_dir($root)) {
            return;
        }
        $entries = scandir($root);
        if ($entries === false) {
            throw new RuntimeException('Cannot inspect the restore project staging tree.');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $labDir = $root . '/' . $entry;
            if (!is_dir($labDir)
                || is_link($labDir)
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/', $entry) !== 1
            ) {
                throw new HttpException(422, 'The backup project tree is invalid.');
            }
            $manifestPath = $labDir . '/manifest.json';
            if (!is_file($manifestPath) || is_link($manifestPath)) {
                throw new HttpException(422, 'The backup project manifest is invalid.');
            }
            $raw = @file_get_contents($manifestPath);
            if ($raw === false) {
                throw new HttpException(422, 'The backup project manifest is invalid.');
            }
            $manifest = json_decode($raw, true, 32);
            if (!is_array($manifest)) {
                throw new HttpException(422, 'The backup project manifest is invalid.');
            }
            try {
                $normalized = ProjectWorkingCopyStore::validateManifest($manifest, $entry);
            } catch (ComposeException) {
                throw new HttpException(422, 'The backup project manifest is invalid.');
            }
            $listed = [];
            foreach ($normalized['files'] as $file) {
                if (!is_array($file) || !is_string($file['path'] ?? null)
                    || !is_string($file['sha256'] ?? null) || !is_int($file['bytes'] ?? null)
                ) {
                    throw new HttpException(422, 'The backup project manifest is invalid.');
                }
                $listed[$file['path']] = ['sha256' => $file['sha256'], 'bytes' => $file['bytes']];
            }
            $found = [];
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($labDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $item) {
                $path = $item->getPathname();
                $relative = str_replace('\\', '/', substr($path, strlen($labDir) + 1));
                if ($item->isLink() || !$item->isFile()) {
                    throw new HttpException(422, 'The backup project tree is invalid.');
                }
                if ($relative === 'manifest.json') {
                    continue;
                }
                if (!str_starts_with($relative, 'files/')) {
                    throw new HttpException(422, 'The backup project tree is invalid.');
                }
                $relativeFile = substr($relative, strlen('files/'));
                if (!isset($listed[$relativeFile])) {
                    throw new HttpException(422, 'The backup project tree is invalid.');
                }
                $found[$relativeFile] = true;
                if ((filesize($path) ?: 0) !== $listed[$relativeFile]['bytes']
                    || (hash_file('sha256', $path) ?: '') !== $listed[$relativeFile]['sha256']
                ) {
                    throw new HttpException(422, 'The backup project manifest does not match its files.');
                }
            }
            foreach ($listed as $relativeFile => $unused) {
                if (!isset($found[$relativeFile])) {
                    throw new HttpException(422, 'The backup project manifest does not match its files.');
                }
            }
        }
    }

    /**
     * @param list<mixed> $images
     * @return array{rows: list<array<string, mixed>>, skipped: int, skipped_ids: list<string>}
     */
    private function prepareImages(array $images): array
    {
        $rows = [];
        $skipped = 0;
        $skippedIds = [];
        foreach ($images as $image) {
            if (!is_array($image) || !is_string($image['path'] ?? null) || $image['path'] === '') {
                throw new HttpException(422, 'The backup image metadata is invalid.');
            }
            $external = $this->normalizeExternal($image['external'] ?? 0);
            foreach (['reference', 'notes', 'backing_file', 'template'] as $optional) {
                if (array_key_exists($optional, $image) && $image[$optional] !== null && !is_string($image[$optional])) {
                    throw new HttpException(422, 'The backup image metadata is invalid.');
                }
            }
            foreach (['id', 'kind', 'name', 'sha256', 'format'] as $text) {
                if (array_key_exists($text, $image) && !is_string($image[$text])) {
                    throw new HttpException(422, 'The backup image metadata is invalid.');
                }
            }
            foreach (['size', 'virtual_size', 'created_at'] as $number) {
                if (array_key_exists($number, $image)
                    && !is_int($image[$number])
                    && !(is_string($image[$number]) && ctype_digit($image[$number]))
                ) {
                    throw new HttpException(422, 'The backup image metadata is invalid.');
                }
            }
            $path = $image['path'];
            if (!is_file($path)) {
                if ($external === 1) {
                    $skipped++;
                }
                if (is_string($image['id'] ?? null) && $image['id'] !== '') {
                    $skippedIds[] = $image['id'];
                }
                continue;
            }
            $sha256 = is_string($image['sha256'] ?? null) && $image['sha256'] !== ''
                ? $image['sha256']
                : hash_file('sha256', $path);
            $size = isset($image['size']) ? (int) $image['size'] : filesize($path);
            $rows[] = [
                'id' => is_string($image['id'] ?? null) && $image['id'] !== ''
                    ? $image['id']
                    : bin2hex(random_bytes(16)),
                'kind' => is_string($image['kind'] ?? null) ? $image['kind'] : 'qemu',
                'name' => is_string($image['name'] ?? null) ? $image['name'] : basename($path),
                'reference' => is_string($image['reference'] ?? null) ? $image['reference'] : null,
                'path' => $path,
                'sha256' => (string) $sha256,
                'size' => (int) $size,
                'virtual_size' => isset($image['virtual_size']) ? (int) $image['virtual_size'] : 0,
                'format' => is_string($image['format'] ?? null) ? $image['format'] : '',
                'backing_file' => is_string($image['backing_file'] ?? null) ? $image['backing_file'] : '',
                'notes' => is_string($image['notes'] ?? null) ? $image['notes'] : null,
                'template' => is_string($image['template'] ?? null) ? $image['template'] : null,
                'created_at' => isset($image['created_at']) ? (int) $image['created_at'] : time(),
                'external' => $external,
            ];
        }

        return ['rows' => $rows, 'skipped' => $skipped, 'skipped_ids' => $skippedIds];
    }

    /**
     * @param list<string> $ids
     */
    private function removeSkippedImages(PDO $pdo, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $statement = $pdo->prepare('DELETE FROM images WHERE id = :id');
        foreach (array_unique($ids) as $id) {
            $statement->execute([':id' => $id]);
        }
    }

    private function normalizeExternal(mixed $value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value;
        }
        if (is_string($value) && ($value === '0' || $value === '1')) {
            return (int) $value;
        }
        throw new HttpException(422, 'The backup image metadata is invalid.');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{restored: int, skipped: int}
     */
    private function restoreImages(PDO $pdo, array $rows, int $skipped = 0): array
    {
        $count = 0;
        $statement = $pdo->prepare(
            'INSERT OR IGNORE INTO images '
            . '(id, kind, name, reference, path, sha256, size, virtual_size, format, backing_file, notes, template, created_at, external) '
            . 'VALUES (:id, :kind, :name, :reference, :path, :sha256, :size, :virtual_size, :format, :backing_file, :notes, :template, :created_at, :external)'
        );
        foreach ($rows as $row) {
            $statement->execute([
                ':id' => (string) $row['id'],
                ':kind' => (string) $row['kind'],
                ':name' => (string) $row['name'],
                ':reference' => $row['reference'],
                ':path' => (string) $row['path'],
                ':sha256' => (string) $row['sha256'],
                ':size' => (int) $row['size'],
                ':virtual_size' => (int) $row['virtual_size'],
                ':format' => (string) $row['format'],
                ':backing_file' => (string) $row['backing_file'],
                ':notes' => $row['notes'],
                ':template' => $row['template'],
                ':created_at' => (int) $row['created_at'],
                ':external' => (int) $row['external'],
            ]);
            $count++;
        }

        return ['restored' => $count, 'skipped' => $skipped];
    }

    /**
     * @param list<array{root: string, relative: string, workPath: string}> $files
     * @return list<array{root: string, relative: string, source: string, mode: int}>
     */
    private function planPublications(string $workDir, array $files): array
    {
        $publications = [];
        $planned = [];
        foreach ($files as $file) {
            $root = $file['root'];
            $relative = $file['relative'];
            $mode = $root === 'projects' ? 0600 : 0640;
            if ($root === 'labs' || $root === 'templates') {
                $basePath = $this->rootPathFor($root);
                if (file_exists($basePath . '/' . $relative) || is_link($basePath . '/' . $relative)) {
                    $info = pathinfo($relative);
                    $directory = $info['dirname'] === '.' ? '' : $info['dirname'] . '/';
                    $extension = isset($info['extension']) ? '.' . $info['extension'] : '';
                    $stem = $info['filename'];
                    $suffix = '-restored-' . gmdate('YmdHis');
                    $candidate = $directory . $stem . $suffix . $extension;
                    $counter = 1;
                    while (file_exists($basePath . '/' . $candidate)
                        || isset($planned[$root . '/' . $candidate])
                    ) {
                        $candidate = $directory . $stem . $suffix . '-' . $counter . $extension;
                        $counter++;
                    }
                    $relative = $candidate;
                }
            }
            $key = $root . '/' . $relative;
            if (isset($planned[$key])) {
                throw new HttpException(422, 'The backup archive contains conflicting restore targets.');
            }
            $planned[$key] = true;
            $publications[] = [
                'root' => $root,
                'relative' => $relative,
                'source' => $file['workPath'],
                'mode' => $mode,
            ];
        }

        return $publications;
    }

    private function publishStagedDatabase(string $source, string $target): void
    {
        $directory = dirname($target);
        if (!is_dir($directory)) {
            throw new RuntimeException('The restore staging directory is missing.');
        }
        $temporary = $target . '.tmp-' . bin2hex(random_bytes(5));
        try {
            RestoreJournal::copyFileExact($source, $temporary);
            @chmod($temporary, 0600);
            if (!@rename($temporary, $target)) {
                throw new RuntimeException('Cannot stage the pending restore database.');
            }
            @chmod($target, 0600);
        } catch (\Throwable $exception) {
            if (is_file($temporary) || is_link($temporary)) {
                @unlink($temporary);
            }
            throw $exception;
        }
    }

    private function publishPendingDescriptor(
        string $path,
        string $operation,
        string $databasePath,
    ): void {
        clearstatcache(true, $databasePath);
        $size = filesize($databasePath);
        $hash = hash_file('sha256', $databasePath);
        if ($size === false || $size <= 0 || $hash === false) {
            throw new RuntimeException('Cannot describe the staged restore database.');
        }
        $descriptor = json_encode([
            'version' => 1,
            'operation' => $operation,
            'created_at' => time(),
            'database_sha256' => $hash,
            'database_bytes' => $size,
        ], JSON_THROW_ON_ERROR);
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(5));
        try {
            RestoreJournal::writeFileExact($temporary, $descriptor, 0600);
            if (!@rename($temporary, $path)) {
                throw new RuntimeException('Cannot publish the pending restore descriptor.');
            }
            @chmod($path, 0600);
        } catch (\Throwable $exception) {
            if (is_file($temporary) || is_link($temporary)) {
                @unlink($temporary);
            }
            throw $exception;
        }
    }

    private function entryCategory(string $name): string
    {
        if (in_array($name, ['settings.json', 'images.json', 'database.sdb'], true)) {
            return match ($name) {
                'settings.json' => 'settings',
                'images.json' => 'images',
                default => 'database',
            };
        }
        if (str_starts_with($name, 'labs/')) {
            $relative = substr($name, strlen('labs/'));
            if (strtolower(pathinfo($relative, PATHINFO_EXTENSION)) !== 'unl') {
                throw new HttpException(422, 'The backup archive contains an unsupported entry.');
            }
            $this->assertSafeRelative($relative);

            return 'labs';
        }
        if (str_starts_with($name, 'templates/')) {
            $relative = substr($name, strlen('templates/'));
            if (strtolower(pathinfo($relative, PATHINFO_EXTENSION)) !== 'yaml') {
                throw new HttpException(422, 'The backup archive contains an unsupported entry.');
            }
            $this->assertSafeRelative($relative);

            return 'templates';
        }
        if (preg_match('#^projects/([A-Za-z0-9][A-Za-z0-9_.-]{0,63})/manifest\.json\z#', $name) === 1) {
            return 'projects';
        }
        if (preg_match('#^projects/([A-Za-z0-9][A-Za-z0-9_.-]{0,63})/files/(.+)\z#', $name, $matches) === 1) {
            $this->assertSafeRelative($matches[1]);

            return 'projects';
        }
        throw new HttpException(422, 'The backup archive contains an unsupported entry.');
    }

    private function assertSafeRelative(string $relative): void
    {
        if ($relative === ''
            || str_contains($relative, "\0")
            || str_contains($relative, '\\')
            || str_starts_with($relative, '/')
            || str_ends_with($relative, '/')
        ) {
            throw new HttpException(422, 'The backup archive contains an unsafe path.');
        }
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new HttpException(422, 'The backup archive contains an unsafe path.');
            }
        }
    }

    private function unsafeEntry(string $name): bool
    {
        return $name === ''
            || str_contains($name, "\0")
            || str_contains($name, '..')
            || str_starts_with($name, '/')
            || str_contains($name, '\\');
    }

    private function nestedArchive(string $name): bool
    {
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        return in_array($extension, self::NESTED_ARCHIVE_EXTENSIONS, true);
    }

    private function addTree(ZipArchive $zip, string $root, string $prefix, string $extension): void
    {
        if (!is_dir($root)) {
            return;
        }
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || !$file->isFile() || strtolower($file->getExtension()) !== ltrim($extension, '.')) {
                continue;
            }
            $path = $file->getRealPath();
            if ($path === false || !str_starts_with($path, $realRoot . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $relative = ltrim(substr($path, strlen($realRoot)), DIRECTORY_SEPARATOR);
            if (str_contains($relative, '.trash' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            if (!$zip->addFile($path, $prefix . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative))) {
                throw new RuntimeException('Cannot add a restore file to the backup archive.');
            }
        }
    }

    private function addAllFiles(ZipArchive $zip, string $root, string $prefix): void
    {
        if (!is_dir($root)) {
            return;
        }
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $path = $file->getRealPath();
            if ($path === false || !str_starts_with($path, $realRoot . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', ltrim(substr($path, strlen($realRoot)), DIRECTORY_SEPARATOR));
            if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '.lock-')
                || str_starts_with($relative, '.staging-') || str_starts_with($relative, '.old-')
            ) {
                continue;
            }
            if (!$zip->addFile($path, $prefix . '/' . $relative)) {
                throw new RuntimeException('Cannot add a project file to the backup archive.');
            }
        }
    }

    private function rootPathFor(string $root): string
    {
        return match ($root) {
            'labs' => $this->config->labsDir,
            'templates' => $this->config->templatesDir,
            'projects' => $this->config->projectStoreDir,
            default => throw new RuntimeException('Unknown restore root.'),
        };
    }

    private function ensureWorkDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('The restore staging directory is unsafe.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create a restore staging directory.');
        }
        @chmod($directory, 0700);
    }

    private function openSqlite(string $path): PDO
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 15000');
        $pdo->exec('PRAGMA foreign_keys = ON');

        return $pdo;
    }

    /**
     * @param resource $handle
     */
    private static function writeChunk(mixed $handle, string $chunk): void
    {
        $offset = 0;
        $length = strlen($chunk);
        while ($offset < $length) {
            $written = @fwrite($handle, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Cannot write a restore file.');
            }
            $offset += $written;
        }
    }
}
