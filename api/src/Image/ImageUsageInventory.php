<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Image;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\LabInventory;
use TeraLab\Api\Templates\QemuDisks;
use TeraLab\Api\Templates\TemplateRepository;

/**
 * Resolves every lab data and template extra-disk reference to an image.
 *
 * The scan is fail-closed: an unreadable or unparseable lab file, a lab node
 * whose template cannot be loaded, or a malformed extra-disk block means the
 * reference inventory is incomplete and deletion is refused.
 */
final class ImageUsageInventory
{
    public function __construct(
        private readonly ImageStore $images,
        private readonly TemplateRepository $templates,
        private readonly LabInventory $labs,
    ) {
    }

    /**
     * @param array<string, mixed> $image
     * @throws HttpException 503 when the lab/template inventory is incomplete,
     *                          409 when the image is referenced
     */
    public function assertUnused(array $image): void
    {
        $scan = $this->labs->scan(false);
        if (!$scan->rootReadable) {
            throw new HttpException(
                503,
                'The lab directory is not readable; refusing to delete an image without the full inventory.',
            );
        }
        if (!$scan->complete()) {
            throw new HttpException(
                503,
                'The lab inventory is incomplete; refusing to delete an image.',
            );
        }

        $checkedTemplates = [];
        foreach ($scan->labs as $lab) {
            $labName = (string) ($lab['name'] ?? $lab['id'] ?? '');
            $nodes = $lab['node_list'] ?? [];
            if (!is_array($nodes)) {
                throw new HttpException(503, 'The lab node inventory is incomplete; refusing to delete an image.');
            }
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    throw new HttpException(503, 'The lab node inventory is incomplete; refusing to delete an image.');
                }
                foreach (['image', 'iso', 'kernel', 'initrd'] as $key) {
                    $value = $node[$key] ?? '';
                    if ($value === '') {
                        continue;
                    }
                    if (!is_string($value)) {
                        throw new HttpException(
                            503,
                            'The lab node inventory is incomplete; refusing to delete an image.',
                        );
                    }
                    if ($this->matches($value, $image)) {
                        throw new HttpException(
                            409,
                            'The image is referenced by lab "' . $labName . '".',
                        );
                    }
                }

                $templateId = $node['template'] ?? '';
                if (!is_string($templateId)) {
                    throw new HttpException(503, 'The lab node inventory is incomplete; refusing to delete an image.');
                }
                $templateId = trim($templateId);
                if ($templateId === '') {
                    continue;
                }
                if (isset($checkedTemplates[$templateId])) {
                    continue;
                }
                $template = $this->findTemplate($templateId, $labName);
                $checkedTemplates[$templateId] = true;
                $this->assertTemplateUnused($template, $templateId, $image);
            }
        }

        // Also protect images declared by templates that are not yet attached
        // to a lab, so a stored template stays usable.
        foreach ($this->templates->all() as $template) {
            $id = $template['id'] ?? null;
            if (!is_string($id) || $id === '' || isset($checkedTemplates[$id])) {
                continue;
            }
            $checkedTemplates[$id] = true;
            $this->assertTemplateUnused($template, $id, $image);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findTemplate(string $templateId, string $labName): array
    {
        try {
            $template = $this->templates->find($templateId);
        } catch (\Throwable) {
            $template = null;
        }
        if ($template === null) {
            throw new HttpException(
                503,
                'Template "' . $templateId . '" referenced by lab "' . $labName
                    . '" is unavailable; refusing to delete an image without the full inventory.',
            );
        }

        return $template;
    }

    /**
     * @param array<string, mixed> $template
     * @param array<string, mixed> $image
     */
    private function assertTemplateUnused(array $template, string $templateId, array $image): void
    {
        if (!array_key_exists('options', $template) || $template['options'] === null) {
            return;
        }
        $options = $template['options'];
        if (!is_array($options)) {
            throw new HttpException(
                503,
                'Template "' . $templateId . '" has an incomplete disk inventory; refusing to delete an image.',
            );
        }
        try {
            $disks = QemuDisks::disks($options);
        } catch (\Throwable) {
            throw new HttpException(
                503,
                'Template "' . $templateId . '" has an invalid disk inventory; refusing to delete an image.',
            );
        }
        foreach ($disks as $disk) {
            if (!isset($disk['image'])) {
                continue;
            }
            if ($this->matches($disk['image'], $image)) {
                throw new HttpException(409, 'The image is referenced by template "' . $templateId . '".');
            }
        }
    }

    /**
     * @param array<string, mixed> $image
     */
    private function matches(string $value, array $image): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        $reference = is_string($image['reference'] ?? null) ? $image['reference'] : '';
        if ($reference !== '' && $value === $reference) {
            return true;
        }
        $path = is_string($image['path'] ?? null) ? $image['path'] : '';
        if ($path === '') {
            return false;
        }
        if ($value === $path) {
            return true;
        }
        $resolved = $this->images->resolveReference($value);
        if ($resolved !== null && $this->samePath($resolved, $path)) {
            return true;
        }

        return $this->samePath($value, $path);
    }

    private function samePath(string $left, string $right): bool
    {
        if ($left === '' || $right === '') {
            return false;
        }
        $leftReal = realpath($left);
        $rightReal = realpath($right);
        if ($leftReal !== false && $rightReal !== false) {
            return $leftReal === $rightReal;
        }

        return rtrim($left, '/\\') === rtrim($right, '/\\');
    }
}
