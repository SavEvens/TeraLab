<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use Closure;
use RuntimeException;

/**
 * Bounded outbound HTTP transport for administrator-approved model and MCP
 * endpoints. Redirects are disabled and response bodies are capped.
 *
 * Tests inject a closure with the same signature; production uses cURL when
 * available and falls back to PHP streams. Request headers/body are never
 * included in thrown errors or logs.
 */
final class AiHttpClient
{
    /** @var Closure(string, string, array<string, string>, string, int, int): mixed */
    private Closure $transport;

    /**
     * @param Closure(string, string, array<string, string>, string, int, int): mixed|null $transport
     */
    public function __construct(?Closure $transport = null)
    {
        $this->transport = $transport ?? self::defaultTransport(...);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     * @return array{status: int, body: string}
     */
    public function postJson(
        string $url,
        array $headers,
        array $payload,
        int $timeoutSeconds,
        int $maxResponseBytes = 1048576,
    ): array {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept'] = $headers['Accept'] ?? 'application/json';
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->request('POST', $url, $headers, $body, $timeoutSeconds, $maxResponseBytes);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxResponseBytes = 1048576,
    ): array {
        $timeout = max(1, min(120, $timeoutSeconds));
        $limit = max(512, $maxResponseBytes);
        $result = ($this->transport)($method, $url, $headers, $body, $timeout, $limit);
        if (!is_array($result) || !array_key_exists('status', $result) || !array_key_exists('body', $result)
            || !is_int($result['status']) || !is_string($result['body'])
        ) {
            throw new RuntimeException('transport_error');
        }
        if (strlen($result['body']) > $limit) {
            throw new RuntimeException('response_too_large');
        }

        return ['status' => $result['status'], 'body' => $result['body']];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function defaultTransport(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxResponseBytes,
    ): array {
        if (function_exists('curl_init')) {
            return self::curlRequest($method, $url, $headers, $body, $timeoutSeconds, $maxResponseBytes);
        }

        return self::streamRequest($method, $url, $headers, $body, $timeoutSeconds, $maxResponseBytes);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function curlRequest(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxResponseBytes,
    ): array {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('transport_error');
        }
        $headerLines = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]+\z/', $name) !== 1
                || preg_match('/[\r\n]/', $value) === 1
            ) {
                curl_close($handle);
                throw new RuntimeException('invalid_header');
            }
            $headerLines[] = $name . ': ' . $value;
        }
        $received = '';
        $tooLarge = false;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$received, &$tooLarge, $maxResponseBytes): int {
                if (strlen($received) + strlen($chunk) > $maxResponseBytes) {
                    $tooLarge = true;

                    return 0;
                }
                $received .= $chunk;

                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($method !== 'GET' && $body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $ok = curl_exec($handle);
        $error = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($tooLarge) {
            throw new RuntimeException('response_too_large');
        }
        if ($ok === false) {
            throw new RuntimeException($error === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'transport_error');
        }

        return ['status' => $status, 'body' => $received];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private static function streamRequest(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxResponseBytes,
    ): array {
        $headerLines = [];
        foreach ($headers as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]+\z/', $name) !== 1
                || preg_match('/[\r\n]/', $value) === 1
            ) {
                throw new RuntimeException('invalid_header');
            }
            $headerLines[] = $name . ': ' . $value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => $body,
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);
        $handle = @fopen($url, 'rb', false, $context);
        if ($handle === false) {
            throw new RuntimeException('transport_error');
        }
        $response = stream_get_contents($handle, $maxResponseBytes + 1);
        $meta = stream_get_meta_data($handle);
        fclose($handle);
        if (!is_string($response)) {
            throw new RuntimeException('transport_error');
        }
        if (strlen($response) > $maxResponseBytes) {
            throw new RuntimeException('response_too_large');
        }
        if ($meta['timed_out'] === true) {
            throw new RuntimeException('timeout');
        }
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return ['status' => $status, 'body' => $response];
    }
}
