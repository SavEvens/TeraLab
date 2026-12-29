<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use PDO;
use RuntimeException;
use TeraLab\Api\Config;
use TeraLab\Api\Database\BusyRetry;
use TeraLab\Api\Http\HttpException;

/**
 * Active AI generation proposal storage plus a per-proposal lock for
 * serialized/idempotent MCP imports. Generated files exist only while the
 * proposal is active and are cleared after import or discard.
 */
final class GenerationProposalStore
{
    private const ID_PATTERN = '/^[a-f0-9]{32}\z/';

    /**
     * Imported and unresolved-import rows are retained for bounded idempotent
     * reconciliation, then purged with their stored preview/reveal metadata.
     */
    public const IMPORTED_RETENTION_SECONDS = 604800;
    public const IMPORTING_RETENTION_SECONDS = 604800;
    public const LOCK_POOL_SIZE = 64;

    private const JSON_COLUMNS = [
        'files_json',
        'preview_json',
        'diagnostics_json',
        'required_images_json',
        'import_result_json',
        'reveal_json',
    ];

    private const SCALAR_COLUMNS = [
        'status',
        'revision',
        'request_text',
        'root',
        'lab_name',
        'description',
        'upload_id',
        'upload_manifest_hash',
        'proposal_hash',
        'project_hash',
        'import_started_at',
        'imported_at',
        'lab_id',
        'lab_revision',
        'last_error_code',
        'last_error_message',
        'updated_at',
        'expires_at',
        'revealed_at',
        'kind',
        'source_lab_id',
        'source_project_revision',
        'source_project_hash',
        'recipe_id',
        'recipe_category',
        'fault_mode',
        'difficulty',
        'target_id',
        'target_label',
        'expected_symptom',
        'narrative',
        'teaching_objective',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
    ) {
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function create(array $fields): array
    {
        $now = time();
        $id = bin2hex(random_bytes(16));
        $row = array_merge([
            'id' => $id,
            'user_id' => '',
            'status' => 'invalid',
            'revision' => 1,
            'request_text' => '',
            'root' => '',
            'lab_name' => '',
            'description' => '',
            'files_json' => '{}',
            'preview_json' => '{}',
            'diagnostics_json' => '[]',
            'required_images_json' => '[]',
            'upload_id' => null,
            'upload_manifest_hash' => null,
            'proposal_hash' => '',
            'project_hash' => '',
            'import_started_at' => null,
            'imported_at' => null,
            'lab_id' => null,
            'lab_revision' => null,
            'import_result_json' => null,
            'reveal_json' => null,
            'revealed_at' => null,
            'last_error_code' => null,
            'last_error_message' => null,
            'created_at' => $now,
            'updated_at' => $now,
            'expires_at' => $now + max(300, $this->config->projectUploadTtl),
            'kind' => 'generate',
            'source_lab_id' => null,
            'source_project_revision' => null,
            'source_project_hash' => null,
            'recipe_id' => null,
            'recipe_category' => null,
            'fault_mode' => null,
            'difficulty' => null,
            'target_id' => null,
            'target_label' => null,
            'expected_symptom' => null,
            'narrative' => null,
            'teaching_objective' => null,
        ], $fields);
        foreach (self::JSON_COLUMNS as $column) {
            if (!is_string($row[$column] ?? null)) {
                $row[$column] = json_encode($row[$column] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        BusyRetry::retry(function () use ($row): void {
            $statement = $this->pdo->prepare(
                'INSERT INTO ai_generation_proposals '
                . '(id, user_id, status, revision, request_text, root, lab_name, description, files_json, preview_json, '
                . 'diagnostics_json, required_images_json, upload_id, upload_manifest_hash, proposal_hash, project_hash, '
                . 'import_started_at, imported_at, lab_id, lab_revision, import_result_json, last_error_code, '
                . 'last_error_message, created_at, updated_at, expires_at, kind, source_lab_id, source_project_revision, '
                . 'source_project_hash, recipe_id, recipe_category, fault_mode, difficulty, target_id, target_label, '
                . 'expected_symptom, narrative, teaching_objective, reveal_json, revealed_at) '
                . 'VALUES (:id, :user_id, :status, :revision, :request_text, :root, :lab_name, :description, :files_json, '
                . ':preview_json, :diagnostics_json, :required_images_json, :upload_id, :upload_manifest_hash, '
                . ':proposal_hash, :project_hash, :import_started_at, :imported_at, :lab_id, :lab_revision, '
                . ':import_result_json, :last_error_code, :last_error_message, :created_at, :updated_at, :expires_at, '
                . ':kind, :source_lab_id, :source_project_revision, :source_project_hash, :recipe_id, :recipe_category, '
                . ':fault_mode, :difficulty, :target_id, :target_label, :expected_symptom, :narrative, '
                . ':teaching_objective, :reveal_json, :revealed_at)'
            );
            $params = [];
            foreach ($row as $key => $value) {
                $params[':' . $key] = $value;
            }
            $statement->execute($params);
        });

        return $this->find($id) ?? throw new RuntimeException('The generation proposal could not be stored.');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id): ?array
    {
        $this->assertId($id);
        $statement = $this->pdo->prepare('SELECT * FROM ai_generation_proposals WHERE id = :id');
        $statement->execute([':id' => $id]);
        $row = $statement->fetch();

        return is_array($row) ? $this->decode($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findForUser(string $id, string $userId): ?array
    {
        $row = $this->find($id);
        if ($row === null || (string) $row['user_id'] !== $userId) {
            return null;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function update(string $id, array $fields): array
    {
        $this->assertId($id);
        $sets = [];
        $params = [':id' => $id];
        foreach ($fields as $column => $value) {
            if (!in_array($column, self::SCALAR_COLUMNS, true) && !in_array($column, self::JSON_COLUMNS, true)) {
                continue;
            }
            if (in_array($column, self::JSON_COLUMNS, true) && !is_string($value)) {
                $value = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $sets[] = $column . ' = :' . $column;
            $params[':' . $column] = $value;
        }
        if ($sets === []) {
            return $this->find($id) ?? throw new HttpException(404, 'Proposal not found.');
        }
        $sets[] = 'updated_at = :updated_at';
        $params[':updated_at'] = time();
        BusyRetry::retry(function () use ($sets, $params): void {
            $statement = $this->pdo->prepare(
                'UPDATE ai_generation_proposals SET ' . implode(', ', $sets) . ' WHERE id = :id'
            );
            $statement->execute($params);
            if ($statement->rowCount() === 0 && $this->find((string) $params[':id']) === null) {
                throw new HttpException(404, 'Proposal not found.');
            }
        });

        return $this->find($id) ?? throw new HttpException(404, 'Proposal not found.');
    }

    public function delete(string $id): void
    {
        $this->assertId($id);
        BusyRetry::retry(function () use ($id): void {
            $statement = $this->pdo->prepare('DELETE FROM ai_generation_proposals WHERE id = :id');
            $statement->execute([':id' => $id]);
        });
    }

    /**
     * Remove active proposals past their TTL, plus imported/importing rows
     * past the bounded idempotency/reconciliation retention window.
     *
     * Candidates are selected first, then each proposal's per-proposal lock is
     * acquired non-blocking. Locked/in-flight rows are skipped and every
     * candidate is re-read after locking so fresh imported_at/import_started_at
     * updates or status changes are respected before deletion.
     */
    public function cleanupExpired(int $now): int
    {
        $select = $this->pdo->prepare(
            'SELECT id FROM ai_generation_proposals WHERE '
            . "(status IN ('valid', 'invalid') AND expires_at < :now) "
            . "OR (status = 'imported' AND CAST(COALESCE(imported_at, updated_at, created_at) AS INTEGER) < :imported_cutoff) "
            . "OR (status = 'importing' AND CAST(COALESCE(import_started_at, updated_at, created_at) AS INTEGER) < :importing_cutoff) "
            . 'ORDER BY id'
        );
        $select->bindValue(':now', $now, PDO::PARAM_INT);
        $select->bindValue(':imported_cutoff', $now - self::IMPORTED_RETENTION_SECONDS, PDO::PARAM_INT);
        $select->bindValue(':importing_cutoff', $now - self::IMPORTING_RETENTION_SECONDS, PDO::PARAM_INT);
        $select->execute();
        $candidates = $select->fetchAll(PDO::FETCH_COLUMN);
        if ($candidates === []) {
            return 0;
        }
        $this->ensureLockDirectory();
        $deleted = 0;
        foreach ($candidates as $id) {
            if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
                continue;
            }
            $path = self::lockPath($this->config, $id);
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                continue;
            }
            @chmod($path, 0600);
            $locked = false;
            try {
                if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                    continue;
                }
                $locked = true;
                $row = $this->find($id);
                if ($row === null || !$this->isCleanupCandidate($row, $now)) {
                    continue;
                }
                $this->delete($id);
                $deleted++;
            } finally {
                if ($locked) {
                    flock($handle, LOCK_UN);
                }
                fclose($handle);
            }
        }

        return $deleted;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isCleanupCandidate(array $row, int $now): bool
    {
        $status = (string) ($row['status'] ?? '');
        if (in_array($status, ['valid', 'invalid'], true)) {
            return (int) ($row['expires_at'] ?? 0) < $now;
        }
        if ($status === 'imported') {
            $stamp = $row['imported_at'] ?? $row['updated_at'] ?? $row['created_at'] ?? null;
            return is_int($stamp) && $stamp < $now - self::IMPORTED_RETENTION_SECONDS;
        }
        if ($status === 'importing') {
            $stamp = $row['import_started_at'] ?? $row['updated_at'] ?? $row['created_at'] ?? null;
            return is_int($stamp) && $stamp < $now - self::IMPORTING_RETENTION_SECONDS;
        }

        return false;
    }

    /**
     * Serialize import/reconcile work for one proposal. A duplicate request
     * waits for the first to finish and then observes its persisted result.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function withLock(string $id, callable $operation): mixed
    {
        $this->assertId($id);
        $this->ensureLockDirectory();
        $path = self::lockPath($this->config, $id);
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new HttpException(500, 'Cannot open the AI generation lock.');
        }
        @chmod($path, 0600);
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new HttpException(500, 'Cannot lock the AI generation proposal.');
            }
            try {
                return $operation();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decode(array $row): array
    {
        foreach (self::JSON_COLUMNS as $column) {
            $raw = $row[$column] ?? null;
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $row[$column] = is_array($decoded) ? $decoded : [];
        }
        $row['revision'] = (int) ($row['revision'] ?? 1);
        $row['source_project_revision'] = isset($row['source_project_revision']) ? (int) $row['source_project_revision'] : null;
        $row['created_at'] = (int) ($row['created_at'] ?? 0);
        $row['updated_at'] = (int) ($row['updated_at'] ?? 0);
        $row['expires_at'] = (int) ($row['expires_at'] ?? 0);
        foreach (['import_started_at', 'imported_at', 'lab_revision', 'revealed_at'] as $column) {
            $row[$column] = isset($row[$column]) ? (int) $row[$column] : null;
        }

        return $row;
    }

    private function assertId(string $id): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new HttpException(422, 'Invalid proposal id.');
        }
    }

    private function ensureLockDirectory(): void
    {
        $directory = rtrim($this->config->dataDir, '/') . '/ai-generation-locks';
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new HttpException(500, 'Cannot create the AI generation lock directory.');
        }
        @chmod($directory, 0750);
    }

    /**
     * Proposal locks use a fixed pool of files so repeated expiry and discard
     * cannot grow the lock directory indefinitely, and no path is ever unlinked
     * while another worker may hold or await its inode.
     */
    public static function lockPath(Config $config, string $id): string
    {
        $slot = (int) (hexdec(substr(hash('sha256', $id), 0, 8)) % self::LOCK_POOL_SIZE);

        return sprintf('%s/ai-generation-locks/lock-%02d.lock', rtrim($config->dataDir, '/'), $slot);
    }
}
