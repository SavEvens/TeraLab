<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

/**
 * Compile-time bounds for authored lab topology and metadata.
 *
 * There is no per-lab cap on the number of nodes or networks, and no cap on
 * interfaces per node; topology size is bounded by the field, body and YAML
 * byte limits below (every explicitly authored network/interface entry
 * costs payload bytes, so counts stay proportional to the input). Integer
 * shortcuts that generate interfaces without per-entry bytes (YAML
 * `ports`/linked indexes, a `.unl` `ethernet` attribute) are bounded
 * separately by maxGeneratedInterfaces() so a few input bytes cannot force
 * unbounded generation. The agent enforces the 64 KiB config limit again
 * at start time.
 */
final class LabLimits
{
    /**
     * Minimum serialized bytes one interface occupies in a lab payload
     * (for example `<interface id="0" name="e0" network_id="0"/>` in the
     * saved .unl). Used only to derive generation bounds; see
     * maxGeneratedInterfaces().
     */
    public const MIN_SERIALIZED_INTERFACE_BYTES = 40;

    /**
     * Most interfaces integer counts/indexes may generate across a whole
     * lab from an input of at most $inputBudgetBytes: the budget divided
     * by the minimum serialized size of one interface. Explicit per-entry
     * lists need no such check because their size is already paid for in
     * input bytes; this lab-total bound only stops integer amplification
     * (a tiny input naming astronomical counts, on one node or spread
     * across many) before any generation loop runs.
     */
    public static function maxGeneratedInterfaces(int $inputBudgetBytes): int
    {
        return intdiv(max(0, $inputBudgetBytes), self::MIN_SERIALIZED_INTERFACE_BYTES);
    }

    /** Lab, node and network labels. */
    public const MAX_NAME_BYTES = 128;

    /**
     * Authoring RAM bounds in MiB, shared by JSON, YAML and `.unl` imports.
     *
     * The agent enforces the same generic and Dynamips maxima at start time;
     * validating here makes invalid values fail before they are written.
     */
    public const DEFAULT_RAM_MB = 512;

    public const MIN_RAM_MB = 64;

    public const MAX_RAM_MB = 131072;

    public const MAX_DYNAMIPS_RAM_MB = 8192;

    public const MAX_DESCRIPTION_BYTES = 65536;

    public const MAX_BODY_BYTES = 65536;

    /** The agent refuses a startup config above this size. */
    public const MAX_CONFIG_BYTES = 65536;

    public const MAX_TAG_COUNT = 20;

    public const MAX_TAG_BYTES = 32;

    /** Node ids, network ids, template ids and lab ids share one grammar. */
    public const ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/';

    public const MAX_NODE_REFERENCE_BYTES = 128;

    public const MAX_TYPE_BYTES = 32;

    /** Image references, console modes, UUIDs and similar short metadata. */
    public const MAX_FIELD_BYTES = 255;

    /** Kernel command lines are longer but still bounded. */
    public const MAX_APPEND_BYTES = 4096;

    /**
     * C0 controls except tab, newline and carriage return, plus DEL.
     *
     * Descriptions, bodies and configs may contain normal line structure; the
     * remaining control bytes cannot be represented in the lab XML anyway.
     */
    public const FORBIDDEN_TEXT_PATTERN = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    /** Names and ids allow no control byte at all. */
    public const FORBIDDEN_NAME_PATTERN = '/[\x00-\x1F\x7F]/';
}
