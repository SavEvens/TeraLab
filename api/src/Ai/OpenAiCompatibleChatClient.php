<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;

/**
 * Small server-side OpenAI-compatible chat-completions adapter.
 *
 * Only administrator-approved endpoints are called. The model request is
 * bounded, never logs request/response bodies or credentials, and treats
 * laboratory evidence as data rather than authority for mutations.
 */
final class OpenAiCompatibleChatClient
{
    public const MAX_ANSWER_BYTES = 65536;

    /** Provider finish_reason values that truthfully mean a length cutoff. */
    private const LENGTH_FINISH_REASONS = ['length', 'max_tokens', 'max_output_tokens'];

    private readonly AiProviderRegistry $registry;

    public function __construct(
        private readonly Config $config,
        private readonly AiHttpClient $http,
        ?AiProviderRegistry $registry = null,
    ) {
        $this->registry = $registry ?? new AiProviderRegistry($config);
    }

    /**
     * @return array{content: string, model: string, truncated: bool, truncation_reason: ?string}
     */
    public function chat(
        string $endpoint,
        string $model,
        ?string $apiKey,
        string $systemPrompt,
        string $userPrompt,
        ?int $maxTokens = null,
        ?int $maxAnswerBytes = null,
    ): array {
        $maxTokens = $maxTokens ?? $this->config->aiMaxOutputTokens;
        $maxTokens = max(1, min(8192, $maxTokens));
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ];
        $completed = $this->complete($endpoint, $model, $apiKey, $messages, $maxTokens);
        $content = $completed['content'];
        $maxAnswer = $maxAnswerBytes === null ? self::MAX_ANSWER_BYTES : max(1024, min(262144, $maxAnswerBytes));
        $truncationReason = null;
        if (strlen($content) > $maxAnswer) {
            if ($maxAnswerBytes !== null) {
                throw new HttpException(502, 'The model provider answer exceeded the maximum size limit.');
            }
            $content = TextTruncator::truncate($content, $maxAnswer);
            $truncationReason = 'server_byte_limit';
        } elseif ($this->isLengthFinishReason($completed['finish_reason'])) {
            $truncationReason = 'provider_length';
        }

        return [
            'content' => $content,
            'model' => $model,
            'truncated' => $truncationReason !== null,
            'truncation_reason' => $truncationReason,
        ];
    }

    public function probe(string $endpoint, string $model, ?string $apiKey): void
    {
        $this->complete(
            $endpoint,
            $model,
            $apiKey,
            [
                ['role' => 'system', 'content' => 'You are a connectivity probe. Reply with OK only.'],
                ['role' => 'user', 'content' => 'Connectivity check.'],
            ],
            min(16, $this->config->aiMaxOutputTokens),
        );
    }

    private function isLengthFinishReason(?string $finishReason): bool
    {
        return $finishReason !== null && in_array($finishReason, self::LENGTH_FINISH_REASONS, true);
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @return array{content: string, finish_reason: ?string}
     */
    private function complete(
        string $endpoint,
        string $model,
        ?string $apiKey,
        array $messages,
        int $maxTokens,
    ): array {
        $provider = $this->approvedProvider($endpoint);
        $endpoint = $provider['url'];
        $model = trim($model);
        if ($model === '' || strlen($model) > 128 || preg_match('//u', $model) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $model) === 1
        ) {
            throw new HttpException(422, 'A valid model name is required.');
        }
        $url = AiProviderPolicy::chatCompletionsUrl($endpoint);
        $headers = ['Accept' => 'application/json'];
        if (is_string($apiKey) && trim($apiKey) !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => 0.2,
            'stream' => false,
        ];
        try {
            $response = $this->http->postJson(
                $url,
                $headers,
                $payload,
                max(1, min(120, $this->config->aiRequestTimeout)),
                1048576,
                $provider['source'] === AiProviderRegistry::SOURCE_DATABASE,
                $this->config->aiProviderLanOrigins,
                $provider['id'],
                $this->registry->approvedLanOrigin($provider['id']),
            );
        } catch (\Throwable $exception) {
            $reason = $exception->getMessage();
            if ($reason === 'timeout') {
                throw new HttpException(504, 'The model provider timed out.');
            }
            if ($reason === 'response_too_large') {
                throw new HttpException(502, 'The model provider response was too large.');
            }
            if ($reason === 'egress_blocked') {
                throw new HttpException(502, 'The model provider destination is blocked by the outbound security policy.');
            }
            if ($reason === 'egress_dns_failed') {
                throw new HttpException(502, 'The model provider host could not be resolved securely.');
            }
            if ($reason === 'egress_unsupported') {
                throw new HttpException(502, 'The model provider connection policy cannot be enforced by this server.');
            }
            throw new HttpException(502, 'The model provider connection failed.');
        }
        $status = $response['status'];
        if ($status < 200 || $status >= 300) {
            throw new HttpException(
                502,
                'The model provider rejected the request (HTTP ' . $status . '). Check the endpoint, model and API key.',
            );
        }
        $decoded = json_decode($response['body'], true, 64);
        if (!is_array($decoded)) {
            throw new HttpException(502, 'The model provider returned an invalid response.');
        }
        $choices = $decoded['choices'] ?? null;
        if (!is_array($choices) || $choices === []) {
            throw new HttpException(502, 'The model provider returned an empty response.');
        }
        $first = $choices[0] ?? null;
        $message = is_array($first) ? ($first['message'] ?? null) : null;
        $content = is_array($message) ? ($message['content'] ?? null) : null;
        if (!is_string($content) || trim($content) === '') {
            throw new HttpException(502, 'The model provider returned an empty answer.');
        }
        $finishReason = null;
        $rawFinishReason = $first['finish_reason'] ?? null;
        if (is_string($rawFinishReason)) {
            $candidate = strtolower(trim($rawFinishReason));
            if ($candidate !== '') {
                $finishReason = $candidate;
            }
        }

        return ['content' => $content, 'finish_reason' => $finishReason];
    }

    /**
     * @return array{id: string, label: string, url: string, models: list<string>, source: string, read_only: bool}
     */
    private function approvedProvider(string $endpoint): array
    {
        $provider = $this->registry->findByEndpoint($endpoint);
        if ($provider === null) {
            throw new HttpException(422, 'The selected model endpoint is not approved by an administrator.');
        }

        return $provider;
    }
}
