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
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

/**
 * ProjectController audit rows must record the trusted-proxy resolved client
 * address like the rest of the API.
 */
final class ProjectAuditIpTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Auth-Admin-2026!';

    private string $root;
    private Config $config;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private PDO $pdo;
    private string $cookie = '';
    private string $csrf = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-c5-project-ip-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests(
            $this->root,
            $this->root . '/data',
            ['10.0.0.0/8'],
        );
        copy(
            dirname(__DIR__) . '/templates/builtin/vpcs.yaml',
            $this->root . '/data/templates/vpcs.yaml',
        );
        $this->installSetupToken($this->config);
        $agent = new AgentClient($this->config, static function (string $method, string $path, array $payload): array {
            if ($path === '/v1/system/status') {
                return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":[]}}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });
        $this->app = (new App($this->config, $agent))->create();
        $this->pdo = (new Database($this->config))->pdo();
        $setup = $this->request('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->cookie = $this->cookie($setup);
        $this->csrf = (string) $this->json($setup)['csrf_token'];
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testProjectFileAndReplaceAuditsUseTrustedProxyAddress(): void
    {
        $label = $this->importComposed('v1');
        $labId = (string) $label['id'];

        $updated = str_replace('inline: "one"', 'inline: "one-proxy"', $this->project('v1')['devices/r1.yaml']);
        $save = $this->request(
            'PUT',
            '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'),
            ['content' => $updated, 'projectRevision' => 1],
            ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'],
        );
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertSame('198.51.100.7', $this->latestAuditIp('lab.project.file.save'));

        $uploadId = $this->uploadSnapshot('v2');
        $replace = $this->request(
            'POST',
            '/api/v2/labs/' . $labId . '/project/replace',
            ['uploadId' => $uploadId, 'projectRevision' => 2],
            ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.77'],
        );
        self::assertSame(200, $replace->getStatusCode(), (string) $replace->getBody());
        self::assertSame('198.51.100.77', $this->latestAuditIp('lab.project.replace'));

        // An untrusted direct peer cannot spoof the audit address.
        $untrusted = $this->request(
            'PUT',
            '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'),
            ['content' => $this->project('v2')['devices/r1.yaml'], 'projectRevision' => 3],
            ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.99'],
        );
        self::assertSame(200, $untrusted->getStatusCode(), (string) $untrusted->getBody());
        self::assertSame('203.0.113.9', $this->latestAuditIp('lab.project.file.save'));
    }

    private function latestAuditIp(string $action): string
    {
        $statement = $this->pdo->prepare(
            'SELECT ip FROM audit_log WHERE action = :action ORDER BY rowid DESC LIMIT 1'
        );
        $statement->execute([':action' => $action]);

        return (string) $statement->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function importComposed(string $version): array
    {
        $uploadId = $this->uploadSnapshot($version);
        $import = $this->request('POST', '/api/v2/labs/import', ['uploadId' => $uploadId]);
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());

        return $this->json($import)['data'];
    }

    private function uploadSnapshot(string $version): string
    {
        $uploadId = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        foreach ($this->project($version) as $path => $contents) {
            $response = $this->putFile($uploadId, $path, $contents);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        }
        self::assertSame(200, $this->request('POST', '/api/v2/project-uploads/' . $uploadId . '/complete')->getStatusCode());

        return $uploadId;
    }

    /**
     * @return array<string, string>
     */
    private function project(string $version): array
    {
        $config = $version === 'v1' ? 'one' : 'two';

        return [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata:
              id: api-project
              name: API Project
            topology:
              source: ./topologies/root.yaml
            YAML,
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: root}
            devices:
              - id: R1
                source: ../devices/r1.yaml
            YAML,
            'devices/r1.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1, name: R1}\ntemplate: vpcs\nconfig:\n  startup:\n    - inline: \"{$config}\"\n",
        ];
    }

    private function putFile(string $id, string $path, string $contents): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest(
            'PUT',
            '/api/v2/project-uploads/' . $id . '/files?path=' . rawurlencode($path),
            ['REMOTE_ADDR' => '127.0.0.1'],
        )->withCookieParams([Config::COOKIE_NAME => $this->cookie])
            ->withHeader('X-CSRF-Token', $this->csrf)
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', (string) strlen($contents))
            ->withBody((new StreamFactory())->createStream($contents));

        return $this->app->handle($request);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $server
     * @return ResponseInterface
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $server = ['REMOTE_ADDR' => '127.0.0.1'],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server);
        if ($this->cookie !== '') {
            $request = $request->withCookieParams([Config::COOKIE_NAME => $this->cookie]);
        }
        if ($this->csrf !== '') {
            $request = $request->withHeader('X-CSRF-Token', $this->csrf);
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
