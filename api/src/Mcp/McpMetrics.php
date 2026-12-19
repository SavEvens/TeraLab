<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

use PDO;
use Throwable;

final class McpMetrics
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Aggregate recent local MCP tool audit rows. No telemetry or phone-home.
     *
     * @return array<string, mixed>
     */
    public function summary(int $windowSeconds = 86400, int $limit = 10000): array
    {
        $since = time() - max(60, $windowSeconds);
        $limit = max(1, min(50000, $limit));
        try {
            $statement = $this->pdo->prepare(
                'SELECT action, result, details_json FROM audit_log '
                . "WHERE action IN ('mcp.tool', 'mcp.rate_limit') AND ts >= :since "
                . 'ORDER BY ts DESC LIMIT :limit'
            );
            $statement->bindValue(':since', $since, PDO::PARAM_INT);
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->execute();
            $rows = $statement->fetchAll();
        } catch (Throwable) {
            $rows = [];
        }

        /** @var array<string, array{tool: string, calls: int, outcomes: array<string, int>, duration_ms: array{count: int, total: int, min: int, max: int, avg: float}}> $tools */
        $tools = [];
        $rateLimited = 0;
        $totalCalls = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $action = (string) ($row['action'] ?? '');
            if ($action === 'mcp.rate_limit') {
                $rateLimited++;
                continue;
            }
            $details = json_decode((string) ($row['details_json'] ?? '{}'), true);
            if (!is_array($details)) {
                $details = [];
            }
            $tool = is_string($details['tool'] ?? null) ? $details['tool'] : 'unknown';
            $outcome = is_string($details['outcome'] ?? null) ? $details['outcome'] : (string) ($row['result'] ?? 'unknown');
            $duration = is_int($details['duration_ms'] ?? null) ? max(0, $details['duration_ms']) : 0;
            $firstCall = !isset($tools[$tool]);
            if ($firstCall) {
                $tools[$tool] = [
                    'tool' => $tool,
                    'calls' => 0,
                    'outcomes' => [],
                    'duration_ms' => ['count' => 0, 'total' => 0, 'min' => 0, 'max' => 0, 'avg' => 0.0],
                ];
            }
            $entry = $tools[$tool];
            $entry['calls']++;
            $entry['outcomes'][$outcome] = ($entry['outcomes'][$outcome] ?? 0) + 1;
            $stats = $entry['duration_ms'];
            $stats['count']++;
            $stats['total'] += $duration;
            $stats['min'] = $firstCall ? $duration : min($stats['min'], $duration);
            $stats['max'] = $firstCall ? $duration : max($stats['max'], $duration);
            $stats['avg'] = round($stats['total'] / $stats['count'], 2);
            $entry['duration_ms'] = $stats;
            $tools[$tool] = $entry;
            $totalCalls++;
        }
        ksort($tools);

        return [
            'window_seconds' => max(60, $windowSeconds),
            'since' => $since,
            'generated_at' => time(),
            'total_tool_calls' => $totalCalls,
            'rate_limited' => $rateLimited,
            'tools' => array_values($tools),
        ];
    }
}
