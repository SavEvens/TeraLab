<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Auth\TurnstileVerifier;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\System\DemoGuard;
use TeraLab\Api\System\SettingsService;

final class HealthController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly SettingsService $settings,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $this->pdo->query('SELECT 1');
        } catch (PDOException) {
            throw new HttpException(503, 'Database unavailable.');
        }

        $turnstileEnabled = $this->settings->int('turnstile_enabled', 0) === 1;
        $turnstileSiteKey = $this->settings->string('turnstile_site_key', '');
        $turnstileSecret = $this->settings->string('turnstile_secret_key', '');

        return Json::response($response, [
            'status' => 'ok',
            'version' => $this->config->version(),
            // The exact PHP version is intentionally absent from the public
            // endpoint. /api/v2/system/status is admin-only if it is needed.
            'time' => time(),
            // Public feature flags for the login page. The Turnstile secret is
            // deliberately absent: only the site key may leave the server.
            'setup' => [
                // Mirrors AuthService::setup(): an empty users table and no
                // completion marker. No token, username or password state is
                // ever part of a health response.
                'required' => $this->setupRequired(),
            ],
            'demo' => [
                'enabled' => $this->settings->int('demo_enabled', 0) === 1,
                'landing' => $this->settings->string('demo_landing', 'login'),
                // Guest-facing template allowlist, normalised exactly like the
                // policy guard; it is public policy, never a secret.
                'templates' => DemoGuard::parseTemplateIds(
                    $this->settings->string('demo_allowed_templates', '')
                ),
            ],
            'turnstile' => [
                'enabled' => $turnstileEnabled,
                'site_key' => $turnstileSiteKey,
                // The UI warns when the gate is enabled with Cloudflare's
                // public testing credentials.
                'test_keys' => $turnstileEnabled && (
                    TurnstileVerifier::isTestSecretKey($turnstileSecret)
                    || TurnstileVerifier::isTestSiteKey($turnstileSiteKey)
                ),
            ],
        ]);
    }

    private function setupRequired(): bool
    {
        try {
            // A cheap existence probe: no user rows and no completion marker
            // are the same conditions AuthService checks under BEGIN IMMEDIATE.
            $statement = $this->pdo->query('SELECT 1 FROM users LIMIT 1');
            if ($statement === false) {
                return false;
            }
            $hasUser = $statement->fetchColumn() !== false;
            $statement->closeCursor();
            if ($hasUser) {
                return false;
            }

            // Read the marker directly, exactly like AuthService::setupComplete(),
            // instead of relying on SettingsService's per-instance cache.
            $marker = $this->pdo->query("SELECT value FROM settings WHERE key = 'setup_complete'");
            if ($marker === false) {
                return false;
            }
            $value = $marker->fetchColumn();
            $marker->closeCursor();

            return $value !== '1' && $value !== 1;
        } catch (PDOException) {
            // Health must stay available, but an unverifiable state must not
            // advertise a setup the API could refuse.
            return false;
        }
    }
}
