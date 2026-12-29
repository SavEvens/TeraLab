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
use TeraLab\Api\Tests\Support\SetupToken;

/**
 * JSON error responses produced by the error middleware must keep the
 * security headers.
 */
final class ErrorResponseHeadersTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Auth-Admin-2026!';
    /** @var array<string, string> */
    private const SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'no-referrer',
        'Permissions-Policy' => 'geolocation=(), camera=(), microphone=()',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        'Cache-Control' => 'no-store',
    ];

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private PDO $pdo;
    private string $cookie = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-c5-headers-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        $this->installSetupToken($this->config);
        $this->app = (new App($this->config))->create();
        $this->pdo = (new Database($this->config))->pdo();

        $setup = $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->cookie = $this->cookie($setup);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testNormalAndErrorResponsesKeepSecurityHeadersAndJsonShape(): void
    {
        $normal = $this->request('GET', '/api/v2/health');
        self::assertSame(200, $normal->getStatusCode());
        $this->assertSecurityHeaders($normal);

        $unauthorized = $this->request('GET', '/api/v2/labs');
        $this->assertSecurityHeaders($unauthorized);
        $this->assertErrorResponse($unauthorized, 401);

        $forbidden = $this->request('POST', '/api/v2/auth/logout', [], [], $this->cookie);
        $this->assertSecurityHeaders($forbidden);
        $this->assertErrorResponse($forbidden, 403);

        $notFound = $this->request('GET', '/api/v2/does-not-exist');
        $this->assertSecurityHeaders($notFound);
        $this->assertErrorResponse($notFound, 404);

        $unprocessable = $this->request('POST', '/api/v2/auth/login', ['username' => 'admin']);
        $this->assertSecurityHeaders($unprocessable);
        $this->assertErrorResponse($unprocessable, 422);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $wrong = $this->request('POST', '/api/v2/auth/login', [
                'username' => 'header-limit-user',
                'password' => 'Wrong-Password-2026!',
            ]);
            self::assertSame(401, $wrong->getStatusCode(), (string) $wrong->getBody());
        }
        $limited = $this->request('POST', '/api/v2/auth/login', [
            'username' => 'header-limit-user',
            'password' => 'Wrong-Password-2026!',
        ]);
        $this->assertSecurityHeaders($limited);
        $this->assertErrorResponse($limited, 429);

        $this->pdo->exec(
            "CREATE TRIGGER c5_fail_login_attempt BEFORE INSERT ON login_attempts "
            . "BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END"
        );
        try {
            $failed = $this->request('POST', '/api/v2/auth/login', [
                'username' => 'header-server-error',
                'password' => 'Wrong-Password-2026!',
            ]);
        } finally {
            $this->pdo->exec('DROP TRIGGER c5_fail_login_attempt');
        }
        $this->assertSecurityHeaders($failed);
        $this->assertErrorResponse($failed, 500);
        self::assertSame('Internal server error.', $this->json($failed)['message']);
    }

    private function assertSecurityHeaders(ResponseInterface $response): void
    {
        foreach (self::SECURITY_HEADERS as $name => $value) {
            self::assertSame($value, $response->getHeaderLine($name), $name . ' header');
        }
        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
    }

    private function assertErrorResponse(ResponseInterface $response, int $status): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertSame($status, $body['code']);
        self::assertSame('error', $body['status']);
        self::assertIsString($body['message']);
        self::assertIsArray($body['details']);
        self::assertIsString($body['request_id']);
        self::assertNotSame('', $body['request_id']);
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string|list<string>> $headers
     * @return ResponseInterface
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        ?string $cookie = null,
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest(
            $method,
            $path,
            ['REMOTE_ADDR' => '127.0.0.1'],
        );
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($cookie !== null && $cookie !== '') {
            $request = $request->withCookieParams([Config::COOKIE_NAME => $cookie]);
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

    private function cookie(ResponseInterface $response): string
    {
        if (preg_match('/' . preg_quote(Config::COOKIE_NAME, '/') . '=([^;]+)/', $response->getHeaderLine('Set-Cookie'), $matches) !== 1) {
            return '';
        }

        return $matches[1];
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
