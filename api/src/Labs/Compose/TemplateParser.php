<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Restricted interpolation scanner/parser for `{{ name }}` and the fixed CIDR
 * operations. This is not an expression language: no eval, arithmetic,
 * conditionals, loops, function definitions, or environment access.
 */
final class TemplateParser
{
    public const OPERATIONS = [
        'host' => 1,
        'networkAddress' => 0,
        'broadcastAddress' => 0,
        'prefixLength' => 0,
        'subnet' => 2,
    ];

    /**
     * @return list<array{kind: string, value?: string, variable?: string, operation?: ?string, args?: list<string>, offset?: int}>
     */
    public function parse(string $template): array
    {
        $tokens = [];
        $literal = '';
        $length = strlen($template);
        $offset = 0;
        while ($offset < $length) {
            if (substr($template, $offset, 4) === '{{{{') {
                $literal .= '{{';
                $offset += 4;
                continue;
            }
            if (substr($template, $offset, 2) === '{{') {
                if ($literal !== '') {
                    $tokens[] = ['kind' => 'literal', 'value' => $literal];
                    $literal = '';
                }
                $start = $offset;
                $close = strpos($template, '}}', $offset + 2);
                if ($close === false) {
                    throw ComposeException::error('invalid_expression', 'Unclosed template reference.');
                }
                $expression = substr($template, $start + 2, $close - $start - 2);
                $tokens[] = $this->parseReference($expression, $start);
                $offset = $close + 2;
                continue;
            }
            $literal .= $template[$offset];
            $offset++;
        }
        if ($literal !== '') {
            $tokens[] = ['kind' => 'literal', 'value' => $literal];
        }

        return $tokens;
    }

    /**
     * @return array{kind: string, variable: string, operation: ?string, args: list<string>, offset: int}
     */
    private function parseReference(string $expression, int $offset): array
    {
        $expression = trim($expression);
        if ($expression === '') {
            throw ComposeException::error('invalid_expression', 'Empty template reference.');
        }
        if (preg_match(
            '/^([A-Za-z_][A-Za-z0-9_-]*)(?:\s*\.\s*([A-Za-z][A-Za-z0-9]*)\s*\(([^()]*)\))?\z/',
            $expression,
            $match,
        ) !== 1) {
            throw ComposeException::error('invalid_expression', 'Invalid template reference expression.');
        }
        $variable = $match[1];
        $operation = null;
        $args = [];
        if (isset($match[2]) && $match[2] !== '') {
            $operation = $match[2];
            if (!array_key_exists($operation, self::OPERATIONS)) {
                throw ComposeException::error(
                    'invalid_expression',
                    'Unsupported template operation "' . $operation . '".',
                );
            }
            $rawArgs = trim($match[3] ?? '');
            if ($rawArgs !== '') {
                foreach (explode(',', $rawArgs) as $rawArg) {
                    $argument = trim($rawArg);
                    if ($argument === '' || preg_match('/^\d+\z/', $argument) !== 1) {
                        throw ComposeException::error(
                            'invalid_expression',
                            'Template operation arguments must be integer literals.',
                        );
                    }
                    $args[] = $argument;
                }
            }
            if (count($args) !== self::OPERATIONS[$operation]) {
                throw ComposeException::error(
                    'invalid_expression',
                    'Template operation "' . $operation . '" has the wrong number of arguments.',
                );
            }
        }

        return [
            'kind' => 'reference',
            'variable' => $variable,
            'operation' => $operation,
            'args' => $args,
            'offset' => $offset,
        ];
    }
}
