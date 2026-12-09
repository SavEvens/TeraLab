<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use TeraLab\Api\Http\HttpException;

/**
 * Single authority for the host-network (uplink) boundary.
 *
 * A `host` network connects a lab L2 segment to an operator-owned host bridge.
 * Creating, re-binding, re-typing or deleting that binding is an administrator
 * action; editors may keep an existing binding, rename/move the network node and
 * attach or detach its interfaces. Every entry point passes the authenticated
 * global role from AccessService: an `is_admin` flag in a lab file, XML element
 * or request body is never consulted.
 *
 * Uplink format is checked here as well so an invalid or stray binding cannot
 * be smuggled onto an ordinary bridge through any authoring path. The agent
 * repeats the format and allowlist checks at ensure/start time.
 */
final class NetworkUplinkPolicy
{
    public const ADMIN_ONLY_MESSAGE = 'Only an administrator may add or change a host network.';

    public const MAX_UPLINK_BYTES = 15;

    private const UPLINK_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D';

    /**
     * @param list<array<string, mixed>> $networks
     */
    public function assertCreate(array $networks, bool $isAdmin): void
    {
        $host = false;
        foreach ($networks as $network) {
            $this->assertNetwork($network);
            $host = $host || $this->isHost($network);
        }
        if ($host && !$isAdmin) {
            throw new HttpException(403, self::ADMIN_ONLY_MESSAGE);
        }
    }

    /**
     * A save may preserve an existing host binding, including a rename or a
     * move, but only an administrator may add, re-bind, re-type or delete it.
     *
     * @param list<array<string, mixed>> $previous Stored network_list
     * @param list<array<string, mixed>> $next Normalized network_list to store
     */
    public function assertSave(array $previous, array $next, bool $isAdmin): void
    {
        $before = [];
        foreach ($previous as $network) {
            if (isset($network['id']) && is_string($network['id'])) {
                $before[$network['id']] = $network;
            }
        }
        foreach ($next as $network) {
            $this->assertNetwork($network);
            if ($isAdmin) {
                continue;
            }
            $id = isset($network['id']) && is_string($network['id']) ? $network['id'] : '';
            $old = $before[$id] ?? null;
            $wasHost = $old !== null && $this->isHost($old);
            $isHost = $this->isHost($network);
            if ($wasHost !== $isHost || ($isHost && $this->uplink($old) !== $this->uplink($network))) {
                throw new HttpException(403, self::ADMIN_ONLY_MESSAGE);
            }
        }
        if ($isAdmin) {
            return;
        }
        $after = [];
        foreach ($next as $network) {
            if (isset($network['id']) && is_string($network['id'])) {
                $after[$network['id']] = true;
            }
        }
        foreach ($previous as $network) {
            if (!$this->isHost($network)) {
                continue;
            }
            $id = isset($network['id']) && is_string($network['id']) ? $network['id'] : '';
            if (!isset($after[$id])) {
                throw new HttpException(403, self::ADMIN_ONLY_MESSAGE);
            }
        }
    }

    /**
     * Import/apply/duplicate/snapshot restore replace a topology wholesale: an
     * editor may not introduce a host network through any of them, even when
     * the document is otherwise unchanged.
     *
     * @param list<array<string, mixed>> $networks
     */
    public function assertAdminOnly(array $networks, bool $isAdmin, string $operation): void
    {
        foreach ($networks as $network) {
            $this->assertNetwork($network);
        }
        if ($isAdmin) {
            return;
        }
        foreach ($networks as $network) {
            if ($this->isHost($network)) {
                throw new HttpException(403, self::ADMIN_ONLY_MESSAGE, ['operation' => $operation]);
            }
        }
    }

    /**
     * Validate uplink shape for a single network. Exposed so the YAML compiler
     * and the start path resolve the same rules as the authoring policy.
     *
     * @param array<string, mixed> $network
     */
    public function assertNetwork(array $network): void
    {
        $label = $this->label($network);
        $type = strtolower(trim((string) ($network['type'] ?? 'bridge')));
        if ($type === '') {
            $type = 'bridge';
        }
        $hasUplink = array_key_exists('uplink', $network)
            && is_string($network['uplink'])
            && $network['uplink'] !== '';
        if ($type === 'host') {
            if (!$hasUplink) {
                throw new HttpException(422, 'Network "' . $label . '" of type "host" requires an uplink.');
            }
            $uplink = (string) $network['uplink'];
            if (!self::validUplink($uplink)) {
                throw new HttpException(422, 'Network "' . $label . '" has an invalid host uplink.');
            }

            return;
        }
        if ($hasUplink) {
            throw new HttpException(422, 'Network "' . $label . '" may not set an uplink unless its type is "host".');
        }
    }

    /**
     * @param list<array<string, mixed>> $networks
     */
    public function assertNetworks(array $networks): void
    {
        foreach ($networks as $network) {
            $this->assertNetwork($network);
        }
    }

    /**
     * Build the single canonical `lab.ensure` entry from a stored network.
     * Both the start path and the network controller use this so an imported
     * type can never reach the agent as an unsupported type. The agent only
     * knows bridge/ovs/host: everything else runs as an isolated bridge.
     *
     * @param array<string, mixed> $network
     * @return array{id: string, name?: string, type: string, uplink?: string}
     */
    public function agentSpec(array $network): array
    {
        $this->assertNetwork($network);
        $spec = ['id' => (string) ($network['id'] ?? '')];
        $name = (string) ($network['name'] ?? '');
        if ($name !== '') {
            $spec['name'] = $name;
        }
        $type = strtolower(trim((string) ($network['type'] ?? 'bridge')));
        $spec['type'] = in_array($type, ['bridge', 'ovs', 'host'], true) ? $type : 'bridge';
        if ($type === 'host' && is_string($network['uplink'] ?? null) && (string) $network['uplink'] !== '') {
            $spec['uplink'] = (string) $network['uplink'];
        }

        return $spec;
    }

    /**
     * Translate an agent rejection of a host binding into the API's actionable
     * 422. A typed 422 from the agent keeps status 422; transport/other 5xx
     * failures keep their own status and message.
     *
     * @param list<array<string, mixed>> $specs Agent network specs
     */
    public function ensureError(array $specs, HttpException $exception): HttpException
    {
        foreach ($specs as $spec) {
            if (($spec['type'] ?? '') !== 'host') {
                continue;
            }
            if ($exception->status >= 500) {
                break;
            }

            return new HttpException(
                422,
                'Network "' . (string) ($spec['name'] ?? $spec['id']) . '" of type "host" cannot use uplink "'
                    . (string) ($spec['uplink'] ?? '') . '": ' . $exception->getMessage()
                    . ' Ask an administrator to re-bind or remove it.',
            );
        }

        return $exception;
    }

    /**
     * @param array<string, mixed> $network
     */
    public function isHost(array $network): bool
    {
        return strtolower(trim((string) ($network['type'] ?? 'bridge'))) === 'host';
    }

    /**
     * Uplinks that are new or changed relative to the stored topology. These
     * are the only bindings that need an agent allowlist read on save.
     *
     * @param list<array<string, mixed>> $previous
     * @param list<array<string, mixed>> $next
     * @return list<string>
     */
    public function changedUplinks(array $previous, array $next): array
    {
        $before = [];
        foreach ($previous as $network) {
            if (isset($network['id']) && is_string($network['id'])) {
                $before[$network['id']] = $network;
            }
        }
        $changed = [];
        foreach ($next as $network) {
            if (!$this->isHost($network)) {
                continue;
            }
            $id = isset($network['id']) && is_string($network['id']) ? $network['id'] : '';
            $old = $before[$id] ?? null;
            if ($old !== null && $this->isHost($old) && $this->uplink($old) === $this->uplink($network)) {
                continue;
            }
            $uplink = $this->uplink($network);
            if ($uplink !== '' && !in_array($uplink, $changed, true)) {
                $changed[] = $uplink;
            }
        }

        return $changed;
    }

    /**
     * Compact audit detail for added, changed and deleted bindings.
     *
     * @param list<array<string, mixed>> $previous
     * @param list<array<string, mixed>> $next
     * @return list<array{network: string, uplink: string, change: string}>
     */
    public function auditDetails(array $previous, array $next): array
    {
        $before = [];
        foreach ($previous as $network) {
            if ($this->isHost($network) && isset($network['id']) && is_string($network['id'])) {
                $before[$network['id']] = $network;
            }
        }
        $details = [];
        $after = [];
        foreach ($next as $network) {
            if (!$this->isHost($network)) {
                continue;
            }
            $id = isset($network['id']) && is_string($network['id']) ? $network['id'] : '';
            $after[$id] = true;
            $old = $before[$id] ?? null;
            if ($old === null) {
                $details[] = [
                    'network' => $this->label($network),
                    'uplink' => $this->uplink($network),
                    'change' => 'added',
                ];
            } elseif ($this->uplink($old) !== $this->uplink($network)) {
                $details[] = [
                    'network' => $this->label($network),
                    'uplink' => $this->uplink($network),
                    'change' => 'changed',
                ];
            }
        }
        foreach ($before as $id => $network) {
            if (isset($after[$id])) {
                continue;
            }
            $details[] = [
                'network' => $this->label($network),
                'uplink' => $this->uplink($network),
                'change' => 'deleted',
            ];
        }

        return $details;
    }

    /**
     * @param array<string, mixed> $network
     */
    private function label(array $network): string
    {
        $name = trim((string) ($network['name'] ?? ''));
        if ($name !== '') {
            return mb_strcut($name, 0, 128, 'UTF-8');
        }

        return mb_strcut((string) ($network['id'] ?? ''), 0, 128, 'UTF-8');
    }

    /**
     * @param array<string, mixed>|null $network
     */
    private function uplink(?array $network): string
    {
        if ($network === null || !is_string($network['uplink'] ?? null)) {
            return '';
        }

        return (string) $network['uplink'];
    }

    private static function validUplink(string $uplink): bool
    {
        if ($uplink === '' || strlen($uplink) > self::MAX_UPLINK_BYTES) {
            return false;
        }
        if (preg_match(self::UPLINK_PATTERN, $uplink) !== 1) {
            return false;
        }

        return strtolower($uplink) !== 'lo' && !str_starts_with(strtolower($uplink), 'tl');
    }
}
