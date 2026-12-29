<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

/**
 * Result of one fail-closed scan of the lab store.
 *
 * A genuinely empty lab store is complete: rootReadable is true and there are
 * no problems. Any unreadable directory, unreadable lab file, parse failure
 * or lab file without a usable id makes the scan incomplete so destructive
 * callers can refuse instead of treating the readable subset as the whole
 * inventory.
 */
final class LabInventoryScan
{
    /**
     * @param list<array<string, mixed>> $labs
     * @param list<string> $problems
     */
    public function __construct(
        public readonly bool $rootReadable,
        public readonly array $labs,
        public readonly array $problems,
    ) {
    }

    public function complete(): bool
    {
        return $this->rootReadable && $this->problems === [];
    }
}
