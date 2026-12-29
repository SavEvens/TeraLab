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
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Http\V1Session;
use TeraLab\Api\Tests\Support\PasswordHash;
use TeraLab\Api\Tests\Support\SetupToken;

/**
 * V1/V2 cookie identity must agree across login, switch and logout.
 */
final class AuthSessionIdentityTest extends TestCase
{
    use SetupToken;

    private const ADMIN_PASSWORD = 'Teralab-Auth-Admin-2026!';
    private const EDITOR_PASSWORD = 'Teralab-Auth-Editor-2026!';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-c5-session-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->installSetupToken($this->config);

        (new App($this->config))->create();
        $this->pdo = (new Database($this->config))->pdo();
        $this->pdo->prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at) '
            . 'ON CONFLICT(key) DO UPDATE SET value = :value, updated_at = :updated_at'
        )->execute([':key' => 'legacy_v1_enabled', ':value' => '1', ':updated_at' => time()]);
        $this->app = (new App($this->config))->create();

        $setup = $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::ADMIN_PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->insertUser('editor', self::EDITOR_PASSWORD, 'editor');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCurrentCookieWinsAcrossVersionsAndV2SwitchRevokesOldSession(): void
    {
        $adminLogin = $this->request('POST', '/api/auth/login', [
            'username' => 'admin',
            'password' => self::ADMIN_PASSWORD,
        ]);
        self::assertSame(200, $adminLogin->getStatusCode(), (string) $adminLogin->getBody());
        $adminCookies = $this->responseCookies($adminLogin);
        self::assertArrayHasKey(V1Session::COOKIE, $adminCookies);
        self::assertArrayHasKey(V1Session::LEGACY_COOKIE, $adminCookies);
        $sessionA = $adminCookies[V1Session::COOKIE]['value'];
        self::assertSame($sessionA, $adminCookies[V1Session::LEGACY_COOKIE]['value']);
        self::assertStringContainsString('Path=/api/', $adminCookies[V1Session::LEGACY_COOKIE]['header']);

        // A real browser sends both cookies to /api/v2 because /api/ covers it.
        $editorLogin = $this->request(
            'POST',
            '/api/v2/auth/login',
            ['username' => 'editor', 'password' => self::EDITOR_PASSWORD],
            [],
            [
                V1Session::COOKIE => $sessionA,
                V1Session::LEGACY_COOKIE => $sessionA,
            ],
        );
        self::assertSame(200, $editorLogin->getStatusCode(), (string) $editorLogin->getBody());
        $editorCookies = $this->responseCookies($editorLogin);
        self::assertArrayHasKey(V1Session::COOKIE, $editorCookies);
        $sessionB = $editorCookies[V1Session::COOKIE]['value'];
        self::assertNotSame($sessionA, $sessionB);
        $legacyAfterSwitch = $editorCookies[V1Session::LEGACY_COOKIE]['value'] ?? $sessionA;

        // V1 must follow the current cookie, not the stale legacy account.
        $v1Identity = $this->request(
            'GET',
            '/api/auth',
            [],
            [],
            [
                V1Session::COOKIE => $sessionB,
                V1Session::LEGACY_COOKIE => $legacyAfterSwitch,
            ],
        );
        self::assertSame(200, $v1Identity->getStatusCode(), (string) $v1Identity->getBody());
        self::assertSame('editor', $this->json($v1Identity)['data']['username']);

        // V2 login keeps both cookie names aligned to the new session.
        self::assertArrayHasKey(V1Session::LEGACY_COOKIE, $editorCookies);
        self::assertSame($sessionB, $editorCookies[V1Session::LEGACY_COOKIE]['value']);

        // Replaying the superseded admin session must fail.
        $replayA = $this->request('GET', '/api/v2/auth/me', [], [], [V1Session::COOKIE => $sessionA]);
        self::assertSame(401, $replayA->getStatusCode(), (string) $replayA->getBody());
    }

    public function testV2LogoutClearsBothPathsAndRevokesPresentedSessions(): void
    {
        $adminLogin = $this->request('POST', '/api/auth/login', [
            'username' => 'admin',
            'password' => self::ADMIN_PASSWORD,
        ]);
        self::assertSame(200, $adminLogin->getStatusCode(), (string) $adminLogin->getBody());
        $sessionA = $this->responseCookies($adminLogin)[V1Session::LEGACY_COOKIE]['value'];

        $editorLogin = $this->request('POST', '/api/v2/auth/login', [
            'username' => 'editor',
            'password' => self::EDITOR_PASSWORD,
        ]);
        self::assertSame(200, $editorLogin->getStatusCode(), (string) $editorLogin->getBody());
        $editorBody = $this->json($editorLogin);
        $sessionC = $this->responseCookies($editorLogin)[V1Session::COOKIE]['value'];
        $csrf = (string) $editorBody['csrf_token'];

        $logout = $this->request(
            'POST',
            '/api/v2/auth/logout',
            [],
            ['X-CSRF-Token' => $csrf],
            [
                V1Session::COOKIE => $sessionC,
                V1Session::LEGACY_COOKIE => $sessionA,
            ],
        );
        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());

        // Both the active session and the legacy cookie's session are revoked.
        $replayC = $this->request('GET', '/api/v2/auth/me', [], [], [V1Session::COOKIE => $sessionC]);
        self::assertSame(401, $replayC->getStatusCode(), (string) $replayC->getBody());
        $replayA = $this->request('GET', '/api/auth', [], [], [V1Session::LEGACY_COOKIE => $sessionA]);
        self::assertSame(401, $replayA->getStatusCode(), (string) $replayA->getBody());

        $cleared = $this->responseCookies($logout);
        self::assertArrayHasKey(V1Session::COOKIE, $cleared);
        self::assertArrayHasKey(V1Session::LEGACY_COOKIE, $cleared);
        self::assertStringContainsString('Max-Age=0', $cleared[V1Session::COOKIE]['header']);
        self::assertStringContainsString('Path=/;', $cleared[V1Session::COOKIE]['header']);
        self::assertStringContainsString('Max-Age=0', $cleared[V1Session::LEGACY_COOKIE]['header']);
        self::assertStringContainsString('Path=/api/;', $cleared[V1Session::LEGACY_COOKIE]['header']);
    }

    public function testV1LogoutRevokesCurrentAndLegacySessionsAndClearsBothPaths(): void
    {
        $adminLogin = $this->request('POST', '/api/auth/login', [
            'username' => 'admin',
            'password' => self::ADMIN_PASSWORD,
        ]);
        self::assertSame(200, $adminLogin->getStatusCode(), (string) $adminLogin->getBody());
        $sessionA = $this->responseCookies($adminLogin)[V1Session::LEGACY_COOKIE]['value'];

        $editorLogin = $this->request('POST', '/api/v2/auth/login', [
            'username' => 'editor',
            'password' => self::EDITOR_PASSWORD,
        ]);
        self::assertSame(200, $editorLogin->getStatusCode(), (string) $editorLogin->getBody());
        $sessionD = $this->responseCookies($editorLogin)[V1Session::COOKIE]['value'];

        $logout = $this->request(
            'GET',
            '/api/auth/logout',
            [],
            [],
            [
                V1Session::COOKIE => $sessionD,
                V1Session::LEGACY_COOKIE => $sessionA,
            ],
        );
        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());

        $replayD = $this->request('GET', '/api/v2/auth/me', [], [], [V1Session::COOKIE => $sessionD]);
        self::assertSame(401, $replayD->getStatusCode(), (string) $replayD->getBody());
        $replayA = $this->request('GET', '/api/auth', [], [], [V1Session::LEGACY_COOKIE => $sessionA]);
        self::assertSame(401, $replayA->getStatusCode(), (string) $replayA->getBody());

        $cleared = $this->responseCookies($logout);
        self::assertArrayHasKey(V1Session::COOKIE, $cleared);
        self::assertArrayHasKey(V1Session::LEGACY_COOKIE, $cleared);
        self::assertStringContainsString('Path=/;', $cleared[V1Session::COOKIE]['header']);
        self::assertStringContainsString('Path=/api/;', $cleared[V1Session::LEGACY_COOKIE]['header']);
        self::assertStringContainsString('Max-Age=0', $cleared[V1Session::COOKIE]['header']);
        self::assertStringContainsString('Max-Age=0', $cleared[V1Session::LEGACY_COOKIE]['header']);
    }

    public function testLegacyOnlyCookieWorksAndInvalidCurrentCookieDoesNotFallBack(): void
    {
        $adminLogin = $this->request('POST', '/api/auth/login', [
            'username' => 'admin',
            'password' => self::ADMIN_PASSWORD,
        ]);
        self::assertSame(200, $adminLogin->getStatusCode(), (string) $adminLogin->getBody());
        $sessionA = $this->responseCookies($adminLogin)[V1Session::LEGACY_COOKIE]['value'];

        // A client that only keeps the legacy cookie still authenticates.
        $legacyOnly = $this->request('GET', '/api/auth', [], [], [V1Session::LEGACY_COOKIE => $sessionA]);
        self::assertSame(200, $legacyOnly->getStatusCode(), (string) $legacyOnly->getBody());
        self::assertSame('admin', $this->json($legacyOnly)['data']['username']);

        // A present-but-invalid current cookie must not fall back to the
        // stale legacy account.
        $staleCurrent = $this->request(
            'GET',
            '/api/auth',
            [],
            [],
            [
                V1Session::COOKIE => 'not-a-real-session',
                V1Session::LEGACY_COOKIE => $sessionA,
            ],
        );
        self::assertSame(401, $staleCurrent->getStatusCode(), (string) $staleCurrent->getBody());

        $staleStatus = $this->request(
            'GET',
            '/api/status',
            [],
            [],
            [
                V1Session::COOKIE => 'not-a-real-session',
                V1Session::LEGACY_COOKIE => $sessionA,
            ],
        );
        self::assertSame(412, $staleStatus->getStatusCode(), (string) $staleStatus->getBody());
    }

    private function insertUser(string $username, string $password, string $role): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, created_at, updated_at) '
            . 'VALUES (:id, :username, :password_hash, :role, -1, :now, :now)'
        );
        $statement->execute([
            ':id' => bin2hex(random_bytes(16)),
            ':username' => $username,
            ':password_hash' => PasswordHash::forFixture($password),
            ':role' => $role,
            ':now' => time(),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string|list<string>> $headers
     * @param array<string, string> $cookies
     * @return ResponseInterface
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        array $cookies = [],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest(
            $method,
            $path,
            ['REMOTE_ADDR' => '127.0.0.1'],
        );
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($cookies !== []) {
            $request = $request->withCookieParams($cookies);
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

    /**
     * @return array<string, array{value: string, header: string}>
     */
    private function responseCookies(ResponseInterface $response): array
    {
        $cookies = [];
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match('/^([^=]+)=([^;]*)/', trim($header), $matches) !== 1) {
                continue;
            }
            $cookies[trim($matches[1])] = [
                'value' => trim($matches[2]),
                'header' => $header,
            ];
        }

        return $cookies;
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
