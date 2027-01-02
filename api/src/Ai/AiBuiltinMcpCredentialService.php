<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use PDO;
use TeraLab\Api\Auth\TokenService;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Lazy, session-bound read-only credential for the built-in MCP server.
 *
 * Only the token hash is persisted in `ai_builtin_mcp_tokens`; the bearer
 * value is derived from the server credential key and the row identity so no
 * durable raw secret is stored. TokenService authenticates it only inside the
 * in-process built-in MCP path, never on public `/mcp` or ordinary bearer REST
 * requests. Rows cascade-delete with their browser session and are also
 * purged on password changes/resets.
 */
final class AiBuiltinMcpCredentialService
{
    private readonly AiSecretBox $secrets;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly TokenService $tokens,
        ?AiSecretBox $secrets = null,
    ) {
        $this->secrets = $secrets ?? new AiSecretBox($config->dataDir . '/ai-secret.key');
    }

    public function automaticAvailableForUser(string $userId): bool
    {
        if ($userId === '') {
            return false;
        }
        $statement = $this->pdo->prepare('SELECT guest FROM users WHERE id = :id');
        $statement->execute([':id' => $userId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && !\TeraLab\Api\System\DemoPolicy::isGuest($row);
    }

    public function tokenForSession(string $userId, string $sessionId): string
    {
        if ($userId === '' || $sessionId === '') {
            throw new HttpException(409, 'A browser session is required for the automatic built-in MCP credential.');
        }
        $sessionHash = hash('sha256', $sessionId);
        $statement = $this->pdo->prepare(
            'SELECT s.expires_at, s.last_seen_at, u.guest, u.expiration '
            . 'FROM sessions s JOIN users u ON u.id = s.user_id '
            . 'WHERE s.id_hash = :hash AND s.user_id = :user_id'
        );
        $statement->execute([':hash' => $sessionHash, ':user_id' => $userId]);
        $session = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($session)) {
            throw new HttpException(409, 'The browser session is no longer active; sign in again.');
        }
        if (\TeraLab\Api\System\DemoPolicy::isGuest($session)) {
            throw new HttpException(
                409,
                'Automatic built-in MCP read-only credentials are not available for guest sessions; enter an MCP API token.',
            );
        }
        $now = time();
        if ((int) ($session['expiration'] ?? -1) >= 0 && (int) $session['expiration'] < $now) {
            throw new HttpException(403, 'This account has expired.');
        }
        if ((int) $session['expires_at'] < $now
            || (int) $session['last_seen_at'] + max(1, $this->config->idleTtl) < $now
        ) {
            throw new HttpException(409, 'The browser session is no longer active; sign in again.');
        }

        $expiresAt = (int) $session['expires_at'];
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $row = $this->tokens->internalReadToken($userId, $sessionHash);
            if ($row !== null) {
                $raw = $this->derive($userId, $sessionHash, (string) $row['id']);
                if ($expiresAt > $now
                    && (int) $row['expires_at'] >= $now
                    && hash_equals((string) $row['token_hash'], hash('sha256', $raw))
                ) {
                    return $raw;
                }
                $this->tokens->deleteInternalReadToken((string) $row['id']);
                continue;
            }
            $id = bin2hex(random_bytes(16));
            $raw = $this->derive($userId, $sessionHash, $id);
            try {
                $created = $this->tokens->createInternalReadToken(
                    $id,
                    $userId,
                    $sessionHash,
                    hash('sha256', $raw),
                    $expiresAt,
                );
            } catch (\PDOException) {
                throw new HttpException(409, 'The browser session is no longer active; sign in again.');
            }
            if ($created) {
                return $raw;
            }
        }

        throw new HttpException(409, 'Could not establish the automatic built-in MCP credential. Try again.');
    }

    public function revokeSession(string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }
        $this->tokens->deleteInternalReadTokensForSessionHash(hash('sha256', $sessionId));
    }

    private function derive(string $userId, string $sessionHash, string $tokenId): string
    {
        return $this->secrets->deriveToken(
            'ai-builtin-mcp-read:' . $tokenId . ':' . $userId . ':' . $sessionHash,
        );
    }
}
