<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Ai;

use RuntimeException;

/**
 * Encrypts session-scoped AI credentials at rest with libsodium secretbox.
 *
 * The key file is created owner-only under the data directory. Secrets are
 * never logged, returned or written to the repository; decryption is only
 * used server-side for outbound provider/MCP calls.
 */
final class AiSecretBox
{
    private ?string $key = null;

    public function __construct(private readonly string $keyFile)
    {
    }

    public function encrypt(?string $plaintext): ?string
    {
        if ($plaintext === null) {
            return null;
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('The sodium extension is required for AI credential storage.');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->key());

        return base64_encode($nonce . $cipher);
    }

    public function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        if (!function_exists('sodium_crypto_secretbox_open')) {
            throw new RuntimeException('The sodium extension is required for AI credential storage.');
        }
        $raw = base64_decode($encoded, true);
        if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('The stored AI credential is malformed.');
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, $this->key());
        if (!is_string($plain)) {
            throw new RuntimeException('The stored AI credential could not be decrypted.');
        }

        return $plain;
    }

    /**
     * Derive a namespaced bearer token from the server credential key without
     * storing or returning the raw key. Used only for internal session-bound
     * credentials whose hash is persisted.
     */
    public function deriveToken(string $context): string
    {
        if (!function_exists('hash_hmac')) {
            throw new RuntimeException('HMAC support is required for internal AI credentials.');
        }

        return 'tl_ai_builtin_' . hash_hmac('sha256', $context, $this->key());
    }

    private function key(): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $directory = dirname($this->keyFile);
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0750, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create the AI credential directory.');
            }
            @chmod($directory, 0750);
        }
        if (!is_file($this->keyFile)) {
            $previousUmask = umask(0077);
            try {
                $handle = @fopen($this->keyFile, 'xb');
                if ($handle !== false) {
                    $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
                    $written = fwrite($handle, $key);
                    fclose($handle);
                    @chmod($this->keyFile, 0600);
                    if ($written !== strlen($key)) {
                        @unlink($this->keyFile);
                        throw new RuntimeException('Cannot write the AI credential key.');
                    }
                }
            } finally {
                umask($previousUmask);
            }
        }
        if (!is_file($this->keyFile) || !is_readable($this->keyFile)) {
            throw new RuntimeException('The AI credential key is unavailable.');
        }
        @chmod($this->keyFile, 0600);
        $key = file_get_contents($this->keyFile);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('The AI credential key is invalid.');
        }
        $this->key = $key;

        return $this->key;
    }
}
