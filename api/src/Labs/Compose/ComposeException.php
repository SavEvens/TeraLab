<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use RuntimeException;

/**
 * Composition load/plan failure carrying one structured diagnostic.
 */
final class ComposeException extends RuntimeException
{
    /** @var list<Diagnostic> */
    public readonly array $diagnostics;

    public function __construct(Diagnostic $diagnostic)
    {
        parent::__construct($diagnostic->message);
        $this->diagnostics = [$diagnostic];
    }

    public function diagnostic(): Diagnostic
    {
        return $this->diagnostics[0];
    }

    public static function error(
        string $code,
        string $message,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
        ?int $line = null,
    ): self {
        return new self(Diagnostic::error($code, $message, $sourceFile, $fieldPath, $resourceId, $line));
    }
}
