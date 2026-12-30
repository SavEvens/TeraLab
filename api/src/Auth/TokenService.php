<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Auth;

use PDO;
use TeraLab\Api\Config;
use TeraLab\Api\Database\BusyRetry;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\System\DemoPolicy;

final class TokenService
{
    /** Bearer traffic must not write api_tokens.last_used_at on every request. */
    public const LAST_USED_THROTTLE_SECONDS = 60;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?Config $config = null,
    ) {
    }

    /**
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    public function create(string $userId, string $name, array $scopes, ?int $expiresIn): array
    {
        $name = trim($name);
        if ($name === ''
            || strlen($name) > 128
            || preg_match('//u', $name) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw new HttpException(422, 'Token name is required.');
        }
        // No fallback here: an explicitly empty list is rejected and direct
        // callers cannot silently obtain a write-capable token. The controller
        // supplies ['read', 'write'] only when the caller omitted `scopes`.
        $scopes = array_values(array_intersect($scopes, ['read', 'write']));
        if ($scopes === []) {
            throw new HttpException(422, 'At least one scope is required.');
        }
        $token = 'tl_' . bin2hex(random_bytes(24));
        $id = bin2hex(random_bytes(16));
        $now = time();
        $expiresAt = $expiresIn !== null ? $now + max(300, min(31536000, $expiresIn)) : null;
        $statement = $this->pdo->prepare(
            'INSERT INTO api_tokens (id, user_id, name, token_hash, scopes, created_at, expires_at) '
            . 'VALUES (:id, :user_id, :name, :hash, :scopes, :created_at, :expires_at)'
        );
        $statement->execute([
            ':id' => $id,
            ':user_id' => $userId,
            ':name' => $name,
            ':hash' => hash('sha256', $token),
            ':scopes' => implode(',', $scopes),
            ':created_at' => $now,
            ':expires_at' => $expiresAt,
        ]);

        return [
            'id' => $id,
            'name' => $name,
            'token' => $token,
            'scopes' => $scopes,
            'created_at' => $now,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(string $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, name, scopes, created_at, last_used_at, expires_at '
            . 'FROM api_tokens WHERE user_id = :user_id ORDER BY created_at DESC'
        );
        $statement->execute([':user_id' => $userId]);
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['scopes'] = array_values(array_filter(explode(',', (string) $row['scopes'])));
            $row['created_at'] = (int) $row['created_at'];
            $row['last_used_at'] = $row['last_used_at'] !== null ? (int) $row['last_used_at'] : null;
            $row['expires_at'] = $row['expires_at'] !== null ? (int) $row['expires_at'] : null;
        }

        return array_values($rows);
    }

    public function revoke(string $userId, string $tokenId): void
    {
        $statement = $this->pdo->prepare('DELETE FROM api_tokens WHERE id = :id AND user_id = :user_id');
        $statement->execute([':id' => $tokenId, ':user_id' => $userId]);
        if ($statement->rowCount() === 0) {
            throw new HttpException(404, 'Token not found.');
        }
    }

    public function count(string $userId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM api_tokens WHERE user_id = :user_id');
        $statement->execute([':user_id' => $userId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return array{user: array<string, mixed>, scopes: list<string>, token_id: string, internal?: bool}|null
     */
    public function authenticate(string $token, bool $allowInternal = false): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.scopes, t.expires_at, t.last_used_at, u.id AS user_id, u.username, u.role, u.email, u.name, '
            . 'u.expiration, u.guest '
            . 'FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = :hash'
        );
        $statement->execute([':hash' => hash('sha256', $token)]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return $allowInternal ? $this->authenticateInternal($token) : null;
        }
        if ($row['expires_at'] !== null && (int) $row['expires_at'] < time()) {
            return null;
        }
        // Bearer tokens must not outlive the account they belong to. Guest
        // accounts always carry an expiration, so this is what ends a guest
        // token when the guest session expires.
        if ((int) $row['expiration'] >= 0 && (int) $row['expiration'] < time()) {
            throw new HttpException(403, 'This account has expired.');
        }
        $lastUsed = $row['last_used_at'] !== null ? (int) $row['last_used_at'] : null;
        if ($lastUsed === null || time() - $lastUsed >= self::LAST_USED_THROTTLE_SECONDS) {
            BusyRetry::retry(function () use ($row): void {
                $update = $this->pdo->prepare('UPDATE api_tokens SET last_used_at = :now WHERE id = :id');
                $update->execute([':now' => time(), ':id' => (string) $row['id']]);
            });
        }

        return [
            'user' => [
                'id' => $row['user_id'],
                'username' => $row['username'],
                'role' => $row['role'],
                'email' => $row['email'],
                'name' => $row['name'],
                'expiration' => (int) $row['expiration'],
                'guest' => DemoPolicy::isGuest($row),
            ],
            'scopes' => array_values(array_filter(explode(',', (string) $row['scopes']))),
            'token_id' => (string) $row['id'],
        ];
    }

    /**
     * @return array{id: string, token_hash: string, expires_at: int}|null
     */
    public function internalReadToken(string $userId, string $sessionHash): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT id, token_hash, expires_at FROM ai_builtin_mcp_tokens '
            . 'WHERE user_id = :user_id AND session_id_hash = :session_hash'
        );
        $statement->execute([':user_id' => $userId, ':session_hash' => $sessionHash]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (string) $row['id'],
            'token_hash' => (string) $row['token_hash'],
            'expires_at' => (int) $row['expires_at'],
        ];
    }

    public function createInternalReadToken(
        string $id,
        string $userId,
        string $sessionHash,
        string $tokenHash,
        int $expiresAt,
    ): bool {
        $statement = $this->pdo->prepare(
            'INSERT OR IGNORE INTO ai_builtin_mcp_tokens '
            . '(id, user_id, session_id_hash, token_hash, scopes, created_at, expires_at) '
            . 'VALUES (:id, :user_id, :session_hash, :token_hash, :scopes, :created_at, :expires_at)'
        );
        BusyRetry::retry(function () use ($statement, $id, $userId, $sessionHash, $tokenHash, $expiresAt): void {
            $statement->execute([
                ':id' => $id,
                ':user_id' => $userId,
                ':session_hash' => $sessionHash,
                ':token_hash' => $tokenHash,
                ':scopes' => 'read',
                ':created_at' => time(),
                ':expires_at' => $expiresAt,
            ]);
        });

        return $statement->rowCount() === 1;
    }

    public function deleteInternalReadToken(string $id): void
    {
        $statement = $this->pdo->prepare('DELETE FROM ai_builtin_mcp_tokens WHERE id = :id');
        $statement->execute([':id' => $id]);
    }

    public function deleteInternalReadTokensForSessionHash(string $sessionHash): void
    {
        $statement = $this->pdo->prepare('DELETE FROM ai_builtin_mcp_tokens WHERE session_id_hash = :hash');
        $statement->execute([':hash' => $sessionHash]);
    }

    public function purgeInternalReadTokensForUser(string $userId): int
    {
        $statement = $this->pdo->prepare('DELETE FROM ai_builtin_mcp_tokens WHERE user_id = :user_id');
        $statement->execute([':user_id' => $userId]);

        return $statement->rowCount();
    }

    /**
     * @return array{user: array<string, mixed>, scopes: list<string>, token_id: string, internal: bool}|null
     */
    private function authenticateInternal(string $token): ?array
    {
        $idleTtl = $this->config !== null ? max(1, $this->config->idleTtl) : 3600;
        $statement = $this->pdo->prepare(
            'SELECT t.id, t.scopes, t.expires_at, t.last_used_at, t.session_id_hash, '
            . 's.expires_at AS session_expires_at, s.last_seen_at, '
            . 'u.id AS user_id, u.username, u.role, u.email, u.name, u.expiration, u.guest '
            . 'FROM ai_builtin_mcp_tokens t '
            . 'JOIN sessions s ON s.id_hash = t.session_id_hash AND s.user_id = t.user_id '
            . 'JOIN users u ON u.id = t.user_id '
            . 'WHERE t.token_hash = :hash'
        );
        $statement->execute([':hash' => hash('sha256', $token)]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $now = time();
        if ((int) $row['expires_at'] < $now) {
            return null;
        }
        if ((int) $row['session_expires_at'] < $now
            || (int) $row['last_seen_at'] + $idleTtl < $now
        ) {
            return null;
        }
        if (DemoPolicy::isGuest($row)) {
            return null;
        }
        if ((int) $row['expiration'] >= 0 && (int) $row['expiration'] < $now) {
            throw new HttpException(403, 'This account has expired.');
        }
        $scopes = array_values(array_filter(explode(',', (string) $row['scopes'])));
        if ($scopes !== ['read']) {
            return null;
        }
        $lastUsed = $row['last_used_at'] !== null ? (int) $row['last_used_at'] : null;
        if ($lastUsed === null || $now - $lastUsed >= self::LAST_USED_THROTTLE_SECONDS) {
            BusyRetry::retry(function () use ($row): void {
                $update = $this->pdo->prepare('UPDATE ai_builtin_mcp_tokens SET last_used_at = :now WHERE id = :id');
                $update->execute([':now' => time(), ':id' => (string) $row['id']]);
            });
        }

        return [
            'user' => [
                'id' => $row['user_id'],
                'username' => $row['username'],
                'role' => $row['role'],
                'email' => $row['email'],
                'name' => $row['name'],
                'expiration' => (int) $row['expiration'],
                'guest' => false,
            ],
            'scopes' => $scopes,
            'token_id' => (string) $row['id'],
            'internal' => true,
        ];
    }
}
