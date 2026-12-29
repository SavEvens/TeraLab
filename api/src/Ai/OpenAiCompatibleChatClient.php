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

    public function __construct(
        private readonly Config $config,
        private readonly AiHttpClient $http,
    ) {
    }

    /**
     * @return array{content: string, model: string}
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
        $content = $this->complete($endpoint, $model, $apiKey, $messages, $maxTokens);
        $maxAnswer = $maxAnswerBytes === null ? self::MAX_ANSWER_BYTES : max(1024, min(262144, $maxAnswerBytes));
        if (strlen($content) > $maxAnswer) {
            if ($maxAnswerBytes !== null) {
                throw new HttpException(502, 'The model provider answer exceeded the maximum size limit.');
            }
            $content = TextTruncator::truncate($content, $maxAnswer);
        }

        return ['content' => $content, 'model' => $model];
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

    /**
     * @param list<array{role: string, content: string}> $messages
     */
    private function complete(
        string $endpoint,
        string $model,
        ?string $apiKey,
        array $messages,
        int $maxTokens,
    ): string {
        $endpoint = $this->approvedEndpoint($endpoint);
        $model = trim($model);
        if ($model === '' || strlen($model) > 128 || preg_match('//u', $model) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $model) === 1
        ) {
            throw new HttpException(422, 'A valid model name is required.');
        }
        $url = str_ends_with($endpoint, '/chat/completions')
            ? $endpoint
            : $endpoint . '/chat/completions';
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
            );
        } catch (\Throwable $exception) {
            $reason = $exception->getMessage();
            if ($reason === 'timeout') {
                throw new HttpException(504, 'The model provider timed out.');
            }
            if ($reason === 'response_too_large') {
                throw new HttpException(502, 'The model provider response was too large.');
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

        return $content;
    }

    private function approvedEndpoint(string $endpoint): string
    {
        $endpoint = rtrim(trim($endpoint), '/');
        foreach ($this->config->aiProviders as $provider) {
            if ($provider['url'] === $endpoint) {
                return $endpoint;
            }
        }

        throw new HttpException(422, 'The selected model endpoint is not approved by an administrator.');
    }
}
