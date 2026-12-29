<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use TeraLab\Api\App;
use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Auth\AuthService;
use TeraLab\Api\Auth\PasswordPolicy;
use TeraLab\Api\Auth\RateLimiter;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Tests\Support\PasswordHash;
use TeraLab\Api\Tests\Support\SetupToken;

/**
 * Bounded login names, IP-wide login budget and throttled current-password
 * verification.
 */
final class AuthLoginThrottleTest extends TestCase
{
    use SetupToken;

    private const ADMIN_PASSWORD = 'Teralab-Auth-Admin-2026!';
    private const IP_WIDE_MAX = 20;
    private const TRUSTED_PROXY = '10.0.0.2';
    private const CLIENT_IP = '198.51.100.7';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-c5-limits-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests(
            $this->root,
            $this->root . '/data',
            ['10.0.0.0/8'],
        );
        $this->installSetupToken($this->config);
        $this->app = (new App($this->config))->create();
        $this->pdo = (new Database($this->config))->pdo();

        $setup = $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::ADMIN_PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());

        $this->pdo->exec('DELETE FROM login_attempts');
        $this->pdo->exec('DELETE FROM audit_log');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testOversizedAndMalformedLoginNamesAreRejectedBeforePersistence(): void
    {
        $oversized = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => str_repeat('a', 1000), 'password' => 'Wrong-Password-2026!'],
        );
        self::assertSame(422, $oversized->getStatusCode(), (string) $oversized->getBody());
        self::assertSame('Invalid username.', $this->json($oversized)['message']);

        $control = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => "bad\nname", 'password' => 'Wrong-Password-2026!'],
        );
        self::assertSame(422, $control->getStatusCode(), (string) $control->getBody());

        self::assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(),
            'rejected usernames must not be persisted in login_attempts'
        );
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login'")->fetchColumn(),
            'rejected usernames must not be audited as failed credentials'
        );
    }

    public function testIpWideBudgetStopsSprayingAndTrustedProxyAddressIsUsed(): void
    {
        // A valid legacy-style name (outside the new registration pattern)
        // still authenticates.
        $legacyName = 'Legacy.User+Ops_2025@example';
        $this->insertUser($legacyName, 'Teralab-Auth-Legacy-Pass-2026!', 'editor');
        $valid = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => $legacyName, 'password' => 'Teralab-Auth-Legacy-Pass-2026!'],
            [],
            ['REMOTE_ADDR' => self::TRUSTED_PROXY, 'HTTP_X_FORWARDED_FOR' => self::CLIENT_IP],
        );
        self::assertSame(200, $valid->getStatusCode(), (string) $valid->getBody());
        self::assertSame($legacyName, $this->json($valid)['user']['username']);
        self::assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(),
            'a successful login clears its reservation and earlier per-name failures'
        );

        for ($attempt = 0; $attempt < self::IP_WIDE_MAX; $attempt++) {
            $response = $this->request(
                'POST',
                '/api/v2/auth/login',
                ['username' => 'spray-' . $attempt, 'password' => 'Wrong-Password-2026!'],
                [],
                ['REMOTE_ADDR' => self::TRUSTED_PROXY, 'HTTP_X_FORWARDED_FOR' => self::CLIENT_IP],
            );
            self::assertSame(401, $response->getStatusCode(), 'attempt ' . $attempt);
        }

        $blocked = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => 'spray-over', 'password' => 'Wrong-Password-2026!'],
            [],
            ['REMOTE_ADDR' => self::TRUSTED_PROXY, 'HTTP_X_FORWARDED_FOR' => self::CLIENT_IP],
        );
        self::assertSame(429, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertSame('Too many login attempts. Try again later.', $this->json($blocked)['message']);

        // The IP budget is checked before expensive credential verification:
        // even a valid password is refused while the source is throttled.
        $validBlocked = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => 'admin', 'password' => self::ADMIN_PASSWORD],
            [],
            ['REMOTE_ADDR' => self::TRUSTED_PROXY, 'HTTP_X_FORWARDED_FOR' => self::CLIENT_IP],
        );
        self::assertSame(429, $validBlocked->getStatusCode(), (string) $validBlocked->getBody());

        // A different trusted proxy forwarding the same client uses the same
        // canonical client source.
        $otherProxy = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => 'admin', 'password' => self::ADMIN_PASSWORD],
            [],
            ['REMOTE_ADDR' => '10.0.0.3', 'HTTP_X_FORWARDED_FOR' => self::CLIENT_IP],
        );
        self::assertSame(429, $otherProxy->getStatusCode(), (string) $otherProxy->getBody());

        // An untrusted peer cannot spoof the forwarded address into the
        // exhausted bucket; it gets its own direct-source budget.
        $untrusted = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => 'spray-untrusted', 'password' => 'Wrong-Password-2026!'],
            [],
            ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => self::CLIENT_IP],
        );
        self::assertSame(401, $untrusted->getStatusCode(), (string) $untrusted->getBody());

        $statement = $this->pdo->prepare(
            "SELECT ip FROM audit_log WHERE action = 'auth.login' AND result = 'failure' "
            . 'ORDER BY rowid DESC LIMIT 1'
        );
        $statement->execute();
        self::assertSame('203.0.113.9', (string) $statement->fetchColumn());
    }

    public function testPasswordChangeThrottlesCurrentPasswordPerAccountAndSource(): void
    {
        $userOne = $this->insertUser('change-one', 'Current-Pass-One-2026!', 'editor');
        $userTwo = $this->insertUser('change-two', 'Current-Pass-Two-2026!', 'editor');
        $auth = new AuthService(
            $this->pdo,
            new PasswordPolicy(),
            new RateLimiter($this->pdo),
            new AuditLogger($this->pdo),
            $this->config,
            new SettingsService($this->pdo),
        );
        $session = bin2hex(random_bytes(16));
        $sourceA = '198.51.100.1';
        $sourceB = '198.51.100.2';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $auth->changePassword($userOne, $session, 'Wrong-Current-2026!', 'New-Valid-Pass-2026!', $sourceA);
                self::fail('A wrong current password was accepted.');
            } catch (HttpException $exception) {
                self::assertSame(403, $exception->status);
            }
        }

        // The sixth check is refused before verifying the correct password.
        try {
            $auth->changePassword($userOne, $session, 'Current-Pass-One-2026!', 'New-Valid-Pass-2026!', $sourceA);
            self::fail('The throttled current-password check was not refused.');
        } catch (HttpException $exception) {
            self::assertSame(429, $exception->status);
            self::assertSame('Too many password change attempts. Try again later.', $exception->getMessage());
        }
        $unchanged = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $unchanged->execute([':id' => $userOne]);
        self::assertTrue(password_verify('Current-Pass-One-2026!', (string) $unchanged->fetchColumn()));

        // Another account from the same source is independent.
        $auth->changePassword($userTwo, $session, 'Current-Pass-Two-2026!', 'New-Valid-Pass-Two-2026!', $sourceA);
        $updatedTwo = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $updatedTwo->execute([':id' => $userTwo]);
        self::assertTrue(password_verify('New-Valid-Pass-Two-2026!', (string) $updatedTwo->fetchColumn()));

        // The throttled account from another source is independent.
        $auth->changePassword($userOne, $session, 'Current-Pass-One-2026!', 'New-Valid-Pass-One-2026!', $sourceB);
        $updatedOne = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $updatedOne->execute([':id' => $userOne]);
        self::assertTrue(password_verify('New-Valid-Pass-One-2026!', (string) $updatedOne->fetchColumn()));
    }

    private function insertUser(string $username, string $password, string $role): string
    {
        $id = bin2hex(random_bytes(16));
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, created_at, updated_at) '
            . 'VALUES (:id, :username, :password_hash, :role, -1, :now, :now)'
        );
        $statement->execute([
            ':id' => $id,
            ':username' => $username,
            ':password_hash' => PasswordHash::forFixture($password),
            ':role' => $role,
            ':now' => time(),
        ]);

        return $id;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string|list<string>> $headers
     * @param array<string, string> $server
     * @return ResponseInterface
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        array $server = ['REMOTE_ADDR' => '127.0.0.1'],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== []) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        }

        return $this->app->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
