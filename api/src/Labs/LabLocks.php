<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use PDO;
use TeraLab\Api\Database\BusyRetry;
use TeraLab\Api\Http\HttpException;
use Throwable;

final class LabLocks
{
    private const TTL_SECONDS = 43200;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function current(string $labID): ?array
    {
        return $this->writeTransaction(function () use ($labID): ?array {
            $row = $this->fetchLock($labID);
            if ($row === null) {
                return null;
            }
            $now = time();
            if ((int) $row['expires_at'] < $now) {
                $this->deleteExpiredObserved($row, $now);

                return null;
            }

            return $row;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function acquire(string $labID, string $userID, bool $isAdmin): array
    {
        return $this->acquireLease($labID, $userID, $isAdmin)['lock'];
    }

    /**
     * Acquire or renew a lease atomically. `created` is true only when no
     * active lease existed before this call, so a failed attempt can release
     * only the lease it actually created.
     *
     * @return array{lock: array<string, mixed>, created: bool}
     */
    public function acquireLease(string $labID, string $userID, bool $isAdmin): array
    {
        $now = time();
        return $this->writeTransaction(function () use ($labID, $userID, $isAdmin, $now): array {
            $row = $this->fetchLock($labID);
            if ($row !== null && (int) $row['expires_at'] < $now) {
                $this->deleteExpiredObserved($row, $now);
                $row = null;
            }
            if ($row !== null && (string) $row['user_id'] !== $userID && !$isAdmin) {
                throw $this->conflict('The lab is running under another user.', $row);
            }
            if ($row !== null && (string) $row['user_id'] === $userID) {
                $statement = $this->pdo->prepare(
                    'UPDATE lab_locks SET expires_at = :expires_at '
                    . 'WHERE lab_id = :lab_id AND user_id = :user_id '
                    . 'AND created_at = :created_at AND expires_at = :old_expires_at'
                );
                $statement->execute([
                    ':expires_at' => $now + self::TTL_SECONDS,
                    ':lab_id' => $labID,
                    ':user_id' => $userID,
                    ':created_at' => (int) $row['created_at'],
                    ':old_expires_at' => (int) $row['expires_at'],
                ]);

                return ['lock' => $this->fetchLock($labID) ?? [], 'created' => false];
            }

            $created = $row === null;
            $statement = $this->pdo->prepare(
                'INSERT INTO lab_locks (lab_id, user_id, created_at, expires_at) '
                . 'VALUES (:lab_id, :user_id, :created_at, :expires_at) '
                . 'ON CONFLICT(lab_id) DO UPDATE SET '
                . 'user_id = excluded.user_id, created_at = excluded.created_at, expires_at = excluded.expires_at'
            );
            $statement->execute([
                ':lab_id' => $labID,
                ':user_id' => $userID,
                ':created_at' => $now,
                ':expires_at' => $now + self::TTL_SECONDS,
            ]);

            return ['lock' => $this->fetchLock($labID) ?? [], 'created' => $created];
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function assertEditable(string $labID, string $userID, bool $isAdmin): ?array
    {
        return $this->writeTransaction(function () use ($labID, $userID, $isAdmin): ?array {
            $row = $this->fetchLock($labID);
            if ($row === null) {
                return null;
            }
            $now = time();
            if ((int) $row['expires_at'] < $now) {
                $this->deleteExpiredObserved($row, $now);

                return null;
            }
            if ((string) $row['user_id'] !== $userID && !$isAdmin) {
                throw $this->conflict('The lab is locked by a running session.', $row);
            }

            return $row;
        });
    }

    /**
     * @param array<string, mixed>|null $expectedLease Lease returned by acquire()/current().
     */
    public function release(string $labID, string $userID, bool $isAdmin, ?array $expectedLease = null): void
    {
        $this->writeTransaction(function () use ($labID, $userID, $isAdmin, $expectedLease): void {
            $row = $this->fetchLock($labID);
            if ($row === null) {
                return;
            }
            $now = time();
            if ((int) $row['expires_at'] < $now) {
                $this->deleteExpiredObserved($row, $now);

                return;
            }
            if ($expectedLease !== null) {
                $expectedUser = (string) ($expectedLease['user_id'] ?? '');
                $expectedCreated = (int) ($expectedLease['created_at'] ?? 0);
                $expectedExpires = (int) ($expectedLease['expires_at'] ?? 0);
                if ((string) $row['user_id'] !== $expectedUser
                    || (int) $row['created_at'] !== $expectedCreated
                    || (int) $row['expires_at'] !== $expectedExpires
                ) {
                    return;
                }
            }
            if ((string) $row['user_id'] !== $userID && !$isAdmin) {
                return;
            }
            $statement = $this->pdo->prepare(
                'DELETE FROM lab_locks WHERE lab_id = :lab_id AND user_id = :user_id '
                . 'AND created_at = :created_at AND expires_at = :expires_at'
            );
            $statement->execute([
                ':lab_id' => $labID,
                ':user_id' => (string) $row['user_id'],
                ':created_at' => (int) $row['created_at'],
                ':expires_at' => (int) $row['expires_at'],
            ]);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchLock(string $labID): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT l.lab_id, l.user_id, l.created_at, l.expires_at, u.username '
            . 'FROM lab_locks l JOIN users u ON u.id = l.user_id WHERE l.lab_id = :lab_id'
        );
        $statement->execute([':lab_id' => $labID]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            return null;
        }
        $row['created_at'] = (int) $row['created_at'];
        $row['expires_at'] = (int) $row['expires_at'];

        /** @var array<string, mixed> $row */
        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function deleteExpiredObserved(array $row, int $now): void
    {
        // Delete only the exact expired lease observed above; a concurrent
        // renewal or newer lease has a different identity/expiry and survives.
        $statement = $this->pdo->prepare(
            'DELETE FROM lab_locks WHERE lab_id = :lab_id AND user_id = :user_id '
            . 'AND created_at = :created_at AND expires_at = :expires_at AND expires_at < :now'
        );
        $statement->execute([
            ':lab_id' => (string) $row['lab_id'],
            ':user_id' => (string) $row['user_id'],
            ':created_at' => (int) $row['created_at'],
            ':expires_at' => (int) $row['expires_at'],
            ':now' => $now,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function conflict(string $message, array $row): HttpException
    {
        return new HttpException(409, $message, [
            'owner' => $row['username'] ?? null,
            'expires_at' => gmdate('c', (int) $row['expires_at']),
        ]);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function writeTransaction(callable $operation): mixed
    {
        return BusyRetry::retry(function () use ($operation): mixed {
            $started = false;
            if (!$this->pdo->inTransaction()) {
                $this->pdo->exec('BEGIN IMMEDIATE');
                $started = true;
            }
            try {
                $result = $operation();
                if ($started) {
                    $this->pdo->exec('COMMIT');
                }

                return $result;
            } catch (Throwable $exception) {
                if ($started) {
                    try {
                        $this->pdo->exec('ROLLBACK');
                    } catch (Throwable) {
                    }
                }
                throw $exception;
            }
        });
    }
}
