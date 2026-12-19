<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api;

use TeraLab\Api\Http\RequestIp;

final class Config
{
    public const COOKIE_NAME = 'teralab_session';

    /**
     * @param list<string> $trustedProxies IPv4/IPv6 addresses or CIDRs allowed
     *        to set X-Forwarded-For/X-Forwarded-Proto on behalf of the client
     */
    public function __construct(
        public readonly string $root,
        public readonly string $dataDir,
        public readonly string $dbPath,
        public readonly string $labsDir,
        public readonly bool $cookieSecure,
        public readonly int $sessionTtl,
        public readonly string $environment,
        public readonly string $agentSocket = '/run/teralab/agent.sock',
        public readonly string $agentSecretFile = '/etc/teralab/agent.secret',
        public readonly string $consolePath = '/ws/console',
        public readonly string $consoleVncPath = '/ws/vnc',
        public readonly string $consoleTcpPath = '/ws/tcp',
        public readonly int $idleTtl = 3600,
        public readonly int $imageQuotaBytes = 0,
        public readonly string $templatesDir = '/etc/teralab/templates',
        public readonly string $imagesDir = '/var/lib/teralab/images',
        public readonly int $maxUploadBytes = 34359738368,
        public readonly array $trustedProxies = [],
        public readonly string $setupTokenFile = '/etc/teralab/setup.token',
        // Public paths are the same-origin Apache proxies. The agent's own
        // loopback listener paths are deliberately different and never exposed.
        public readonly string $capturePath = '/ws/capture',
        public readonly string $captureStreamPath = '/capture/stream',
        public readonly string $captureExchangePath = '/api/v2/capture/desktop/exchange',
        ?string $projectStagingDir = null,
        ?string $projectStoreDir = null,
        public readonly int $projectUploadTtl = 3600,
        public readonly int $projectUploadMaxSessionsPerOwner = 16,
        public readonly int $projectUploadMaxFilesPerOwner = 1024,
        public readonly int $projectUploadMaxBytesPerOwner = 67108864,
        public readonly bool $mcpEnabled = false,
        /** @var list<string> */
        public readonly array $mcpAllowedOrigins = [],
        /** @var list<string> */
        public readonly array $mcpAllowedHosts = [],
        /** @var list<string> */
        public readonly array $mcpDisabledTools = [],
        /** @var list<string> */
        public readonly array $mcpDisabledGroups = [],
        public readonly int $mcpMaxBodyBytes = 1048576,
        public readonly int $mcpMaxFileBytes = 262144,
        public readonly int $mcpRateLimitMax = 120,
        public readonly int $mcpRateLimitWindow = 60,
    ) {
        $this->projectStagingDir = $projectStagingDir ?? $dataDir . '/project-uploads';
        $this->projectStoreDir = $projectStoreDir ?? $dataDir . '/projects';
    }

    public readonly string $projectStagingDir;
    public readonly string $projectStoreDir;

    public static function fromEnvironment(): self
    {
        $values = self::loadConfigFile();
        $root = self::env(
            'TERALAB_ROOT',
            self::stringValue($values, 'root', self::defaultRoot()),
        );
        $dataDir = self::env(
            'TERALAB_DATA_DIR',
            self::stringValue($values, 'data_dir', '/var/lib/teralab'),
        );
        // Parse once: cookieSecure auto-detection and the constructed config
        // must use exactly the same trusted-peer list.
        $trustedProxies = self::parseTrustedProxies(
            self::env(
                'TERALAB_TRUSTED_PROXIES',
                self::listValue($values, 'trusted_proxies'),
            ),
        );

        return new self(
            root: $root,
            dataDir: $dataDir,
            dbPath: self::env(
                'TERALAB_DB',
                self::stringValue($values, 'db_path', $dataDir . '/database.sdb'),
            ),
            labsDir: self::env(
                'TERALAB_LABS',
                self::stringValue($values, 'labs_dir', $dataDir . '/labs'),
            ),
            cookieSecure: self::boolEnv(
                'TERALAB_COOKIE_SECURE',
                self::boolValue($values, 'cookie_secure', self::requestIsHttps([], $trustedProxies)),
            ),
            sessionTtl: self::intEnv(
                'TERALAB_SESSION_TTL',
                self::intValue($values, 'session_ttl', 3600),
            ),
            environment: self::env(
                'TERALAB_ENV',
                self::stringValue($values, 'environment', 'production'),
            ),
            agentSocket: self::env(
                'TERALAB_AGENT_SOCKET',
                self::stringValue($values, 'agent_socket', '/run/teralab/agent.sock'),
            ),
            agentSecretFile: self::env(
                'TERALAB_AGENT_SECRET_FILE',
                self::stringValue($values, 'agent_secret_file', '/etc/teralab/agent.secret'),
            ),
            consolePath: self::env(
                'TERALAB_CONSOLE_PATH',
                self::stringValue($values, 'console_path', '/ws/console'),
            ),
            consoleVncPath: self::env(
                'TERALAB_CONSOLE_VNC_PATH',
                self::stringValue($values, 'console_vnc_path', '/ws/vnc'),
            ),
            consoleTcpPath: self::env(
                'TERALAB_CONSOLE_TCP_PATH',
                self::stringValue($values, 'console_tcp_path', '/ws/tcp'),
            ),
            idleTtl: self::intEnv(
                'TERALAB_IDLE_TTL',
                self::intValue($values, 'idle_ttl', 3600),
            ),
            imageQuotaBytes: self::intEnv(
                'TERALAB_IMAGE_QUOTA_BYTES',
                self::intValue($values, 'image_quota_bytes', 0),
            ),
            templatesDir: self::env(
                'TERALAB_TEMPLATES_DIR',
                self::stringValue($values, 'templates_dir', '/etc/teralab/templates'),
            ),
            imagesDir: self::env(
                'TERALAB_IMAGES_DIR',
                self::stringValue($values, 'images_dir', $dataDir . '/images'),
            ),
            maxUploadBytes: self::intEnv(
                'TERALAB_MAX_UPLOAD_BYTES',
                self::intValue($values, 'max_upload_bytes', 34359738368),
            ),
            trustedProxies: $trustedProxies,
            setupTokenFile: self::env(
                'TERALAB_SETUP_TOKEN_FILE',
                self::stringValue($values, 'setup_token_file', '/etc/teralab/setup.token'),
            ),
            capturePath: self::env(
                'TERALAB_CAPTURE_PATH',
                self::stringValue($values, 'capture_path', '/ws/capture'),
            ),
            captureStreamPath: self::env(
                'TERALAB_CAPTURE_STREAM_PATH',
                self::stringValue($values, 'capture_stream_path', '/capture/stream'),
            ),
            projectStagingDir: self::env(
                'TERALAB_PROJECT_STAGING_DIR',
                self::stringValue($values, 'project_staging_dir', $dataDir . '/project-uploads'),
            ),
            projectStoreDir: self::env(
                'TERALAB_PROJECT_STORE_DIR',
                self::stringValue($values, 'project_store_dir', $dataDir . '/projects'),
            ),
            projectUploadTtl: self::intEnv(
                'TERALAB_PROJECT_UPLOAD_TTL',
                self::intValue($values, 'project_upload_ttl', 3600),
            ),
            projectUploadMaxSessionsPerOwner: self::intEnv(
                'TERALAB_PROJECT_UPLOAD_MAX_SESSIONS_PER_OWNER',
                self::intValue($values, 'project_upload_max_sessions_per_owner', 16),
            ),
            projectUploadMaxFilesPerOwner: self::intEnv(
                'TERALAB_PROJECT_UPLOAD_MAX_FILES_PER_OWNER',
                self::intValue($values, 'project_upload_max_files_per_owner', 1024),
            ),
            projectUploadMaxBytesPerOwner: self::intEnv(
                'TERALAB_PROJECT_UPLOAD_MAX_BYTES_PER_OWNER',
                self::intValue($values, 'project_upload_max_bytes_per_owner', 67108864),
            ),
            mcpEnabled: self::boolEnv(
                'TERALAB_MCP_ENABLED',
                self::boolValue($values, 'mcp_enabled', false),
            ),
            mcpAllowedOrigins: self::parseStringList(self::env(
                'TERALAB_MCP_ALLOWED_ORIGINS',
                self::listValue($values, 'mcp_allowed_origins'),
            )),
            mcpAllowedHosts: self::parseStringList(self::env(
                'TERALAB_MCP_ALLOWED_HOSTS',
                self::listValue($values, 'mcp_allowed_hosts'),
            )),
            mcpDisabledTools: self::parseStringList(self::env(
                'TERALAB_MCP_DISABLED_TOOLS',
                self::listValue($values, 'mcp_disabled_tools'),
            )),
            mcpDisabledGroups: self::parseStringList(self::env(
                'TERALAB_MCP_DISABLED_GROUPS',
                self::listValue($values, 'mcp_disabled_groups'),
            )),
            mcpMaxBodyBytes: self::intEnv(
                'TERALAB_MCP_MAX_BODY_BYTES',
                self::intValue($values, 'mcp_max_body_bytes', 1048576),
            ),
            mcpMaxFileBytes: self::intEnv(
                'TERALAB_MCP_MAX_FILE_BYTES',
                self::intValue($values, 'mcp_max_file_bytes', 262144),
            ),
            mcpRateLimitMax: self::intEnv(
                'TERALAB_MCP_RATE_LIMIT_MAX',
                self::intValue($values, 'mcp_rate_limit_max', 120),
            ),
            mcpRateLimitWindow: self::intEnv(
                'TERALAB_MCP_RATE_LIMIT_WINDOW',
                self::intValue($values, 'mcp_rate_limit_window', 60),
            ),
        );
    }

    /**
     * @param list<string> $trustedProxies
     */
    /**
     * @param list<string> $trustedProxies
     * @param list<string> $mcpAllowedOrigins
     * @param list<string> $mcpAllowedHosts
     * @param list<string> $mcpDisabledTools
     * @param list<string> $mcpDisabledGroups
     */
    public static function forTests(
        string $root,
        string $dataDir,
        array $trustedProxies = [],
        ?int $projectUploadMaxSessionsPerOwner = null,
        ?int $projectUploadMaxFilesPerOwner = null,
        ?int $projectUploadMaxBytesPerOwner = null,
        ?bool $mcpEnabled = null,
        array $mcpAllowedOrigins = [],
        array $mcpAllowedHosts = [],
        array $mcpDisabledTools = [],
        array $mcpDisabledGroups = [],
        ?int $mcpMaxBodyBytes = null,
        ?int $mcpMaxFileBytes = null,
        ?int $mcpRateLimitMax = null,
        ?int $mcpRateLimitWindow = null,
    ): self {
        return new self(
            root: $root,
            dataDir: $dataDir,
            dbPath: $dataDir . '/database.sdb',
            labsDir: $root . '/labs',
            cookieSecure: false,
            sessionTtl: 3600,
            environment: 'test',
            agentSocket: $dataDir . '/agent.sock',
            agentSecretFile: $dataDir . '/agent.secret',
            imagesDir: $dataDir . '/images',
            maxUploadBytes: 2147483648,
            templatesDir: $dataDir . '/templates',
            trustedProxies: $trustedProxies,
            setupTokenFile: $dataDir . '/setup.token',
            projectUploadMaxSessionsPerOwner: $projectUploadMaxSessionsPerOwner ?? 16,
            projectUploadMaxFilesPerOwner: $projectUploadMaxFilesPerOwner ?? 1024,
            projectUploadMaxBytesPerOwner: $projectUploadMaxBytesPerOwner ?? 67108864,
            mcpEnabled: $mcpEnabled ?? false,
            mcpAllowedOrigins: $mcpAllowedOrigins,
            mcpAllowedHosts: $mcpAllowedHosts,
            mcpDisabledTools: $mcpDisabledTools,
            mcpDisabledGroups: $mcpDisabledGroups,
            mcpMaxBodyBytes: $mcpMaxBodyBytes ?? 1048576,
            mcpMaxFileBytes: $mcpMaxFileBytes ?? 262144,
            mcpRateLimitMax: $mcpRateLimitMax ?? 120,
            mcpRateLimitWindow: $mcpRateLimitWindow ?? 60,
        );
    }

    public function version(): string
    {
        $file = $this->root . '/TERALAB_VERSION';
        if (is_file($file)) {
            $version = trim((string) file_get_contents($file));
            if ($version !== '') {
                return $version;
            }
        }

        return '1.6.0';
    }

    /**
     * Detect HTTPS from the web SAPI so first-run HTTP installs can log in.
     * A direct HTTPS connection or port 443 is authoritative. A forwarded
     * protocol is consulted only when the direct peer is a configured trusted
     * proxy: any other client can spoof X-Forwarded-Proto.
     *
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    public static function requestIsHttps(array $server = [], array $trustedProxies = []): bool
    {
        $server = $server !== [] ? $server : $_SERVER;
        $https = $server['HTTPS'] ?? '';
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }
        if ((string) ($server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        if (!RequestIp::isTrustedPeer($server['REMOTE_ADDR'] ?? null, $trustedProxies)) {
            return false;
        }
        $proto = $server['HTTP_X_FORWARDED_PROTO'] ?? '';

        return is_string($proto) && strtolower(trim(explode(',', $proto)[0])) === 'https';
    }

    public function migrationsDir(): string
    {
        return dirname(__DIR__) . '/migrations';
    }

    private static function defaultRoot(): string
    {
        return is_dir('/opt/teralab') ? '/opt/teralab' : dirname(__DIR__, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadConfigFile(): array
    {
        $file = getenv('TERALAB_CONFIG');
        if ($file === false || $file === '') {
            $file = '/etc/teralab/config.php';
        }
        if (!is_file($file)) {
            return [];
        }

        $loaded = require $file;
        if (!is_array($loaded)) {
            throw new \RuntimeException('TeraLab config must return an array.');
        }

        /** @var array<string, mixed> $loaded */
        return $loaded;
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function stringValue(array $values, string $key, string $default): string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * Accept either a comma-separated string or a list of strings from the
     * config file so both styles behave like the environment variable.
     *
     * @param array<string, mixed> $values
     */
    private static function listValue(array $values, string $key): string
    {
        $value = $values[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }
        $entries = [];
        foreach ($value as $entry) {
            if (is_string($entry)) {
                $entries[] = $entry;
            }
        }

        return implode(',', $entries);
    }

    /**
     * @return list<string>
     */
    private static function parseTrustedProxies(string $value): array
    {
        return self::parseStringList($value);
    }

    /**
     * @return list<string>
     */
    private static function parseStringList(string $value): array
    {
        $entries = [];
        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry);
            if ($entry !== '' && !in_array($entry, $entries, true)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function boolValue(array $values, string $key, bool $default): bool
    {
        $value = $values[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function intValue(array $values, string $key, int $default): int
    {
        $value = $values[$key] ?? null;
        if (is_int($value)) {
            return max(1, $value);
        }
        if (is_string($value) && ctype_digit($value)) {
            return max(1, (int) $value);
        }

        return $default;
    }

    private static function boolEnv(string $key, bool $default): bool
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    private static function intEnv(string $key, int $default): int
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }

        return max(1, (int) $value);
    }
}
