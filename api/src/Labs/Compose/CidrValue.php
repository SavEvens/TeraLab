<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Packed big-endian CIDR value and the fixed IPv4/IPv6 operations exposed to
 * templates. No GMP, BCMath, floating point or 32-bit assumptions are used.
 */
final class CidrValue
{
    private function __construct(
        private readonly string $bytes,
        private readonly int $bits,
        private readonly int $prefix,
    ) {
    }

    public static function tryParse(string $value): ?self
    {
        try {
            return self::parse($value);
        } catch (ComposeException) {
            return null;
        }
    }

    public static function parse(string $value): self
    {
        if ($value === '' || $value !== trim($value)) {
            throw ComposeException::error('invalid_cidr', 'Invalid CIDR value.');
        }
        $slash = strpos($value, '/');
        if ($slash === false || strpos($value, '/', $slash + 1) !== false) {
            throw ComposeException::error('invalid_cidr', 'Invalid CIDR value.');
        }
        $address = substr($value, 0, $slash);
        $prefixPart = substr($value, $slash + 1);
        if ($prefixPart === '' || preg_match('/^\d{1,3}\z/', $prefixPart) !== 1) {
            throw ComposeException::error('invalid_cidr', 'Invalid CIDR prefix length.');
        }
        $prefix = (int) $prefixPart;
        $packed = @inet_pton($address);
        if ($packed === false) {
            throw ComposeException::error('invalid_cidr', 'Invalid CIDR address.');
        }
        $bits = strlen($packed) === 4 ? 32 : 128;
        if ($prefix > $bits) {
            throw ComposeException::error('invalid_cidr', 'CIDR prefix length is out of range.');
        }
        $masked = self::maskBytes($packed, $bits, $prefix);
        if ($masked !== $packed) {
            throw ComposeException::error('invalid_cidr', 'CIDR host bits must be zero.');
        }

        return new self($masked, $bits, $prefix);
    }

    public function addressBits(): int
    {
        return $this->bits;
    }

    public function prefixLength(): int
    {
        return $this->prefix;
    }

    public function networkAddress(): string
    {
        return self::format($this->bytes);
    }

    public function broadcastAddress(): string
    {
        if ($this->bits !== 32) {
            throw ComposeException::error('invalid_cidr_operation', 'Broadcast address is not defined for IPv6.');
        }
        $hostBits = $this->bits - $this->prefix;
        $host = self::onesBytes($hostBits, strlen($this->bytes));

        return self::format(self::addBytes($this->bytes, $host));
    }

    public function host(string $decimal): string
    {
        $hostBits = $this->bits - $this->prefix;
        if ($hostBits <= 0) {
            throw ComposeException::error('invalid_cidr_operation', 'CIDR has no usable host addresses.');
        }
        $index = self::normalizeDecimal($decimal);
        if ($index === null || $index === '0') {
            throw ComposeException::error('invalid_cidr_operation', 'Host index must be a positive integer literal.');
        }
        $byteLength = strlen($this->bytes);
        $indexBytes = self::decimalToBytes($index, $byteLength);
        if ($indexBytes === null) {
            throw ComposeException::error('invalid_cidr_operation', 'Host index is out of range for this CIDR.');
        }
        $max = self::onesBytes($hostBits, $byteLength);
        if ($this->bits === 32) {
            $max = self::subOne($max);
        }
        if (self::compareBytes($indexBytes, $max) > 0) {
            throw ComposeException::error('invalid_cidr_operation', 'Host index is out of range for this CIDR.');
        }

        return self::format(self::addBytes($this->bytes, $indexBytes));
    }

    public function subnet(string $newPrefixDecimal, string $indexDecimal): self
    {
        $newPrefix = self::parseSmallInt($newPrefixDecimal);
        if ($newPrefix === null || $newPrefix < $this->prefix || $newPrefix > $this->bits) {
            throw ComposeException::error('invalid_cidr_operation', 'Subnet prefix must not shorten or exceed the address size.');
        }
        $index = self::normalizeDecimal($indexDecimal);
        if ($index === null) {
            throw ComposeException::error('invalid_cidr_operation', 'Subnet index must be a non-negative integer literal.');
        }
        $byteLength = strlen($this->bytes);
        $indexBytes = self::decimalToBytes($index, $byteLength);
        if ($indexBytes === null) {
            throw ComposeException::error('invalid_cidr_operation', 'Subnet index is out of range.');
        }
        $difference = $newPrefix - $this->prefix;
        $max = self::onesBytes($difference, $byteLength);
        if (self::compareBytes($indexBytes, $max) > 0) {
            throw ComposeException::error('invalid_cidr_operation', 'Subnet index is out of range.');
        }
        $shift = $this->bits - $newPrefix;
        $offset = self::shiftLeftBytes($indexBytes, $shift, $byteLength);
        $network = self::addBytes($this->bytes, $offset);

        return new self($network, $this->bits, $newPrefix);
    }

    /**
     * True when the other CIDR network is fully contained in this one.
     */
    public function contains(self $other): bool
    {
        if ($this->bits !== $other->bits || $other->prefix < $this->prefix) {
            return false;
        }
        $fullBytes = intdiv($this->prefix, 8);
        if ($fullBytes > 0
            && substr($other->bytes, 0, $fullBytes) !== substr($this->bytes, 0, $fullBytes)
        ) {
            return false;
        }
        $remainingBits = $this->prefix % 8;
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($other->bytes[$fullBytes]) & $mask)
            === (ord($this->bytes[$fullBytes]) & $mask);
    }

    /**
     * Two aligned CIDR networks overlap when one contains the other.
     */
    public function overlaps(self $other): bool
    {
        return $this->bits === $other->bits
            && ($this->contains($other) || $other->contains($this));
    }

    /**
     * Find the first aligned free subnet of the requested prefix inside this
     * network, avoiding every overlapping reserved CIDR. Returns null when the
     * network is exhausted.
     *
     * @param list<self> $reserved
     * @param (callable(): void)|null $onCheck invoked before each CIDR comparison
     */
    public function findFreeSubnet(int $prefix, array $reserved, ?callable $onCheck = null): ?self
    {
        if ($prefix < $this->prefix || $prefix > $this->bits) {
            return null;
        }
        $overlapping = [];
        foreach ($reserved as $allocation) {
            if ($allocation->bits !== $this->bits) {
                continue;
            }
            if ($onCheck !== null) {
                $onCheck();
            }
            if ($this->overlaps($allocation)) {
                $overlapping[] = $allocation;
            }
        }
        if ($prefix === $this->prefix) {
            return $overlapping === [] ? $this : null;
        }

        usort(
            $overlapping,
            static fn (self $left, self $right): int => self::compareBytes($left->bytes, $right->bytes),
        );
        $length = strlen($this->bytes);
        $one = str_repeat("\0", $length - 1) . "\x01";
        $blockSize = self::shiftLeftBytes($one, $this->bits - $prefix, $length);
        $candidate = $this->bytes;
        while (true) {
            $candidateCidr = new self($candidate, $this->bits, $prefix);
            if ($onCheck !== null) {
                $onCheck();
            }
            if (!$this->contains($candidateCidr)) {
                return null;
            }
            $conflict = null;
            foreach ($overlapping as $allocation) {
                if ($onCheck !== null) {
                    $onCheck();
                }
                if ($candidateCidr->overlaps($allocation)) {
                    $conflict = $allocation;
                    break;
                }
            }
            if ($conflict === null) {
                return $candidateCidr;
            }
            if ($conflict->prefix === 0) {
                return null;
            }
            $conflictSize = self::shiftLeftBytes($one, $this->bits - $conflict->prefix, $length);
            $conflictEnd = self::addBytes($conflict->bytes, $conflictSize);
            if (self::compareBytes($conflictEnd, $conflict->bytes) <= 0) {
                return null;
            }
            $next = self::alignUpBytes($conflictEnd, $prefix, $this->bits, $length);
            if ($next === null || self::compareBytes($next, $candidate) <= 0) {
                return null;
            }
            $candidate = $next;
        }
    }

    public function equals(self $other): bool
    {
        return $this->bytes === $other->bytes
            && $this->bits === $other->bits
            && $this->prefix === $other->prefix;
    }

    public function __toString(): string
    {
        return $this->networkAddress() . '/' . $this->prefix;
    }

    private static function maskBytes(string $bytes, int $bits, int $prefix): string
    {
        $length = strlen($bytes);
        $out = $bytes;
        $hostBits = $bits - $prefix;
        for ($i = 0; $i < $hostBits; $i++) {
            $bitPos = $bits - 1 - $i;
            $byteIndex = intdiv($bitPos, 8);
            $bit = 1 << (7 - ($bitPos % 8));
            $out[$byteIndex] = chr(ord($out[$byteIndex]) & (~$bit & 0xff));
        }

        return $out;
    }

    private static function format(string $bytes): string
    {
        $formatted = @inet_ntop($bytes);
        if ($formatted === false) {
            throw ComposeException::error('invalid_cidr', 'Invalid packed address bytes.');
        }

        return $formatted;
    }

    private static function normalizeDecimal(string $decimal): ?string
    {
        if ($decimal === '' || preg_match('/^\d+\z/', $decimal) !== 1) {
            return null;
        }
        $digits = ltrim($decimal, '0');

        return $digits === '' ? '0' : $digits;
    }

    private static function parseSmallInt(string $decimal): ?int
    {
        $normalized = self::normalizeDecimal($decimal);
        if ($normalized === null || strlen($normalized) > 3) {
            return null;
        }

        return (int) $normalized;
    }

    private static function onesBytes(int $hostBits, int $byteLength): string
    {
        if ($hostBits <= 0) {
            return str_repeat("\0", $byteLength);
        }
        if ($hostBits >= $byteLength * 8) {
            return str_repeat("\xff", $byteLength);
        }
        $out = array_fill(0, $byteLength, 0);
        $fullBytes = intdiv($hostBits, 8);
        $remainder = $hostBits % 8;
        for ($i = 0; $i < $fullBytes; $i++) {
            $out[$byteLength - 1 - $i] = 0xff;
        }
        if ($remainder > 0) {
            $out[$byteLength - 1 - $fullBytes] = (1 << $remainder) - 1;
        }

        return implode('', array_map('chr', $out));
    }

    private static function alignUpBytes(string $bytes, int $prefix, int $bits, int $length): ?string
    {
        if ($prefix === 0) {
            return $bytes === str_repeat("\0", $length) ? $bytes : null;
        }
        $lowOnes = self::onesBytes($bits - $prefix, $length);
        $sum = self::addBytes($bytes, $lowOnes);
        if (self::compareBytes($sum, $bytes) < 0) {
            return null;
        }

        return self::maskBytes($sum, $bits, $prefix);
    }

    private static function addBytes(string $left, string $right): string
    {
        $length = strlen($left);
        $out = str_repeat("\0", $length);
        $carry = 0;
        for ($i = $length - 1; $i >= 0; $i--) {
            $sum = ord($left[$i]) + ord($right[$i]) + $carry;
            $out[$i] = chr($sum & 0xff);
            $carry = intdiv($sum, 256);
        }

        return $out;
    }

    private static function subOne(string $bytes): string
    {
        $out = $bytes;
        for ($i = strlen($out) - 1; $i >= 0; $i--) {
            $value = ord($out[$i]);
            if ($value > 0) {
                $out[$i] = chr($value - 1);
                return $out;
            }
            $out[$i] = "\xff";
        }

        return $out;
    }

    private static function compareBytes(string $left, string $right): int
    {
        return strcmp($left, $right);
    }

    private static function decimalToBytes(string $decimal, int $length): ?string
    {
        $digits = ltrim($decimal, '0');
        if ($digits === '') {
            return str_repeat("\0", $length);
        }
        $out = array_fill(0, $length, 0);
        $position = $length - 1;
        $number = $digits;
        while ($number !== '') {
            if ($position < 0) {
                return null;
            }
            $quotient = '';
            $remainder = 0;
            $lengthOfNumber = strlen($number);
            for ($i = 0; $i < $lengthOfNumber; $i++) {
                $current = $remainder * 10 + (ord($number[$i]) - 48);
                $digit = intdiv($current, 256);
                $remainder = $current % 256;
                if ($quotient !== '' || $digit !== 0) {
                    $quotient .= (string) $digit;
                }
            }
            $out[$position--] = $remainder;
            $number = $quotient;
        }

        return implode('', array_map('chr', $out));
    }

    private static function shiftLeftBytes(string $bytes, int $shift, int $length): string
    {
        if ($shift <= 0) {
            return $bytes;
        }
        if ($shift >= $length * 8) {
            return str_repeat("\0", $length);
        }
        $input = array_map('ord', str_split($bytes));
        $out = array_fill(0, $length, 0);
        $byteShift = intdiv($shift, 8);
        $bitShift = $shift % 8;
        for ($i = 0; $i < $length; $i++) {
            $value = $input[$i];
            if ($value === 0) {
                continue;
            }
            $destination = $i - $byteShift;
            if ($destination < 0) {
                continue;
            }
            $out[$destination] |= ($value << $bitShift) & 0xff;
            if ($bitShift > 0 && $destination - 1 >= 0) {
                $out[$destination - 1] |= $value >> (8 - $bitShift);
            }
        }

        return implode('', array_map('chr', $out));
    }
}
