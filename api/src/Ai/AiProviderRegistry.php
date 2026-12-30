<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use InvalidArgumentException;
use PDO;
use Throwable;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Single approved model-provider registry shared by per-user settings,
 * model discovery, connection tests and every AI inference flow.
 *
 * Config/env providers are read-only and keep their legacy IDs/URLs.
 * Administrator-created records live in the nonsecret `ai_providers` table
 * with stable, non-reused IDs and strict managed egress validation (HTTP or
 * HTTPS public destinations plus RFC1918/IPv6 ULA literal origins explicitly
 * confirmed and persisted per managed provider, with operator-allowlist
 * compatibility for legacy/loopback entries).
 */
final class AiProviderRegistry
{
    public const SOURCE_CONFIG = 'config';
    public const SOURCE_DATABASE = 'database';

    public function __construct(
        private readonly Config $config,
        private readonly ?PDO $pdo = null,
    ) {
    }

    /**
     * @return list<array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }>
     */
    public function all(): array
    {
        $providers = [];
        foreach ($this->config->aiProviders as $entry) {
            $providers[] = [
                'id' => $entry['id'],
                'label' => $entry['label'],
                'url' => $entry['url'],
                'models' => $entry['models'],
                'source' => self::SOURCE_CONFIG,
                'read_only' => true,
            ];
        }
        foreach ($this->databaseRows() as $row) {
            $providers[] = $this->rowToProvider($row);
        }

        return $providers;
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }|null
     */
    public function findById(string $id): ?array
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->all() as $provider) {
            if ($provider['id'] === $id) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }|null
     */
    public function findByEndpoint(string $endpoint): ?array
    {
        $endpoint = rtrim(trim($endpoint), '/');
        if ($endpoint === '') {
            return null;
        }
        foreach ($this->all() as $provider) {
            if (rtrim($provider['url'], '/') === $endpoint) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }|null
     */
    public function findByIdentity(string $identity): ?array
    {
        $identity = trim($identity);
        if ($identity === '') {
            return null;
        }
        $endpoint = rtrim($identity, '/');
        foreach ($this->all() as $provider) {
            if ($provider['id'] === $identity
                || rtrim($provider['url'], '/') === $endpoint
                || $provider['label'] === $identity
            ) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * Resolve a persisted per-user selection. Legacy provider identity forms
     * (id, URL, label) remain accepted while the endpoint must match exactly.
     *
     * @param array<string, mixed> $settings
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }|null
     */
    public function matchSettings(array $settings): ?array
    {
        $endpoint = rtrim(trim((string) ($settings['endpoint'] ?? '')), '/');
        if ($endpoint === '') {
            return null;
        }
        $provider = $this->findByEndpoint($endpoint);
        if ($provider === null) {
            return null;
        }
        $selected = trim((string) ($settings['provider'] ?? ''));
        if ($selected !== ''
            && $selected !== $provider['id']
            && $selected !== $provider['url']
            && $selected !== $provider['label']
        ) {
            return null;
        }

        return $provider;
    }

    /**
     * Immutable per-record binding identity for session-scoped credentials.
     * The non-reused provider ID ensures an old key cannot bind to a removed
     * endpoint recreated under a new record.
     *
     * @param array{id: string, url: string, source?: string} $provider
     */
    public function bindingKey(array $provider): string
    {
        return hash('sha256', json_encode([
            'kind' => 'provider',
            'source' => (string) ($provider['source'] ?? self::SOURCE_CONFIG),
            'id' => (string) $provider['id'],
            'url' => rtrim((string) $provider['url'], '/'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string, mixed> $settings
     */
    public function bindingForSettings(array $settings): string
    {
        $provider = $this->matchSettings($settings);
        if ($provider !== null) {
            return $this->bindingKey($provider);
        }
        $endpoint = rtrim(trim((string) ($settings['endpoint'] ?? '')), '/');
        $selected = trim((string) ($settings['provider'] ?? ''));

        return hash('sha256', json_encode([
            'kind' => 'provider',
            'source' => 'unapproved',
            'provider' => $selected,
            'url' => $endpoint,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Create an administrator-managed provider record. No outbound network
     * request or DNS lookup is performed here.
     *
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }
     */
    public function createProvider(
        mixed $urlInput,
        mixed $labelInput,
        string $createdBy,
        mixed $confirmLanOriginInput = null,
    ): array {
        if (!is_string($urlInput)) {
            throw new HttpException(422, 'Provider URL is required.');
        }
        $confirmLanOrigin = null;
        if ($confirmLanOriginInput !== null) {
            if (!is_string($confirmLanOriginInput)) {
                throw new HttpException(422, 'confirm_lan_origin must be a string.');
            }
            if (trim($confirmLanOriginInput) !== '') {
                $confirmLanOrigin = $confirmLanOriginInput;
            }
        }
        try {
            $url = AiProviderPolicy::normalizeManagedBaseUrl(
                $urlInput,
                $this->config->aiProviderLanOrigins,
                $confirmLanOrigin,
            );
        } catch (InvalidArgumentException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        $approvalOrigin = AiProviderPolicy::managedLanApprovalOrigin($url);
        if ($labelInput === null || (is_string($labelInput) && trim($labelInput) === '')) {
            $label = AiProviderPolicy::defaultLabelForUrl($url);
        } elseif (is_string($labelInput)) {
            try {
                $label = AiProviderPolicy::validateLabel($labelInput);
            } catch (InvalidArgumentException $exception) {
                throw new HttpException(422, $exception->getMessage());
            }
        } else {
            throw new HttpException(422, 'Provider label must be a string.');
        }

        $urlKey = AiProviderPolicy::collisionKey($url);
        $labelKey = self::normalizeLabelKey($label);
        foreach ($this->all() as $existing) {
            if (AiProviderPolicy::collisionKey($existing['url']) === $urlKey) {
                throw new HttpException(
                    422,
                    $existing['source'] === self::SOURCE_CONFIG
                        ? 'This provider endpoint is already configured in config/environment and is read-only.'
                        : 'A model provider with this endpoint already exists.',
                );
            }
            if (self::normalizeLabelKey($existing['label']) === $labelKey) {
                throw new HttpException(422, 'A model provider with this label already exists; choose a distinct label.');
            }
        }
        if ($this->pdo === null) {
            throw new HttpException(503, 'Provider storage is unavailable.');
        }

        $pdo = $this->pdo;
        $now = time();
        $pdo->beginTransaction();
        try {
            $created = null;
            for ($attempt = 0; $attempt < 16; $attempt++) {
                $pdo->exec('UPDATE ai_provider_sequence SET last_value = last_value + 1 WHERE singleton = 1');
                $statement = $pdo->query('SELECT last_value FROM ai_provider_sequence WHERE singleton = 1');
                $sequence = $statement === false ? null : $statement->fetchColumn();
                if (!is_int($sequence) && !is_string($sequence)) {
                    throw new HttpException(503, 'Provider storage is unavailable.');
                }
                $candidateId = 'custom-' . (int) $sequence;
                if ($this->findById($candidateId) !== null) {
                    continue;
                }
                $insert = $pdo->prepare(
                    'INSERT INTO ai_providers (id, label, url, created_at, created_by) '
                    . 'VALUES (:id, :label, :url, :created_at, :created_by)'
                );
                try {
                    $insert->execute([
                        ':id' => $candidateId,
                        ':label' => $label,
                        ':url' => $url,
                        ':created_at' => $now,
                        ':created_by' => $createdBy,
                    ]);
                    if ($approvalOrigin !== null) {
                        $approval = $pdo->prepare(
                            'INSERT INTO ai_provider_lan_approvals '
                            . '(provider_id, origin, approved_by, approved_at) '
                            . 'VALUES (:provider_id, :origin, :approved_by, :approved_at)'
                        );
                        $approval->execute([
                            ':provider_id' => $candidateId,
                            ':origin' => $approvalOrigin,
                            ':approved_by' => $createdBy,
                            ':approved_at' => $now,
                        ]);
                    }
                } catch (Throwable $exception) {
                    if (str_contains(strtolower($exception->getMessage()), 'unique')) {
                        throw new HttpException(409, 'The provider record collided with an existing provider; retry.');
                    }
                    throw $exception;
                }
                $created = $candidateId;
                break;
            }
            if ($created === null) {
                throw new HttpException(503, 'Could not allocate a provider identifier.');
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return [
            'id' => $created,
            'label' => $label,
            'url' => $url,
            'models' => [],
            'source' => self::SOURCE_DATABASE,
            'read_only' => false,
        ];
    }

    /**
     * Remove an administrator-created provider. Config/env entries are
     * read-only. Removal revokes future calls; it never retargets saved
     * selections or stored session credentials.
     *
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }
     */
    public function removeProvider(string $id): array
    {
        $id = trim($id);
        $provider = $this->findById($id);
        if ($provider === null) {
            throw new HttpException(404, 'Model provider not found.');
        }
        if ($provider['source'] === self::SOURCE_CONFIG) {
            throw new HttpException(409, 'Configuration-defined model providers are read-only.');
        }
        if ($this->pdo === null) {
            throw new HttpException(503, 'Provider storage is unavailable.');
        }
        $pdo = $this->pdo;
        $pdo->beginTransaction();
        try {
            $deleteApproval = $pdo->prepare('DELETE FROM ai_provider_lan_approvals WHERE provider_id = :id');
            $deleteApproval->execute([':id' => $id]);
            $statement = $pdo->prepare('DELETE FROM ai_providers WHERE id = :id');
            $statement->execute([':id' => $id]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return $provider;
    }

    /**
     * Return the persisted LAN approval origin bound to exactly this managed
     * provider record, or null when no DB approval exists (including legacy
     * pre-migration rows that must not be grandfathered automatically).
     */
    public function approvedLanOrigin(string $providerId): ?string
    {
        $providerId = trim($providerId);
        if ($providerId === '' || $this->pdo === null) {
            return null;
        }
        try {
            $statement = $this->pdo->prepare(
                'SELECT origin FROM ai_provider_lan_approvals WHERE provider_id = :provider_id'
            );
            $statement->execute([':provider_id' => $providerId]);
            $origin = $statement->fetchColumn();
        } catch (Throwable) {
            return null;
        }

        if (!is_string($origin) || $origin === '') {
            return null;
        }
        if (AiProviderPolicy::isProtectedMetadataUrl($origin)) {
            return null;
        }

        return $origin;
    }

    /**
     * @return list<array{id: string, label: string, url: string, created_at: int, created_by: ?string}>
     */
    private function databaseRows(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $statement = $this->pdo->query(
                'SELECT id, label, url, created_at, created_by FROM ai_providers '
                . 'ORDER BY created_at ASC, rowid ASC'
            );
        } catch (Throwable) {
            return [];
        }
        if ($statement === false) {
            return [];
        }
        $rows = [];
        foreach ($statement->fetchAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? null;
            $label = $row['label'] ?? null;
            $url = $row['url'] ?? null;
            $createdAt = $row['created_at'] ?? null;
            if (!is_string($id) || !is_string($label) || !is_string($url)) {
                continue;
            }
            $rows[] = [
                'id' => $id,
                'label' => $label,
                'url' => $url,
                'created_at' => is_int($createdAt) ? $createdAt : (int) $createdAt,
                'created_by' => is_string($row['created_by'] ?? null) ? $row['created_by'] : null,
            ];
        }

        return $rows;
    }

    /**
     * @param array{id: string, label: string, url: string, created_at: int, created_by: ?string} $row
     * @return array{
     *     id: string,
     *     label: string,
     *     url: string,
     *     models: list<string>,
     *     source: string,
     *     read_only: bool
     * }
     */
    private function rowToProvider(array $row): array
    {
        return [
            'id' => $row['id'],
            'label' => $row['label'],
            'url' => $row['url'],
            'models' => [],
            'source' => self::SOURCE_DATABASE,
            'read_only' => false,
        ];
    }

    private static function normalizeLabelKey(string $label): string
    {
        $label = trim($label);

        return function_exists('mb_strtolower') ? mb_strtolower($label, 'UTF-8') : strtolower($label);
    }
}
