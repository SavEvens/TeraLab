<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\App;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Tests\Support\PasswordHash;
use TeraLab\Api\Tests\Support\SetupToken;

final class CaptureControllerTest extends TestCase
{
    use SetupToken;

    private const PASSWORD = 'Teralab-Capture-Admin-2026!';
    private const USER_PASSWORD = 'Teralab-Capture-User-2026!';
    private const CAPTURE_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    /** Raw 32-byte capabilities as Go RawURLEncoding emits them. */
    private const URL_CAPABILITY_DASH = 'oFWyXFbr6z-muPvFjID3cGQLyNxfI6Ozhv6Da3NB7C4';
    private const URL_CAPABILITY_UNDERSCORE = 'k5uqY17mQUwOdRzhbAeS2k_sVJMJkjRVvjPOd1smqbs';
    private const URL_CAPABILITY_BOTH = 'tUnvLYs_Q2xItwYWPkCvWVlHAI_gyClw0HrZN-jlHV0';
    private const DEFAULT_CAPTURE_LIMITS = [
        'max_packets' => 100000,
        'max_bytes' => 16777216,
        'max_seconds' => 300,
        'snaplen' => 0,
    ];

    private string $root;
    private string $labId = '';
    private string $adminId = '';
    private string $cookie = '';
    private string $csrf = '';
    private string $nodeState = 'running';

    /** @var list<array{method: string, path: string, payload: array<string, mixed>}> */
    private array $calls = [];

    private ?\Closure $override = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-captures-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->installSetupToken(Config::forTests($this->root, $this->root . '/data'));
        $this->appWithSession();
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCookieCreationRequiresCsrf(): void
    {
        $response = $this->create([], [], $this->cookie);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->calls);
    }

    public function testCookieCreationRequiresEffectiveEditorRole(): void
    {
        // A global "user" stays read-only even with a local editor row.
        $cookie = $this->loginViewer('viewer-capped', 'user', 'editor');
        $response = $this->create([], ['X-CSRF-Token' => $this->viewerCsrf], $cookie);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->calls);

        // A global editor with only a read-only lab grant is capped too.
        $cookie = $this->loginViewer('viewer-read', 'editor', 'user');
        $response = $this->create([], ['X-CSRF-Token' => $this->viewerCsrf], $cookie);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testAnotherUsersLabNeverReachesTheAgent(): void
    {
        $cookie = $this->loginViewer('other-editor', 'editor', null);
        $headers = ['X-CSRF-Token' => $this->viewerCsrf];
        $normal = $this->create([], $headers, $cookie);
        $desktop = $this->create($this->desktopBody(), $headers, $cookie);
        self::assertSame(403, $normal->getStatusCode(), (string) $normal->getBody());
        self::assertSame(403, $desktop->getStatusCode(), (string) $desktop->getBody());
        self::assertSame([], $this->calls);
    }

    public function testDesktopCreationUsesTheSameCookieAuthorization(): void
    {
        $response = $this->create($this->desktopBody(), [], $this->cookie);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->calls);

        $viewer = $this->loginViewer('desktop-viewer', 'user', 'editor');
        $response = $this->create($this->desktopBody(), ['X-CSRF-Token' => $this->viewerCsrf], $viewer);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testBearerWriteScopeIsRequiredForCreateAndStop(): void
    {
        $read = $this->token(['read']);
        $withRead = ['Authorization' => 'Bearer ' . $read];
        $created = $this->create([], $withRead);
        $stopped = $this->delete([], $withRead);
        self::assertSame(403, $created->getStatusCode(), (string) $created->getBody());
        self::assertSame(403, $stopped->getStatusCode(), (string) $stopped->getBody());
        self::assertSame([], $this->calls);

        $write = $this->token(['read', 'write']);
        $withWrite = ['Authorization' => 'Bearer ' . $write];
        $created = $this->create([], $withWrite);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $open = $this->captureCall('/v1/capture.open');
        self::assertSame($this->adminId, $open['payload']['user_id']);
        $stopped = $this->delete([], $withWrite);
        self::assertSame(200, $stopped->getStatusCode(), (string) $stopped->getBody());
        self::assertSame($this->adminId, $this->captureCall('/v1/capture.stop')['payload']['user_id']);
    }

    public function testCreationBuildsTheExactInternalPayloadFromCanonicalIds(): void
    {
        $response = $this->create([
            'capture_filter' => 'icmp',
            'snaplen' => 128,
            'max_packets' => 500,
            'max_bytes' => 4096,
            'max_seconds' => 45,
            'labels' => ['lab' => 'Shown lab', 'node' => 'Shown node', 'interface' => 'Shown port'],
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $open = $this->captureCall('/v1/capture.open');
        self::assertSame('POST', $open['method']);
        self::assertSame([
            'lab_id' => $this->labId,
            'node_id' => $this->labId . '-1',
            'interface_index' => 0,
            'user_id' => $this->adminId,
            'delivery' => 'raw',
            'capture_filter' => 'icmp',
            'snaplen' => 128,
            'max_packets' => 500,
            'max_bytes' => 4096,
            'max_seconds' => 45,
            'labels' => ['lab' => 'Shown lab', 'node' => 'Shown node', 'interface' => 'Shown port'],
        ], $open['payload']);
    }

    public function testNodeNameAndHostileFieldsCannotChangeTheBinding(): void
    {
        $path = $this->capturePath('PC1', '0');
        foreach ([
            ['ifname', 'tap0'],
            ['tap', 'tap0'],
            ['bridge', 'virbr0'],
            ['node_id', 'a-foreign-agent-node'],
            ['lab_id', 'another-lab'],
            ['user_id', 'another-user'],
            ['command', '/bin/sh -c id'],
        ] as [$field, $value]) {
            $response = $this->send('POST', $path, [$field => $value], $this->cookieHeaders(), $this->cookie);
            self::assertSame(422, $response->getStatusCode(), (string) $field);
        }
        self::assertSame([], $this->calls);

        $this->calls = [];
        $response = $this->send('POST', $path, [], $this->cookieHeaders(), $this->cookie);
        self::assertSame(201, $response->getStatusCode());
        $payload = $this->captureCall('/v1/capture.open')['payload'];
        self::assertSame($this->labId . '-1', $payload['node_id']);
        self::assertSame($this->labId, $payload['lab_id']);
        self::assertSame(0, $payload['interface_index']);
        self::assertSame($this->adminId, $payload['user_id']);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidOptionProvider')]
    public function testInvalidOptionsAreRejectedBeforeTheAgent(array $body): void
    {
        $response = $this->create($body);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->calls);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidOptionProvider(): array
    {
        return [
            'filter too long' => [['capture_filter' => str_repeat('a', 1025)]],
            'filter control' => [['capture_filter' => "icmp\nhost 1.2.3.4"]],
            'filter type' => [['capture_filter' => ['icmp']]],
            'snaplen negative' => [['snaplen' => -1]],
            'snaplen gap' => [['snaplen' => 63]],
            'snaplen too large' => [['snaplen' => 262145]],
            'snaplen fractional' => [['snaplen' => 100.5]],
            'snaplen string' => [['snaplen' => '100']],
            'packets negative' => [['max_packets' => -1]],
            'packets too large' => [['max_packets' => 100001]],
            'packets boolean' => [['max_packets' => true]],
            'bytes negative' => [['max_bytes' => -1]],
            'bytes too large' => [['max_bytes' => 67108865]],
            'seconds negative' => [['max_seconds' => -1]],
            'seconds too large' => [['max_seconds' => 3601]],
            'seconds null' => [['max_seconds' => null]],
            'labels type' => [['labels' => 'lab']],
            'labels too long' => [['labels' => ['lab' => str_repeat('x', 129)]]],
            'labels control' => [['labels' => ['node' => "bad\x01name"]]],
            'labels unknown field' => [['labels' => ['token' => 'x']]],
            'delivery unknown' => [['delivery' => 'browser']],
            'raw with launch id' => [['launch_id' => 'launch-1234']],
            'raw with challenge' => [['code_challenge' => self::capability('b')]],
            'unknown field' => [['something_else' => 1]],
        ];
    }

    public function testZeroOptionsSelectDocumentedDefaults(): void
    {
        $response = $this->create([
            'snaplen' => 0,
            'max_packets' => 0,
            'max_bytes' => 0,
            'max_seconds' => 0,
        ]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $payload = $this->captureCall('/v1/capture.open')['payload'];
        self::assertSame('', $payload['capture_filter']);
        self::assertSame(0, $payload['snaplen']);
        self::assertSame(100000, $payload['max_packets']);
        self::assertSame(16777216, $payload['max_bytes']);
        self::assertSame(300, $payload['max_seconds']);
        $data = $this->json($response)['data'];
        self::assertSame(100000, $data['limits']['max_packets']);
        self::assertSame(16777216, $data['limits']['max_bytes']);
        self::assertSame(300, $data['limits']['max_seconds']);
    }

    public function testRouteAndTopologyValidationPrecedesTheAgent(): void
    {
        foreach (['abc', '-1', '1.5', '2', '000'] as $index) {
            $response = $this->send('POST', $this->capturePath('1', $index), [], $this->cookieHeaders(), $this->cookie);
            self::assertSame(422, $response->getStatusCode(), 'index ' . $index);
        }
        // Interface 1 is declared but has no network.
        $response = $this->send('POST', $this->capturePath('1', '1'), [], $this->cookieHeaders(), $this->cookie);
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        $response = $this->send('POST', $this->capturePath('missing', '0'), [], $this->cookieHeaders(), $this->cookie);
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->calls);
    }

    public function testAgentOpenErrorsMapToPublicStatuses(): void
    {
        foreach ([
            [400, 'invalid_request', 422],
            [404, 'not_found', 404],
            [409, 'capture_failed', 409],
            [429, 'capture_limit', 429],
            [503, 'capture_unavailable', 503],
            [500, 'capture_failed', 502],
        ] as [$status, $code, $expected]) {
            $this->calls = [];
            $this->respondWith('/v1/capture.open', self::errorEnvelope($status, $code));
            $response = $this->create();
            self::assertSame($expected, $response->getStatusCode(), (string) $response->getBody());
        }
    }

    public function testStoppedNodeIsAConflictNotAnAgentFailure(): void
    {
        $this->respondWith(
            '/v1/node.status?id=' . rawurlencode($this->labId . '-1'),
            self::errorEnvelope(404, 'not_found'),
        );
        $response = $this->create();
        self::assertSame(409, $response->getStatusCode(), 'a declared node with no runtime record is not running');
        self::assertSame('Node is not running; start the node before capturing.', $this->json($response)['message']);

        $this->nodeState = 'stopped';
        $this->override = null;
        $response = $this->create();
        self::assertSame(409, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/capture.open',
        )));
    }

    public function testNormalResponseCarriesCapabilitiesWithoutInternalPaths(): void
    {
        $response = $this->create();
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertSame('success', $body['status']);
        $data = $body['data'];
        self::assertSame([
            'id', 'expires_in', 'format', 'interface_index', 'limits',
            'token', 'stream_method', 'stream_path', 'stream_header', 'ws_path', 'subprotocol',
        ], array_keys($data));
        self::assertSame(self::CAPTURE_ID, $data['id']);
        self::assertSame(self::capability('a'), $data['token']);
        self::assertSame(60, $data['expires_in']);
        self::assertSame('pcapng', $data['format']);
        self::assertSame(0, $data['interface_index']);
        self::assertSame('POST', $data['stream_method']);
        self::assertSame('/capture/stream', $data['stream_path']);
        self::assertSame('X-TeraLab-Capture-Token', $data['stream_header']);
        self::assertSame('/ws/capture', $data['ws_path']);
        self::assertSame('teralab.capture.' . self::capability('a'), $data['subprotocol']);
        self::assertStringNotContainsString('?', $data['ws_path']);
        self::assertStringNotContainsString('token', $data['ws_path']);
        self::assertSame(
            ['max_packets' => 100000, 'max_bytes' => 16777216, 'max_seconds' => 300, 'snaplen' => 0],
            $data['limits'],
        );
    }

    public function testDesktopResponseHasNoRawOrWebSocketCapabilities(): void
    {
        $response = $this->create($this->desktopBody());
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertSame([
            'id', 'expires_in', 'format', 'interface_index', 'limits',
            'launch_id', 'launch_code', 'exchange_path',
        ], array_keys($data));
        self::assertSame(self::capability('c'), $data['launch_code']);
        self::assertSame('/api/v2/capture/desktop/exchange', $data['exchange_path']);
        self::assertSame('launch-abcdefgh', $data['launch_id']);
        foreach (['token', 'ws_path', 'subprotocol', 'stream_path', 'stream_method', 'stream_header'] as $key) {
            self::assertArrayNotHasKey($key, $data);
        }
        $open = $this->captureCall('/v1/capture.open')['payload'];
        self::assertSame('desktop', $open['delivery']);
        self::assertSame('launch-abcdefgh', $open['launch_id']);
        self::assertSame(self::capability('b'), $open['code_challenge']);
        self::assertSame('S256', $open['code_challenge_method']);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidDesktopProofProvider')]
    public function testInvalidDesktopProofsAreRejected(array $body): void
    {
        $response = $this->create($body);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $this->calls);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidDesktopProofProvider(): array
    {
        return [
            'short launch id' => [[
                'delivery' => 'desktop', 'launch_id' => 'short',
                'code_challenge' => self::capability('b'), 'code_challenge_method' => 'S256',
            ]],
            'launch id control' => [[
                'delivery' => 'desktop', 'launch_id' => "launch-\x01abcdef",
                'code_challenge' => self::capability('b'), 'code_challenge_method' => 'S256',
            ]],
            'bad challenge' => [[
                'delivery' => 'desktop', 'launch_id' => 'launch-abcdefgh',
                'code_challenge' => 'not-a-challenge', 'code_challenge_method' => 'S256',
            ]],
            'wrong method' => [[
                'delivery' => 'desktop', 'launch_id' => 'launch-abcdefgh',
                'code_challenge' => self::capability('b'), 'code_challenge_method' => 'plain',
            ]],
            'missing method' => [[
                'delivery' => 'desktop', 'launch_id' => 'launch-abcdefgh',
                'code_challenge' => self::capability('b'),
            ]],
        ];
    }

    public function testStopUsesCanonicalBindingAndAudits(): void
    {
        $response = $this->delete();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['status' => 'success', 'data' => ['state' => 'stopped']], $this->json($response));
        $call = $this->captureCall('/v1/capture.stop');
        self::assertSame('POST', $call['method']);
        self::assertSame([
            'id' => self::CAPTURE_ID,
            'node_id' => $this->labId . '-1',
            'interface_index' => 0,
            'user_id' => $this->adminId,
        ], $call['payload']);

        $row = $this->auditRow('capture.stop');
        self::assertSame($this->adminId, $row['user_id']);
        self::assertSame(self::CAPTURE_ID, $row['target']);
        self::assertSame('success', $row['result']);
        self::assertSame([
            'lab_id' => $this->labId,
            'node_id' => '1',
            'interface_index' => 0,
            'capture_id' => self::CAPTURE_ID,
        ], $row['details']);
    }

    public function testInvalidCaptureIdsNeverReachTheAgent(): void
    {
        foreach ([strtoupper(self::CAPTURE_ID), 'short', self::CAPTURE_ID . 'ff', "capture\x00id"] as $id) {
            $response = $this->delete([], [], $id);
            self::assertSame(422, $response->getStatusCode(), 'id ' . $id);
        }
        self::assertSame([], $this->calls);
    }

    public function testStopMapsAgentFailures(): void
    {
        $this->respondWith('/v1/capture.stop', self::errorEnvelope(404, 'not_found'));
        $response = $this->delete();
        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('Capture not found.', $this->json($response)['message']);

        $this->respondWith('/v1/capture.stop', self::errorEnvelope(400, 'invalid_request'));
        self::assertSame(422, $this->delete()->getStatusCode());
    }

    public function testCreationAuditContainsOnlyTrustedMetadata(): void
    {
        $response = $this->create(['capture_filter' => 'tcp port 1234']);
        self::assertSame(201, $response->getStatusCode());
        $row = $this->auditRow('capture.create');
        self::assertSame($this->adminId, $row['user_id']);
        self::assertSame(self::CAPTURE_ID, $row['target']);
        self::assertSame([
            'lab_id' => $this->labId,
            'node_id' => '1',
            'interface_index' => 0,
            'capture_id' => self::CAPTURE_ID,
            'delivery' => 'raw',
        ], $row['details']);
        $raw = (string) $this->pdo()->query("SELECT details_json FROM audit_log WHERE action = 'capture.create'")->fetchColumn();
        foreach ([self::capability('a'), 'tcp port 1234', 'token', 'challenge'] as $secret) {
            self::assertStringNotContainsString($secret, $raw);
        }
    }

    public function testExchangeSuccessStripsAuditAndUsesOnlyAgentMetadata(): void
    {
        $response = $this->exchange($this->exchangeBody(), [
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTPS' => 'on',
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $body = $this->json($response);
        self::assertSame('success', $body['status']);
        $data = $body['data'];
        self::assertSame([
            'id', 'token', 'expires_in', 'format', 'stream_method', 'stream_path', 'stream_header', 'limits',
        ], array_keys($data));
        self::assertSame(self::CAPTURE_ID, $data['id']);
        self::assertSame(self::capability('a'), $data['token']);
        self::assertSame('/capture/stream', $data['stream_path']);
        self::assertArrayNotHasKey('audit', $data);
        self::assertArrayNotHasKey('launch_code', $data);

        $call = $this->captureCall('/v1/capture.exchange');
        self::assertSame([
            'launch_id' => 'launch-abcdefgh',
            'launch_code' => self::capability('c'),
            'code_verifier' => str_repeat('v', 43),
        ], $call['payload']);

        $row = $this->auditRow('capture.desktop.exchange');
        self::assertSame('success', $row['result']);
        self::assertSame(self::CAPTURE_ID, $row['target']);
        self::assertSame($this->adminId, $row['user_id']);
        self::assertSame([
            'lab_id' => $this->labId,
            'node_id' => '1',
            'interface_index' => 0,
            'user_id' => $this->adminId,
        ], $row['details']);
    }

    /**
     * @param array{int, string} $envelope
     */
    #[DataProvider('exchangeFailureProvider')]
    public function testExchangeFailuresAreGenericAndAudited(array $envelope): void
    {
        $this->respondWith('/v1/capture.exchange', $envelope);
        $response = $this->exchange($this->exchangeBody());
        self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('Desktop capture exchange was rejected.', $this->json($response)['message']);
        $row = $this->auditRow('capture.desktop.exchange');
        self::assertSame('failure', $row['result']);
        self::assertNull($row['user_id']);
        self::assertNull($row['target']);
        self::assertSame([], $row['details']);
        $raw = (string) $this->pdo()->query("SELECT details_json FROM audit_log WHERE action = 'capture.desktop.exchange'")->fetchColumn();
        foreach ([self::capability('c'), str_repeat('v', 43), 'launch-abcdefgh'] as $secret) {
            self::assertStringNotContainsString($secret, $raw);
        }
    }

    /**
     * @return array<string, array{array{int, string}}>
     */
    public static function exchangeFailureProvider(): array
    {
        return [
            'bad verifier' => [self::errorEnvelope(400, 'invalid_exchange')],
            'wrong launch id' => [self::errorEnvelope(404, 'not_found')],
            'expired' => [self::errorEnvelope(400, 'invalid_exchange')],
            'replay' => [self::errorEnvelope(400, 'invalid_exchange')],
        ];
    }

    public function testExchangeThrottlesRepeatedFailedProofs(): void
    {
        $this->respondWith('/v1/capture.exchange', self::errorEnvelope(400, 'invalid_exchange'));
        $body = $this->exchangeBody('launch-failing-0001');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $response = $this->exchange($body);
            self::assertSame(400, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame($attempt + 1, $this->callCount('/v1/capture.exchange'));
        }
        $throttled = $this->exchange($body);
        self::assertSame(429, $throttled->getStatusCode(), (string) $throttled->getBody());
        self::assertSame(5, $this->callCount('/v1/capture.exchange'), 'no agent call after the proof budget is spent');
    }

    public function testExchangeRejectsMalformedProofWithoutCallingTheAgent(): void
    {
        foreach ([
            [400, ['launch_id' => 'short', 'launch_code' => self::capability('c'), 'code_verifier' => str_repeat('v', 43)]],
            [400, ['launch_id' => 'launch-abcdefgh', 'launch_code' => 'bad', 'code_verifier' => str_repeat('v', 43)]],
            [400, ['launch_id' => 'launch-abcdefgh', 'launch_code' => self::capability('c'), 'code_verifier' => str_repeat('!', 43)]],
            [400, ['launch_id' => 'launch-abcdefgh', 'launch_code' => self::capability('c'), 'code_verifier' => str_repeat('v', 42)]],
            [400, ['launch_id' => 'launch-abcdefgh', 'launch_code' => self::capability('c')]],
            [422, ['launch_id' => 'launch-abcdefgh', 'launch_code' => self::capability('c'), 'code_verifier' => str_repeat('v', 43), 'token' => 'x']],
        ] as [$expected, $body]) {
            $response = $this->exchange($body);
            self::assertSame($expected, $response->getStatusCode(), (string) $response->getBody());
        }
        self::assertSame([], $this->calls);
    }

    /**
     * A real Go RawURLEncoding capability contains `-` and/or `_` for almost
     * every random 32-byte value. PHP's strict base64_decode does not accept
     * that alphabet unless it is translated first.
     *
     * @return array<string, array{string}>
     */
    public static function urlCapabilityProvider(): array
    {
        return [
            'dash only' => [self::URL_CAPABILITY_DASH],
            'underscore only' => [self::URL_CAPABILITY_UNDERSCORE],
            'dash and underscore' => [self::URL_CAPABILITY_BOTH],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCapabilityProvider(): array
    {
        return [
            'standard base64 plus' => [str_repeat('A', 20) . '+' . str_repeat('A', 22)],
            'standard base64 slash' => [str_repeat('A', 20) . '/' . str_repeat('A', 22)],
            'padded' => [str_repeat('A', 42) . '='],
            'whitespace' => [str_repeat('A', 21) . ' ' . str_repeat('A', 21)],
            'too short' => [str_repeat('A', 42)],
            'too long' => [str_repeat('A', 44)],
            'wrong decoded length' => [str_repeat('A', 41) . 'B'],
        ];
    }

    #[DataProvider('urlCapabilityProvider')]
    public function testNormalOpenAcceptsUrlSafeCapability(string $capability): void
    {
        $this->respondWith('/v1/capture.open', $this->openEnvelope($capability));
        $response = $this->create();
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertSame($capability, $data['token']);
        self::assertSame('teralab.capture.' . $capability, $data['subprotocol']);
    }

    #[DataProvider('urlCapabilityProvider')]
    public function testDesktopOpenAcceptsUrlSafeLaunchCode(string $capability): void
    {
        $this->respondWith('/v1/capture.open', $this->desktopOpenEnvelope($capability));
        $response = $this->create($this->desktopBody());
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertSame($capability, $data['launch_code']);
        self::assertArrayNotHasKey('token', $data);
    }

    #[DataProvider('urlCapabilityProvider')]
    public function testDesktopCreationAcceptsUrlSafeChallenge(string $capability): void
    {
        $body = $this->desktopBody();
        $body['code_challenge'] = $capability;
        $response = $this->create($body);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($capability, $this->captureCall('/v1/capture.open')['payload']['code_challenge']);
    }

    #[DataProvider('urlCapabilityProvider')]
    public function testDesktopExchangeAcceptsUrlSafeCapabilities(string $capability): void
    {
        $body = $this->exchangeBody();
        $body['launch_code'] = $capability;
        $this->respondWith('/v1/capture.exchange', $this->exchangeEnvelope($capability));
        $response = $this->exchange($body);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];
        self::assertSame($capability, $data['token']);
        self::assertSame($capability, $this->captureCall('/v1/capture.exchange')['payload']['launch_code']);
    }

    #[DataProvider('invalidCapabilityProvider')]
    public function testInvalidCapabilitiesAreRejectedOnOpenAndExchange(string $capability): void
    {
        $this->respondWith('/v1/capture.open', $this->openEnvelope($capability));
        $opened = $this->create();
        self::assertSame(502, $opened->getStatusCode(), (string) $opened->getBody());
        self::assertSame('The agent returned an invalid capture capability.', $this->json($opened)['message']);

        $body = $this->exchangeBody();
        $body['launch_code'] = $capability;
        $exchanged = $this->exchange($body);
        self::assertSame(400, $exchanged->getStatusCode(), (string) $exchanged->getBody());
        self::assertSame('Desktop capture exchange was rejected.', $this->json($exchanged)['message']);
        self::assertSame(0, $this->callCount('/v1/capture.exchange'));
    }

    public function testExchangeNeedsNoCookieSessionOrCsrf(): void
    {
        $app = $this->app;
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/api/v2/capture/desktop/exchange',
            ['REMOTE_ADDR' => '127.0.0.1'],
        );
        $request = $request
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cookie', Config::COOKIE_NAME . '=not-a-session')
            ->withBody((new StreamFactory())->createStream((string) json_encode($this->exchangeBody(), JSON_THROW_ON_ERROR)));
        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    public function testExchangeRejectsRemotePlainHttp(): void
    {
        $response = $this->exchange($this->exchangeBody(), ['REMOTE_ADDR' => '203.0.113.7']);
        self::assertSame(403, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('Desktop capture exchange requires HTTPS.', $this->json($response)['message']);

        // A client cannot manufacture TLS by sending a forwarded protocol
        // header unless its peer is a trusted proxy.
        $spoof = $this->send(
            'POST',
            '/api/v2/capture/desktop/exchange',
            $this->exchangeBody(),
            ['X-Forwarded-Proto' => 'https'],
            null,
            ['REMOTE_ADDR' => '203.0.113.7'],
        );
        self::assertSame(403, $spoof->getStatusCode(), (string) $spoof->getBody());
        self::assertSame([], $this->calls);
    }

    public function testExchangeTrustsForwardedHttpsOnlyFromConfiguredProxy(): void
    {
        $this->remove($this->root);
        $this->root = sys_get_temp_dir() . '/teralab-captures-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        $this->installSetupToken(Config::forTests($this->root, $this->root . '/data'));
        $this->appWithSession(['10.0.0.0/8', '2001:db8::/32']);

        $spoof = $this->send(
            'POST',
            '/api/v2/capture/desktop/exchange',
            $this->exchangeBody('launch-spoof-0001'),
            [],
            null,
            ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_PROTO' => 'https'],
        );
        self::assertSame(403, $spoof->getStatusCode(), (string) $spoof->getBody());
        self::assertSame('Desktop capture exchange requires HTTPS.', $this->json($spoof)['message']);

        foreach (['10.0.0.2', '2001:db8::2'] as $proxy) {
            $trusted = $this->send(
                'POST',
                '/api/v2/capture/desktop/exchange',
                $this->exchangeBody('launch-trusted-' . str_replace(['.', ':'], '-', $proxy)),
                [],
                null,
                ['REMOTE_ADDR' => $proxy, 'HTTP_X_FORWARDED_PROTO' => 'https'],
            );
            self::assertSame(200, $trusted->getStatusCode(), (string) $trusted->getBody());
        }
        self::assertSame(2, $this->callCount('/v1/capture.exchange'));
        self::assertSame(0, $this->callCount('/v1/capture.open'));
    }

    public function testExchangeAcceptsLoopbackPlainHttp(): void
    {
        $response = $this->exchange($this->exchangeBody(), ['REMOTE_ADDR' => '127.0.0.1']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertCount(1, array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === '/v1/capture.exchange',
        )));
    }

    public function testExchangeThrottlesPerLaunchAndPerAddress(): void
    {
        $body = $this->exchangeBody();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            self::assertSame(200, $this->exchange($body)->getStatusCode());
        }
        $throttled = $this->exchange($body);
        self::assertSame(429, $throttled->getStatusCode(), (string) $throttled->getBody());
        self::assertSame('Too many desktop capture exchange attempts. Try again later.', $this->json($throttled)['message']);

        // A different launch id from the same address still hits the address
        // budget only after its own per-launch budget is spent.
        for ($attempt = 0; $attempt < 15; $attempt++) {
            $other = $this->exchangeBody('launch-other-' . str_pad((string) $attempt, 3, '0', STR_PAD_LEFT));
            self::assertSame(200, $this->exchange($other)->getStatusCode());
        }
        $other = $this->exchangeBody('launch-final-0001');
        self::assertSame(429, $this->exchange($other)->getStatusCode());
    }

    /** @var SlimApp<\DI\Container> */
    private SlimApp $app;

    /**
     * @return array<string, mixed>
     */
    private function desktopBody(): array
    {
        return [
            'delivery' => 'desktop',
            'launch_id' => 'launch-abcdefgh',
            'code_challenge' => self::capability('b'),
            'code_challenge_method' => 'S256',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function exchangeBody(string $launchId = 'launch-abcdefgh'): array
    {
        return [
            'launch_id' => $launchId,
            'launch_code' => self::capability('c'),
            'code_verifier' => str_repeat('v', 43),
        ];
    }

    private static function capability(string $letter): string
    {
        return rtrim(strtr(base64_encode(str_repeat($letter, 32)), '+/', '-_'), '=');
    }

    /**
     * @return array{int, string}
     */
    private function openEnvelope(string $token): array
    {
        return self::successEnvelope([
            'id' => self::CAPTURE_ID,
            'expires_in' => 60,
            'format' => 'pcapng',
            'interface_index' => 0,
            'token' => $token,
            'stream_method' => 'POST',
            'stream_path' => '/capture/stream',
            'stream_header' => 'X-TeraLab-Capture-Token',
            'ws_path' => '/capture',
            'subprotocol' => 'teralab.capture.' . $token,
            'limits' => self::DEFAULT_CAPTURE_LIMITS,
        ]);
    }

    /**
     * @return array{int, string}
     */
    private function desktopOpenEnvelope(string $launchCode): array
    {
        return self::successEnvelope([
            'id' => self::CAPTURE_ID,
            'launch_id' => 'launch-abcdefgh',
            'launch_code' => $launchCode,
            'expires_in' => 60,
            'format' => 'pcapng',
            'interface_index' => 0,
            'exchange_path' => '/v1/capture.exchange',
            'limits' => self::DEFAULT_CAPTURE_LIMITS,
        ]);
    }

    /**
     * @return array{int, string}
     */
    private function exchangeEnvelope(string $token): array
    {
        return self::successEnvelope([
            'id' => self::CAPTURE_ID,
            'token' => $token,
            'expires_in' => 60,
            'format' => 'pcapng',
            'stream_method' => 'POST',
            'stream_path' => '/capture/stream',
            'stream_header' => 'X-TeraLab-Capture-Token',
            'limits' => self::DEFAULT_CAPTURE_LIMITS,
            'audit' => [
                'lab_id' => $this->labId,
                'node_id' => '1',
                'interface_index' => 0,
                'user_id' => $this->adminId,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $result
     * @return array{int, string}
     */
    private static function successEnvelope(array $result): array
    {
        return [200, (string) json_encode(['ok' => true, 'result' => $result], JSON_THROW_ON_ERROR)];
    }

    /**
     * @return array{int, string}
     */
    private static function errorEnvelope(int $status, string $code): array
    {
        return [$status, (string) json_encode([
            'ok' => false,
            'error' => ['code' => $code, 'message' => 'capture request was rejected'],
        ], JSON_THROW_ON_ERROR)];
    }

    /**
     * @param list<string> $trustedProxies
     */
    private function appWithSession(array $trustedProxies = []): void
    {
        $config = Config::forTests($this->root, $this->root . '/data', $trustedProxies);
        $client = new AgentClient($config, function (string $method, string $path, array $payload): array {
            $this->calls[] = ['method' => $method, 'path' => $path, 'payload' => $payload];

            return $this->override !== null
                ? ($this->override)($method, $path, $payload)
                : $this->defaultTransport($method, $path, $payload);
        });
        $this->app = (new App($config, $client))->create();

        $setup = $this->send('POST', '/api/v2/setup', [
            'username' => 'admin',
            'password' => self::PASSWORD,
            'setup_token' => $this->setupToken(),
        ]);
        self::assertSame(201, $setup->getStatusCode(), (string) $setup->getBody());
        $this->adminId = (string) $this->json($setup)['user']['id'];
        $this->cookie = $this->cookie($setup);
        $this->csrf = (string) $this->json($setup)['csrf_token'];

        $created = $this->send('POST', '/api/v2/labs', [
            'name' => 'Capture Lab',
            // Network id "0" is the EVE-NG unconnected marker, so use "1" for
            // the real bridge and leave port 1 disconnected.
            'networks' => [['id' => '1', 'name' => 'Net-1']],
            'nodes' => [[
                'id' => '1',
                'name' => 'PC1',
                'type' => 'vpcs',
                'interfaces' => [
                    ['id' => 0, 'name' => 'eth0', 'network_id' => '1'],
                    ['id' => 1, 'name' => 'eth1', 'network_id' => ''],
                ],
            ]],
        ], ['X-CSRF-Token' => $this->csrf], $this->cookie);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->labId = (string) $this->json($created)['data']['id'];
        $this->calls = [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, string}
     */
    private function defaultTransport(string $method, string $path, array $payload): array
    {
        if (str_starts_with($path, '/v1/node.status')) {
            return self::successEnvelope([
                'id' => $this->labId . '-1',
                'state' => $this->nodeState,
                'ready' => $this->nodeState === 'running',
            ]);
        }
        $limits = [
            'max_packets' => ($payload['max_packets'] ?? 0) ?: 100000,
            'max_bytes' => ($payload['max_bytes'] ?? 0) ?: 16777216,
            'max_seconds' => ($payload['max_seconds'] ?? 0) ?: 300,
            'snaplen' => $payload['snaplen'] ?? 0,
        ];
        if ($path === '/v1/capture.open') {
            $result = [
                'id' => self::CAPTURE_ID,
                'expires_in' => 60,
                'format' => 'pcapng',
                'interface_index' => $payload['interface_index'] ?? 0,
                'limits' => $limits,
            ];
            if (($payload['delivery'] ?? '') === 'desktop') {
                $result['launch_id'] = $payload['launch_id'] ?? '';
                $result['launch_code'] = self::capability('c');
                $result['exchange_path'] = '/v1/capture.exchange';
            } else {
                $result['token'] = self::capability('a');
                $result['stream_method'] = 'POST';
                $result['stream_path'] = '/capture/stream';
                $result['stream_header'] = 'X-TeraLab-Capture-Token';
                $result['ws_path'] = '/capture';
                $result['subprotocol'] = 'teralab.capture.' . self::capability('a');
            }

            return self::successEnvelope($result);
        }
        if ($path === '/v1/capture.exchange') {
            return self::successEnvelope([
                'id' => self::CAPTURE_ID,
                'token' => self::capability('a'),
                'expires_in' => 60,
                'format' => 'pcapng',
                'stream_method' => 'POST',
                'stream_path' => '/capture/stream',
                'stream_header' => 'X-TeraLab-Capture-Token',
                'limits' => ['max_packets' => 100000, 'max_bytes' => 16777216, 'max_seconds' => 300, 'snaplen' => 0],
                'audit' => [
                    'lab_id' => $this->labId,
                    'node_id' => '1',
                    'interface_index' => 0,
                    'user_id' => $this->adminId,
                ],
            ]);
        }
        if ($path === '/v1/capture.stop') {
            return self::successEnvelope(['state' => 'stopped']);
        }

        return self::successEnvelope([]);
    }

    /**
     * @param array{int, string} $envelope
     */
    private function respondWith(string $path, array $envelope): void
    {
        $this->override = function (string $method, string $actual, array $payload) use ($path, $envelope): array {
            return $actual === $path ? $envelope : $this->defaultTransport($method, $actual, $payload);
        };
    }

    private function capturePath(string $node, string $index): string
    {
        return '/api/v2/labs/' . $this->labId . '/nodes/' . rawurlencode($node)
            . '/interfaces/' . rawurlencode($index) . '/captures';
    }

    /**
     * @return array{method: string, path: string, payload: array<string, mixed>}
     */
    private function captureCall(string $path): array
    {
        $matches = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === $path,
        ));
        self::assertCount(1, $matches, 'expected one ' . $path . ' agent call');

        return $matches[0];
    }

    private function callCount(string $path): int
    {
        return count(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['path'] === $path,
        ));
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string>|null $headers Null means the admin's CSRF header
     */
    private function create(array $body = [], ?array $headers = null, ?string $cookie = null): ResponseInterface
    {
        return $this->send(
            'POST',
            $this->capturePath('1', '0'),
            $body,
            $headers ?? $this->cookieHeaders(),
            $cookie ?? $this->cookie,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function delete(array $body = [], array $headers = [], string $capture = self::CAPTURE_ID): ResponseInterface
    {
        return $this->send(
            'DELETE',
            $this->capturePath('1', '0') . '/' . rawurlencode($capture),
            $body,
            $headers === [] ? $this->cookieHeaders() : $headers,
            $this->cookie,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $server
     */
    private function exchange(array $body, array $server = ['REMOTE_ADDR' => '127.0.0.1']): ResponseInterface
    {
        return $this->send('POST', '/api/v2/capture/desktop/exchange', $body, [], null, $server);
    }

    /**
     * @return array<string, string>
     */
    private function cookieHeaders(): array
    {
        return ['X-CSRF-Token' => $this->csrf];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $server
     */
    private function send(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        ?string $cookie = null,
        array $server = ['REMOTE_ADDR' => '127.0.0.1'],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path, $server);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($cookie !== null && $cookie !== '') {
            $request = $request->withCookieParams([Config::COOKIE_NAME => $cookie]);
        }
        if ($body !== []) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream((string) json_encode($body, JSON_THROW_ON_ERROR)));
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

    /**
     * @param list<string> $scopes
     */
    private function token(array $scopes): string
    {
        $response = $this->send('POST', '/api/v2/system/tokens', [
            'name' => 'capture-' . bin2hex(random_bytes(4)),
            'scopes' => $scopes,
        ], ['X-CSRF-Token' => $this->csrf], $this->cookie);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (string) $this->json($response)['data']['token'];
    }

    private string $viewerCsrf = '';

    private function loginViewer(string $username, string $role, ?string $labRole): string
    {
        $pdo = $this->pdo();
        $statement = $pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, expiration, created_at, updated_at) '
            . 'VALUES (:id, :username, :password_hash, :role, -1, :now, :now)'
        );
        $id = bin2hex(random_bytes(8));
        $statement->execute([
            ':id' => $id,
            ':username' => $username,
            ':password_hash' => PasswordHash::forFixture(self::USER_PASSWORD),
            ':role' => $role,
            ':now' => time(),
        ]);
        if ($labRole !== null) {
            $pdo->prepare(
                'INSERT INTO permissions (lab_id, user_id, role, created_at) VALUES (:lab, :user, :role, :now)'
            )->execute([':lab' => $this->labId, ':user' => $id, ':role' => $labRole, ':now' => time()]);
        }

        $login = $this->send('POST', '/api/v2/auth/login', [
            'username' => $username,
            'password' => self::USER_PASSWORD,
        ]);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $this->viewerCsrf = (string) $this->json($login)['csrf_token'];

        return $this->cookie($login);
    }

    private function pdo(): \PDO
    {
        return (new Database(Config::forTests($this->root, $this->root . '/data')))->pdo();
    }

    /**
     * @return array{user_id: ?string, target: ?string, result: string, details: array<string, mixed>}
     */
    private function auditRow(string $action): array
    {
        $statement = $this->pdo()->prepare(
            'SELECT user_id, target, result, details_json FROM audit_log WHERE action = :action ORDER BY ts DESC LIMIT 1'
        );
        $statement->execute([':action' => $action]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row, 'no audit row for ' . $action);
        $decoded = json_decode((string) $row['details_json'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return [
            'user_id' => $row['user_id'] === null ? null : (string) $row['user_id'],
            'target' => $row['target'] === null ? null : (string) $row['target'],
            'result' => (string) $row['result'],
            'details' => $decoded,
        ];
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
