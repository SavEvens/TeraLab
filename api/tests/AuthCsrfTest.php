<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Http\V1Session;
use TeraLab\Api\Tests\Support\SetupToken;

/**
 * Focused regression coverage for the /auth/me CSRF rotation exception.
 * ApiTest.php owns the broader session lifecycle and is left untouched.
 */
final class AuthCsrfTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Csrf-Admin-2026!';

    private string $root;
    /** @var SlimApp<Container> */
    private SlimApp $app;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-auth-csrf-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $config = Config::forTests($this->root, $this->root . '/data');
        $this->installSetupToken($config);
        $this->app = (new App($config))->create();
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCrossSiteMeReturnsUserWithoutRotatingOrEchoingCsrf(): void
    {
        $login = $this->login();
        $cookie = $this->cookie($login);
        $token = (string) $this->json($login)['csrf_token'];

        $me = $this->request('GET', '/api/v2/auth/me', [], ['Sec-Fetch-Site' => ' Cross-SiTe '], $cookie);
        self::assertSame(200, $me->getStatusCode(), (string) $me->getBody());
        $body = $this->json($me);
        self::assertSame('admin', $body['user']['username']);
        self::assertArrayNotHasKey('csrf_token', $body);
        self::assertStringNotContainsString('csrf_token', (string) $me->getBody());

        // The token from login is still the stored hash: a mutation succeeds.
        $logout = $this->request('POST', '/api/v2/auth/logout', [], ['X-CSRF-Token' => $token], $cookie);
        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());
    }

    /**
     * @return iterable<string, array{0: array<string, string|list<string>>}>
     */
    public static function rotatingFetchSiteProvider(): iterable
    {
        yield 'absent' => [[]];
        yield 'same-origin' => [['Sec-Fetch-Site' => 'same-origin']];
        yield 'same-site' => [['Sec-Fetch-Site' => ' same-site ']];
        yield 'none (reload)' => [['Sec-Fetch-Site' => 'none']];
        yield 'empty' => [['Sec-Fetch-Site' => '']];
        yield 'not exactly cross-site' => [['Sec-Fetch-Site' => 'cross-site, same-origin']];
        yield 'multiple header lines' => [['Sec-Fetch-Site' => ['cross-site', 'same-origin']]];
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    #[DataProvider('rotatingFetchSiteProvider')]
    public function testOtherFetchSitesKeepRotatingCsrf(array $headers): void
    {
        $login = $this->login();
        $cookie = $this->cookie($login);
        $token = (string) $this->json($login)['csrf_token'];

        $me = $this->request('GET', '/api/v2/auth/me', [], $headers, $cookie);
        self::assertSame(200, $me->getStatusCode(), (string) $me->getBody());
        $body = $this->json($me);
        self::assertSame('admin', $body['user']['username']);
        self::assertArrayHasKey('csrf_token', $body);
        $rotated = (string) $body['csrf_token'];
        self::assertNotSame($token, $rotated);

        // The pre-rotation token no longer authorizes a mutation.
        $stale = $this->request('POST', '/api/v2/auth/logout', [], ['X-CSRF-Token' => $token], $cookie);
        self::assertSame(403, $stale->getStatusCode(), (string) $stale->getBody());

        // The response token does authorize it.
        $logout = $this->request('POST', '/api/v2/auth/logout', [], ['X-CSRF-Token' => $rotated], $cookie);
        self::assertSame(200, $logout->getStatusCode(), (string) $logout->getBody());
    }

    private function login(): ResponseInterface
    {
        return $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'email' => 'admin@example.test',
            'setup_token' => $this->setupToken(),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string|list<string>> $headers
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
            $request = $request->withCookieParams([
                Config::COOKIE_NAME => $cookie,
                V1Session::LEGACY_COOKIE => $cookie,
            ]);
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
        $header = $response->getHeaderLine('Set-Cookie');
        if (preg_match('/' . preg_quote(Config::COOKIE_NAME, '/') . '=([^;]+)/', $header, $matches) !== 1) {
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
