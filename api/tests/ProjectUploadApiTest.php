<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;
use TeraLab\Api\Tests\Support\SetupToken;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ProjectUploadApiTest extends TestCase
{
    use SetupToken;
    use StaticAssets;

    private const PASSWORD = 'Teralab-Admin-2026!';

    private string $root;
    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;
    private Config $config;
    private string $cookie = '';
    private string $csrf = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-project-api-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['vpcs', 'iol'] as $id) {
            file_put_contents(
                $this->config->templatesDir . '/' . $id . '.yaml',
                (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'),
            );
        }
        $this->installSetupToken($this->config);
        $agent = new AgentClient($this->config, static function (string $method, string $path, array $payload): array {
            if ($path === '/v1/system/status') {
                return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":[]}}'];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
            }

            return [200, '{"ok":true,"result":{}}'];
        });
        $this->app = (new App($this->config, $agent))->create();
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

    public function testUploadSessionLifecycleAndInspectionWaitsForComplete(): void
    {
        $create = $this->request('POST', '/api/v2/project-uploads');
        self::assertSame(201, $create->getStatusCode(), (string) $create->getBody());
        $session = $this->json($create)['data'];
        $id = (string) $session['id'];
        self::assertFalse($session['completed']);
        self::assertArrayHasKey('limits', $session);
        self::assertArrayHasKey('expiresAt', $session);

        $yaml = "kind: Lab\nname: [broken\n";
        $put = $this->putFile($id, 'lab.yaml', $yaml, hash('sha256', $yaml));
        self::assertSame(200, $put->getStatusCode(), (string) $put->getBody());
        self::assertSame('lab.yaml', $this->json($put)['data']['path']);

        // Idempotent retry, then conflict without changing content.
        $retry = $this->putFile($id, 'lab.yaml', $yaml, hash('sha256', $yaml));
        self::assertSame(200, $retry->getStatusCode());
        self::assertTrue($this->json($retry)['data']['idempotent']);
        $conflict = $this->putFile($id, 'lab.yaml', "different\n", hash('sha256', "different\n"));
        self::assertSame(409, $conflict->getStatusCode());
        // Traversal/archive/hash failures.
        self::assertSame(422, $this->putFile($id, '../escape.yaml', 'x')->getStatusCode());
        self::assertSame(422, $this->putFile($id, 'archive.zip', 'text')->getStatusCode());
        self::assertSame(422, $this->putFile($id, 'bad.yaml', "PK\x03\x04data")->getStatusCode());
        self::assertSame(422, $this->putFile($id, 'hash.yaml', 'x', str_repeat('0', 64))->getStatusCode());

        // Inspection does not validate and shows no candidates before complete.
        $inspect = $this->request('GET', '/api/v2/project-uploads/' . $id);
        self::assertSame(200, $inspect->getStatusCode(), (string) $inspect->getBody());
        $data = $this->json($inspect)['data'];
        self::assertFalse($data['completed']);
        self::assertSame(1, $data['file_count']);
        self::assertSame([], $data['rootCandidates']);

        // An incomplete upload cannot be planned or imported.
        $planIncomplete = $this->request('POST', '/api/v2/projects/plan', ['uploadId' => $id]);
        self::assertSame(409, $planIncomplete->getStatusCode(), (string) $planIncomplete->getBody());
        $importIncomplete = $this->request('POST', '/api/v2/labs/import', ['uploadId' => $id]);
        self::assertSame(409, $importIncomplete->getStatusCode(), (string) $importIncomplete->getBody());

        $complete = $this->request('POST', '/api/v2/project-uploads/' . $id . '/complete');
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        $completed = $this->json($complete)['data'];
        self::assertTrue($completed['completed']);
        self::assertTrue($completed['frozen']);
        self::assertSame(['lab.yaml'], $completed['rootCandidates']);
        $again = $this->request('POST', '/api/v2/project-uploads/' . $id . '/complete');
        self::assertSame(200, $again->getStatusCode());
        self::assertSame($completed['manifest_hash'], $this->json($again)['data']['manifest_hash']);

        // Frozen sessions reject mutation; plan may be repeated and does not consume.
        self::assertSame(409, $this->putFile($id, 'other.yaml', 'x')->getStatusCode());
        $firstPlan = $this->request('POST', '/api/v2/projects/plan', ['uploadId' => $id]);
        self::assertSame(200, $firstPlan->getStatusCode(), (string) $firstPlan->getBody());
        self::assertFalse($this->json($firstPlan)['data']['valid']);
        self::assertSame('invalid_yaml', $this->json($firstPlan)['data']['diagnostics'][0]['code']);
        $secondPlan = $this->request('POST', '/api/v2/projects/plan', ['uploadId' => $id]);
        self::assertSame(200, $secondPlan->getStatusCode());

        $abort = $this->request('DELETE', '/api/v2/project-uploads/' . $id);
        self::assertSame(200, $abort->getStatusCode(), (string) $abort->getBody());
        self::assertSame(404, $this->request('GET', '/api/v2/project-uploads/' . $id)->getStatusCode());
    }

    public function testExpiredUploadIsRejectedAndCleanedUp(): void
    {
        $id = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        $this->putFile($id, 'lab.yaml', "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology: {source: ./t.yaml}\n");
        $sessionFile = $this->config->projectStagingDir . '/' . $id . '/session.json';
        $session = json_decode((string) file_get_contents($sessionFile), true, 512, JSON_THROW_ON_ERROR);
        $session['expires_at'] = time() - 1;
        file_put_contents($sessionFile, json_encode($session, JSON_THROW_ON_ERROR));
        self::assertSame(410, $this->request('GET', '/api/v2/project-uploads/' . $id)->getStatusCode());
        self::assertDirectoryDoesNotExist($this->config->projectStagingDir . '/' . $id);
        self::assertSame(404, $this->request('POST', '/api/v2/projects/plan', ['uploadId' => $id])->getStatusCode());
    }

    public function testUploadSessionsAreOwnerBoundAndDetectAmbiguousRoots(): void
    {
        $session = $this->json($this->request('POST', '/api/v2/project-uploads'))['data'];
        $id = (string) $session['id'];
        $files = $this->project('v1');
        foreach ($files as $path => $contents) {
            $response = $this->putFile($id, $path, $contents);
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        }
        $edit = $this->request('POST', '/api/v2/users', [
            'username' => 'editor2',
            'role' => 'editor',
            'password' => 'Editor-Password-2026!',
        ]);
        self::assertSame(201, $edit->getStatusCode(), (string) $edit->getBody());
        $login = $this->request('POST', '/api/v2/auth/login', [
            'username' => 'editor2',
            'password' => 'Editor-Password-2026!',
        ], [], '');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $otherCookie = $this->cookie($login);
        $otherCsrf = (string) $this->json($login)['csrf_token'];

        // Foreign user is rejected on inspect, upload, complete, abort and plan.
        self::assertSame(403, $this->request('GET', '/api/v2/project-uploads/' . $id, [], [], $otherCookie)->getStatusCode());
        self::assertSame(403, $this->putFile($id, 'foreign.yaml', 'x', null, $otherCookie, $otherCsrf)->getStatusCode());
        self::assertSame(403, $this->request('POST', '/api/v2/project-uploads/' . $id . '/complete', [], [], $otherCookie, $otherCsrf)->getStatusCode());
        self::assertSame(403, $this->request('DELETE', '/api/v2/project-uploads/' . $id, [], [], $otherCookie, $otherCsrf)->getStatusCode());
        self::assertSame(403, $this->request('POST', '/api/v2/projects/plan', ['uploadId' => $id], [], $otherCookie, $otherCsrf)->getStatusCode());

        $complete = $this->request('POST', '/api/v2/project-uploads/' . $id . '/complete');
        self::assertSame(200, $complete->getStatusCode());
        self::assertSame(['lab.yaml'], $this->json($complete)['data']['rootCandidates']);
        $validPlan = $this->request('POST', '/api/v2/projects/plan', [
            'uploadId' => $id,
            'root' => 'lab.yaml',
        ]);
        self::assertSame(200, $validPlan->getStatusCode(), (string) $validPlan->getBody());
        self::assertTrue($this->json($validPlan)['data']['valid']);
        self::assertSame('Lab', $this->json($validPlan)['data']['composition']['kind']);

        // Two Lab candidates require a root chooser / explicit root.
        $twoLabs = $this->json($this->request('POST', '/api/v2/project-uploads'))['data'];
        $twoId = (string) $twoLabs['id'];
        foreach ([
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: a, name: A}\ntopology: {source: ./t.yaml}\n",
            'b.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: b, name: B}\ntopology: {source: ./t.yaml}\n",
            't.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: R1, template: vpcs}\n",
        ] as $path => $contents) {
            $this->putFile($twoId, $path, $contents);
        }
        $completeTwo = $this->json($this->request('POST', '/api/v2/project-uploads/' . $twoId . '/complete'))['data'];
        self::assertSame(['a.yaml', 'b.yaml'], $completeTwo['rootCandidates']);
        $ambiguous = $this->request('POST', '/api/v2/projects/plan', ['uploadId' => $twoId]);
        self::assertSame(200, $ambiguous->getStatusCode());
        self::assertFalse($this->json($ambiguous)['data']['valid']);
        self::assertSame('root_ambiguous', $this->json($ambiguous)['data']['diagnostics'][0]['code']);
        $chosen = $this->request('POST', '/api/v2/projects/plan', [
            'uploadId' => $twoId,
            'root' => 'b.yaml',
        ]);
        self::assertSame(200, $chosen->getStatusCode(), (string) $chosen->getBody());
        self::assertTrue($this->json($chosen)['data']['valid']);
        self::assertSame('b', $this->json($chosen)['data']['summary']['id']);
    }

    public function testUploadImportApplyConsumeAndSavedRevisionHooks(): void
    {
        $session = $this->json($this->request('POST', '/api/v2/project-uploads'))['data'];
        $uploadId = (string) $session['id'];
        foreach ($this->project('v1') as $path => $contents) {
            $this->putFile($uploadId, $path, $contents);
        }
        $this->request('POST', '/api/v2/project-uploads/' . $uploadId . '/complete');

        $import = $this->request('POST', '/api/v2/labs/import', ['uploadId' => $uploadId]);
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $lab = $this->json($import)['data'];
        $labId = (string) $lab['id'];
        // Consumed upload cannot be replayed.
        self::assertSame(404, $this->request('GET', '/api/v2/project-uploads/' . $uploadId)->getStatusCode());
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(1, $show['extensions']['compose']['project_revision']);
        $store = new ProjectWorkingCopyStore($this->config);
        self::assertNotNull($store->manifest($labId));

        // Create a second upload (v2) and apply it to the stopped lab.
        $upload2 = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        foreach ($this->project('v2') as $path => $contents) {
            $this->putFile($upload2, $path, $contents);
        }
        $this->request('POST', '/api/v2/project-uploads/' . $upload2 . '/complete');
        $apply = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'uploadId' => $upload2,
            'revision' => 1,
        ]);
        self::assertSame(200, $apply->getStatusCode(), (string) $apply->getBody());
        self::assertSame(2, $this->json($apply)['data']['revision']);
        self::assertSame(404, $this->request('GET', '/api/v2/project-uploads/' . $upload2)->getStatusCode());
        self::assertSame(2, $store->manifest($labId)['projectRevision']);

        // Save a v3 draft directly in the working-copy store; plan and apply
        // through the saved-revision hooks.
        $store->replace($labId, ProjectSnapshot::fromMap($this->project('v3'), 'lab.yaml'), 'lab.yaml', 2);
        $plan = $this->request('POST', '/api/v2/projects/plan', [
            'labId' => $labId,
            'projectRevision' => 3,
        ]);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        self::assertTrue($this->json($plan)['data']['valid']);
        $applySaved = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 3,
            'revision' => 2,
        ]);
        self::assertSame(200, $applySaved->getStatusCode(), (string) $applySaved->getBody());
        self::assertSame(3, $this->json($applySaved)['data']['revision']);
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(3, $show['extensions']['compose']['project_revision']);
        self::assertSame(3, $store->manifest($labId)['projectRevision']);
        // Stale project revision and stale lab revision both conflict.
        self::assertSame(409, $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 2,
            'revision' => 3,
        ])->getStatusCode());
        self::assertSame(409, $this->request('POST', '/api/v2/projects/plan', [
            'labId' => $labId,
            'projectRevision' => 2,
        ])->getStatusCode());
    }

    /**
     * @return array<string, string>
     */
    private function project(string $version): array
    {
        $config = $version === 'v1' ? 'one' : ($version === 'v2' ? 'two' : 'three');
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

    private function putFile(
        string $id,
        string $path,
        string $contents,
        ?string $sha256 = null,
        ?string $cookie = null,
        ?string $csrf = null,
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest(
            'PUT',
            '/api/v2/project-uploads/' . $id . '/files?path=' . rawurlencode($path),
            ['REMOTE_ADDR' => '127.0.0.1'],
        )->withCookieParams([Config::COOKIE_NAME => $cookie ?? $this->cookie])
            ->withHeader('X-CSRF-Token', $csrf ?? $this->csrf)
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Length', (string) strlen($contents));
        if ($sha256 !== null && $sha256 !== '') {
            $request = $request->withHeader('X-Content-SHA256', $sha256);
        }
        $request = $request->withBody((new StreamFactory())->createStream($contents));

        return $this->app->handle($request);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function request(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        ?string $cookie = null,
        ?string $csrf = null,
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, ['REMOTE_ADDR' => '127.0.0.1']);
        $effectiveCookie = $cookie ?? $this->cookie;
        $effectiveCsrf = $csrf ?? $this->csrf;
        if ($effectiveCookie !== '') {
            $request = $request->withCookieParams([Config::COOKIE_NAME => $effectiveCookie]);
        }
        if ($effectiveCsrf !== '') {
            $request = $request->withHeader('X-CSRF-Token', $effectiveCsrf);
        }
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
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
