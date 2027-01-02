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
 * Trusted configuration/env endpoints keep the existing bounded HTTP/stream
 * transport. Browser-created model providers additionally use the strict
 * managed destination policy: HTTP and HTTPS are supported, public DNS
 * resolution is validated and pinned at the actual cURL transport, exact
 * operator-approved LAN literal origins are rechecked per request, proxies
 * and redirects are disabled, TLS verification stays enabled for HTTPS, and
 * the request fails closed when a policy-enforcing transport is unavailable.
 *
 * Tests inject a closure with the same signature; request headers/body are
 * never included in thrown errors or logs.
 */
final class AiHttpClient
{
    /** @var Closure|null */
    private ?Closure $transport;

    /** @var Closure(string): array<int, string> */
    private Closure $resolver;

    private bool $curlAvailable;

    /**
     * Test seam for the policy-enforcing cURL path. Production leaves this
     * null and uses the internal cURL transport with pinned DNS/proxy-off
     * options.
     *
     * @var Closure(string, string, array<string, string>, string, int, int, array{host: string, port: int, is_ip: bool, is_lan: bool, scheme: string}, list<string>): mixed|null
     */
    private ?Closure $curlExecutor;

    /**
     * @param Closure(string, string, array<string, string>, string, int, int): mixed|null $transport
     * @param Closure(string): array<int, string>|null $resolver
     * @param Closure(string, string, array<string, string>, string, int, int, array{host: string, port: int, is_ip: bool, is_lan: bool, scheme: string}, list<string>): mixed|null $curlExecutor
     */
    public function __construct(
        ?Closure $transport = null,
        ?Closure $resolver = null,
        ?bool $curlAvailable = null,
        ?Closure $curlExecutor = null,
    ) {
        $this->transport = $transport;
        $this->resolver = $resolver ?? AiProviderPolicy::resolveHost(...);
        $this->curlAvailable = $curlAvailable ?? function_exists('curl_init');
        $this->curlExecutor = $curlExecutor;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     * @param list<string> $allowedLanOrigins
     * @param string|null $managedProviderId
     * @param string|null $approvedLanOrigin
     * @return array{status: int, body: string}
     */
    public function postJson(
        string $url,
        array $headers,
        array $payload,
        int $timeoutSeconds,
        int $maxResponseBytes = 1048576,
        bool $strictManagedEgress = false,
        array $allowedLanOrigins = [],
        ?string $managedProviderId = null,
        ?string $approvedLanOrigin = null,
    ): array {
        $headers['Content-Type'] = 'application/json';
        $headers['Accept'] = $headers['Accept'] ?? 'application/json';
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->request(
            'POST',
            $url,
            $headers,
            $body,
            $timeoutSeconds,
            $maxResponseBytes,
            $strictManagedEgress,
            $allowedLanOrigins,
            $managedProviderId,
            $approvedLanOrigin,
        );
    }

    /**
     * @param array<string, string> $headers
     * @param list<string> $allowedLanOrigins
     * @param string|null $managedProviderId
     * @param string|null $approvedLanOrigin
     * @return array{status: int, body: string}
     */
    public function request(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxResponseBytes = 1048576,
        bool $strictManagedEgress = false,
        array $allowedLanOrigins = [],
        ?string $managedProviderId = null,
        ?string $approvedLanOrigin = null,
    ): array {
        $timeout = max(1, min(120, $timeoutSeconds));
        $limit = max(512, $maxResponseBytes);
        if (AiProviderPolicy::isProtectedMetadataUrl($url)) {
            throw new RuntimeException('egress_blocked');
        }
        if ($strictManagedEgress) {
            $target = AiProviderPolicy::validateStrictRequestUrl(
                $url,
                $allowedLanOrigins,
                $managedProviderId,
                $approvedLanOrigin,
            );
            if ($target['is_ip']) {
                $addresses = [$target['host']];
                if (!$target['is_lan']) {
                    $addresses = AiProviderPolicy::assertPublicAddresses($addresses);
                }
            } else {
                try {
                    $addresses = ($this->resolver)($target['host']);
                } catch (\Throwable) {
                    throw new RuntimeException('egress_dns_failed');
                }
                $addresses = AiProviderPolicy::assertPublicAddresses($addresses);
            }
            if ($this->transport !== null) {
                $result = ($this->transport)($method, $url, $headers, $body, $timeout, $limit);
            } elseif ($this->curlExecutor !== null) {
                $result = ($this->curlExecutor)(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $timeout,
                    $limit,
                    $target,
                    $addresses,
                );
            } elseif ($this->curlAvailable) {
                $result = self::curlRequest(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $timeout,
                    $limit,
                    $target,
                    $addresses,
                );
            } else {
                // The streams fallback cannot pin a validated DNS result or
                // guarantee proxy bypass; fail closed for untrusted endpoints.
                throw new RuntimeException('egress_unsupported');
            }
        } elseif ($this->transport !== null) {
            $result = ($this->transport)($method, $url, $headers, $body, $timeout, $limit);
        } elseif ($this->curlAvailable) {
            $result = self::curlRequest($method, $url, $headers, $body, $timeout, $limit);
        } else {
            $result = self::streamRequest($method, $url, $headers, $body, $timeout, $limit);
        }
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
     * @param array{host: string, port: int, is_ip: bool, is_lan: bool, scheme: string}|null $strictTarget
     * @param list<string> $resolvedAddresses
     * @return array{status: int, body: string}
     */
    private static function curlRequest(
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutSeconds,
        int $maxResponseBytes,
        ?array $strictTarget = null,
        array $resolvedAddresses = [],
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
        if ($strictTarget !== null) {
            // Never let an environment/configured proxy bypass the pinned
            // destination decision; redirects stay disabled and TLS stays
            // verified for HTTPS.
            $options = array_replace($options, self::strictTransportOptions());
            if (!$strictTarget['is_ip']) {
                $entries = self::curlResolveEntries($strictTarget, $resolvedAddresses);
                if ($entries !== []) {
                    $options[CURLOPT_RESOLVE] = $entries;
                }
            }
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
     * cURL options enforced for strict managed egress: no environment/configured
     * proxy, no redirects, HTTP/HTTPS protocols only and TLS verification on
     * (used when the scheme is HTTPS).
     *
     * @return array<int, mixed>
     */
    public static function strictTransportOptions(): array
    {
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROXY')) {
            $options[CURLOPT_PROXY] = '';
        }
        if (defined('CURLOPT_NOPROXY')) {
            $options[CURLOPT_NOPROXY] = '*';
        }
        if (defined('CURLOPT_PROTOCOLS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        return $options;
    }

    /**
     * @param array{host: string, port: int, is_ip: bool, is_lan: bool, scheme: string} $target
     * @param list<string> $resolvedAddresses
     * @return list<string>
     */
    public static function curlResolveEntries(array $target, array $resolvedAddresses): array
    {
        if ($target['is_ip'] || $resolvedAddresses === []) {
            return [];
        }
        $formatted = array_map(
            static fn (string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address,
            $resolvedAddresses,
        );

        return [$target['host'] . ':' . $target['port'] . ':' . implode(',', $formatted)];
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
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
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
