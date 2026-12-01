<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Auth\AccessService;
use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Auth\RateLimiter;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Http\RequestIp;
use TeraLab\Api\Http\RouteId;
use TeraLab\Api\Labs\LabService;

/**
 * Public live-capture control plane.
 *
 * PHP authorizes, resolves canonical topology, issues small agent RPCs and
 * audits. It never sees capture bytes: the raw stream and browser WebSocket
 * are served by the agent's loopback gateway through same-origin proxies.
 */
final class CaptureController
{
    private const MAX_BODY_BYTES = 8192;
    private const EXCHANGE_WINDOW_SECONDS = 900;
    private const EXCHANGE_MAX_PER_ADDRESS = 20;
    private const EXCHANGE_MAX_PER_LAUNCH = 5;
    private const EXCHANGE_FAILURE = 'Desktop capture exchange was rejected.';
    private const RATE_LIMIT_FAILURE = 'Too many desktop capture exchange attempts. Try again later.';

    public function __construct(
        private readonly AccessService $access,
        private readonly LabService $labs,
        private readonly Config $config,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param array<string, string> $args
     */
    public function create(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, (string) ($args['id'] ?? ''), 'editor');
        $userId = $this->userId($user);
        $index = $this->interfaceIndex($args['index'] ?? '');
        $body = Json::body($request, self::MAX_BODY_BYTES);
        $this->assertFields($body, [
            'capture_filter', 'snaplen', 'max_packets', 'max_bytes', 'max_seconds',
            'labels', 'delivery', 'launch_id', 'code_challenge', 'code_challenge_method',
        ]);
        $options = $this->options($body);
        $desktop = $this->desktop($body);

        $opened = $this->labs->openCapture(
            (string) $lab['id'],
            (string) ($args['node'] ?? ''),
            $index,
            $userId,
            $options,
            $desktop,
            is_array($body['labels'] ?? null) ? $body['labels'] : [],
        );
        $result = $this->arrayValue($opened, 'result');
        $meta = $this->arrayValue($opened, 'meta');
        $id = $this->captureId($result['id'] ?? null);
        $limits = $this->limits($result, $options);

        $data = [
            'id' => $id,
            'expires_in' => $this->intValue($result, 'expires_in'),
            'format' => $this->stringValue($result, 'format'),
            'interface_index' => $index,
            'limits' => $limits,
        ];
        if ($desktop === []) {
            $token = $this->capability($result['token'] ?? null);
            $data['token'] = $token;
            $data['stream_method'] = 'POST';
            $data['stream_path'] = $this->config->captureStreamPath;
            $data['stream_header'] = 'X-TeraLab-Capture-Token';
            $data['ws_path'] = $this->config->capturePath;
            $data['subprotocol'] = 'teralab.capture.' . $token;
        } else {
            // The browser only receives the PKCE-bound launch code. It must
            // never learn the raw capability, a WebSocket path or a
            // subprotocol: those belong to the helper's TLS exchange.
            $data['launch_id'] = $desktop['launch_id'];
            $data['launch_code'] = $this->capability($result['launch_code'] ?? null);
            $data['exchange_path'] = $this->config->captureExchangePath;
        }

        $details = [
            'lab_id' => (string) ($meta['lab_id'] ?? ''),
            'node_id' => (string) ($meta['node_id'] ?? ''),
            'interface_index' => (int) ($meta['interface_index'] ?? $index),
            'capture_id' => $id,
            'delivery' => $desktop === [] ? 'raw' : 'desktop',
        ];
        $this->audit->log($userId, $this->address($request), 'capture.create', $id, 'success', $details);

        return Json::response($response, ['status' => 'success', 'data' => $data], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, (string) ($args['id'] ?? ''), 'editor');
        $userId = $this->userId($user);
        $index = $this->interfaceIndex($args['index'] ?? '');
        $captureID = $this->captureId($args['capture'] ?? '', 422);

        $stopped = $this->labs->stopCapture(
            (string) $lab['id'],
            (string) ($args['node'] ?? ''),
            $index,
            $captureID,
            $userId,
        );
        $meta = $this->arrayValue($stopped, 'meta');
        $details = [
            'lab_id' => (string) ($meta['lab_id'] ?? ''),
            'node_id' => (string) ($meta['node_id'] ?? ''),
            'interface_index' => (int) ($meta['interface_index'] ?? $index),
            'capture_id' => $captureID,
        ];
        $this->audit->log($userId, $this->address($request), 'capture.stop', $captureID, 'success', $details);

        return Json::response($response, [
            'status' => 'success',
            'data' => ['state' => 'stopped'],
        ]);
    }

    /**
     * Deliberately narrow public route: no cookie, session or CSRF middleware
     * runs here. Its authorization is the earlier authenticated launch, which
     * the agent binds to a single-use code and an S256 proof.
     */
    public function exchange(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->assertSecureTransport($request);
        $address = $this->address($request);
        $body = Json::body($request, self::MAX_BODY_BYTES);
        $this->assertFields($body, ['launch_id', 'launch_code', 'code_verifier']);

        $launchID = $body['launch_id'] ?? null;
        $launchCode = $body['launch_code'] ?? null;
        $verifier = $body['code_verifier'] ?? null;
        if (
            !$this->validLaunchId($launchID)
            || !$this->isCapability($launchCode)
            || !$this->validVerifier($verifier)
        ) {
            throw new HttpException(400, self::EXCHANGE_FAILURE);
        }

        /** @var string $launchID */
        /** @var string $launchCode */
        /** @var string $verifier */
        $launchKey = 'capture:exchange:launch:' . substr(hash('sha256', $launchID), 0, 32);
        $this->rateLimiter->assertCountBelow(
            'capture:exchange:address',
            $address,
            self::EXCHANGE_MAX_PER_ADDRESS,
            self::EXCHANGE_WINDOW_SECONDS,
            self::RATE_LIMIT_FAILURE,
        );
        $this->rateLimiter->assertCountBelow(
            $launchKey,
            '*',
            self::EXCHANGE_MAX_PER_LAUNCH,
            self::EXCHANGE_WINDOW_SECONDS,
            self::RATE_LIMIT_FAILURE,
        );
        $this->rateLimiter->consume('capture:exchange:address', $address);
        $this->rateLimiter->consume($launchKey, '*');

        try {
            $result = $this->labs->exchangeCapture($launchID, $launchCode, $verifier);
            $id = $this->captureId($result['id'] ?? null);
            $token = $this->capability($result['token'] ?? null);
            $limits = $this->limits($result, null);
            $trusted = $this->trustedAudit($result['audit'] ?? null);
        } catch (HttpException $exception) {
            // Failed proofs carry no trusted metadata. Audit the generic result
            // only, never the supplied code, verifier or launch id.
            $this->audit->log(null, $address, 'capture.desktop.exchange', null, 'failure');
            if ($exception->status === 429) {
                throw $exception;
            }
            if ($exception->status >= 500) {
                throw new HttpException(503, 'Desktop capture exchange is temporarily unavailable.');
            }

            throw new HttpException(400, self::EXCHANGE_FAILURE);
        }

        $this->audit->log(
            $trusted['user_id'] ?? null,
            $address,
            'capture.desktop.exchange',
            $id,
            'success',
            $trusted,
        );

        // The agent's audit block is for the server only. The helper receives
        // the one-shot capability and stream parameters, nothing else.
        return Json::response($response, [
            'status' => 'success',
            'data' => [
                'id' => $id,
                'token' => $token,
                'expires_in' => $this->intValue($result, 'expires_in'),
                'format' => $this->stringValue($result, 'format'),
                'stream_method' => $this->stringValue($result, 'stream_method'),
                'stream_path' => $this->config->captureStreamPath,
                'stream_header' => $this->stringValue($result, 'stream_header'),
                'limits' => $limits,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $user
     */
    private function userId(array $user): string
    {
        $id = $user['id'] ?? null;
        if (!is_string($id) || $id === '' || strlen($id) > 128 || preg_match('/[\x00-\x1F\x7F]/', $id) === 1) {
            throw new HttpException(403, 'The session has no capture owner.');
        }

        return $id;
    }

    private function interfaceIndex(mixed $value): int
    {
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,8})\z/', $value) !== 1) {
            throw new HttpException(422, 'Invalid interface index.');
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $body
     * @param list<string> $allowed
     */
    private function assertFields(array $body, array $allowed): void
    {
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new HttpException(422, 'Unknown capture field.');
            }
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{capture_filter: string, snaplen: int, max_packets: int, max_bytes: int, max_seconds: int}
     */
    private function options(array $body): array
    {
        $filter = $body['capture_filter'] ?? '';
        if (!is_string($filter) || strlen($filter) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $filter) === 1) {
            throw new HttpException(422, 'Invalid capture filter.');
        }
        if (array_key_exists('labels', $body)) {
            $labels = $body['labels'];
            if (!is_array($labels)) {
                throw new HttpException(422, 'Invalid labels.');
            }
            foreach ($labels as $key => $value) {
                if (
                    !in_array($key, ['lab', 'node', 'interface'], true)
                    || !is_string($value)
                    || strlen($value) > 128
                    || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                ) {
                    throw new HttpException(422, 'Invalid labels.');
                }
            }
        }

        return [
            'capture_filter' => $filter,
            'snaplen' => $this->boundedInt($body, 'snaplen', 0, 0, 262144, true),
            'max_packets' => $this->boundedInt($body, 'max_packets', 100000, 0, 100000, false),
            'max_bytes' => $this->boundedInt($body, 'max_bytes', 16777216, 0, 67108864, false),
            'max_seconds' => $this->boundedInt($body, 'max_seconds', 300, 0, 3600, false),
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function boundedInt(array $body, string $key, int $default, int $min, int $max, bool $allowGap): int
    {
        if (!array_key_exists($key, $body)) {
            return $default;
        }
        $value = $body[$key];
        if (!is_int($value)) {
            throw new HttpException(422, 'Invalid ' . $key . '.');
        }
        if ($value === 0) {
            // The agent treats zero as "use the documented default".
            return $default;
        }
        if ($value < $min || $value > $max || ($allowGap && $value < 64)) {
            throw new HttpException(422, 'Invalid ' . $key . '.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, string> Empty for raw delivery
     */
    private function desktop(array $body): array
    {
        $delivery = $body['delivery'] ?? 'raw';
        if (!is_string($delivery) || !in_array($delivery, ['', 'raw', 'desktop'], true)) {
            throw new HttpException(422, 'Invalid capture delivery.');
        }
        if ($delivery !== 'desktop') {
            foreach (['launch_id', 'code_challenge', 'code_challenge_method'] as $key) {
                if (array_key_exists($key, $body)) {
                    throw new HttpException(422, 'Desktop fields are not allowed for raw delivery.');
                }
            }

            return [];
        }
        $launchID = $body['launch_id'] ?? null;
        $challenge = $body['code_challenge'] ?? null;
        $method = $body['code_challenge_method'] ?? null;
        if (
            !$this->validLaunchId($launchID)
            || !$this->isCapability($challenge)
            || $method !== 'S256'
        ) {
            throw new HttpException(422, 'Invalid desktop launch proof.');
        }

        /** @var string $launchID */
        /** @var string $challenge */
        return ['launch_id' => $launchID, 'code_challenge' => $challenge];
    }

    private function validLaunchId(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) >= 8
            && strlen($value) <= 128
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1
            && preg_match('/^[\x21-\x7e]+\z/', $value) === 1;
    }

    private function validVerifier(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) >= 43
            && strlen($value) <= 128
            && preg_match('/^[A-Za-z0-9._~-]+\z/', $value) === 1;
    }

    private function isCapability(mixed $value): bool
    {
        if (!is_string($value) || strlen($value) !== 43 || preg_match('/^[A-Za-z0-9_-]+\z/', $value) !== 1) {
            return false;
        }
        // The agent emits Go RawURLEncoding (43 chars, no padding). PHP's
        // base64_decode only understands the standard alphabet, so translate
        // '-'/'_' back to '+'/'/' before strict decoding. The regex above has
        // already rejected standard-base64 '+', '/' and '=' padding.
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded !== false && strlen($decoded) === 32;
    }

    private function capability(mixed $value): string
    {
        if (!$this->isCapability($value)) {
            throw new HttpException(502, 'The agent returned an invalid capture capability.');
        }

        /** @var string $value */
        return $value;
    }

    private function captureId(mixed $value, int $status = 502): string
    {
        if (!is_string($value) || preg_match(RouteId::HEX32_PATTERN, $value) !== 1) {
            throw new HttpException(
                $status,
                $status === 422 ? 'Invalid capture id.' : 'The agent returned an invalid capture id.',
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $defaults
     * @return array<string, int>
     */
    private function limits(array $result, ?array $defaults): array
    {
        $reported = $result['limits'] ?? null;
        $values = is_array($reported) ? $reported : [];
        $limits = [];
        foreach (['max_packets', 'max_bytes', 'max_seconds', 'snaplen'] as $key) {
            if (is_int($values[$key] ?? null)) {
                $limits[$key] = $values[$key];
                continue;
            }
            if ($defaults !== null && is_int($defaults[$key] ?? null)) {
                $limits[$key] = $defaults[$key];
                continue;
            }
            throw new HttpException(502, 'The agent returned invalid capture limits.');
        }

        return $limits;
    }

    /**
     * Only agent-validated audit metadata is logged. Unrecognized fields and
     * anything that looks like a secret are dropped before the audit write.
     *
     * @return array<string, string|int>
     */
    private function trustedAudit(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $audit = [];
        foreach (['lab_id', 'node_id'] as $key) {
            $candidate = $value[$key] ?? null;
            if (
                is_string($candidate)
                && $candidate !== ''
                && strlen($candidate) <= 128
                && preg_match('/[\x00-\x1F\x7F]/', $candidate) !== 1
            ) {
                $audit[$key] = $candidate;
            }
        }
        if (is_int($value['interface_index'] ?? null) && $value['interface_index'] >= 0) {
            $audit['interface_index'] = $value['interface_index'];
        }
        $user = $value['user_id'] ?? null;
        if (
            is_string($user)
            && $user !== ''
            && strlen($user) <= 128
            && preg_match('/[\x00-\x1F\x7F]/', $user) !== 1
        ) {
            $audit['user_id'] = $user;
        }

        return $audit;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function arrayValue(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (!is_array($value)) {
            throw new HttpException(502, 'The agent returned an incomplete capture response.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $source
     */
    private function intValue(array $source, string $key): int
    {
        $value = $source[$key] ?? null;
        if (!is_int($value)) {
            throw new HttpException(502, 'The agent returned an incomplete capture response.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $source
     */
    private function stringValue(array $source, string $key): string
    {
        $value = $source[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new HttpException(502, 'The agent returned an incomplete capture response.');
        }

        return $value;
    }

    private function address(ServerRequestInterface $request): string
    {
        return RequestIp::resolve($request->getServerParams(), $this->config->trustedProxies);
    }

    private function assertSecureTransport(ServerRequestInterface $request): void
    {
        $server = $request->getServerParams();
        // A client in front of a trusted proxy may legitimately carry a
        // forwarded protocol; an untrusted one must not be able to spoof TLS.
        if (isset($server['HTTP_X_FORWARDED_PROTO']) && !$this->trustedProxy((string) ($server['REMOTE_ADDR'] ?? ''))) {
            unset($server['HTTP_X_FORWARDED_PROTO']);
        }
        if (Config::requestIsHttps($server)) {
            return;
        }
        $address = $this->address($request);
        if ($address === '::1' || str_starts_with($address, '127.')) {
            // Loopback development servers only. The helper itself rejects any
            // remote plain-HTTP TeraLab URL before it sends the PKCE proof.
            return;
        }

        throw new HttpException(403, 'Desktop capture exchange requires HTTPS.');
    }

    private function trustedProxy(string $address): bool
    {
        foreach ($this->config->trustedProxies as $cidr) {
            if ($cidr === $address) {
                return true;
            }
            if (!str_contains($cidr, '/')) {
                continue;
            }
            [$subnet, $suffix] = explode('/', $cidr, 2);
            if (!ctype_digit($suffix)) {
                continue;
            }
            $network = @inet_pton($subnet);
            $peer = @inet_pton($address);
            if ($network === false || $peer === false || strlen($network) !== strlen($peer)) {
                continue;
            }
            $bits = (int) $suffix;
            $maximum = strlen($peer) * 8;
            if ($bits < 0 || $bits > $maximum) {
                continue;
            }
            $whole = intdiv($bits, 8);
            $remainder = $bits % 8;
            if ($whole > 0 && substr($network, 0, $whole) !== substr($peer, 0, $whole)) {
                continue;
            }
            if ($remainder === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $remainder)) & 0xFF;
            if ((ord($network[$whole]) & $mask) === (ord($peer[$whole]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
