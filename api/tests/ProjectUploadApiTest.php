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
use TeraLab\Api\Labs\Compose\ProjectUploadStore;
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
    private string $nodeState = 'stopped';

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
        $agent = new AgentClient($this->config, function (string $method, string $path, array $payload): array {
            if ($path === '/v1/system/status') {
                return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":[]}}'];
            }
            if (str_starts_with($path, '/v1/node.status')) {
                return [200, json_encode([
                    'ok' => true,
                    'result' => ['state' => $this->nodeState, 'ready' => $this->nodeState === 'running'],
                ], JSON_THROW_ON_ERROR)];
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

    public function testNumericOnlyProjectPathsPlanFromFilesMapAndUpload(): void
    {
        $lab = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: numeric-path, name: Numeric Path}\n"
            . "topology: {source: ./root.yaml}\n";
        $root = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: numeric-root}\n"
            . "devices:\n  - id: D\n    template: vpcs\n    config:\n      startup:\n"
            . "        - source: ./123\n";
        $files = ['lab.yaml' => $lab, 'root.yaml' => $root, 123 => "hostname numeric\n"];

        $direct = $this->request('POST', '/api/v2/projects/plan', [
            'files' => $files,
            'root' => 'lab.yaml',
            'includeResolved' => true,
        ]);
        self::assertSame(200, $direct->getStatusCode(), (string) $direct->getBody());
        self::assertTrue($this->json($direct)['data']['valid']);
        self::assertStringContainsString('hostname numeric', (string) $this->json($direct)['data']['resolved']['payload']['nodes'][0]['config']);

        $session = $this->json($this->request('POST', '/api/v2/project-uploads'))['data'];
        $id = (string) $session['id'];
        foreach ($files as $path => $contents) {
            $response = $this->putFile($id, (string) $path, (string) $contents);
            self::assertSame(200, $response->getStatusCode(), (string) $path . ' ' . (string) $response->getBody());
        }
        $complete = $this->request('POST', '/api/v2/project-uploads/' . $id . '/complete');
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        self::assertSame(['lab.yaml'], $this->json($complete)['data']['rootCandidates']);
        $plan = $this->request('POST', '/api/v2/projects/plan', [
            'uploadId' => $id,
            'root' => 'lab.yaml',
            'includeResolved' => true,
        ]);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        self::assertTrue($this->json($plan)['data']['valid']);
        self::assertStringContainsString('hostname numeric', (string) $this->json($plan)['data']['resolved']['payload']['nodes'][0]['config']);
    }

    public function testSequentialNumericProjectFilesObjectPlansAndRejectsListInput(): void
    {
        $lab = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: zero-project, name: Zero Project}\n"
            . "topology: {source: ./1}\n";
        $topology = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: zero-root}\n"
            . "devices:\n  - id: D\n    template: vpcs\n    config:\n      startup:\n"
            . "        - source: ./2\n";
        $config = "hostname zero\n";
        $rawObject = json_encode([
            'files' => (object) [0 => $lab, 1 => $topology, 2 => $config],
            'root' => '0',
            'includeResolved' => true,
        ], JSON_THROW_ON_ERROR);
        $planResponse = $this->rawJsonRequest('POST', '/api/v2/projects/plan', $rawObject);
        self::assertSame(200, $planResponse->getStatusCode(), (string) $planResponse->getBody());
        $plan = $this->json($planResponse);
        self::assertTrue($plan['data']['valid']);
        self::assertStringContainsString('hostname zero', (string) $plan['data']['resolved']['payload']['nodes'][0]['config']);
        self::assertSame(['0', '1', '2'], array_column($plan['data']['manifest'], 'path'));

        $rawList = json_encode([
            'files' => [$lab, $topology, $config],
            'root' => '0',
        ], JSON_THROW_ON_ERROR);
        $listResponse = $this->rawJsonRequest('POST', '/api/v2/projects/plan', $rawList);
        self::assertSame(422, $listResponse->getStatusCode(), (string) $listResponse->getBody());
        self::assertStringContainsString('mapping', strtolower((string) $this->json($listResponse)['message']));

        $plain = $this->request('POST', '/api/v2/labs', ['name' => 'Apply List Guard']);
        self::assertSame(201, $plain->getStatusCode(), (string) $plain->getBody());
        $plainId = (string) $this->json($plain)['data']['id'];
        $applyList = $this->rawJsonRequest(
            'POST',
            '/api/v2/labs/' . $plainId . '/apply',
            json_encode(['files' => [$lab, $topology, $config], 'root' => '0'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(422, $applyList->getStatusCode(), (string) $applyList->getBody());
        self::assertStringContainsString('mapping', strtolower((string) $this->json($applyList)['message']));

        $applyObject = $this->rawJsonRequest(
            'POST',
            '/api/v2/labs/' . $plainId . '/apply',
            json_encode([
                'files' => (object) [0 => $lab, 1 => $topology, 2 => $config],
                'root' => '0',
            ], JSON_THROW_ON_ERROR),
        );
        self::assertSame(200, $applyObject->getStatusCode(), (string) $applyObject->getBody());
        $project = $this->request('GET', '/api/v2/labs/' . $plainId . '/project');
        self::assertSame(200, $project->getStatusCode(), (string) $project->getBody());
        self::assertSame('0', $this->json($project)['data']['root']);
        self::assertSame(['0', '1', '2'], array_column($this->json($project)['data']['files'], 'path'));
    }

    public function testSequentialNumericProjectPathsUploadImportProjectSaveApplyAndReload(): void
    {
        $lab = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: zero-project, name: Zero Project}\n"
            . "topology: {source: ./1}\n";
        $topology = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: zero-root}\n"
            . "devices:\n  - id: D\n    template: vpcs\n    config:\n      startup:\n"
            . "        - source: ./2\n";
        $config = "hostname zero\n";

        $id = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        self::assertSame(200, $this->putFile($id, '0', $lab)->getStatusCode());
        self::assertSame(200, $this->putFile($id, '1', $topology)->getStatusCode());
        self::assertSame(200, $this->putFile($id, '2', $config)->getStatusCode());
        self::assertSame(200, $this->request('POST', '/api/v2/project-uploads/' . $id . '/complete')->getStatusCode());

        $plan = $this->request('POST', '/api/v2/projects/plan', [
            'uploadId' => $id,
            'root' => '0',
            'includeResolved' => true,
        ]);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        self::assertTrue($this->json($plan)['data']['valid']);
        self::assertStringContainsString('hostname zero', (string) $this->json($plan)['data']['resolved']['payload']['nodes'][0]['config']);

        $import = $this->request('POST', '/api/v2/labs/import', ['uploadId' => $id, 'root' => '0']);
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $labId = (string) $this->json($import)['data']['id'];

        $summary = $this->request('GET', '/api/v2/labs/' . $labId . '/project');
        self::assertSame(200, $summary->getStatusCode(), (string) $summary->getBody());
        $project = $this->json($summary)['data'];
        self::assertSame('0', $project['root']);
        self::assertSame(['0', '1', '2'], array_column($project['files'], 'path'));

        $file0 = $this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('0'));
        self::assertSame(200, $file0->getStatusCode(), (string) $file0->getBody());
        self::assertSame($lab, $this->json($file0)['data']['content']);

        $editedRoot = $lab . "# numeric root edit\n";
        $saveZero = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('0'), [
            'content' => $editedRoot,
            'projectRevision' => 1,
        ]);
        self::assertSame(200, $saveZero->getStatusCode(), (string) $saveZero->getBody());
        self::assertSame(2, $this->json($saveZero)['data']['projectRevision']);

        $addThree = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('3'), [
            'content' => "extra\n",
            'projectRevision' => 2,
        ]);
        self::assertSame(200, $addThree->getStatusCode(), (string) $addThree->getBody());
        self::assertSame(['0', '1', '2', '3'], array_column($this->json($addThree)['data']['files'], 'path'));

        $apply = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 3,
            'revision' => 1,
        ]);
        self::assertSame(200, $apply->getStatusCode(), (string) $apply->getBody());
        $applied = $this->json($apply)['data'];
        self::assertSame(2, $applied['revision']);

        $after = $this->request('GET', '/api/v2/labs/' . $labId . '/project');
        self::assertSame(200, $after->getStatusCode(), (string) $after->getBody());
        self::assertSame(['0', '1', '2', '3'], array_column($this->json($after)['data']['files'], 'path'));
        $savedRoot = $this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('0'));
        self::assertSame($editedRoot, $this->json($savedRoot)['data']['content']);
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
        $listed = null;
        foreach ($this->json($this->request('GET', '/api/v2/labs'))['data'] as $row) {
            if ((string) $row['id'] === $labId) {
                $listed = $row;
                break;
            }
        }
        self::assertIsArray($listed);
        self::assertSame('composed', $listed['yaml_kind']);
        self::assertTrue($listed['composed']);
        self::assertArrayNotHasKey('extensions', $listed);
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

    public function testStoredProjectEndpointsReadEditConflictAndNoCompile(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];

        $summary = $this->request('GET', '/api/v2/labs/' . $labId . '/project');
        self::assertSame(200, $summary->getStatusCode(), (string) $summary->getBody());
        $project = $this->json($summary)['data'];
        self::assertSame('lab.yaml', $project['root']);
        self::assertSame(1, $project['projectRevision']);
        self::assertSame(1, $project['applied']['project_revision']);
        self::assertSame(1, $project['applied']['lab_revision']);
        self::assertSame('current', $project['staleness']['state']);
        self::assertCount(3, $project['files']);
        self::assertNotEmpty($project['fileTree']);
        self::assertTrue($project['canEdit']);

        $file = $this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'));
        self::assertSame(200, $file->getStatusCode(), (string) $file->getBody());
        $fileData = $this->json($file)['data'];
        self::assertStringContainsString('inline: "one"', (string) $fileData['content']);
        self::assertSame(hash('sha256', (string) $fileData['content']), $fileData['sha256']);
        self::assertSame(1, $fileData['projectRevision']);

        $beforeLab = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(1, $beforeLab['revision']);
        self::assertSame('one', $beforeLab['node_list'][0]['config'] ?? $beforeLab['nodes'][0]['config'] ?? 'one');

        $devices = $this->project('v1')['devices/r1.yaml'];
        $updated = str_replace('inline: "one"', 'inline: "one-updated"', $devices);
        $save = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $updated,
            'projectRevision' => 1,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $saved = $this->json($save)['data'];
        self::assertSame(2, $saved['projectRevision']);
        self::assertSame('source_newer', $saved['staleness']['state']);
        self::assertSame('devices/r1.yaml', $saved['file']['path']);
        self::assertSame(hash('sha256', $updated), $saved['file']['sha256']);

        // Draft saves never compile or change the lab file.
        $afterLab = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame($beforeLab['revision'], $afterLab['revision']);
        self::assertSame($beforeLab['node_list'], $afterLab['node_list']);
        self::assertSame(1, $afterLab['extensions']['compose']['project_revision']);

        $stale = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $updated,
            'projectRevision' => 1,
        ]);
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        self::assertSame(2, $this->json($stale)['details']['projectRevision'] ?? null);

        self::assertSame(422, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $updated,
        ])->getStatusCode());
        self::assertSame(422, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('../escape.yaml'), [
            'content' => 'x',
            'projectRevision' => 2,
        ])->getStatusCode());

        $add = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('configs/note.cfg'), [
            'content' => "note\n",
            'projectRevision' => 2,
        ]);
        self::assertSame(200, $add->getStatusCode(), (string) $add->getBody());
        self::assertSame(3, $this->json($add)['data']['projectRevision']);
        $delete = $this->request('DELETE', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('configs/note.cfg'), [
            'projectRevision' => 3,
        ]);
        self::assertSame(200, $delete->getStatusCode(), (string) $delete->getBody());
        self::assertSame(4, $this->json($delete)['data']['projectRevision']);
        self::assertSame('configs/note.cfg', $this->json($delete)['data']['deleted']['path']);
        self::assertSame(409, $this->request('DELETE', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'projectRevision' => 3,
        ])->getStatusCode());
        self::assertSame(404, $this->request('DELETE', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('missing.cfg'), [
            'projectRevision' => 4,
        ])->getStatusCode());
        self::assertSame(404, $this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('missing.cfg'))->getStatusCode());
        self::assertSame(422, $this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('../x'))->getStatusCode());
        self::assertSame(422, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('archive.zip'), [
            'content' => 'x',
            'projectRevision' => 4,
        ])->getStatusCode());
        self::assertSame(422, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => 'x',
            'projectRevision' => 4,
            'bogus' => true,
        ])->getStatusCode());
        // Raw octet-stream save with header revision rejects invalid UTF-8.
        $raw = (new ServerRequestFactory())->createServerRequest(
            'PUT',
            '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('bad.txt'),
            ['REMOTE_ADDR' => '127.0.0.1'],
        )->withCookieParams([Config::COOKIE_NAME => $this->cookie])
            ->withHeader('X-CSRF-Token', $this->csrf)
            ->withHeader('X-Project-Revision', '4')
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withBody((new StreamFactory())->createStream("\xff\xfe"));
        self::assertSame(422, $this->app->handle($raw)->getStatusCode());
        self::assertSame(4, $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project'))['data']['projectRevision']);

        // Missing projectRevision/CSRF are rejected without advancing.
        self::assertSame(422, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $updated,
        ])->getStatusCode());
        self::assertSame(403, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $updated,
            'projectRevision' => 4,
        ], [], $this->cookie, '')->getStatusCode());

        // Non-composed labs have no stored project or composition.
        $plain = $this->request('POST', '/api/v2/labs', ['name' => 'Plain Lab']);
        self::assertSame(201, $plain->getStatusCode(), (string) $plain->getBody());
        $plainId = (string) $this->json($plain)['data']['id'];
        self::assertSame(404, $this->request('GET', '/api/v2/labs/' . $plainId . '/project')->getStatusCode());
        self::assertSame(404, $this->request('GET', '/api/v2/labs/' . $plainId . '/composition')->getStatusCode());
    }

    public function testStoredProjectViewerReadOnlyAndRolePermissions(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];

        self::assertSame(201, $this->request('POST', '/api/v2/users', [
            'username' => 'project-viewer',
            'role' => 'user',
            'password' => 'Viewer-Password-2026!',
        ])->getStatusCode());
        self::assertSame(201, $this->request('POST', '/api/v2/users', [
            'username' => 'project-editor',
            'role' => 'editor',
            'password' => 'Editor-Password-2026!',
        ])->getStatusCode());
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $labId . '/permissions', [
            'username' => 'project-viewer',
            'role' => 'user',
        ])->getStatusCode());
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $labId . '/permissions', [
            'username' => 'project-editor',
            'role' => 'editor',
        ])->getStatusCode());

        [$viewerCookie, $viewerCsrf] = $this->login('project-viewer', 'Viewer-Password-2026!');
        [$editorCookie, $editorCsrf] = $this->login('project-editor', 'Editor-Password-2026!');

        $viewerProject = $this->request('GET', '/api/v2/labs/' . $labId . '/project', [], [], $viewerCookie);
        self::assertSame(200, $viewerProject->getStatusCode(), (string) $viewerProject->getBody());
        self::assertFalse($this->json($viewerProject)['data']['canEdit']);
        self::assertSame('user', $this->json($viewerProject)['data']['permissions']['role']);
        $viewerFile = $this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('lab.yaml'), [], [], $viewerCookie);
        self::assertSame(200, $viewerFile->getStatusCode(), (string) $viewerFile->getBody());
        $viewerComposition = $this->request('GET', '/api/v2/labs/' . $labId . '/composition', [], [], $viewerCookie);
        self::assertSame(200, $viewerComposition->getStatusCode());
        $viewerCompositionData = $this->json($viewerComposition)['data'];
        self::assertFalse($viewerCompositionData['project']['canEdit']);
        self::assertSame('user', $viewerCompositionData['project']['permissions']['role']);

        // Viewers cannot mutate files, replace, or run editor plan operations.
        self::assertSame(403, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('lab.yaml'), [
            'content' => 'x',
            'projectRevision' => 1,
        ], [], $viewerCookie, $viewerCsrf)->getStatusCode());
        self::assertSame(403, $this->request('DELETE', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('lab.yaml'), [
            'projectRevision' => 1,
        ], [], $viewerCookie, $viewerCsrf)->getStatusCode());
        self::assertSame(403, $this->request('POST', '/api/v2/labs/' . $labId . '/project/replace', [
            'uploadId' => str_repeat('a', 32),
            'projectRevision' => 1,
        ], [], $viewerCookie, $viewerCsrf)->getStatusCode());
        self::assertSame(403, $this->request('POST', '/api/v2/projects/plan', [
            'labId' => $labId,
            'projectRevision' => 1,
        ], [], $viewerCookie, $viewerCsrf)->getStatusCode());

        // A granted editor can save with CSRF; missing CSRF is rejected.
        $content = $this->project('v1')['devices/r1.yaml'];
        self::assertSame(403, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $content,
            'projectRevision' => 1,
        ], [], $editorCookie, '')->getStatusCode());
        $editorSave = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $content,
            'projectRevision' => 1,
        ], [], $editorCookie, $editorCsrf);
        self::assertSame(200, $editorSave->getStatusCode(), (string) $editorSave->getBody());
        self::assertSame(2, $this->json($editorSave)['data']['projectRevision']);
        self::assertTrue($this->json($editorSave)['data']['canEdit']);

        // A global editor without a permission row is denied.
        self::assertSame(201, $this->request('POST', '/api/v2/users', [
            'username' => 'project-outsider',
            'role' => 'editor',
            'password' => 'Outsider-Password-2026!',
        ])->getStatusCode());
        [$outCookie, $outCsrf] = $this->login('project-outsider', 'Outsider-Password-2026!');
        self::assertSame(403, $this->request('GET', '/api/v2/labs/' . $labId . '/project', [], [], $outCookie)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/v2/labs/' . $labId . '/composition', [], [], $outCookie)->getStatusCode());
        self::assertSame(403, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $content,
            'projectRevision' => 2,
        ], [], $outCookie, $outCsrf)->getStatusCode());
    }

    public function testCompositionStalenessStatesAndSnapshotRestoreKeepsSource(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];

        $composition = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/composition'))['data'];
        self::assertSame(1, $composition['schemaVersion']);
        self::assertSame('Lab', $composition['kind']);
        self::assertSame('api-project', $composition['definition_id']);
        self::assertIsArray($composition['applied_manifest']);
        self::assertIsArray($composition['instance_tree']);
        self::assertArrayHasKey('id', $composition['instance_tree']);
        self::assertIsArray($composition['node_ids']);
        self::assertNotEmpty($composition['node_ids']);
        self::assertIsArray($composition['allocations']);
        self::assertSame(1, $composition['project_revision']);
        self::assertSame($composition['project_hash'], $composition['project']['projectHash']);
        self::assertSame(1, $composition['applied']['lab_revision']);
        self::assertSame('current', $composition['staleness']['state']);
        self::assertTrue($composition['project']['canEdit']);
        self::assertSame('admin', $composition['project']['permissions']['role']);

        // Draft edit makes only the source newer.
        $content = $this->project('v1')['devices/r1.yaml'];
        $edited = str_replace('inline: "one"', 'inline: "one-draft"', $content);
        $save = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $edited,
            'projectRevision' => 1,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $afterSource = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/composition'))['data'];
        self::assertSame('source_newer', $afterSource['staleness']['state']);
        self::assertTrue($afterSource['staleness']['sourceNewer']);
        self::assertFalse($afterSource['staleness']['canvasNewer']);

        // Snapshot restore advances the canvas; source stays stale but unchanged.
        $snapshot = $this->json($this->request('POST', '/api/v2/labs/' . $labId . '/snapshots', ['name' => 'base']))['data'];
        $restore = $this->request('POST', '/api/v2/labs/' . $labId . '/snapshots/' . $snapshot['id'] . '/restore');
        self::assertSame(200, $restore->getStatusCode(), (string) $restore->getBody());
        self::assertSame(2, $this->json($restore)['data']['revision']);
        $afterRestore = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/composition'))['data'];
        self::assertSame('both', $afterRestore['staleness']['state']);
        self::assertTrue($afterRestore['staleness']['sourceNewer']);
        self::assertTrue($afterRestore['staleness']['canvasNewer']);
        self::assertSame(1, $afterRestore['project_revision']);
        self::assertSame(2, $afterRestore['project']['projectRevision']);
        $storedFile = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml')))['data'];
        self::assertSame($edited, $storedFile['content']);
        self::assertSame(2, $storedFile['projectRevision']);

        // Canvas-only staleness: restoring a snapshot with an unchanged source.
        $labB = $this->importComposed('v1');
        $labBId = (string) $labB['id'];
        $snapshotB = $this->json($this->request('POST', '/api/v2/labs/' . $labBId . '/snapshots', ['name' => 'base-b']))['data'];
        self::assertSame(200, $this->request('POST', '/api/v2/labs/' . $labBId . '/snapshots/' . $snapshotB['id'] . '/restore')->getStatusCode());
        $canvasOnly = $this->json($this->request('GET', '/api/v2/labs/' . $labBId . '/composition'))['data'];
        self::assertSame('canvas_newer', $canvasOnly['staleness']['state']);
        self::assertFalse($canvasOnly['staleness']['sourceNewer']);
        self::assertTrue($canvasOnly['staleness']['canvasNewer']);
        self::assertSame(1, $canvasOnly['project_revision']);
        $storedB = $this->json($this->request('GET', '/api/v2/labs/' . $labBId . '/project/files?path=' . rawurlencode('devices/r1.yaml')))['data'];
        self::assertSame($this->project('v1')['devices/r1.yaml'], $storedB['content']);
        self::assertSame(1, $storedB['projectRevision']);
    }

    public function testRunningLabDraftEditingAllowedButSavedApplyBlocked(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];
        $this->nodeState = 'running';

        $edited = str_replace('inline: "one"', 'inline: "one-running-draft"', $this->project('v1')['devices/r1.yaml']);
        $save = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $edited,
            'projectRevision' => 1,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertSame(2, $this->json($save)['data']['projectRevision']);

        $plan = $this->request('POST', '/api/v2/projects/plan', [
            'labId' => $labId,
            'projectRevision' => 2,
        ]);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        self::assertTrue($this->json($plan)['data']['valid']);

        $blocked = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 2,
            'revision' => 1,
        ]);
        self::assertSame(409, $blocked->getStatusCode(), (string) $blocked->getBody());
        self::assertStringContainsString('Stop and wipe', (string) $this->json($blocked)['message']);
        self::assertSame(2, $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project'))['data']['projectRevision']);
        $stillOld = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(1, $stillOld['revision']);
        self::assertSame('one', (string) $stillOld['node_list'][0]['config']);

        $this->nodeState = 'stopped';
        $applied = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 2,
            'revision' => 1,
        ]);
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        self::assertSame(2, $this->json($applied)['data']['revision']);
        $after = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(2, $after['extensions']['compose']['project_revision']);
        self::assertStringContainsString('one-running-draft', (string) $after['node_list'][0]['config']);
    }

    public function testProjectReplaceAdvancesRevisionOnceAndConsumesUpload(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];
        // Existing draft at revision 2.
        $save = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $this->project('v1')['devices/r1.yaml'],
            'projectRevision' => 1,
        ]);
        self::assertSame(2, $this->json($save)['data']['projectRevision']);

        $uploadId = $this->uploadSnapshot('v2');
        $replace = $this->request('POST', '/api/v2/labs/' . $labId . '/project/replace', [
            'uploadId' => $uploadId,
            'projectRevision' => 2,
        ]);
        self::assertSame(200, $replace->getStatusCode(), (string) $replace->getBody());
        $replaced = $this->json($replace)['data'];
        self::assertSame(3, $replaced['projectRevision']);
        self::assertSame('lab.yaml', $replaced['root']);
        self::assertSame('source_newer', $replaced['staleness']['state']);
        $stored = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml')))['data'];
        self::assertStringContainsString('inline: "two"', (string) $stored['content']);
        self::assertSame(3, $stored['projectRevision']);
        self::assertSame(404, $this->request('GET', '/api/v2/project-uploads/' . $uploadId)->getStatusCode());

        // Replace never compiles: the lab revision/config are unchanged.
        $labAfter = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(1, $labAfter['revision']);
        self::assertSame('one', (string) $labAfter['node_list'][0]['config']);

        // Stale projectRevision conflicts before consuming the upload.
        $upload2 = $this->uploadSnapshot('v3');
        $stale = $this->request('POST', '/api/v2/labs/' . $labId . '/project/replace', [
            'uploadId' => $upload2,
            'projectRevision' => 2,
        ]);
        self::assertSame(409, $stale->getStatusCode(), (string) $stale->getBody());
        self::assertSame(3, $this->json($stale)['details']['projectRevision'] ?? null);
        self::assertSame(200, $this->request('GET', '/api/v2/project-uploads/' . $upload2)->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/v2/labs/' . $labId . '/project/replace', [
            'uploadId' => $upload2,
            'projectRevision' => 3,
            'root' => 'missing.yaml',
        ])->getStatusCode());
        $this->request('DELETE', '/api/v2/project-uploads/' . $upload2);
    }

    public function testResolvedExportContractAndRejectedAsAuthoredSource(): void
    {
        $files = $this->project('v1');
        $withResolved = $this->request('POST', '/api/v2/projects/plan', [
            'files' => $files,
            'root' => 'lab.yaml',
            'includeResolved' => true,
        ]);
        self::assertSame(200, $withResolved->getStatusCode(), (string) $withResolved->getBody());
        $data = $this->json($withResolved)['data'];
        self::assertTrue($data['valid']);
        self::assertArrayNotHasKey('resolved', $this->json($this->request('POST', '/api/v2/projects/plan', [
            'files' => $files,
            'root' => 'lab.yaml',
        ]))['data']);
        $resolved = $data['resolved'];
        self::assertSame('Lab', $resolved['kind']);
        self::assertTrue($resolved['resolved']);
        self::assertSame('teralab-resolved-v1', $resolved['format']);
        self::assertIsString($resolved['yaml']);
        self::assertArrayHasKey('instance_tree', $resolved);
        self::assertArrayHasKey('manifest', $resolved);
        self::assertArrayHasKey('allocations', $resolved);
        self::assertArrayHasKey('node_ids', $resolved);

        $parsed = \Symfony\Component\Yaml\Yaml::parse($resolved['yaml']);
        self::assertIsArray($parsed);
        self::assertSame('ResolvedPlan', $parsed['kind']);
        self::assertTrue($parsed['resolved']);
        self::assertSame('teralab-resolved-v1', $parsed['format']);
        self::assertSame($resolved['payload']['nodes'], $parsed['payload']['nodes']);
        self::assertSame($resolved['instance_tree'], $parsed['instance_tree']);
        self::assertStringContainsString('kind: ResolvedPlan', $resolved['yaml']);
        // Canonical dump is deterministic for the same project plan.
        $repeated = $this->json($this->request('POST', '/api/v2/projects/plan', [
            'files' => $files,
            'root' => 'lab.yaml',
            'includeResolved' => true,
        ]))['data'];
        self::assertSame($resolved['yaml'], $repeated['resolved']['yaml']);
        self::assertSame($resolved['node_ids'], $repeated['resolved']['node_ids']);

        $asSource = $this->request('POST', '/api/v2/projects/plan', [
            'yaml' => $resolved['yaml'],
            'filename' => 'resolved-plan.yaml',
        ]);
        self::assertSame(200, $asSource->getStatusCode(), (string) $asSource->getBody());
        $invalid = $this->json($asSource)['data'];
        self::assertFalse($invalid['valid']);
        self::assertArrayNotHasKey('resolved', $invalid);
        $diagnostic = $invalid['diagnostics'][0];
        self::assertSame(
            ['severity', 'code', 'message', 'sourceFile', 'fieldPath', 'resourceId', 'line'],
            array_keys($diagnostic),
        );
        self::assertSame('error', $diagnostic['severity']);
        self::assertSame('invalid_kind', $diagnostic['code']);
        self::assertSame('resolved-plan.yaml', $diagnostic['sourceFile']);
        self::assertSame('kind', $diagnostic['fieldPath']);
        self::assertNull($diagnostic['resourceId']);
        self::assertNull($diagnostic['line']);
    }

    public function testSchemaOneApplyClearsComposedStateAndWarns(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];
        $schema1 = "schema: 1\nname: Plain Lab\ndefaults: {template: vpcs}\nnodes:\n  A: {}\n";
        $applied = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'yaml' => $schema1,
            'filename' => 'plain.yaml',
            'revision' => 1,
        ]);
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        $warnings = $this->json($applied)['meta']['warnings'] ?? [];
        self::assertContains('compose_metadata_cleared', array_column($warnings, 'type'));
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertArrayNotHasKey('compose', $show['extensions'] ?? []);
        self::assertSame(404, $this->request('GET', '/api/v2/labs/' . $labId . '/project')->getStatusCode());
        self::assertSame(404, $this->request('GET', '/api/v2/labs/' . $labId . '/composition')->getStatusCode());
    }

    public function testFailedSavedRevisionValidationAndApplyPreserveDraftAndLab(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];
        $bad = str_replace('template: vpcs', 'template: missing', $this->project('v1')['devices/r1.yaml']);
        $save = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $bad,
            'projectRevision' => 1,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        self::assertSame(2, $this->json($save)['data']['projectRevision']);

        $plan = $this->request('POST', '/api/v2/projects/plan', [
            'labId' => $labId,
            'projectRevision' => 2,
            'includeResolved' => true,
        ]);
        self::assertSame(200, $plan->getStatusCode(), (string) $plan->getBody());
        $planData = $this->json($plan)['data'];
        self::assertFalse($planData['valid']);
        self::assertArrayNotHasKey('resolved', $planData);
        self::assertSame(
            ['severity', 'code', 'message', 'sourceFile', 'fieldPath', 'resourceId', 'line'],
            array_keys($planData['diagnostics'][0]),
        );
        self::assertArrayHasKey('sourceFile', $planData['diagnostics'][0]);

        $failed = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 2,
            'revision' => 1,
        ]);
        self::assertSame(422, $failed->getStatusCode(), (string) $failed->getBody());
        $draft = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project'))['data'];
        self::assertSame(2, $draft['projectRevision']);
        $draftFile = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml')))['data'];
        self::assertSame($bad, $draftFile['content']);
        $labAfter = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(1, $labAfter['revision']);
        self::assertSame('one', (string) $labAfter['node_list'][0]['config']);

        // Fix the draft, validate the exact revision, and apply without re-upload.
        $good = $this->project('v2')['devices/r1.yaml'];
        $fix = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml'), [
            'content' => $good,
            'projectRevision' => 2,
        ]);
        self::assertSame(200, $fix->getStatusCode(), (string) $fix->getBody());
        self::assertSame(3, $this->json($fix)['data']['projectRevision']);
        $validPlan = $this->request('POST', '/api/v2/projects/plan', [
            'labId' => $labId,
            'projectRevision' => 3,
            'includeResolved' => true,
        ]);
        self::assertSame(200, $validPlan->getStatusCode(), (string) $validPlan->getBody());
        self::assertTrue($this->json($validPlan)['data']['valid']);
        self::assertIsString($this->json($validPlan)['data']['resolved']['yaml'] ?? null);
        $applied = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 3,
            'revision' => 1,
        ]);
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        self::assertSame(2, $this->json($applied)['data']['revision']);
        $labFinal = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame(3, $labFinal['extensions']['compose']['project_revision']);
        self::assertSame('two', (string) $labFinal['node_list'][0]['config']);
    }

    public function testUploadRequiresValidContentLengthAndBoundsBodyReads(): void
    {
        $id = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        $send = function (array $headers, string $contents) use ($id): ResponseInterface {
            $request = (new ServerRequestFactory())->createServerRequest(
                'PUT',
                '/api/v2/project-uploads/' . $id . '/files?path=lab.yaml',
                ['REMOTE_ADDR' => '127.0.0.1'],
            )->withCookieParams([Config::COOKIE_NAME => $this->cookie])
                ->withHeader('X-CSRF-Token', $this->csrf)
                ->withHeader('Content-Type', 'application/octet-stream')
                ->withBody((new StreamFactory())->createStream($contents));
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, (string) $value);
            }

            return $this->app->handle($request);
        };

        self::assertSame(413, $send([], 'x')->getStatusCode());
        self::assertSame(413, $send(['Content-Length' => 'nope'], 'x')->getStatusCode());
        self::assertSame(413, $send(['Content-Length' => '1'], 'xy')->getStatusCode());
        self::assertSame(413, $send(['Content-Length' => '5'], 'xy')->getStatusCode());
        self::assertSame(413, $send(['Content-Length' => '0'], 'x')->getStatusCode());
        self::assertSame(413, $send(['Content-Length' => (string) (ProjectUploadStore::MAX_FILE_BYTES + 1)], 'x')->getStatusCode());
        self::assertSame(413, $send(
            ['Content-Length' => (string) ProjectUploadStore::MAX_FILE_BYTES],
            str_repeat('a', ProjectUploadStore::MAX_FILE_BYTES + 1),
        )->getStatusCode());

        $inspect = $this->json($this->request('GET', '/api/v2/project-uploads/' . $id))['data'];
        self::assertSame(0, $inspect['file_count']);
        self::assertSame([], $inspect['files']);
    }

    public function testStagedUploadAndStoredProjectRejectPathPrefixCollisions(): void
    {
        $id = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        self::assertSame(200, $this->putFile($id, 'a', 'x')->getStatusCode());
        $conflict = $this->putFile($id, 'a/b', 'y');
        self::assertSame(422, $conflict->getStatusCode(), (string) $conflict->getBody());
        self::assertSame('path_conflict', $this->json($conflict)['details']['code'] ?? null);
        self::assertSame(['a'], array_column($this->json($this->request('GET', '/api/v2/project-uploads/' . $id))['data']['files'], 'path'));

        $reverseId = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        self::assertSame(200, $this->putFile($reverseId, 'a/b', 'y')->getStatusCode());
        $reverse = $this->putFile($reverseId, 'a', 'x');
        self::assertSame(422, $reverse->getStatusCode(), (string) $reverse->getBody());
        self::assertSame('path_conflict', $this->json($reverse)['details']['code'] ?? null);
        self::assertSame(['a/b'], array_column($this->json($this->request('GET', '/api/v2/project-uploads/' . $reverseId))['data']['files'], 'path'));

        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];
        self::assertSame(200, $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('notes'), [
            'content' => "note\n",
            'projectRevision' => 1,
        ])->getStatusCode());
        $projectConflict = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('notes/child.txt'), [
            'content' => "child\n",
            'projectRevision' => 2,
        ]);
        self::assertSame(422, $projectConflict->getStatusCode(), (string) $projectConflict->getBody());
        self::assertSame('path_conflict', $this->json($projectConflict)['details']['diagnostics'][0]['code'] ?? null);
        $project = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project'))['data'];
        self::assertSame(2, $project['projectRevision']);
        self::assertContains('notes', array_column($project['files'], 'path'));
        self::assertNotContains('notes/child.txt', array_column($project['files'], 'path'));
    }

    public function testStagedUploadRejectsNonAdjacentPathPrefixCollisionsInBothOrders(): void
    {
        $sets = [
            ['a', 'a-b', 'a/b'],
            ['a', 'a.yaml', 'a/b'],
        ];
        foreach ($sets as $set) {
            foreach ([$set, array_reverse($set)] as $order) {
                $id = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
                self::assertSame(200, $this->putFile($id, $order[0], 'first')->getStatusCode());
                self::assertSame(200, $this->putFile($id, $order[1], 'second')->getStatusCode());
                $conflict = $this->putFile($id, $order[2], 'third');
                self::assertSame(422, $conflict->getStatusCode(), (string) $conflict->getBody());
                self::assertSame('path_conflict', $this->json($conflict)['details']['code'] ?? null);
                $paths = array_column($this->json($this->request('GET', '/api/v2/project-uploads/' . $id))['data']['files'], 'path');
                sort($paths);
                $expected = [$order[0], $order[1]];
                sort($expected);
                self::assertSame($expected, $paths);
            }
        }
    }

    public function testStagedUploadPerOwnerQuotaReturns429AndReleasesOnDelete(): void
    {
        $ids = [];
        for ($index = 0; $index < 16; $index++) {
            $response = $this->request('POST', '/api/v2/project-uploads');
            self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
            $ids[] = (string) $this->json($response)['data']['id'];
        }
        $blocked = $this->request('POST', '/api/v2/project-uploads');
        self::assertSame(429, $blocked->getStatusCode(), (string) $blocked->getBody());
        $details = $this->json($blocked)['details'];
        self::assertSame('project_upload_quota_exceeded', $details['code'] ?? null);
        self::assertSame('active_sessions', $details['quota'] ?? null);
        self::assertSame(16, $details['limit'] ?? null);
        self::assertSame(16, $details['current'] ?? null);

        self::assertSame(200, $this->request('DELETE', '/api/v2/project-uploads/' . $ids[0])->getStatusCode());
        $replacement = $this->request('POST', '/api/v2/project-uploads');
        self::assertSame(201, $replacement->getStatusCode(), (string) $replacement->getBody());
        $limits = $this->json($replacement)['data']['limits'];
        self::assertSame(16, $limits['maxOwnerSessions'] ?? null);
        self::assertSame(1024, $limits['maxOwnerFiles'] ?? null);
        self::assertSame(67108864, $limits['maxOwnerBytes'] ?? null);
    }

    public function testApplyAcceptsJsonRootFilesProjectInputAndEnforcesGuards(): void
    {
        $lab = $this->importComposed('v1');
        $labId = (string) $lab['id'];
        $files = $this->project('v3');
        $applied = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'files' => $files,
            'root' => 'lab.yaml',
            'revision' => 1,
        ]);
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        self::assertSame(2, $this->json($applied)['data']['revision']);
        $show = $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data'];
        self::assertSame('three', $show['node_list'][0]['config']);
        self::assertSame(2, $show['extensions']['compose']['project_revision']);
        $stored = $this->json($this->request('GET', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('devices/r1.yaml')))['data'];
        self::assertStringContainsString('inline: "three"', (string) $stored['content']);
        self::assertSame(2, $stored['projectRevision']);

        self::assertSame(409, $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'files' => $files,
            'root' => 'lab.yaml',
            'revision' => 1,
        ])->getStatusCode());
        $badPath = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'files' => ['a' => 'x', 'a/b' => 'y'],
            'root' => 'a',
            'revision' => 2,
        ]);
        self::assertSame(422, $badPath->getStatusCode(), (string) $badPath->getBody());
        self::assertSame('path_conflict', $this->json($badPath)['details']['diagnostics'][0]['code'] ?? null);
        $badRoot = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'files' => $files,
            'root' => 'missing.yaml',
            'revision' => 2,
        ]);
        self::assertSame(422, $badRoot->getStatusCode(), (string) $badRoot->getBody());
        self::assertSame(2, $this->json($this->request('GET', '/api/v2/labs/' . $labId))['data']['revision']);
    }

    public function testNumericDeviceIdsPreserveStringKeyedNodeIdsAcrossPlanImportApplyAndStaleness(): void
    {
        $files = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: numeric-ids, name: Numeric IDs}\ntopology: {source: ./root.yaml}\n",
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: numeric-root}\ndevices:\n  - {id: \"0\", name: D0, template: vpcs}\n  - {id: \"1\", name: D1, template: vpcs}\n",
        ];
        $planResponse = $this->request('POST', '/api/v2/projects/plan', [
            'files' => $files,
            'root' => 'lab.yaml',
            'includeResolved' => true,
        ]);
        self::assertSame(200, $planResponse->getStatusCode(), (string) $planResponse->getBody());
        $planRaw = json_decode((string) $planResponse->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($planRaw->data->composition->node_ids);
        self::assertSame('1', $planRaw->data->composition->node_ids->{'0'});
        self::assertSame('2', $planRaw->data->composition->node_ids->{'1'});
        self::assertIsObject($planRaw->data->resolved->node_ids);
        self::assertSame('1', $planRaw->data->resolved->node_ids->{'0'});
        $resolvedYaml = (string) $planRaw->data->resolved->yaml;
        self::assertStringNotContainsString('node_ids: null', $resolvedYaml);
        $parsedResolved = \Symfony\Component\Yaml\Yaml::parse(
            $resolvedYaml,
            \Symfony\Component\Yaml\Yaml::PARSE_OBJECT_FOR_MAP,
        );
        self::assertIsObject($parsedResolved->composition->node_ids);
        self::assertSame('1', $parsedResolved->composition->node_ids->{'0'});
        self::assertSame('2', $parsedResolved->composition->node_ids->{'1'});

        $uploadId = (string) $this->json($this->request('POST', '/api/v2/project-uploads'))['data']['id'];
        foreach ($files as $path => $contents) {
            self::assertSame(200, $this->putFile($uploadId, $path, $contents)->getStatusCode());
        }
        self::assertSame(200, $this->request('POST', '/api/v2/project-uploads/' . $uploadId . '/complete')->getStatusCode());
        $import = $this->request('POST', '/api/v2/labs/import', ['uploadId' => $uploadId]);
        self::assertSame(201, $import->getStatusCode(), (string) $import->getBody());
        $labId = (string) $this->json($import)['data']['id'];

        $showRaw = json_decode((string) $this->request('GET', '/api/v2/labs/' . $labId)->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($showRaw->data->extensions->compose->node_ids);
        self::assertSame('1', $showRaw->data->extensions->compose->node_ids->{'0'});
        self::assertSame('2', $showRaw->data->extensions->compose->node_ids->{'1'});
        $compositionRaw = json_decode((string) $this->request('GET', '/api/v2/labs/' . $labId . '/composition')->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($compositionRaw->data->node_ids);
        self::assertIsObject($compositionRaw->data->composition->node_ids);
        self::assertSame('1', $compositionRaw->data->node_ids->{'0'});

        $edited = $files['root.yaml'] . "# stale draft\n";
        $save = $this->request('PUT', '/api/v2/labs/' . $labId . '/project/files?path=' . rawurlencode('root.yaml'), [
            'content' => $edited,
            'projectRevision' => 1,
        ]);
        self::assertSame(200, $save->getStatusCode(), (string) $save->getBody());
        $staleRaw = json_decode((string) $this->request('GET', '/api/v2/labs/' . $labId . '/composition')->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($staleRaw->data->node_ids);
        self::assertSame('source_newer', $staleRaw->data->staleness->state);

        $applied = $this->request('POST', '/api/v2/labs/' . $labId . '/apply', [
            'projectRevision' => 2,
            'revision' => 1,
        ]);
        self::assertSame(200, $applied->getStatusCode(), (string) $applied->getBody());
        $appliedShow = json_decode((string) $this->request('GET', '/api/v2/labs/' . $labId)->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($appliedShow->data->extensions->compose->node_ids);
        self::assertSame('1', $appliedShow->data->extensions->compose->node_ids->{'0'});
        self::assertSame('2', $appliedShow->data->extensions->compose->node_ids->{'1'});
        $current = json_decode((string) $this->request('GET', '/api/v2/labs/' . $labId . '/composition')->getBody(), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('current', $current->data->staleness->state);
        self::assertIsObject($current->data->node_ids);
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
     * @return array{0: string, 1: string}
     */
    private function login(string $username, string $password): array
    {
        $login = $this->request('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => $password,
        ], [], '', '');
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());

        return [$this->cookie($login), (string) $this->json($login)['csrf_token']];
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
     * @param array<string, string> $headers
     */
    private function rawJsonRequest(
        string $method,
        string $path,
        string $rawBody,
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

        $request = $request
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream($rawBody));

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
