<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Envelope dispatch helper: schema 1 stays on LabYamlCompiler; any document
 * carrying apiVersion or a kind enters the strict teralab.io/v2 pipeline.
 * Unparseable input deliberately returns false so schema 1 reports its
 * existing YAML syntax error unchanged.
 */
final class YamlEnvelopeDetector
{
    public static function isV2(string $yaml): bool
    {
        if (trim($yaml) === '') {
            return false;
        }
        try {
            $document = (new YamlReader())->parse($yaml);
        } catch (\Throwable) {
            return false;
        }

        return array_key_exists('apiVersion', $document) || array_key_exists('kind', $document);
    }
}
