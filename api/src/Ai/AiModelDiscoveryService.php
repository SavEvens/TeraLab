<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use TeraLab\Api\Auth\AuditLogger;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * On-demand OpenAI-compatible model discovery for one approved provider.
 *
 * Discovery performs a bounded GET <base>/models only, never persists
 * results, settings or credentials, sends no lab context, and never logs
 * request bodies, response bodies, headers or secrets. A transient request key
 * overrides an exactly target-bound stored session key; otherwise the request
 * is keyless. Provider egress policy is enforced by the shared registry and
 * transport on every discovery call.
 */
final class AiModelDiscoveryService
{
    public const MAX_RESPONSE_BYTES = 262144;
    public const MAX_MODELS = 200;
    public const MAX_MODEL_LENGTH = 128;

    public function __construct(
        private readonly Config $config,
        private readonly AiProviderRegistry $registry,
        private readonly AiSettingsService $settings,
        private readonly AiHttpClient $http,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @return array{
     *     provider: string,
     *     label: string,
     *     url: string,
     *     source: string,
     *     models: list<string>,
     *     truncated: bool
     * }
     */
    public function discover(
        string $userId,
        string $sessionId,
        array $body,
        string $clientIp,
    ): array {
        $started = hrtime(true);
        $providerId = '';
        $source = '';
        try {
            foreach (array_keys($body) as $key) {
                if (!in_array($key, ['provider', 'api_key'], true)) {
                    throw new HttpException(422, 'Unsupported model discovery field: ' . (string) $key . '.');
                }
            }
            $rawProvider = $body['provider'] ?? null;
            if (!is_string($rawProvider) || trim($rawProvider) === '') {
                throw new HttpException(422, 'provider is required.');
            }
            $requestedProvider = trim($rawProvider);
            if (strlen($requestedProvider) > 512 || preg_match('/[\x00-\x1F\x7F]/', $requestedProvider) === 1) {
                throw new HttpException(422, 'provider is invalid.');
            }
            if (!$this->settings->aiEnabled()) {
                throw new HttpException(409, 'The AI assistant is disabled by an administrator.');
            }
            $provider = $this->registry->findById($requestedProvider);
            if ($provider === null) {
                throw new HttpException(422, 'The selected model provider is not approved by an administrator.');
            }
            $source = $provider['source'];
            $providerId = $provider['id'];

            $transientKey = $this->transientKey($body);
            if ($transientKey !== null) {
                $apiKey = $transientKey;
            } else {
                $apiKey = $this->settings->providerApiKeyForProvider($sessionId, $provider);
            }

            $headers = ['Accept' => 'application/json'];
            if (is_string($apiKey) && $apiKey !== '') {
                $headers['Authorization'] = 'Bearer ' . $apiKey;
            }
            $url = AiProviderPolicy::modelsUrl($provider['url']);
            try {
                $response = $this->http->request(
                    'GET',
                    $url,
                    $headers,
                    '',
                    max(1, min(60, $this->config->aiRequestTimeout)),
                    self::MAX_RESPONSE_BYTES,
                    $provider['source'] === AiProviderRegistry::SOURCE_DATABASE,
                    $this->config->aiProviderLanOrigins,
                    $provider['id'],
                    $this->registry->approvedLanOrigin($provider['id']),
                );
            } catch (\Throwable $exception) {
                throw $this->mapTransportFailure($exception);
            }
            $status = $response['status'];
            if ($status < 200 || $status >= 300) {
                $message = in_array($status, [401, 403], true)
                    ? 'Model discovery was rejected (HTTP ' . $status . '). Check the provider URL and API key.'
                    : 'Model discovery failed (HTTP ' . $status . '). Check the provider URL and API key.';
                throw new HttpException(502, $message);
            }
            $decoded = json_decode($response['body'], true, 64);
            if (!is_array($decoded) || !array_key_exists('data', $decoded)
                || !is_array($decoded['data']) || !array_is_list($decoded['data'])
            ) {
                throw new HttpException(502, 'The model provider returned an invalid model list.');
            }
            $models = [];
            $seen = [];
            $truncated = false;
            foreach ($decoded['data'] as $item) {
                if (!is_array($item) || !is_string($item['id'] ?? null)) {
                    continue;
                }
                $model = trim($item['id']);
                if ($model === '' || strlen($model) > self::MAX_MODEL_LENGTH
                    || preg_match('//u', $model) !== 1
                    || preg_match('/[\x00-\x1F\x7F]/', $model) === 1
                ) {
                    continue;
                }
                if (isset($seen[$model])) {
                    continue;
                }
                if (count($models) >= self::MAX_MODELS) {
                    $truncated = true;
                    break;
                }
                $seen[$model] = true;
                $models[] = $model;
            }
            $this->audit->log(
                $userId,
                $clientIp,
                'ai.models.discover',
                $provider['id'],
                'success',
                [
                    'provider' => $provider['id'],
                    'source' => $source,
                    'model_count' => count($models),
                    'truncated' => $truncated,
                    'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
                ],
            );

            return [
                'provider' => $provider['id'],
                'label' => $provider['label'],
                'url' => $provider['url'],
                'source' => $source,
                'models' => $models,
                'truncated' => $truncated,
            ];
        } catch (\Throwable $exception) {
            $status = $exception instanceof HttpException ? $exception->status : 500;
            $this->audit->log(
                $userId,
                $clientIp,
                'ai.models.discover',
                $providerId !== '' ? $providerId : null,
                'failure',
                [
                    'provider' => $providerId !== '' ? substr($providerId, 0, 128) : '',
                    'source' => $source,
                    'error_code' => 'http_' . $status,
                    'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
                ],
            );
            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function transientKey(array $body): ?string
    {
        if (!array_key_exists('api_key', $body)) {
            return null;
        }
        $value = $body['api_key'];
        if (!is_string($value)) {
            throw new HttpException(422, 'api_key must be a string.');
        }
        if (trim($value) === '') {
            return null;
        }
        if (strlen($value) > 2048 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new HttpException(422, 'api_key is invalid.');
        }

        return $value;
    }

    private function mapTransportFailure(\Throwable $exception): HttpException
    {
        $reason = $exception->getMessage();

        return match ($reason) {
            'timeout' => new HttpException(504, 'The model provider timed out.'),
            'response_too_large' => new HttpException(502, 'The model provider response was too large.'),
            'egress_blocked' => new HttpException(
                502,
                'The model provider destination is blocked by the outbound security policy.',
            ),
            'egress_dns_failed' => new HttpException(
                502,
                'The model provider host could not be resolved securely.',
            ),
            'egress_unsupported' => new HttpException(
                502,
                'The model provider connection policy cannot be enforced by this server.',
            ),
            default => new HttpException(502, 'The model provider connection failed.'),
        };
    }
}
