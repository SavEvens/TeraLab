<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Mcp;

final class McpLimits
{
    public const PROTOCOL_VERSION = '2026-07-28';

    public const DEFAULT_PAGE_LIMIT = 50;
    public const MAX_PAGE_LIMIT = 100;

    public const MAX_RESPONSE_BYTES = 524288;
    public const MAX_RESOLVED_BYTES = 65536;
    public const DEFAULT_READ_BYTES = 65536;
    public const MAX_READ_BYTES = 262144;
    public const MAX_CONFIG_BYTES = 16384;
    public const MAX_DESCRIPTION_BYTES = 1024;
    public const MAX_PATH_BYTES = 512;
    public const MAX_ID_BYTES = 128;
    public const MAX_TEXT_ARGUMENT_BYTES = 65536;
    public const MAX_SHA256_BYTES = 64;
    public const MAX_CONFIRM_BYTES = 256;
}
