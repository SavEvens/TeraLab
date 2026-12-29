<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Auth;

use PDO;
use Throwable;
use TeraLab\Api\Database\BusyRetry;
use TeraLab\Api\Http\HttpException;

final class RateLimiter
{
    private const WINDOW_SECONDS = 900;
    private const MAX_FAILURES = 5;

    /** Captcha verification budget: every attempt is charged before egress. */
    public const CAPTCHA_WINDOW_SECONDS = 900;

    public const CAPTCHA_MAX_ATTEMPTS = 20;

    public const CAPTCHA_LIMIT_MESSAGE = 'Too many captcha attempts. Try again later.';

    /** Guest-entry budget: one minted guest consumes one slot. */
    public const GUEST_WINDOW_SECONDS = 3600;

    public const GUEST_MAX_ENTRIES = 20;

    public const GUEST_LIMIT_MESSAGE = 'Too many demo entries from this network. Try again later.';

    /**
     * First-run setup budget. Setup is a one-time operator action, so both an
     * address budget and a global budget are small; every attempt is charged
     * before the token is compared.
     */
    public const SETUP_WINDOW_SECONDS = 900;

    public const SETUP_MAX_PER_IP = 10;

    public const SETUP_MAX_GLOBAL = 50;

    public const SETUP_GLOBAL_KEY = 'setup:global';

    public const SETUP_GLOBAL_IP = '*';

    public const SETUP_LIMIT_MESSAGE = 'Too many setup attempts. Try again later.';

    /** API-token minting: bounded per user+address, separate from the token cap. */
    public const TOKEN_WINDOW_SECONDS = 900;

    public const TOKEN_MAX_PER_WINDOW = 10;

    public const TOKEN_LIMIT_MESSAGE = 'Too many API token requests. Try again later.';

    public const LOGIN_LIMIT_MESSAGE = 'Too many login attempts. Try again later.';

    /**
     * IP-wide failure budget across arbitrary usernames, so spraying different
     * accounts from one source cannot evade the per-username limiter.
     */
    public const LOGIN_IP_WINDOW_SECONDS = 900;

    public const LOGIN_IP_MAX_FAILURES = 20;

    public const LOGIN_IP_KEY_PREFIX = 'login-ip:';

    /** Self-service current-password verification budget per account+source. */
    public const PASSWORD_CHANGE_WINDOW_SECONDS = 900;

    public const PASSWORD_CHANGE_MAX_FAILURES = 5;

    public const PASSWORD_CHANGE_LIMIT_MESSAGE = 'Too many password change attempts. Try again later.';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function assertAllowed(string $username, string $ip): void
    {
        if ($this->countAttempts($username, $ip, self::WINDOW_SECONDS, true) >= self::MAX_FAILURES) {
            throw new HttpException(429, self::LOGIN_LIMIT_MESSAGE);
        }
    }

    /**
     * Count every attempt for a budget key inside the window, regardless of
     * the stored success flag.
     */
    public function count(string $key, string $ip, int $windowSeconds): int
    {
        return $this->countAttempts($key, $ip, $windowSeconds, false);
    }

    /**
     * Enforce a count-based budget. Unlike assertAllowed(), this counts both
     * successful and failed rows: it bounds total attempts, not credentials.
     */
    public function assertCountBelow(
        string $key,
        string $ip,
        int $max,
        int $windowSeconds,
        string $message,
    ): void {
        if ($this->count($key, $ip, $windowSeconds) >= $max) {
            throw new HttpException(429, $message);
        }
    }

    /**
     * Consume one slot in a count-based budget.
     *
     * Budget rows are stored as successful attempts so they never appear as
     * login failures in anomaly reports; assertCountBelow() counts them
     * regardless of that flag. Callers that need an atomic decision and
     * reservation must use reserve()/reserveMany() instead of a separate
     * assertCountBelow()+consume() pair.
     */
    public function consume(string $key, string $ip): void
    {
        $this->record($key, $ip, true);
    }

    /**
     * Atomically check a count-based budget and reserve one slot.
     */
    public function reserve(
        string $key,
        string $ip,
        int $max,
        int $windowSeconds,
        string $message,
    ): void {
        $this->reserveMany([
            [
                'key' => $key,
                'ip' => $ip,
                'max' => $max,
                'windowSeconds' => $windowSeconds,
                'message' => $message,
            ],
        ]);
    }

    /**
     * Atomically check several count-based budgets and reserve one slot in
     * each, rolling back every bucket when any budget is exhausted.
     *
     * @param list<array{key: string, ip: string, max: int, windowSeconds: int, message: string}> $budgets
     */
    public function reserveMany(array $budgets): void
    {
        $specs = [];
        foreach ($budgets as $budget) {
            $specs[] = [
                'key' => $budget['key'],
                'ip' => $budget['ip'],
                'max' => $budget['max'],
                'windowSeconds' => $budget['windowSeconds'],
                'message' => $budget['message'],
                'failuresOnly' => false,
            ];
        }
        $this->atomicReserve($specs);
    }

    /**
     * Atomically check a failure budget and reserve one failure slot.
     *
     * @return int inserted attempt row id
     */
    public function reserveFailure(
        string $key,
        string $ip,
        int $max,
        int $windowSeconds,
        string $message,
    ): int {
        $ids = $this->atomicReserve([[
            'key' => $key,
            'ip' => $ip,
            'max' => $max,
            'windowSeconds' => $windowSeconds,
            'message' => $message,
            'failuresOnly' => true,
        ]]);

        return $ids[0];
    }

    /**
     * Reserve a login attempt against both the per-username and IP-wide
     * failure budgets in one transaction.
     *
     * @return array{username_id: int, ip_id: int}
     */
    public function reserveLoginFailure(string $username, string $ip): array
    {
        $ids = $this->atomicReserve([
            [
                'key' => $username,
                'ip' => $ip,
                'max' => self::MAX_FAILURES,
                'windowSeconds' => self::WINDOW_SECONDS,
                'message' => self::LOGIN_LIMIT_MESSAGE,
                'failuresOnly' => true,
            ],
            [
                'key' => self::LOGIN_IP_KEY_PREFIX . $ip,
                'ip' => '*',
                'max' => self::LOGIN_IP_MAX_FAILURES,
                'windowSeconds' => self::LOGIN_IP_WINDOW_SECONDS,
                'message' => self::LOGIN_LIMIT_MESSAGE,
                'failuresOnly' => true,
            ],
        ]);

        return [
            'username_id' => $ids[0],
            'ip_id' => $ids[1],
        ];
    }

    /**
     * Clear a successful login's prior per-name failures and release exactly
     * the IP-wide reservation for this attempt. Later rows from simultaneous
     * attempts (id > the reserved username row) and other sources' failures
     * remain intact.
     */
    public function clearLoginSuccess(
        string $username,
        string $ip,
        int $usernameAttemptId,
        int $ipAttemptId,
    ): void {
        $statement = $this->pdo->prepare(
            'DELETE FROM login_attempts '
            . 'WHERE (username = :username AND ip = :ip AND id <= :username_id) OR id = :ip_id'
        );
        BusyRetry::retry(static function () use (
            $statement,
            $username,
            $ip,
            $usernameAttemptId,
            $ipAttemptId,
        ): void {
            $statement->execute([
                ':username' => $username,
                ':ip' => $ip,
                ':username_id' => $usernameAttemptId,
                ':ip_id' => $ipAttemptId,
            ]);
        });
    }

    public function record(string $username, string $ip, bool $success): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO login_attempts (username, ip, attempted_at, success) '
            . 'VALUES (:username, :ip, :attempted_at, :success)'
        );
        // Appending a budget row twice is harmless, so a SQLITE_BUSY retry is
        // safe and keeps a burst of failed logins from surfacing a lock error.
        BusyRetry::retry(function () use ($statement, $username, $ip, $success): void {
            $statement->execute([
                ':username' => $username,
                ':ip' => $ip,
                ':attempted_at' => time(),
                ':success' => $success ? 1 : 0,
            ]);
        });
    }

    public function clear(string $username, string $ip): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM login_attempts WHERE username = :username AND ip = :ip'
        );
        $statement->execute([':username' => $username, ':ip' => $ip]);
    }

    /**
     * @param list<array{key: string, ip: string, max: int, windowSeconds: int, message: string, failuresOnly: bool}> $specs
     * @return list<int>
     */
    private function atomicReserve(array $specs): array
    {
        return BusyRetry::retry(function () use ($specs): array {
            $this->pdo->exec('BEGIN IMMEDIATE');
            try {
                foreach ($specs as $spec) {
                    if ($this->countAttempts(
                        $spec['key'],
                        $spec['ip'],
                        $spec['windowSeconds'],
                        $spec['failuresOnly'],
                    ) >= $spec['max']) {
                        throw new HttpException(429, $spec['message']);
                    }
                }

                $statement = $this->pdo->prepare(
                    'INSERT INTO login_attempts (username, ip, attempted_at, success) '
                    . 'VALUES (:username, :ip, :attempted_at, :success)'
                );
                $ids = [];
                foreach ($specs as $spec) {
                    $statement->execute([
                        ':username' => $spec['key'],
                        ':ip' => $spec['ip'],
                        ':attempted_at' => time(),
                        ':success' => $spec['failuresOnly'] ? 0 : 1,
                    ]);
                    $ids[] = (int) $this->pdo->lastInsertId();
                }
                $this->pdo->commit();

                return $ids;
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    try {
                        $this->pdo->rollBack();
                    } catch (Throwable) {
                    }
                }
                throw $exception;
            }
        });
    }

    private function countAttempts(
        string $key,
        string $ip,
        int $windowSeconds,
        bool $failuresOnly,
    ): int {
        $sql = 'SELECT COUNT(*) FROM login_attempts '
            . 'WHERE username = :username AND ip = :ip AND attempted_at >= :since';
        if ($failuresOnly) {
            $sql .= ' AND success = 0';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            ':username' => $key,
            ':ip' => $ip,
            ':since' => time() - $windowSeconds,
        ]);

        return (int) $statement->fetchColumn();
    }
}
