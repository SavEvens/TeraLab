<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

use TeraLab\Api\Http\HttpException;

/**
 * Shared linked-interface attachment checks.
 */
final class AttachmentChecker
{
    /**
     * @param array<string, array<int, string>> $attachments
     */
    public function assertFreePort(array $attachments, string $nodeKey, int $port, string $portName): void
    {
        if (isset($attachments[$nodeKey][$port])) {
            throw new HttpException(
                422,
                'Node "' . $nodeKey . '": interface "' . $portName . '" is linked more than once.'
            );
        }
    }
}
