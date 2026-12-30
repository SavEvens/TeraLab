<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use PDO;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Server-wide AI feature runtime switch.
 *
 * An administrator-saved override lives in the existing SQLite settings table
 * (not in application config, environment or a process cache) so toggling is
 * immediate across requests/workers without editing /etc or reloading. When
 * no valid override row exists, the existing TERALAB_AI_ENABLED / config.php
 * value remains the default. The toggle intentionally has no effect on the
 * independent MCP enablement flag or on per-user settings and credentials.
 */
final class AiRuntimeService
{
    public const SETTING_KEY = 'ai_enabled';

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
    ) {
    }

    public function enabled(): bool
    {
        $override = $this->override();

        return $override ?? $this->config->aiEnabled;
    }

    public function defaultEnabled(): bool
    {
        return $this->config->aiEnabled;
    }

    public function override(): ?bool
    {
        $statement = $this->pdo->prepare('SELECT value FROM settings WHERE key = :key');
        $statement->execute([':key' => self::SETTING_KEY]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !isset($row['value']) || !is_string($row['value'])) {
            return null;
        }
        if ($row['value'] === '1') {
            return true;
        }
        if ($row['value'] === '0') {
            return false;
        }

        return null;
    }

    /**
     * @return array{ai_enabled: bool, ai_enabled_default: bool, ai_enabled_override: ?bool}
     */
    public function snapshot(): array
    {
        $override = $this->override();

        return [
            'ai_enabled' => $override ?? $this->config->aiEnabled,
            'ai_enabled_default' => $this->config->aiEnabled,
            'ai_enabled_override' => $override,
        ];
    }

    /**
     * Strict boolean write. Returns the resulting runtime state snapshot.
     *
     * @return array{ai_enabled: bool, ai_enabled_default: bool, ai_enabled_override: ?bool}
     */
    public function set(mixed $enabled): array
    {
        if (!is_bool($enabled)) {
            throw new HttpException(422, 'enabled must be a boolean.');
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at) '
            . 'ON CONFLICT(key) DO UPDATE SET value = :value, updated_at = :updated_at'
        );
        $statement->execute([
            ':key' => self::SETTING_KEY,
            ':value' => $enabled ? '1' : '0',
            ':updated_at' => time(),
        ]);

        return $this->snapshot();
    }
}
