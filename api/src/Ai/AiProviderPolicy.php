<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use InvalidArgumentException;
use RuntimeException;

/**
 * Canonical URL helpers and the strict public-egress policy for
 * administrator-created model providers.
 *
 * Configuration/env providers are trusted operator configuration and keep the
 * existing bounded URL rules. Browser-created providers are restricted to
 * public HTTPS destinations whose resolved addresses are checked and pinned
 * at the actual outbound transport (including every discovery/completion).
 */
final class AiProviderPolicy
{
    public const MAX_URL_BYTES = 512;
    public const MAX_LABEL_BYTES = 120;

    /**
     * Canonicalize a managed (browser-created) provider base URL.
     *
     * Host-only URLs use the common OpenAI-compatible `/v1` base; explicit
     * path prefixes are preserved. A legacy `/chat/completions` suffix is
     * removed so chat routing stays on the same path without adding `/v1` to a
     * root-style legacy endpoint.
     */
    public static function normalizeManagedBaseUrl(string $raw): string
    {
        $url = trim($raw);
        if ($url === '' || strlen($url) > self::MAX_URL_BYTES
            || preg_match('//u', $url) !== 1
            || preg_match('/[\x00-\x20\x7F]/', $url) === 1
        ) {
            throw new InvalidArgumentException('Provider URL must be a valid public HTTPS URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Provider URL must be a valid public HTTPS URL.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Provider URL must use HTTPS.');
        }
        if (isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Provider URL must not include credentials, a query or a fragment.');
        }
        $hostRaw = (string) ($parts['host'] ?? '');
        if ($hostRaw === '') {
            throw new InvalidArgumentException('Provider URL must include a public hostname.');
        }
        $host = self::normalizePublicHost($hostRaw);
        $port = null;
        if (array_key_exists('port', $parts)) {
            $port = self::validPort($parts['port']);
            if ($port === null) {
                throw new InvalidArgumentException('Provider URL port is invalid.');
            }
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && !str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Provider URL path is invalid.');
        }
        if ($path !== '' && (preg_match('/[\x00-\x20\x7F\\\\]/', $path) === 1
            || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1
            || str_contains($path, '//'))
        ) {
            throw new InvalidArgumentException('Provider URL path is invalid.');
        }
        $path = rtrim($path, '/');
        $legacyChatSuffix = str_ends_with($path, '/chat/completions');
        if ($legacyChatSuffix) {
            $path = substr($path, 0, -strlen('/chat/completions'));
            $path = rtrim($path, '/');
        } elseif ($path === '') {
            $path = '/v1';
        }
        $authority = $host;
        if ($port !== null && $port !== 443) {
            $authority .= ':' . $port;
        }

        return 'https://' . $authority . $path;
    }

    public static function defaultLabelForUrl(string $normalizedUrl): string
    {
        $parts = parse_url($normalizedUrl);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        if ($host === '') {
            return 'model-provider';
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        $host = strtolower($host);

        return strlen($host) > self::MAX_LABEL_BYTES ? substr($host, 0, self::MAX_LABEL_BYTES) : $host;
    }

    public static function validateLabel(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Provider label must be a string.');
        }
        $label = trim($value);
        if ($label === '' || strlen($label) > self::MAX_LABEL_BYTES
            || preg_match('//u', $label) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $label) === 1
        ) {
            throw new InvalidArgumentException('Provider label must be 1-120 printable characters.');
        }

        return $label;
    }

    public static function modelsUrl(string $endpoint): string
    {
        $base = self::stripChatCompletionsSuffix($endpoint);
        $base = rtrim($base, '/');

        return $base . '/models';
    }

    public static function chatCompletionsUrl(string $endpoint): string
    {
        $endpoint = rtrim(trim($endpoint), '/');
        if (str_ends_with($endpoint, '/chat/completions')) {
            return $endpoint;
        }

        return $endpoint . '/chat/completions';
    }

    /**
     * Key used for deterministic provider URL collision detection. Different
     * trailing-slash or legacy `/chat/completions` spellings of one API base
     * collide deliberately.
     */
    public static function collisionKey(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return strtolower(rtrim(trim($url), '/'));
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if (($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) {
            $port = null;
        }
        $path = self::stripChatCompletionsSuffix((string) ($parts['path'] ?? ''));
        $path = rtrim($path, '/');

        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . $path;
    }

    /**
     * Validate a destination URL for a strict public HTTPS request and return
     * the host/port needed for resolution and connection pinning. Throws
     * RuntimeException('egress_blocked') when the destination is not eligible.
     *
     * @return array{host: string, port: int, is_ip: bool}
     */
    public static function validateStrictRequestUrl(string $url): array
    {
        if (strlen($url) > self::MAX_URL_BYTES || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new RuntimeException('egress_blocked');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new RuntimeException('egress_blocked');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new RuntimeException('egress_blocked');
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && (preg_match('/[\x00-\x20\x7F\\\\]/', $path) === 1
            || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1)
        ) {
            throw new RuntimeException('egress_blocked');
        }
        $hostRaw = (string) ($parts['host'] ?? '');
        if ($hostRaw === '') {
            throw new RuntimeException('egress_blocked');
        }
        $normalizedHost = self::normalizePublicHost($hostRaw);
        $host = str_starts_with($normalizedHost, '[') && str_ends_with($normalizedHost, ']')
            ? substr($normalizedHost, 1, -1)
            : $normalizedHost;
        $port = 443;
        if (array_key_exists('port', $parts)) {
            $parsedPort = self::validPort($parts['port']);
            if ($parsedPort === null) {
                throw new RuntimeException('egress_blocked');
            }
            $port = $parsedPort;
        }

        return [
            'host' => $host,
            'port' => $port,
            'is_ip' => filter_var($host, FILTER_VALIDATE_IP) !== false,
        ];
    }

    /**
     * @param list<mixed> $addresses
     * @return list<string>
     */
    public static function assertPublicAddresses(array $addresses): array
    {
        if ($addresses === []) {
            throw new RuntimeException('egress_dns_failed');
        }
        $public = [];
        foreach ($addresses as $address) {
            if (!is_string($address) || !self::isPublicAddress($address)) {
                throw new RuntimeException('egress_blocked');
            }
            if (!in_array($address, $public, true)) {
                $public[] = $address;
            }
        }
        return $public;
    }

    /**
     * @return list<string>
     */
    public static function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $addresses = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                if ($ip !== '') {
                    $addresses[] = $ip;
                }
            }
        }
        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (is_string($record['ipv6'] ?? null) && $record['ipv6'] !== '') {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    public static function isPublicAddress(string $ip): bool
    {
        $ip = trim($ip);
        if ($ip === '' || str_contains($ip, '%')) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            foreach ([
                ['0.0.0.0', 8],
                ['10.0.0.0', 8],
                ['100.64.0.0', 10],
                ['127.0.0.0', 8],
                ['169.254.0.0', 16],
                ['172.16.0.0', 12],
                ['192.0.0.0', 24],
                ['192.0.2.0', 24],
                ['192.88.99.0', 24],
                ['192.168.0.0', 16],
                ['198.18.0.0', 15],
                ['198.51.100.0', 24],
                ['203.0.113.0', 24],
                ['224.0.0.0', 4],
                ['240.0.0.0', 4],
            ] as [$network, $bits]) {
                $netLong = ip2long($network);
                if ($netLong === false) {
                    continue;
                }
                $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
                if (($long & $mask) === ($netLong & $mask)) {
                    return false;
                }
            }

            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $binary = inet_pton($ip);
        if (!is_string($binary) || strlen($binary) !== 16) {
            return false;
        }
        // Only global unicast (2000::/3) is eligible; reject transition,
        // documentation, loopback, link-local, ULA, multicast and mapped forms.
        if ((ord($binary[0]) & 0xE0) !== 0x20) {
            return false;
        }
        foreach ([
            ['2001:0:0:0:0:0:0:0', 32], // Teredo
            ['2001:2:0:0:0:0:0:0', 48], // benchmarking
            ['2001:10:0:0:0:0:0:0', 28], // ORCHID
            ['2001:20:0:0:0:0:0:0', 28], // ORCHIDv2
            ['2001:db8:0:0:0:0:0:0', 32], // documentation
            ['2002:0:0:0:0:0:0:0', 16], // 6to4
        ] as [$network, $bits]) {
            if (self::ipv6InPrefix($binary, $network, $bits)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate and canonicalize a public hostname or IP literal for managed
     * provider URLs. Private/link-local/reserved literals and ambiguous legacy
     * numeric forms are rejected without performing DNS or any outbound call.
     */
    private static function normalizePublicHost(string $hostRaw): string
    {
        $raw = strtolower($hostRaw);
        if (str_starts_with($raw, '[') || str_ends_with($raw, ']')) {
            if (!str_starts_with($raw, '[') || !str_ends_with($raw, ']')) {
                throw new InvalidArgumentException('Provider URL host is invalid.');
            }
            $inner = substr($raw, 1, -1);
            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
                || !self::isPublicAddress($inner)
            ) {
                throw new InvalidArgumentException('Provider URL must use a public destination host.');
            }
            $packed = inet_pton($inner);
            $canonical = is_string($packed) ? inet_ntop($packed) : $inner;
            if (!is_string($canonical) || $canonical === '') {
                throw new InvalidArgumentException('Provider URL host is invalid.');
            }

            return '[' . strtolower($canonical) . ']';
        }
        if (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (!self::isPublicAddress($raw)) {
                throw new InvalidArgumentException('Provider URL must use a public destination host.');
            }

            return $raw;
        }
        if (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if (!self::isPublicAddress($raw)) {
                throw new InvalidArgumentException('Provider URL must use a public destination host.');
            }
            $packed = inet_pton($raw);
            $canonical = is_string($packed) ? inet_ntop($packed) : $raw;

            return '[' . strtolower((string) $canonical) . ']';
        }
        if (strlen($raw) > 253 || $raw === '' || str_ends_with($raw, '.') || str_contains($raw, '*')
            || str_contains($raw, '_') || str_contains($raw, ':') || str_contains($raw, '%')
        ) {
            throw new InvalidArgumentException('Provider URL must use a valid public hostname.');
        }
        if ($raw === 'localhost' || str_ends_with($raw, '.localhost')
            || str_ends_with($raw, '.local') || str_ends_with($raw, '.internal')
            || str_ends_with($raw, '.home.arpa')
        ) {
            throw new InvalidArgumentException('Provider URL must use a public destination host.');
        }
        $labels = explode('.', $raw);
        if (count($labels) < 2) {
            throw new InvalidArgumentException('Provider URL must use a valid public hostname.');
        }
        foreach ($labels as $index => $label) {
            if ($label === '' || strlen($label) > 63
                || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/', $label) !== 1
            ) {
                throw new InvalidArgumentException('Provider URL must use a valid public hostname.');
            }
            if ($index === count($labels) - 1
                && preg_match('/^(?:[a-z][a-z0-9-]*|xn--[a-z0-9-]+)\z/', $label) !== 1
            ) {
                throw new InvalidArgumentException('Provider URL must use a valid public hostname.');
            }
        }

        return $raw;
    }

    private static function validPort(mixed $raw): ?int
    {
        if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
            return null;
        }
        $port = (int) $raw;
        if ($port < 1 || $port > 65535) {
            return null;
        }

        return $port;
    }

    private static function stripChatCompletionsSuffix(string $endpoint): string
    {
        $endpoint = rtrim(trim($endpoint), '/');
        if (str_ends_with($endpoint, '/chat/completions')) {
            $endpoint = substr($endpoint, 0, -strlen('/chat/completions'));
        }

        return rtrim($endpoint, '/');
    }

    private static function ipv6InPrefix(string $binary, string $network, int $bits): bool
    {
        $net = inet_pton($network);
        if (!is_string($net) || strlen($net) !== 16) {
            return false;
        }
        $full = intdiv($bits, 8);
        $rem = $bits % 8;
        if (substr($binary, 0, $full) !== substr($net, 0, $full)) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;

        return (ord($binary[$full]) & $mask) === (ord($net[$full]) & $mask);
    }
}
