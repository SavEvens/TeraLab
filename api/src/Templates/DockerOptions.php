<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Templates;

use TeraLab\Api\Http\HttpException;

/**
 * Bounded `options.docker` block for container-backed templates.
 *
 * A docker node is a container, not a virtual machine: there is no image store
 * lookup, no iso/kernel/initrd and no QEMU parameters. The values a template
 * can contribute are the container reference, the console command, a small
 * capability allowlist, an optional daemon selection, the container path
 * where the node's startup config is injected and an optional in-container
 * readiness probe. The agent validates the same values again (defence in
 * depth); this class is the API-side authority.
 */
final class DockerOptions
{
    /** Template option name of the block. */
    public const OPTION = 'docker';

    /** Keys allowed inside `options.docker`. */
    public const KEYS = [
        'image', 'console_command', 'cap_add', 'pull', 'daemons', 'config_path',
        'ready_command', 'ready_timeout_seconds',
    ];

    /**
     * Docker reference grammar: optional registry host (with optional port),
     * lowercase repository path, optional tag, optional sha256 digest.
     *
     * Deliberately stricter than the distribution/reference parser: the
     * repository path is lower-case only and a digest must be a full sha256.
     */
    public const IMAGE_PATTERN = '~^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*(?::[0-9]{1,5})?/)?[a-z0-9]+(?:(?:[._]|__|[-]+)[a-z0-9]+)*(?:/[a-z0-9]+(?:(?:[._]|__|[-]+)[a-z0-9]+)*)*(?::[A-Za-z0-9_][A-Za-z0-9_.-]{0,127})?(?:@sha256:[a-f0-9]{64})?\z~';

    public const IMAGE_MAX_LENGTH = 255;

    /** Console command: an absolute path, no shell metacharacters. */
    public const CONSOLE_COMMAND_PATTERN = '~^/[A-Za-z0-9_./+-]{1,255}\z~';

    /**
     * Capabilities a template may add. Everything else stays dropped.
     * `SYS_ADMIN` is required by some routing daemons (FRR zebra) and remains
     * opt-in per template; there is no blanket escalation.
     */
    public const CAP_ADD = ['NET_ADMIN', 'NET_RAW', 'SYS_ADMIN'];

    public const MAX_CAP_ADD = 8;

    /**
     * Daemons a template may select. This is the selectable set of the
     * published FRR image's `/etc/frr/daemons` file; `zebra` and `staticd`
     * always run and listing `zebra` is allowed for readability.
     */
    public const DAEMONS = [
        'zebra', 'bgpd', 'ospfd', 'ospf6d', 'ripd', 'ripngd', 'isisd', 'pimd',
        'pim6d', 'ldpd', 'nhrpd', 'eigrpd', 'babeld', 'sharpd', 'pbrd', 'bfdd',
        'fabricd', 'vrrpd', 'pathd',
    ];

    public const MAX_DAEMONS = 12;

    /**
     * A readiness probe is a short argv executed with docker exec, never a
     * shell. argv[0] reuses CONSOLE_COMMAND_PATTERN (an absolute path); the
     * remaining elements are bounded plain arguments. Spaces are allowed
     * inside one element ("show daemons") but quotes, shell metacharacters,
     * control characters and newlines are not.
     */
    public const READY_ARGUMENT_PATTERN = '~^[A-Za-z0-9_./:=+ -]{1,128}\z~';

    public const MAX_READY_COMMAND_ARGS = 8;

    public const MAX_READY_TIMEOUT_SECONDS = 30;

    /**
     * Container path for the node's startup config: absolute, no shell
     * metacharacters, at most 200 path characters after the leading slash.
     */
    public const CONFIG_PATH_PATTERN = '~^/[A-Za-z0-9_./-]{1,200}\z~';

    /**
     * Container paths that expose host or kernel state. A startup config is
     * injected by the agent, so pointing it at these would give a template a
     * way to overwrite kernel interfaces; reject them at save and start.
     */
    public const DENIED_CONFIG_PREFIXES = ['/proc', '/sys', '/dev'];

    /**
     * Validate `options.docker` when present.
     *
     * @param array<string, mixed> $options
     * @throws HttpException 422 when the block or one of its values is invalid
     */
    public static function validate(array $options, bool $required = false): void
    {
        if (!array_key_exists(self::OPTION, $options)) {
            if ($required) {
                throw new HttpException(422, 'A docker template requires options.docker.image.');
            }

            return;
        }

        $docker = $options[self::OPTION];
        if (!self::isMapping($docker)) {
            throw new HttpException(422, 'Template option docker must be a mapping.');
        }

        foreach (array_keys($docker) as $key) {
            if (!is_string($key) || !in_array($key, self::KEYS, true)) {
                throw new HttpException(
                    422,
                    'Template option docker has an unsupported key: ' . (string) $key . '.',
                );
            }
        }

        $image = $docker['image'] ?? null;
        if ($image === null || (is_string($image) && trim($image) === '')) {
            if ($required) {
                throw new HttpException(422, 'A docker template requires options.docker.image.');
            }
        } else {
            if (!is_string($image)) {
                throw new HttpException(422, 'Template option docker.image must be a string.');
            }
            self::assertImage($image);
        }

        if (array_key_exists('console_command', $docker)) {
            $command = $docker['console_command'];
            if (!is_string($command)) {
                throw new HttpException(422, 'Template option docker.console_command must be a string.');
            }
            if (trim($command) !== '') {
                self::assertConsoleCommand($command);
            }
        }

        if (array_key_exists('cap_add', $docker)) {
            $capabilities = $docker['cap_add'];
            if (!is_array($capabilities) || !array_is_list($capabilities)) {
                throw new HttpException(422, 'Template option docker.cap_add must be a list.');
            }
            if (count($capabilities) > self::MAX_CAP_ADD) {
                throw new HttpException(
                    422,
                    'Template option docker.cap_add allows at most ' . self::MAX_CAP_ADD . ' entries.',
                );
            }
            foreach ($capabilities as $capability) {
                if (!is_string($capability) || !in_array($capability, self::CAP_ADD, true)) {
                    throw new HttpException(
                        422,
                        'Template option docker.cap_add must be one of: ' . implode(', ', self::CAP_ADD) . '.',
                    );
                }
            }
        }

        if (array_key_exists('daemons', $docker)) {
            self::assertDaemons($docker['daemons']);
        }

        if (array_key_exists('config_path', $docker)) {
            $path = $docker['config_path'];
            if (!is_string($path)) {
                throw new HttpException(422, 'Template option docker.config_path must be a string.');
            }
            if (trim($path) !== '') {
                self::assertConfigPath($path);
            }
        }

        if (array_key_exists('pull', $docker) && !is_bool($docker['pull'])) {
            throw new HttpException(422, 'Template option docker.pull must be a boolean.');
        }

        if (array_key_exists('ready_command', $docker)) {
            self::assertReadyCommand($docker['ready_command']);
        }
        if (array_key_exists('ready_timeout_seconds', $docker)) {
            self::assertReadyTimeout($docker['ready_timeout_seconds']);
        }
    }

    /**
     * The container reference declared by the template, if any.
     *
     * @param array<string, mixed> $options
     * @return string|null
     * @throws HttpException 422 when the declaration is invalid
     */
    public static function image(array $options): ?string
    {
        $docker = $options[self::OPTION] ?? null;
        if (!is_array($docker)) {
            return null;
        }
        $image = $docker['image'] ?? null;
        if (!is_string($image) || trim($image) === '') {
            return null;
        }
        self::assertImage($image);

        return $image;
    }

    /**
     * Map a validated template `options` mapping to the agent's `docker`
     * block. `pull` is always explicit; empty optional fields are omitted.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     * @throws HttpException 422 when a value is invalid
     */
    public static function spec(array $options): array
    {
        $docker = $options[self::OPTION] ?? null;
        if (!is_array($docker)) {
            $docker = [];
        }

        $spec = [];
        $command = $docker['console_command'] ?? null;
        if (is_string($command) && trim($command) !== '') {
            self::assertConsoleCommand($command);
            $spec['console_command'] = $command;
        }

        $capabilities = $docker['cap_add'] ?? null;
        if (is_array($capabilities)) {
            $valid = [];
            foreach ($capabilities as $capability) {
                if (!is_string($capability) || !in_array($capability, self::CAP_ADD, true)) {
                    throw new HttpException(
                        422,
                        'Template option docker.cap_add must be one of: ' . implode(', ', self::CAP_ADD) . '.',
                    );
                }
                if (!in_array($capability, $valid, true)) {
                    $valid[] = $capability;
                }
            }
            if ($valid !== []) {
                $spec['cap_add'] = $valid;
            }
        }

        $daemons = $docker['daemons'] ?? null;
        if ($daemons !== null) {
            $valid = self::assertDaemons($daemons);
            if ($valid !== []) {
                $spec['daemons'] = $valid;
            }
        }

        $configPath = $docker['config_path'] ?? null;
        if (is_string($configPath) && trim($configPath) !== '') {
            self::assertConfigPath($configPath);
            $spec['config_path'] = $configPath;
        }

        $pull = $docker['pull'] ?? true;
        if (!is_bool($pull)) {
            throw new HttpException(422, 'Template option docker.pull must be a boolean.');
        }
        $spec['pull'] = $pull;

        $readyCommand = $docker['ready_command'] ?? null;
        if ($readyCommand !== null) {
            $command = self::assertReadyCommand($readyCommand);
            if ($command !== []) {
                $spec['ready_command'] = $command;
            }
        }
        $readyTimeout = $docker['ready_timeout_seconds'] ?? null;
        if ($readyTimeout !== null) {
            $seconds = self::assertReadyTimeout($readyTimeout);
            if ($seconds !== 0) {
                $spec['ready_timeout_seconds'] = $seconds;
            }
        }

        return $spec;
    }

    /**
     * Validate a node-authored container reference with the same grammar as a
     * template's `options.docker.image`.
     *
     * Authors may select a reference, but only an administrator may choose one
     * that differs from the selected template (enforced by NodeTemplatePolicy).
     * This method only decides whether the reference is syntactically valid.
     *
     * @throws HttpException 422 when the reference is not acceptable
     */
    public static function assertNodeImage(string $image): void
    {
        try {
            self::assertImage($image);
        } catch (HttpException) {
            throw new HttpException(
                422,
                'Node container image must be a valid container image reference.',
            );
        }
    }

    /**
     * @throws HttpException 422 when the reference is not acceptable
     */
    private static function assertImage(string $image): void
    {
        if (strlen($image) > self::IMAGE_MAX_LENGTH) {
            throw new HttpException(
                422,
                'Template option docker.image must be at most ' . self::IMAGE_MAX_LENGTH . ' characters.',
            );
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $image) === 1
            || str_contains($image, ' ')
            || str_contains($image, '..')
            || str_starts_with($image, '/')
        ) {
            throw new HttpException(422, 'Template option docker.image must be a valid container image reference.');
        }
        if (preg_match(self::IMAGE_PATTERN, $image) !== 1) {
            throw new HttpException(422, 'Template option docker.image must be a valid container image reference.');
        }
    }

    /**
     * Validate a daemon selection and return it as a list.
     *
     * @throws HttpException 422 when the selection is not a bounded list
     * @return list<string>
     */
    private static function assertDaemons(mixed $daemons): array
    {
        if (!is_array($daemons) || !array_is_list($daemons)) {
            throw new HttpException(422, 'Template option docker.daemons must be a list.');
        }
        if (count($daemons) > self::MAX_DAEMONS) {
            throw new HttpException(
                422,
                'Template option docker.daemons allows at most ' . self::MAX_DAEMONS . ' entries.',
            );
        }
        $valid = [];
        foreach ($daemons as $daemon) {
            if (!is_string($daemon) || !in_array($daemon, self::DAEMONS, true)) {
                throw new HttpException(
                    422,
                    'Template option docker.daemons must be one of: ' . implode(', ', self::DAEMONS) . '.',
                );
            }
            if (in_array($daemon, $valid, true)) {
                throw new HttpException(422, 'Template option docker.daemons must not repeat a daemon.');
            }
            $valid[] = $daemon;
        }

        return $valid;
    }

    /**
     * @throws HttpException 422 when the path is not an absolute container path
     */
    private static function assertConfigPath(string $path): void
    {
        if (preg_match(self::CONFIG_PATH_PATTERN, $path) !== 1) {
            throw new HttpException(
                422,
                'Template option docker.config_path must be an absolute path without shell metacharacters.',
            );
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                throw new HttpException(
                    422,
                    'Template option docker.config_path must not contain parent directory segments.',
                );
            }
        }
        foreach (self::DENIED_CONFIG_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                throw new HttpException(
                    422,
                    'Template option docker.config_path must not target host or kernel pseudo-filesystems.',
                );
            }
        }
    }

    /**
     * Validate the in-container readiness argv and return it as a list.
     * Order matters: this is argv, not a set, so entries are never deduped.
     *
     * @throws HttpException 422 when the argv is not bounded or unsafe
     * @return list<string>
     */
    private static function assertReadyCommand(mixed $command): array
    {
        if (!is_array($command) || !array_is_list($command)) {
            throw new HttpException(422, 'Template option docker.ready_command must be a list.');
        }
        if (count($command) > self::MAX_READY_COMMAND_ARGS) {
            throw new HttpException(
                422,
                'Template option docker.ready_command allows at most ' . self::MAX_READY_COMMAND_ARGS . ' entries.',
            );
        }
        $valid = [];
        foreach ($command as $index => $argument) {
            if (!is_string($argument)) {
                throw new HttpException(422, 'Template option docker.ready_command entries must be strings.');
            }
            if ($index === 0) {
                if (preg_match(self::CONSOLE_COMMAND_PATTERN, $argument) !== 1) {
                    throw new HttpException(
                        422,
                        'Template option docker.ready_command argv[0] must be an absolute path without shell metacharacters.',
                    );
                }
            } elseif (preg_match(self::READY_ARGUMENT_PATTERN, $argument) !== 1) {
                throw new HttpException(
                    422,
                    'Template option docker.ready_command accepts only bounded plain arguments.',
                );
            }
            $valid[] = $argument;
        }

        return $valid;
    }

    /**
     * @throws HttpException 422 when the timeout is out of range
     */
    private static function assertReadyTimeout(mixed $seconds): int
    {
        if (!is_int($seconds) || $seconds < 0 || $seconds > self::MAX_READY_TIMEOUT_SECONDS) {
            throw new HttpException(
                422,
                'Template option docker.ready_timeout_seconds must be an integer between 0 and '
                    . self::MAX_READY_TIMEOUT_SECONDS . '.',
            );
        }

        return $seconds;
    }

    /**
     * @throws HttpException 422 when the command is not an absolute path
     */
    private static function assertConsoleCommand(string $command): void
    {
        if (preg_match(self::CONSOLE_COMMAND_PATTERN, $command) !== 1) {
            throw new HttpException(
                422,
                'Template option docker.console_command must be an absolute path without shell metacharacters.',
            );
        }
    }

    private static function isMapping(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
