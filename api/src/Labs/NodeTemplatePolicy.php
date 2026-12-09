<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Templates\DockerOptions;
use TeraLab\Api\Templates\TemplateRepository;

/**
 * Single authority for the node type / selected template invariant.
 *
 * A topology may name a template and a container image independently. The
 * agent dispatches on the node `type` but compiles options from the selected
 * template, so a mismatch (or an editor-chosen image combined with a
 * privileged template Docker block) would run code the template never
 * authorised. This policy resolves the template from the administrator-owned
 * catalogue on every authoring mutation and again at start. It never accepts
 * an `isAdmin`, `allow_image_override` or equivalent value from a lab file,
 * request body or XML attribute: the caller passes the authenticated global
 * role obtained from AccessService.
 *
 * Guest demo limits (allowlist, RAM and node caps) remain in DemoGuard and
 * run before this general invariant, preserving their stricter messages.
 */
final class NodeTemplatePolicy
{
    /** Node types the agent can run; mirrors LabService::ENGINES. */
    private const ENGINES = ['qemu', 'vpcs', 'iol', 'dynamips', 'docker'];

    public function __construct(private readonly TemplateRepository $templates)
    {
    }

    /**
     * @param list<array<string, mixed>> $nodes
     */
    public function assertAuthorable(array $nodes, bool $isAdmin): void
    {
        foreach ($nodes as $node) {
            $type = strtolower(trim((string) ($node['type'] ?? 'qemu')));
            if (!in_array($type, self::ENGINES, true)) {
                // Text and picture annotations have no engine or template.
                continue;
            }
            $templateID = trim((string) ($node['template'] ?? ''));
            $template = $templateID !== '' ? $this->templates->find($templateID) : null;
            if ($template !== null) {
                $kind = strtolower(trim((string) ($template['kind'] ?? '')));
                if ($kind !== '' && $kind !== $type) {
                    throw new HttpException(
                        422,
                        'Template "' . $templateID . '" does not match the node type "' . $type . '".',
                    );
                }
            }
            if ($type !== 'docker') {
                continue;
            }

            $image = trim((string) ($node['image'] ?? ''));
            if ($image === '') {
                // An empty image inherits the template default; a template
                // without one still fails at start as it always has.
                continue;
            }
            DockerOptions::assertNodeImage($image);
            if ($isAdmin) {
                continue;
            }
            $default = $this->templateImage($template);
            if ($default === '' || $image !== $default) {
                throw new HttpException(
                    403,
                    'Only an administrator may use a container image other than the selected template default'
                        . ($default !== '' ? ' "' . $default . '"' : '')
                        . '. Select the template default or ask an administrator to perform this operation.',
                );
            }
        }
    }

    /**
     * Start-time checks: re-resolve the template and require Docker template
     * metadata before the caller creates networks, allocates UIDs or contacts
     * the agent. The authoring checks are repeated for every role.
     *
     * @param list<array<string, mixed>> $nodes
     */
    public function assertStartable(array $nodes, bool $isAdmin): void
    {
        $this->assertAuthorable($nodes, $isAdmin);
        foreach ($nodes as $node) {
            if (strtolower(trim((string) ($node['type'] ?? 'qemu'))) !== 'docker') {
                continue;
            }
            $image = trim((string) ($node['image'] ?? ''));
            if ($image === '') {
                // The service reports the older "no container image reference"
                // error for this case before compiling the agent spec.
                continue;
            }
            $templateID = trim((string) ($node['template'] ?? ''));
            $template = $templateID !== '' ? $this->templates->find($templateID) : null;
            if ($this->templateImage($template) === '') {
                throw new HttpException(
                    422,
                    'Docker node "' . (string) ($node['name'] ?? $node['id'] ?? '') . '" has no '
                        . 'administrator-authored template image. Select a container template with '
                        . 'options.docker.image or ask an administrator to configure one.',
                );
            }
        }
    }

    /**
     * Resolve a template's container image without trusting cached data.
     *
     * @param array<string, mixed>|null $template
     *
     * Start re-resolves the catalogue so an edit after save, or a lab written
     * before this policy existed, cannot keep a stale authorisation decision.
     */
    public function templateImage(?array $template): string
    {
        if ($template === null || !is_array($template['options'] ?? null)) {
            return '';
        }

        return DockerOptions::image($template['options']) ?? '';
    }

    /**
     * @return array{image: string, docker: array<string, mixed>}
     */
    public function dockerTemplate(string $templateID): array
    {
        $template = $templateID !== '' ? $this->templates->find($templateID) : null;
        $options = $template !== null && is_array($template['options'] ?? null) ? $template['options'] : [];

        return [
            'image' => DockerOptions::image($options) ?? '',
            'docker' => DockerOptions::spec($options),
        ];
    }
}
