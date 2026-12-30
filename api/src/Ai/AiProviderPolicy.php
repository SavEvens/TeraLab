<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use InvalidArgumentException;
use RuntimeException;

/**
 * Canonical URL helpers and the strict managed-egress policy for
 * administrator-created model providers.
 *
 * Configuration/env providers are trusted operator configuration and keep the
 * bounded URL rules (HTTP or HTTPS). Browser-created providers accept HTTP or
 * HTTPS public destinations whose resolved addresses are checked and pinned
 * at the actual outbound transport (including every discovery/completion).
 * Private LAN literals are permitted only for exact scheme + canonical IP
 * literal + port origins explicitly configured by the server operator.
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
     *
     * @param list<string> $lanOrigins Operator-approved exact LAN origins.
     */
    public static function normalizeManagedBaseUrl(string $raw, array $lanOrigins = []): string
    {
        $url = trim($raw);
        if ($url === '' || strlen($url) > self::MAX_URL_BYTES
            || preg_match('//u', $url) !== 1
            || preg_match('/[\x00-\x20\x7F]/', $url) === 1
        ) {
            throw new InvalidArgumentException('Provider URL must be a valid HTTP or HTTPS URL.');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Provider URL must be a valid HTTP or HTTPS URL.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Provider URL must use HTTP or HTTPS.');
        }
        if (isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Provider URL must not include credentials, a query or a fragment.');
        }
        $hostRaw = (string) ($parts['host'] ?? '');
        if ($hostRaw === '') {
            throw new InvalidArgumentException('Provider URL must include a destination host.');
        }
        $port = null;
        if (array_key_exists('port', $parts)) {
            $port = self::validPort($parts['port']);
            if ($port === null) {
                throw new InvalidArgumentException('Provider URL port is invalid.');
            }
        }
        $effectivePort = $port ?? self::defaultPort($scheme);
        $allowed = self::normalizeLanOrigins($lanOrigins);
        $hostInfo = self::assessHost($hostRaw, $scheme, $effectivePort, $allowed);
        $host = $hostInfo['url_host'];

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
        if ($port !== null && $port !== self::defaultPort($scheme)) {
            $authority .= ':' . $port;
        }

        return $scheme . '://' . $authority . $path;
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
     * collide deliberately; HTTP and HTTPS remain distinct schemes.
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
     * Normalize an operator-configured allowlist of exact private LAN origins.
     * Entries are canonical `scheme://IP-literal:port` strings; wildcards,
     * CIDRs, hostnames, paths, credentials and ineligible address classes are
     * dropped (default deny).
     *
     * @return list<string>
     */
    public static function normalizeLanOrigins(mixed $raw): array
    {
        $items = [];
        if (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item)) {
                    $items[] = $item;
                }
            }
        }
        $origins = [];
        foreach ($items as $item) {
            $origin = self::normalizeLanOrigin($item);
            if ($origin !== null && !in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }

        return $origins;
    }

    /**
     * Normalize one exact private LAN origin. Returns null for any non-literal
     * host, scope operator, path or ineligible address class.
     */
    public static function normalizeLanOrigin(string $raw): ?string
    {
        $url = trim($raw);
        if ($url === '' || strlen($url) > self::MAX_URL_BYTES
            || preg_match('//u', $url) !== 1
            || preg_match('/[\x00-\x20\x7F]/', $url) === 1
        ) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            return null;
        }
        $hostRaw = (string) ($parts['host'] ?? '');
        $literal = self::parseIpLiteralHost($hostRaw);
        if ($literal === null || !self::isLanEligibleAddress($literal['ip'])) {
            return null;
        }
        $port = self::defaultPort($scheme);
        if (array_key_exists('port', $parts)) {
            $parsedPort = self::validPort($parts['port']);
            if ($parsedPort === null) {
                return null;
            }
            $port = $parsedPort;
        }

        return $scheme . '://' . $literal['url_host'] . ':' . $port;
    }

    /**
     * IPv4 RFC1918 ranges and loopback, plus IPv6 ULA and loopback literals.
     * Link-local, metadata, multicast, reserved, CGNAT, mapped and exotic
     * forms are never eligible even if explicitly listed.
     */
    public static function isLanEligibleAddress(string $ip): bool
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
                ['10.0.0.0', 8],
                ['172.16.0.0', 12],
                ['192.168.0.0', 16],
                ['127.0.0.0', 8],
            ] as [$network, $bits]) {
                $netLong = ip2long($network);
                if ($netLong === false) {
                    continue;
                }
                $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
                if (($long & $mask) === ($netLong & $mask)) {
                    return true;
                }
            }

            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $binary = inet_pton($ip);
        if (!is_string($binary) || strlen($binary) !== 16) {
            return false;
        }
        if ($ip === '::1') {
            return true;
        }

        return self::ipv6InPrefix($binary, 'fc00::', 7);
    }

    /**
     * Validate a destination URL for strict managed egress and return the
     * host/port needed for resolution and connection pinning. Throws
     * RuntimeException('egress_blocked') when the destination is not eligible.
     *
     * @param list<string> $lanOrigins Operator-approved exact LAN origins
     *        rechecked on every request.
     * @return array{host: string, port: int, is_ip: bool, is_lan: bool, scheme: string}
     */
    public static function validateStrictRequestUrl(string $url, array $lanOrigins = []): array
    {
        if (strlen($url) > self::MAX_URL_BYTES || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new RuntimeException('egress_blocked');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new RuntimeException('egress_blocked');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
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
        $port = self::defaultPort($scheme);
        if (array_key_exists('port', $parts)) {
            $parsedPort = self::validPort($parts['port']);
            if ($parsedPort === null) {
                throw new RuntimeException('egress_blocked');
            }
            $port = $parsedPort;
        }
        try {
            $hostInfo = self::assessHost(
                $hostRaw,
                $scheme,
                $port,
                self::normalizeLanOrigins($lanOrigins),
            );
        } catch (InvalidArgumentException) {
            throw new RuntimeException('egress_blocked');
        }

        return [
            'host' => $hostInfo['host'],
            'port' => $port,
            'is_ip' => $hostInfo['is_ip'],
            'is_lan' => $hostInfo['is_lan'],
            'scheme' => $scheme,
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
     * Classify and canonicalize a destination host. Public hostnames and
     * public IP literals are accepted; private LAN literals require an exact
     * operator-approved origin; ineligible address forms are denied.
     *
     * @param list<string> $lanOrigins Normalized LAN origins.
     * @return array{host: string, url_host: string, is_ip: bool, is_lan: bool}
     */
    private static function assessHost(string $hostRaw, string $scheme, int $port, array $lanOrigins): array
    {
        $literal = self::parseIpLiteralHost($hostRaw);
        if ($literal !== null) {
            $ip = $literal['ip'];
            if (self::isPublicAddress($ip)) {
                return [
                    'host' => $ip,
                    'url_host' => $literal['url_host'],
                    'is_ip' => true,
                    'is_lan' => false,
                ];
            }
            if (self::isLanEligibleAddress($ip)) {
                $origin = $scheme . '://' . $literal['url_host'] . ':' . $port;
                if (in_array($origin, $lanOrigins, true)) {
                    return [
                        'host' => $ip,
                        'url_host' => $literal['url_host'],
                        'is_ip' => true,
                        'is_lan' => true,
                    ];
                }
                throw new InvalidArgumentException(
                    'Provider URL host is not public; private LAN literals require an exact operator-approved origin (scheme, canonical IP literal and port).',
                );
            }
            throw new InvalidArgumentException(
                'Provider URL destination is not eligible for model provider access.',
            );
        }
        if (str_starts_with(strtolower($hostRaw), '[') || str_ends_with(strtolower($hostRaw), ']')) {
            throw new InvalidArgumentException('Provider URL host is invalid.');
        }
        $raw = strtolower($hostRaw);
        if (strlen($raw) > 253 || $raw === '' || str_ends_with($raw, '.') || str_contains($raw, '*')
            || str_contains($raw, '_') || str_contains($raw, ':') || str_contains($raw, '%')
        ) {
            throw new InvalidArgumentException('Provider URL must use a valid public hostname.');
        }
        if ($raw === 'localhost' || str_ends_with($raw, '.localhost')
            || str_ends_with($raw, '.local') || str_ends_with($raw, '.internal')
            || str_ends_with($raw, '.home.arpa') || str_ends_with($raw, '.lan')
            || str_ends_with($raw, '.home') || str_ends_with($raw, '.localdomain')
            || str_ends_with($raw, '.intranet') || str_ends_with($raw, '.corp')
        ) {
            throw new InvalidArgumentException(
                'Provider URL must use a public hostname or an explicitly allowlisted LAN IP literal; configure private hostnames in config/environment.',
            );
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

        return [
            'host' => $raw,
            'url_host' => $raw,
            'is_ip' => false,
            'is_lan' => false,
        ];
    }

    /**
     * Parse a strictly literal IP authority (canonical IPv4 or bracketed
     * IPv6). Ambiguous/numeric/hostname forms return null.
     *
     * @return array{ip: string, url_host: string, is_v6: bool}|null
     */
    private static function parseIpLiteralHost(string $hostRaw): ?array
    {
        $raw = strtolower($hostRaw);
        if (str_starts_with($raw, '[') || str_ends_with($raw, ']')) {
            if (!str_starts_with($raw, '[') || !str_ends_with($raw, ']')) {
                return null;
            }
            $inner = substr($raw, 1, -1);
            if (filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
            $packed = inet_pton($inner);
            if (!is_string($packed)) {
                return null;
            }
            $canonical = inet_ntop($packed);
            if (!is_string($canonical) || $canonical === '') {
                return null;
            }
            $canonical = strtolower($canonical);

            return ['ip' => $canonical, 'url_host' => '[' . $canonical . ']', 'is_v6' => true];
        }
        if (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $packed = inet_pton($raw);
        if (!is_string($packed)) {
            return null;
        }
        $canonical = inet_ntop($packed);
        if (!is_string($canonical) || $canonical === '') {
            return null;
        }

        return ['ip' => $canonical, 'url_host' => $canonical, 'is_v6' => false];
    }

    private static function defaultPort(string $scheme): int
    {
        return $scheme === 'https' ? 443 : 80;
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
