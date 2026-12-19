<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Labs\Compose\CidrValue;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\TemplateParser;
use TeraLab\Api\Labs\Compose\TemplateValue;

final class ComposeCidrTemplateTest extends TestCase
{
    public function testIpv4CidrOperationsAndBoundaries(): void
    {
        $cidr = CidrValue::parse('10.0.0.0/24');
        self::assertSame('10.0.0.0/24', (string) $cidr);
        self::assertSame(32, $cidr->addressBits());
        self::assertSame(24, $cidr->prefixLength());
        self::assertSame('10.0.0.0', $cidr->networkAddress());
        self::assertSame('10.0.0.255', $cidr->broadcastAddress());
        self::assertSame('10.0.0.1', $cidr->host('1'));
        self::assertSame('10.0.0.254', $cidr->host('254'));
        $this->assertCidrError(fn () => $cidr->host('0'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->host('255'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->host('-1'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->host('x'), 'invalid_cidr_operation');

        // /31 and /32 have no usable host addresses under usable-host semantics.
        $this->assertCidrError(fn () => CidrValue::parse('10.0.0.0/31')->host('1'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => CidrValue::parse('10.0.0.1/32')->host('1'), 'invalid_cidr_operation');
        self::assertSame('10.0.0.1', CidrValue::parse('10.0.0.1/32')->broadcastAddress());
        self::assertSame('10.0.0.0', CidrValue::parse('10.0.0.0/30')->networkAddress());
        self::assertSame('10.0.0.3', CidrValue::parse('10.0.0.0/30')->broadcastAddress());
        self::assertSame('10.0.0.2', CidrValue::parse('10.0.0.0/30')->host('2'));
        $this->assertCidrError(fn () => CidrValue::parse('10.0.0.0/30')->host('3'), 'invalid_cidr_operation');

        // 32-bit boundary without signed 32-bit overflow.
        $all = CidrValue::parse('0.0.0.0/0');
        self::assertSame('255.255.255.254', $all->host('4294967294'));
        self::assertSame('255.255.255.255', $all->broadcastAddress());
        $this->assertCidrError(fn () => $all->host('4294967295'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $all->host('4294967296'), 'invalid_cidr_operation');
    }

    public function testIpv4SubnetAlignmentAndBounds(): void
    {
        $cidr = CidrValue::parse('10.0.0.0/24');
        self::assertSame('10.0.0.0/26', (string) $cidr->subnet('26', '0'));
        self::assertSame('10.0.0.64/26', (string) $cidr->subnet('26', '1'));
        self::assertSame('10.0.0.128/26', (string) $cidr->subnet('26', '2'));
        self::assertSame('10.0.0.192/26', (string) $cidr->subnet('26', '3'));
        self::assertSame('10.0.0.0/24', (string) $cidr->subnet('24', '0'));
        $this->assertCidrError(fn () => $cidr->subnet('26', '4'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->subnet('23', '0'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->subnet('33', '0'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->subnet('26', '-1'), 'invalid_cidr_operation');

        // A /0 pool can derive the last /32 subnet index 2^32-1.
        $last = CidrValue::parse('0.0.0.0/0')->subnet('32', '4294967295');
        self::assertSame('255.255.255.255/32', (string) $last);
        $this->assertCidrError(fn () => CidrValue::parse('0.0.0.0/0')->subnet('32', '4294967296'), 'invalid_cidr_operation');
    }

    public function testIpv6CidrOperationsAndBoundaries(): void
    {
        $cidr = CidrValue::parse('2001:db8::/32');
        self::assertSame(128, $cidr->addressBits());
        self::assertSame(32, $cidr->prefixLength());
        self::assertSame('2001:db8::', $cidr->networkAddress());
        self::assertSame('2001:db8::1', $cidr->host('1'));
        self::assertSame('2001:db8:c000::/34', (string) $cidr->subnet('34', '3'));
        $this->assertCidrError(fn () => $cidr->broadcastAddress(), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->host('0'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->subnet('31', '0'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->subnet('129', '0'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => $cidr->subnet('34', '4'), 'invalid_cidr_operation');

        $small = CidrValue::parse('2001:db8::/126');
        self::assertSame('2001:db8::1', $small->host('1'));
        self::assertSame('2001:db8::2', $small->host('2'));
        self::assertSame('2001:db8::3', $small->host('3'));
        $this->assertCidrError(fn () => $small->host('4'), 'invalid_cidr_operation');
        $this->assertCidrError(fn () => CidrValue::parse('2001:db8::/128')->host('1'), 'invalid_cidr_operation');

        $all = CidrValue::parse('::/0');
        self::assertSame('::1', $all->host('1'));
        self::assertSame('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff/128', (string) $all->subnet('128', '340282366920938463463374607431768211455'));
        $this->assertCidrError(
            fn () => $all->subnet('128', '340282366920938463463374607431768211456'),
            'invalid_cidr_operation',
        );
    }

    public function testInvalidCidrValuesAreRejected(): void
    {
        foreach ([
            '10.0.0.0',
            '10.0.0.0/33',
            '10.0.0.1/24',
            '10.0.0.256/24',
            '2001:db8::/129',
            '2001:db8::1/64',
            'not-a-cidr',
            ' 10.0.0.0/24',
        ] as $value) {
            $this->assertCidrError(fn () => CidrValue::parse($value), 'invalid_cidr');
            self::assertNull(CidrValue::tryParse($value));
        }
    }

    public function testTemplateParserGrammarAndEscapedBraces(): void
    {
        $parser = new TemplateParser();
        $tokens = $parser->parse('a {{ x }} {{ cidr.host(2) }} {{{{literal}}');
        self::assertSame([
            ['kind' => 'literal', 'value' => 'a '],
            ['kind' => 'reference', 'variable' => 'x', 'operation' => null, 'args' => [], 'offset' => 2],
            ['kind' => 'literal', 'value' => ' '],
            ['kind' => 'reference', 'variable' => 'cidr', 'operation' => 'host', 'args' => ['2'], 'offset' => 10],
            ['kind' => 'literal', 'value' => ' {{literal}}'],
        ], $tokens);

        foreach ([
            '{{ }}',
            '{{ 1abc }}',
            '{{ x }',
            '{{ x + 1 }}',
            '{{ x.missing() }}',
            '{{ x.host() }}',
            '{{ x.host(1,2) }}',
            '{{ x.host(a) }}',
            '{{ x.subnet(24) }}',
            '{{ x.networkAddress(1) }}',
            '{{ x(1) }}',
            '{{ x.y(1) }}',
        ] as $template) {
            try {
                $parser->parse($template);
                self::fail('expected template syntax rejection: ' . $template);
            } catch (ComposeException $exception) {
                self::assertSame('invalid_expression', $exception->diagnostic()->code, $template);
            }
        }
        self::assertSame([], $parser->parse(''));
        self::assertSame([['kind' => 'literal', 'value' => '{{x}}']], $parser->parse('{{{{x}}'));
    }

    public function testTypedValueStringificationAndStructuredRejection(): void
    {
        self::assertSame('42', TemplateValue::integer(42)->stringify());
        self::assertSame('true', TemplateValue::boolean(true)->stringify());
        self::assertSame('false', TemplateValue::boolean(false)->stringify());
        self::assertSame(42, TemplateValue::integer(42)->toFieldValue());
        self::assertSame(false, TemplateValue::boolean(false)->toFieldValue());
        self::assertSame('10.0.0.0/24', TemplateValue::cidr(CidrValue::parse('10.0.0.0/24'))->stringify());

        foreach ([
            [null, 'invalid_variable_value'],
            ['', 'invalid_variable_value'],
            [[1, 2], 'unsupported_value_type'],
            [['a' => 1], 'unsupported_value_type'],
            [1.5, 'unsupported_value_type'],
        ] as [$raw, $code]) {
            try {
                TemplateValue::fromYamlScalar($raw, 'lab.yaml', 'variables.x', 'x');
                self::fail('expected rejection for variable value');
            } catch (ComposeException $exception) {
                self::assertSame($code, $exception->diagnostic()->code);
            }
        }
    }

    private function assertCidrError(callable $callback, string $code): void
    {
        try {
            $callback();
            self::fail('expected CIDR error ' . $code);
        } catch (ComposeException $exception) {
            self::assertSame($code, $exception->diagnostic()->code, $exception->getMessage());
        }
    }
}
