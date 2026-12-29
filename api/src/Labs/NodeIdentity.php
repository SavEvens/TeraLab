<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use TeraLab\Api\Http\HttpException;

/**
 * Engine node identity rules shared by every persistence and runtime path.
 *
 * Engine node ids are persisted verbatim, while the agent id is derived from
 * `<lab id>-<node id>` by replacing unsafe bytes and truncating to 64 chars.
 * A lab with a blank, duplicate or colliding engine node identity cannot be
 * addressed safely: imports and writes are rejected before persistence, and
 * runtime actions refuse an already-stored ambiguous lab before any agent call.
 *
 * Display-only text/picture elements keep their own compatible namespace and
 * are not part of the engine node identity checks.
 */
final class NodeIdentity
{
    private const DISPLAY_ONLY_TYPES = ['text', 'picture'];

    private const AGENT_ID_MAX_LENGTH = 64;

    public static function agentNodeID(string $labID, string $nodeID): string
    {
        $value = (string) preg_replace('/[^A-Za-z0-9_.-]/', '-', $labID . '-' . $nodeID);
        $value = ltrim($value, '.-');

        return substr($value, 0, self::AGENT_ID_MAX_LENGTH);
    }

    public static function isEngineNode(mixed $node): bool
    {
        if (!is_array($node)) {
            return false;
        }
        $type = strtolower(trim((string) ($node['type'] ?? 'qemu')));

        return !in_array($type, self::DISPLAY_ONLY_TYPES, true);
    }

    /**
     * Validate the stored node-id shape: every engine node needs one nonempty
     * id, and those ids must be unique within the lab.
     *
     * @param array<string, mixed> $lab
     */
    public static function assertEngineNodeIds(array $lab): void
    {
        $seen = [];
        foreach (($lab['node_list'] ?? []) as $node) {
            if (!is_array($node) || !self::isEngineNode($node)) {
                continue;
            }
            $id = self::nodeId($node);
            if ($id === '') {
                throw new HttpException(422, 'Node id is required for engine nodes.');
            }
            if (isset($seen[$id])) {
                throw new HttpException(422, 'Duplicate node id: ' . mb_strcut($id, 0, 64, 'UTF-8'));
            }
            $seen[$id] = true;
            self::assertNodeIdBytes($id);
        }
    }

    /**
     * Reject distinct engine node ids whose derived agent ids coincide after
     * sanitization or truncation.
     *
     * @param array<string, mixed> $lab
     */
    public static function assertDistinctAgentNodeIds(string $labID, array $lab): void
    {
        if ($labID === '') {
            return;
        }
        $seen = [];
        foreach (($lab['node_list'] ?? []) as $node) {
            if (!is_array($node) || !self::isEngineNode($node)) {
                continue;
            }
            $id = self::nodeId($node);
            $agentID = self::agentNodeID($labID, $id);
            if (isset($seen[$agentID])) {
                $first = $seen[$agentID];
                throw new HttpException(
                    422,
                    'Node ids "' . self::clip($first) . '" and "' . self::clip($id)
                        . '" map to the same agent node id "' . $agentID
                        . '"; choose distinct node ids.',
                );
            }
            $seen[$agentID] = $id;
        }
    }

    /**
     * @param array<string, mixed> $lab
     */
    public static function assertValid(string $labID, array $lab): void
    {
        self::assertEngineNodeIds($lab);
        self::assertDistinctAgentNodeIds($labID, $lab);
    }

    /**
     * @param array<string, mixed> $lab
     */
    public static function problem(string $labID, array $lab): ?string
    {
        try {
            self::assertValid($labID, $lab);
        } catch (HttpException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    /**
     * Refuse an already-stored ambiguous lab before any runtime/agent action.
     *
     * @param array<string, mixed> $lab
     */
    public static function assertRuntimeReady(string $labID, array $lab): void
    {
        $problem = self::problem($labID, $lab);
        if ($problem === null) {
            return;
        }

        throw new HttpException(
            409,
            'This lab has ambiguous node identity and cannot run until it is repaired: '
                . $problem . ' No agent action was taken.',
        );
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function nodeId(array $node): string
    {
        if (!array_key_exists('id', $node) || !is_scalar($node['id'])) {
            return '';
        }

        return trim((string) $node['id']);
    }

    private static function assertNodeIdBytes(string $id): void
    {
        if (strlen($id) > LabLimits::MAX_FIELD_BYTES
            || preg_match('//u', $id) !== 1
            || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $id) === 1
        ) {
            throw new HttpException(422, 'Invalid node id.');
        }
    }

    private static function clip(string $value): string
    {
        return mb_strcut($value, 0, 64, 'UTF-8');
    }
}
