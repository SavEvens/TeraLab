<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs;

use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Config;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\RouteId;
use TeraLab\Api\Image\ImageReferences;
use TeraLab\Api\Image\ImageUsageLock;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\Diagnostic;
use TeraLab\Api\Labs\Compose\NodeIdAllocator;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ProjectUploadStore;
use TeraLab\Api\Labs\Compose\ProjectWorkingCopyStore;
use TeraLab\Api\Labs\Compose\ResolvedPlan;
use TeraLab\Api\Labs\Compose\YamlEnvelopeDetector;
use TeraLab\Api\Policy\IconPolicy;
use TeraLab\Api\Policy\PicturePolicy;
use TeraLab\Api\Snapshots\SnapshotRepository;
use TeraLab\Api\System\DemoGuard;
use TeraLab\Api\System\SettingsService;
use TeraLab\Api\Templates\DockerOptions;
use TeraLab\Api\Templates\QemuDisks;
use TeraLab\Api\Templates\QemuOptions;
use TeraLab\Api\Templates\TemplateRepository;

final class LabService
{
    private const TRASH_TTL = 2592000; // 30 days
    private const MAX_UNL_BYTES = 10485760;

    /** Public aliases so callers and tests can assert the documented bounds. */
    public const MAX_NAME_BYTES = LabLimits::MAX_NAME_BYTES;
    public const MAX_DESCRIPTION_BYTES = LabLimits::MAX_DESCRIPTION_BYTES;
    public const MAX_BODY_BYTES = LabLimits::MAX_BODY_BYTES;
    public const MAX_CONFIG_BYTES = LabLimits::MAX_CONFIG_BYTES;

    public const DEFAULT_RAM_MB = LabLimits::DEFAULT_RAM_MB;
    public const MIN_RAM_MB = LabLimits::MIN_RAM_MB;
    public const MAX_RAM_MB = LabLimits::MAX_RAM_MB;
    public const MAX_DYNAMIPS_RAM_MB = LabLimits::MAX_DYNAMIPS_RAM_MB;

    /** Default snapshot cap when the settings service is not injected (tests/CLI). */
    private const DEFAULT_SNAPSHOT_COUNT_CAP = 3;

    /** Default snapshot byte budget; matches demo_max_lab_bytes_per_guest. */
    private const DEFAULT_SNAPSHOT_BYTES_CAP = 20971520;

    /** Node types the agent can run. */
    private const ENGINES = ['qemu', 'vpcs', 'iol', 'dynamips', 'docker'];

    /** Lab-facing error for a console request on a declared node that is not running. */
    private const CONSOLE_NOT_RUNNING = 'Node is not running; start the lab before opening the console.';

    /** Exact agent 409 message for a known node whose runtime process is stopped. */
    private const AGENT_CONSOLE_NOT_RUNNING = 'node is not running';

    /**
     * Runtime states that mean the node is already active. An intermediate
     * state must never trigger a duplicate launch.
     */
    private const ACTIVE_RUNTIME_STATES = ['running', 'starting', 'stopping'];

    public function __construct(
        private readonly Config $config,
        private readonly UnlParser $parser,
        private readonly UnlWriter $writer,
        private readonly AgentClient $agent,
        private readonly LabLocks $locks,
        private readonly ImageReferences $images,
        private readonly ?SnapshotRepository $snapshots = null,
        private readonly ?TemplateRepository $templates = null,
        private readonly ?LabYamlCompiler $yamlCompiler = null,
        private readonly ?DemoGuard $demoGuard = null,
        private readonly ?IconPolicy $icons = null,
        private readonly ?PicturePolicy $pictures = null,
        private readonly ?SettingsService $settings = null,
        ?ProjectWorkingCopyStore $workingCopyStore = null,
    ) {
        $this->workingCopyStore = $workingCopyStore;
    }

    private ?PlanService $composePlanner = null;
    private ?ProjectUploadStore $projectUploadStore = null;
    private ?ProjectWorkingCopyStore $workingCopyStore = null;
    private ?ImageUsageLock $imageUsageLock = null;

    /** @var array<string, array<string, string>> Template id => resolved QEMU spec fields. */
    private array $templateOptions = [];

    /**
     * Template id => validated `qemu_disks` entries (image references unresolved).
     *
     * @var array<string, list<array{slot: string, image: string}|array{slot: string, size_gb: int}>>
     */
    private array $templateDiskEntries = [];

    /** @var array<string, list<array<string, string|int>>> Template id => resolved disk spec entries. */
    private array $resolvedTemplateDisks = [];

    private ?NodeTemplatePolicy $policy = null;

    private ?NetworkUplinkPolicy $uplinkPolicy = null;

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $extensions
     * @return array<string, mixed>
     */
    public function create(
        array $input,
        ?string $author = null,
        ?string $ownerId = null,
        ?array $extensions = null,
        bool $isAdmin = false,
        bool $checkUplinkAllowlist = true,
    ): array {
        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $ownerId,
                fn (): array => $this->createLocked($input, $author, $ownerId, $extensions, $isAdmin, $checkUplinkAllowlist),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $extensions
     * @return array<string, mixed>
     */
    private function createLocked(
        array $input,
        ?string $author = null,
        ?string $ownerId = null,
        ?array $extensions = null,
        bool $isAdmin = false,
        bool $checkUplinkAllowlist = true,
    ): array {
        $name = self::labName($input['name'] ?? null);
        [$nodes, $networks] = $this->pruneLinks(
            $this->normalizeNodes($input['nodes'] ?? []),
            $this->normalizeNetworks($input['networks'] ?? []),
        );
        $this->demoGuard?->assertCanAuthor($ownerId, $nodes);
        $this->demoGuard?->assertNoHostNetworks($ownerId, $networks);
        $this->uplinkPolicy()->assertCreate($networks, $isAdmin);
        // Imports deliberately skip this check: a stale binding must import
        // cleanly and fail at start until an administrator re-binds it.
        if ($checkUplinkAllowlist && $isAdmin) {
            $this->assertUplinkAllowlist($this->uplinkPolicy()->changedUplinks([], $networks));
        }
        $this->assertNodeTemplatePolicy($nodes, $isAdmin);
        $labId = $this->uuid();
        $lab = [
            'id' => $labId,
            'name' => $name,
            'author' => $author ?? '',
            'description' => $this->text($input['description'] ?? '', 'description', LabLimits::MAX_DESCRIPTION_BYTES),
            'body' => $this->text($input['body'] ?? '', 'body', LabLimits::MAX_BODY_BYTES),
            'version' => '1',
            'revision' => 1,
            'node_list' => $nodes,
            'network_list' => $networks,
            'attributes' => array_filter([
                'owner' => $ownerId,
                'created_at' => gmdate('c'),
                'updated_at' => gmdate('c'),
                'tags' => $this->tags($input['tags'] ?? []),
            ], static fn (mixed $value): bool => is_string($value) && $value !== ''),
            'extra_xml' => [],
        ];
        if ($extensions !== null && $extensions !== []) {
            $lab['extensions'] = $extensions;
        }

        return $this->withLabMutationLock($labId, function () use ($name, $lab, $ownerId): array {
            $path = $this->targetPath($name, null);
            $lab = $this->write($path, $lab, $ownerId);

            return $this->metadata($lab, $path);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function save(string $id, array $input, ?int $expectedRevision, ?string $userId = null, bool $isAdmin = false): array
    {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $userId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->saveLocked($labId, $input, $expectedRevision, $userId, $isAdmin),
                ),
            ),
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function saveLocked(string $id, array $input, ?int $expectedRevision, ?string $userId = null, bool $isAdmin = false): array
    {
        [$lab, $path] = $this->loadById($id);
        if ($userId !== null) {
            $this->locks->assertEditable((string) $lab['id'], $userId, $isAdmin);
        }
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $revision = (int) $lab['revision'];
        if ($expectedRevision !== null && $expectedRevision !== $revision) {
            throw new HttpException(409, 'The lab was modified by another session.', [
                'revision' => $revision,
            ]);
        }
        $oldNetworks = $this->labNetworks($lab);
        $storedNetworks = [];
        foreach ($oldNetworks as $network) {
            if (isset($network['id']) && is_string($network['id'])) {
                $storedNetworks[$network['id']] = $network;
            }
        }

        // Engine ids present only in the stored topology must have their run
        // state cleaned up after the new revision is written. Compute the set
        // up front; a metadata-only save or a rename leaves it empty. Renames
        // are deliberately not treated as removals here (unlike a YAML apply).
        $oldEngines = [];
        foreach ($this->engineNodes($lab) as $node) {
            $oldEngines[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
        }

        $lab['name'] = self::labName($input['name'] ?? $lab['name']);
        $lab['description'] = $this->text($input['description'] ?? $lab['description'], 'description', LabLimits::MAX_DESCRIPTION_BYTES);
        $lab['body'] = $this->text($input['body'] ?? $lab['body'], 'body', LabLimits::MAX_BODY_BYTES);
        $nodes = array_key_exists('nodes', $input)
            ? $this->normalizeNodes($input['nodes'])
            : $this->labNodes($lab);
        if (array_key_exists('nodes', $input)) {
            $this->demoGuard?->assertCanAuthor($userId, $nodes, (string) $lab['id']);
        }
        $networks = array_key_exists('networks', $input)
            ? $this->normalizeNetworks($input['networks'], $storedNetworks)
            : $oldNetworks;
        [$prunedNodes, $prunedNetworks] = $this->pruneLinks($nodes, $networks);
        foreach ($prunedNodes as $node) {
            if (in_array((string) ($node['type'] ?? 'qemu'), self::ENGINES, true)) {
                unset($oldEngines[(string) $node['id']]);
            }
        }
        $removedEngines = $oldEngines;
        if (array_key_exists('nodes', $input) || $prunedNodes !== $nodes) {
            $lab['node_list'] = $prunedNodes;
        }
        if (array_key_exists('networks', $input) || $prunedNetworks !== $networks) {
            $lab['network_list'] = $prunedNetworks;
        }
        $lab['revision'] = $revision + 1;
        $lab['attributes']['updated_at'] = gmdate('c');
        if (array_key_exists('tags', $input)) {
            $tags = $this->tags($input['tags']);
            if ($tags === '') {
                unset($lab['attributes']['tags']);
            } else {
                $lab['attributes']['tags'] = $tags;
            }
        }
        // Re-check the effective topology even for a metadata-only save: a
        // legacy override must not become writable by a non-admin because the
        // node list was omitted from the request.
        $this->assertNodeTemplatePolicy($prunedNodes, $isAdmin);
        $this->uplinkPolicy()->assertSave($oldNetworks, $prunedNetworks, $isAdmin);
        // The lab owner decides demo status, so an admin editing a guest lab
        // cannot add a host network on the guest's behalf either.
        $this->demoGuard?->assertNoHostNetworks(
            isset($lab['attributes']['owner']) && is_string($lab['attributes']['owner'])
                ? $lab['attributes']['owner']
                : $userId,
            $prunedNetworks,
        );
        if ($isAdmin) {
            $this->assertUplinkAllowlist($this->uplinkPolicy()->changedUplinks($oldNetworks, $prunedNetworks));
        }
        // Write and XML-validate the new lab before stopping anything, so a
        // failed write cannot wipe a runtime node the stored lab still names.
        $lab = $this->write($path, $lab, $userId, (string) $lab['id']);
        foreach ($removedEngines as $nodeID => $nodeName) {
            try {
                $this->stopAndWipeRunState((string) $lab['id'], (string) $nodeID);
            } catch (\Throwable $exception) {
                throw $this->postWriteCleanupFailure($lab, (string) $nodeID, (string) $nodeName, $exception);
            }
        }

        return $this->metadata($lab, $path);
    }

    /**
     * @return array<string, mixed>
     */
    public function import(
        UploadedFileInterface $file,
        ?string $author,
        ?string $ownerId = null,
        bool $isAdmin = false,
    ): array {
        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $ownerId,
                fn (): array => $this->importLocked($file, $author, $ownerId, $isAdmin),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function importLocked(
        UploadedFileInterface $file,
        ?string $author,
        ?string $ownerId = null,
        bool $isAdmin = false,
    ): array {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new HttpException(400, 'The lab upload did not complete.');
        }
        $stream = $file->getStream();
        $stream->rewind();
        $xml = $stream->getContents();
        if ($xml === '' || strlen($xml) > 10485760) {
            throw new HttpException(422, 'The lab file is empty or too large.');
        }

        $lab = $this->parser->parseXml($xml, true);
        $this->assertLabBounds($lab);
        $prepared = $this->demoGuard?->prepareImport($ownerId, $lab);
        if ($prepared !== null) {
            $lab = $prepared['lab'];
            if ($prepared['warnings'] !== []) {
                $existing = is_array($lab['warnings'] ?? null) ? $lab['warnings'] : [];
                $lab['warnings'] = array_merge($existing, $prepared['warnings']);
            }
        }
        // Validate the effective imported topology before any file is created,
        // so a 1 TiB .unl does not become a deferred start-time failure. Demo
        // clamping above runs first and keeps its existing precedence.
        $this->validateEngineRam($lab);
        [$lab['node_list'], $lab['network_list']] = $this->pruneLinks(
            $this->labNodes($lab),
            $this->labNetworks($lab),
        );
        $this->uplinkPolicy()->assertAdminOnly($lab['network_list'], $isAdmin, 'import');
        $this->demoGuard?->assertNoHostNetworks($ownerId, $lab['network_list']);
        $this->demoGuard?->assertCanAuthor($ownerId, $this->labNodes($lab));
        $this->assertNodeTemplatePolicy($lab['node_list'], $isAdmin);
        $lab['id'] = $this->uuid();
        $lab['author'] = $lab['author'] !== '' ? $lab['author'] : ($author ?? '');
        $lab['revision'] = 1;
        if ($ownerId !== null) {
            $lab['attributes']['owner'] = $ownerId;
        }
        $lab['attributes']['created_at'] = gmdate('c');
        $lab['attributes']['updated_at'] = gmdate('c');

        $name = self::labName($lab['name']);
        $labId = (string) $lab['id'];

        return $this->withLabMutationLock($labId, function () use ($name, $lab, $ownerId): array {
            // The filename already gets a numeric suffix on collision. Mirror it
            // in the display name so repeated exports are distinguishable; this is
            // collision clarity, not a global uniqueness guarantee.
            [$path, $suffix] = $this->targetAndSuffix($name, null);
            if ($suffix > 1) {
                $lab['name'] = self::labName($this->suffixedName($name, $suffix));
            }
            $lab = $this->write($path, $lab, $ownerId);

            return $this->metadata($lab, $path);
        });
    }

    /**
     * Compile a YAML lab and store it through the ordinary create pipeline.
     *
     * @return array<string, mixed>
     */
    public function importYaml(
        string $contents,
        string $filename,
        ?string $author = null,
        ?string $ownerId = null,
        bool $isAdmin = false,
    ): array {
        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $ownerId,
                fn (): array => $this->importYamlLocked($contents, $filename, $author, $ownerId, $isAdmin),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function importYamlLocked(
        string $contents,
        string $filename,
        ?string $author = null,
        ?string $ownerId = null,
        bool $isAdmin = false,
    ): array {
        if (YamlEnvelopeDetector::isV2($contents)) {
            $snapshot = $this->projectSnapshotFromYaml($contents, $filename);
            return $this->importComposedProject($snapshot, null, $author, $ownerId, $isAdmin);
        }
        $compiled = $this->yamlCompiler()->compile($contents, $filename);
        $payload = $compiled['payload'];
        $networks = is_array($payload['networks'] ?? null) ? $payload['networks'] : [];
        $this->uplinkPolicy()->assertAdminOnly($networks, $isAdmin, 'yaml.import');
        $this->demoGuard?->assertNoHostNetworks($ownerId, $networks);
        $yamlAuthor = $payload['author'] ?? null;
        $effectiveAuthor = is_string($yamlAuthor) && $yamlAuthor !== '' ? $yamlAuthor : $author;
        $source = $compiled['source'];
        $source['revision'] = 1;

        // A YAML import restores the authored binding verbatim. A binding that
        // has since left the agent allowlist imports cleanly and fails at start.
        $created = $this->create($payload, $effectiveAuthor, $ownerId, ['source' => $source], $isAdmin, false);
        if ($compiled['warnings'] !== []) {
            $existing = is_array($created['warnings'] ?? null) ? $created['warnings'] : [];
            $created['warnings'] = array_merge($existing, $compiled['warnings']);
        }

        return $created;
    }

    /**
     * Import a composed project snapshot, store its working copy after the
     * lab write succeeds, and consume a staged upload when supplied.
     *
     * @return array<string, mixed>
     */
    public function importComposedProject(
        ProjectSnapshot $snapshot,
        ?string $root,
        ?string $author,
        ?string $ownerId,
        bool $isAdmin,
        ?string $uploadId = null,
        ?string $uploadOwnerId = null,
    ): array {
        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $ownerId,
                fn (): array => $this->importComposedProjectLocked(
                    $snapshot,
                    $root,
                    $author,
                    $ownerId,
                    $isAdmin,
                    $uploadId,
                    $uploadOwnerId,
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function importComposedProjectLocked(
        ProjectSnapshot $snapshot,
        ?string $root,
        ?string $author,
        ?string $ownerId,
        bool $isAdmin,
        ?string $uploadId = null,
        ?string $uploadOwnerId = null,
    ): array {
        $plan = $this->composePlanner()->plan($snapshot, $root);
        if (!$plan->valid) {
            throw $this->planFailure($plan);
        }
        $payload = $plan->payload;
        $networks = is_array($payload['networks'] ?? null) ? $payload['networks'] : [];
        $this->uplinkPolicy()->assertAdminOnly($networks, $isAdmin, 'yaml.import');
        $this->demoGuard?->assertNoHostNetworks($ownerId, $networks);
        $yamlAuthor = $payload['author'] ?? null;
        $effectiveAuthor = is_string($yamlAuthor) && $yamlAuthor !== '' ? $yamlAuthor : $author;
        $planRoot = (string) ($plan->composition['root'] ?? $root ?? $snapshot->root() ?? 'lab.yaml');
        $composition = $plan->composition;
        $composition['root'] = $planRoot;
        $composition['applied_revision'] = 1;
        $composition['project_revision'] = 1;
        $composition['project_hash'] = ProjectWorkingCopyStore::snapshotHash($snapshot, $planRoot);
        $composition['node_ids'] = NodeIdAllocator::forOutput(
            is_array($composition['node_ids'] ?? null) ? $composition['node_ids'] : [],
        );

        $created = $this->create(
            $payload,
            $effectiveAuthor,
            $ownerId,
            ['compose' => $composition],
            $isAdmin,
            false,
        );
        try {
            $this->withLabMutationLock((string) $created['id'], function () use ($created, $snapshot, $planRoot): void {
                $this->projectWorkingCopyStore()->create((string) $created['id'], $snapshot, $planRoot);
            });
        } catch (\Throwable $exception) {
            $labFile = $this->config->labsDir . '/' . (string) $created['path'];
            if (is_file($labFile)) {
                @unlink($labFile);
            }
            try {
                $this->projectWorkingCopyStore()->deleteForLab((string) $created['id']);
            } catch (\Throwable) {
            }
            throw $exception;
        }
        if ($uploadId !== null && $uploadOwnerId !== null) {
            try {
                $this->projectUploads()->consume($uploadId, $uploadOwnerId);
            } catch (\Throwable) {
            }
        }

        return $created;
    }

    /**
     * @return array<string, mixed>
     */
    public function importProjectUpload(
        string $uploadId,
        ?string $root,
        ?string $author,
        ?string $ownerId,
        bool $isAdmin,
        string $uploadOwnerId,
    ): array {
        return $this->withImageUsageShared(function () use (
            $uploadId,
            $root,
            $author,
            $ownerId,
            $isAdmin,
            $uploadOwnerId,
        ): array {
            $snapshot = $this->projectUploads()->snapshot($uploadId, $uploadOwnerId);

            return $this->importComposedProject($snapshot, $root, $author, $ownerId, $isAdmin, $uploadId, $uploadOwnerId);
        });
    }

    /**
     * Plan a completed staged upload without consuming it.
     */
    public function planUpload(string $uploadId, string $ownerId, ?string $root = null): ResolvedPlan
    {
        $snapshot = $this->projectUploads()->snapshot($uploadId, $ownerId);
        return $this->composePlanner()->plan($snapshot, $root);
    }

    /**
     * Plan the saved working copy at an exact project revision.
     */
    public function planSavedProject(string $labId, int $projectRevision): ResolvedPlan
    {
        $loaded = $this->projectWorkingCopyStore()->load($labId, $projectRevision);
        $root = is_string($loaded['manifest']['root'] ?? null) ? $loaded['manifest']['root'] : null;
        $previousAllocations = null;
        $previousNodeIds = [];
        $trustPrevious = false;
        try {
            [$lab] = $this->loadById($labId);
            $oldCompose = is_array($lab['extensions']['compose'] ?? null) ? $lab['extensions']['compose'] : [];
            $previousAllocations = is_array($oldCompose['allocations'] ?? null)
                ? $oldCompose['allocations']
                : null;
            if (is_array($oldCompose['node_ids'] ?? null)) {
                $previousNodeIds = NodeIdAllocator::normalizeMap($oldCompose['node_ids']);
            }
            $trustPrevious = $previousNodeIds !== []
                && $this->composedMappingTrusted($lab, $oldCompose, $previousNodeIds);
        } catch (HttpException) {
            $previousAllocations = null;
            $previousNodeIds = [];
            $trustPrevious = false;
        }
        return $this->composePlanner()->plan(
            $loaded['snapshot'],
            $root,
            $previousNodeIds,
            $trustPrevious,
            $previousAllocations,
        );
    }

    /**
     * Read a stored project working copy's manifest and staleness state without
     * compiling the project.
     *
     * @return array<string, mixed>
     */
    public function projectSummary(string $id): array
    {
        [$lab] = $this->loadById($id);
        $labId = (string) $lab['id'];
        $manifest = $this->projectWorkingCopyStore()->manifest($labId);
        if ($manifest === null) {
            throw new HttpException(404, 'No stored project working copy exists for this lab.');
        }

        return $this->projectView($lab, $manifest);
    }

    /**
     * Read one stored project source file without compiling.
     *
     * @return array<string, mixed>
     */
    public function projectFile(string $id, string $path): array
    {
        [$lab] = $this->loadById($id);
        $labId = (string) $lab['id'];
        try {
            $logical = ProjectSnapshot::normalizePath($path);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage());
        }
        $loaded = $this->projectWorkingCopyStore()->load($labId);
        $content = $loaded['snapshot']->content($logical);
        if ($content === null) {
            throw new HttpException(404, 'Project file not found.');
        }
        $manifest = $loaded['manifest'];

        return [
            'schemaVersion' => 1,
            'labId' => $labId,
            'path' => $logical,
            'content' => $content,
            'sha256' => hash('sha256', $content),
            'bytes' => strlen($content),
            'projectRevision' => (int) ($manifest['projectRevision'] ?? 0),
            'root' => is_string($manifest['root'] ?? null) ? $manifest['root'] : null,
        ];
    }

    /**
     * Atomically add/replace one source file in the stored working copy. This
     * never validates or compiles and never touches the lab file.
     *
     * @return array<string, mixed>
     */
    public function saveProjectFile(
        string $id,
        string $path,
        string $contents,
        ?int $expectedProjectRevision,
    ): array {
        [$lab] = $this->loadById($id);
        $labId = (string) $lab['id'];
        if ($expectedProjectRevision === null || $expectedProjectRevision < 1) {
            throw new HttpException(422, 'projectRevision is required.');
        }
        try {
            $logical = ProjectSnapshot::normalizePath($path);
            $manifest = $this->projectWorkingCopyStore()->saveFile(
                $labId,
                $logical,
                $contents,
                $expectedProjectRevision,
            );
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage(), [
                'diagnostics' => array_map(
                    static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                    $exception->diagnostics,
                ),
            ]);
        }
        $view = $this->projectView($lab, $manifest);
        $view['file'] = $this->projectFileEntry($logical, $contents);
        $view['file']['projectRevision'] = (int) ($manifest['projectRevision'] ?? 0);

        return $view;
    }

    /**
     * Delete one source file from the stored working copy without compiling.
     *
     * @return array<string, mixed>
     */
    public function deleteProjectFile(
        string $id,
        string $path,
        ?int $expectedProjectRevision,
    ): array {
        [$lab] = $this->loadById($id);
        $labId = (string) $lab['id'];
        if ($expectedProjectRevision === null || $expectedProjectRevision < 1) {
            throw new HttpException(422, 'projectRevision is required.');
        }
        try {
            $logical = ProjectSnapshot::normalizePath($path);
            $manifest = $this->projectWorkingCopyStore()->deleteFile(
                $labId,
                $logical,
                $expectedProjectRevision,
            );
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage(), [
                'diagnostics' => array_map(
                    static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                    $exception->diagnostics,
                ),
            ]);
        }
        $view = $this->projectView($lab, $manifest);
        $view['deleted'] = ['path' => $logical];

        return $view;
    }

    /**
     * Atomically replace the stored working copy with a completed upload
     * snapshot. This advances projectRevision once and never compiles.
     *
     * @return array<string, mixed>
     */
    public function replaceProjectFromUpload(
        string $id,
        string $uploadId,
        string $uploadOwnerId,
        ?string $root,
        ?int $expectedProjectRevision,
    ): array {
        [$lab] = $this->loadById($id);
        $labId = (string) $lab['id'];
        if ($expectedProjectRevision === null || $expectedProjectRevision < 1) {
            throw new HttpException(422, 'projectRevision is required.');
        }
        $snapshot = $this->projectUploads()->snapshot($uploadId, $uploadOwnerId);
        $existing = $this->projectWorkingCopyStore()->manifest($labId);
        $resolvedRoot = null;
        if ($root !== null) {
            try {
                $resolvedRoot = ProjectSnapshot::normalizePath($root);
            } catch (ComposeException $exception) {
                throw new HttpException(422, $exception->getMessage());
            }
            if (!$snapshot->has($resolvedRoot)) {
                throw new HttpException(422, 'Project root "' . $resolvedRoot . '" is not present in the uploaded snapshot.');
            }
        } else {
            $existingRoot = is_array($existing) && is_string($existing['root'] ?? null)
                ? $existing['root']
                : null;
            if ($existingRoot !== null && $snapshot->has($existingRoot)) {
                $resolvedRoot = $existingRoot;
            } else {
                $candidates = $snapshot->labRootCandidates();
                if (count($candidates) === 1) {
                    $resolvedRoot = $candidates[0];
                }
            }
        }
        try {
            $manifest = $this->projectWorkingCopyStore()->replace(
                $labId,
                $snapshot,
                $resolvedRoot,
                $expectedProjectRevision,
            );
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage(), [
                'diagnostics' => array_map(
                    static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                    $exception->diagnostics,
                ),
            ]);
        }
        try {
            $this->projectUploads()->consume($uploadId, $uploadOwnerId);
        } catch (\Throwable) {
        }

        return $this->projectView($lab, $manifest);
    }

    /**
     * Applied composition metadata and current staleness for a composed lab.
     *
     * @return array<string, mixed>
     */
    public function composition(string $id): array
    {
        [$lab] = $this->loadById($id);
        $labId = (string) $lab['id'];
        $compose = is_array($lab['extensions']['compose'] ?? null) ? $lab['extensions']['compose'] : [];
        if ($compose === []) {
            throw new HttpException(404, 'This lab has no composition metadata.');
        }
        $manifest = $this->projectWorkingCopyStore()->manifest($labId);
        $staleness = $this->stalenessFor($lab, $manifest, $compose);
        $project = $manifest !== null ? $this->projectView($lab, $manifest) : null;

        return [
            'schemaVersion' => 1,
            'labId' => $labId,
            'version' => (int) ($compose['version'] ?? 1),
            'kind' => $compose['kind'] ?? null,
            'definition_id' => $compose['definition_id'] ?? null,
            'root' => $compose['root'] ?? ($manifest['root'] ?? null),
            'source' => $compose['source'] ?? null,
            'topology_definition_id' => $compose['topology_definition_id'] ?? null,
            'topology_source' => $compose['topology_source'] ?? null,
            'manifest' => $compose['manifest'] ?? [],
            'applied_manifest' => $compose['manifest'] ?? [],
            'instance_tree' => $compose['instance_tree'] ?? [],
            'node_ids' => NodeIdAllocator::forOutput(is_array($compose['node_ids'] ?? null) ? $compose['node_ids'] : []),
            'allocations' => is_array($compose['allocations'] ?? null) ? $compose['allocations'] : [],
            'project_revision' => $compose['project_revision'] ?? null,
            'project_hash' => $compose['project_hash'] ?? null,
            'applied_revision' => $compose['applied_revision'] ?? null,
            'project' => $project,
            'applied' => [
                'lab_revision' => $compose['applied_revision'] ?? null,
                'project_revision' => $compose['project_revision'] ?? null,
                'project_hash' => $compose['project_hash'] ?? null,
            ],
            'staleness' => $staleness,
            'composition' => $this->compositionOutput($compose),
        ];
    }

    /**
     * @param array<string, mixed> $composition
     * @return array<string, mixed>
     */
    private function compositionOutput(array $composition): array
    {
        if (is_array($composition['node_ids'] ?? null)) {
            $composition['node_ids'] = NodeIdAllocator::forOutput($composition['node_ids']);
        }

        return $composition;
    }

    /**
     * @param array<string, mixed> $lab
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private function projectView(array $lab, array $manifest): array
    {
        $compose = is_array($lab['extensions']['compose'] ?? null) ? $lab['extensions']['compose'] : [];
        $files = [];
        $total = 0;
        foreach ((is_array($manifest['files'] ?? null) ? $manifest['files'] : []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $bytes = (int) ($entry['bytes'] ?? 0);
            $total += $bytes;
            $files[] = [
                'path' => (string) ($entry['path'] ?? ''),
                'sha256' => (string) ($entry['sha256'] ?? ''),
                'bytes' => $bytes,
                'size' => $bytes,
            ];
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        $applied = [
            'lab_revision' => is_int($compose['applied_revision'] ?? null) ? $compose['applied_revision'] : null,
            'project_revision' => is_int($compose['project_revision'] ?? null) ? $compose['project_revision'] : null,
            'project_hash' => is_string($compose['project_hash'] ?? null) ? $compose['project_hash'] : null,
        ];
        $projectRevision = (int) ($manifest['projectRevision'] ?? 0);
        $projectHash = (string) ($manifest['hash'] ?? '');
        $root = is_string($manifest['root'] ?? null) ? $manifest['root'] : null;

        return [
            'schemaVersion' => 1,
            'version' => 1,
            'labId' => (string) $lab['id'],
            'root' => $root,
            'projectRevision' => $projectRevision,
            'projectHash' => $projectHash,
            'hash' => $projectHash,
            'files' => $files,
            'fileCount' => count($files),
            'file_count' => count($files),
            'totalBytes' => $total,
            'manifest' => $manifest,
            'fileTree' => $this->buildFileTree($files),
            'file_tree' => $this->buildFileTree($files),
            'applied' => $applied,
            'appliedRevision' => $applied['lab_revision'],
            'appliedLabRevision' => $applied['lab_revision'],
            'appliedProjectRevision' => $applied['project_revision'],
            'appliedProjectHash' => $applied['project_hash'],
            'labRevision' => (int) ($lab['revision'] ?? 0),
            'staleness' => $this->stalenessFor($lab, $manifest, $compose),
        ];
    }

    /**
     * @param array<string, mixed> $lab
     * @param array<string, mixed>|null $manifest
     * @param array<string, mixed>|null $compose
     * @return array<string, mixed>
     */
    private function stalenessFor(array $lab, ?array $manifest, ?array $compose = null): array
    {
        $compose ??= is_array($lab['extensions']['compose'] ?? null) ? $lab['extensions']['compose'] : [];
        $hasCompose = $compose !== [];
        $labRevision = (int) ($lab['revision'] ?? 0);
        $appliedLabRevision = $hasCompose && is_int($compose['applied_revision'] ?? null)
            ? $compose['applied_revision']
            : null;
        $appliedProjectRevision = $hasCompose && is_int($compose['project_revision'] ?? null)
            ? $compose['project_revision']
            : null;
        $appliedProjectHash = $hasCompose && is_string($compose['project_hash'] ?? null)
            ? $compose['project_hash']
            : null;
        $projectRevision = $manifest !== null ? (int) ($manifest['projectRevision'] ?? 0) : null;
        $projectHash = $manifest !== null ? (string) ($manifest['hash'] ?? '') : null;
        $sourceNewer = !$hasCompose
            || $manifest === null
            || $appliedProjectRevision === null
            || $projectRevision !== $appliedProjectRevision
            || $projectHash !== $appliedProjectHash;
        $canvasNewer = $hasCompose && $appliedLabRevision !== $labRevision;
        $both = $sourceNewer && $canvasNewer;
        $state = $both ? 'both' : ($sourceNewer ? 'source_newer' : ($canvasNewer ? 'canvas_newer' : 'current'));

        return [
            'sourceNewer' => $sourceNewer,
            'canvasNewer' => $canvasNewer,
            'both' => $both,
            'source_newer' => $sourceNewer,
            'canvas_newer' => $canvasNewer,
            'state' => $state,
            'labRevision' => $labRevision,
            'appliedLabRevision' => $appliedLabRevision,
            'projectRevision' => $projectRevision,
            'appliedProjectRevision' => $appliedProjectRevision,
            'projectHash' => $projectHash,
            'appliedProjectHash' => $appliedProjectHash,
        ];
    }

    /**
     * @param list<array<string, mixed>> $files
     * @return list<array<string, mixed>>
     */
    private function buildFileTree(array $files): array
    {
        $tree = [];
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if ($path === '') {
                continue;
            }
            $segments = explode('/', $path);
            $cursor = &$tree;
            foreach ($segments as $index => $segment) {
                $last = $index === count($segments) - 1;
                if (!isset($cursor[$segment])) {
                    $cursor[$segment] = $last
                        ? [
                            'name' => $segment,
                            'path' => $path,
                            'type' => 'file',
                            'sha256' => (string) ($file['sha256'] ?? ''),
                            'bytes' => (int) ($file['bytes'] ?? 0),
                            'children' => [],
                        ]
                        : [
                            'name' => $segment,
                            'path' => implode('/', array_slice($segments, 0, $index + 1)),
                            'type' => 'directory',
                            'children' => [],
                        ];
                }
                if (!$last) {
                    $cursor = &$cursor[$segment]['children'];
                }
            }
            unset($cursor);
        }
        $sort = function (array $nodes) use (&$sort): array {
            usort($nodes, static function (array $left, array $right): int {
                if (($left['type'] ?? '') !== ($right['type'] ?? '')) {
                    return ($left['type'] ?? '') === 'directory' ? -1 : 1;
                }
                return strcmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? ''));
            });
            foreach ($nodes as &$node) {
                if (($node['type'] ?? '') === 'directory') {
                    $node['children'] = $sort(is_array($node['children'] ?? null) ? $node['children'] : []);
                }
            }
            unset($node);

            return $nodes;
        };

        return $sort(array_values($tree));
    }

    /**
     * @return array{path: string, sha256: string, bytes: int}
     */
    private function projectFileEntry(string $path, string $contents): array
    {
        return [
            'path' => $path,
            'sha256' => hash('sha256', $contents),
            'bytes' => strlen($contents),
        ];
    }

    /**
     * Dry-run YAML compilation: resolves templates and reports the same
     * warnings an import would produce. Nothing is written.
     *
     * @return array{
     *   valid: bool,
     *   errors: list<string>,
     *   warnings: list<array<string, string>>,
     *   counts: array{nodes: int, networks: int, links: int}
     * }
     */
    public function validateYaml(string $contents, string $filename = 'lab.yaml'): array
    {
        $emptyCounts = ['nodes' => 0, 'networks' => 0, 'links' => 0];
        if (YamlEnvelopeDetector::isV2($contents)) {
            $plan = $this->composePlanner()->planYaml($contents, $filename);
            if (!$plan->valid) {
                return [
                    'valid' => false,
                    'errors' => array_map(
                        static fn (Diagnostic $diagnostic): string => $diagnostic->message,
                        $plan->diagnostics,
                    ),
                    'warnings' => [],
                    'counts' => $emptyCounts,
                ];
            }
            $synthetic = [
                'node_list' => $plan->payload['nodes'] ?? [],
                'network_list' => $plan->payload['networks'] ?? [],
                'warnings' => [],
            ];

            return [
                'valid' => true,
                'errors' => [],
                'warnings' => $this->warningsFor($synthetic),
                'counts' => $plan->counts,
            ];
        }
        try {
            $compiled = $this->yamlCompiler()->compile($contents, $filename);
        } catch (HttpException $exception) {
            return [
                'valid' => false,
                'errors' => [$exception->getMessage()],
                'warnings' => [],
                'counts' => $emptyCounts,
            ];
        }
        $synthetic = [
            'node_list' => $compiled['payload']['nodes'] ?? [],
            'network_list' => $compiled['payload']['networks'] ?? [],
            'warnings' => $compiled['warnings'],
        ];

        return [
            'valid' => true,
            'errors' => [],
            'warnings' => $this->warningsFor($synthetic),
            'counts' => $compiled['counts'],
        ];
    }

    /**
     * Replace an existing lab's topology and metadata from YAML.
     *
     * The lab id, file path/folder, owner and created_at survive; revision
     * increments by one and the YAML provenance marker is restamped. The lab
     * is written and XML-validated first, then run state is reconciled: nodes
     * that disappear are wiped, and any id -> name reassignment wipes every
     * old node so a run dir can never be inherited by a different node.
     * Requires every node to be stopped.
     *
     * @return array<string, mixed>
     */
    public function applyYaml(
        string $id,
        string $contents,
        ?string $filename,
        ?int $expectedRevision,
        ?string $userId = null,
        bool $isAdmin = false,
    ): array {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $userId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->applyYamlLocked($labId, $contents, $filename, $expectedRevision, $userId, $isAdmin),
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applyYamlLocked(
        string $id,
        string $contents,
        ?string $filename,
        ?int $expectedRevision,
        ?string $userId = null,
        bool $isAdmin = false,
    ): array {
        [$lab, $path] = $this->loadById($id);
        $oldNetworks = $this->labNetworks($lab);
        if ($userId !== null) {
            $this->locks->assertEditable((string) $lab['id'], $userId, $isAdmin);
        }
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $revision = (int) $lab['revision'];
        if ($expectedRevision !== null && $expectedRevision !== $revision) {
            throw new HttpException(409, 'The lab was modified by another session.', [
                'revision' => $revision,
            ]);
        }
        $this->assertApplyStopped($lab);

        $sourceName = $this->sourceName($lab, $filename);
        if (YamlEnvelopeDetector::isV2($contents)) {
            $snapshot = $this->projectSnapshotFromYaml($contents, $sourceName);
            return $this->applyComposedSnapshot(
                $lab,
                $path,
                $snapshot,
                null,
                $revision,
                $oldNetworks,
                $userId,
                $isAdmin,
            );
        }
        $compiled = $this->yamlCompiler()->compile($contents, $sourceName);
        $payload = $compiled['payload'];
        [$nodes, $networks] = $this->pruneLinks(
            $this->normalizeNodes($payload['nodes'] ?? []),
            $this->normalizeNetworks($payload['networks'] ?? []),
        );
        $this->demoGuard?->assertCanAuthor($userId, $nodes, (string) $lab['id']);
        $this->uplinkPolicy()->assertAdminOnly($networks, $isAdmin, 'yaml.apply');
        // A host-free document must not let an editor delete an existing host
        // binding by replacing the whole topology. The canvas save path already
        // applies this diff check; apply is no exception.
        $this->uplinkPolicy()->assertSave($oldNetworks, $networks, $isAdmin);
        $this->demoGuard?->assertNoHostNetworks(
            isset($lab['attributes']['owner']) && is_string($lab['attributes']['owner'])
                ? $lab['attributes']['owner']
                : $userId,
            $networks,
        );
        $this->assertNodeTemplatePolicy($nodes, $isAdmin);

        $oldRuns = [];
        foreach ($this->engineNodes($lab) as $node) {
            $oldRuns[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
        }
        $newRuns = [];
        foreach ($nodes as $node) {
            if (!in_array((string) ($node['type'] ?? 'qemu'), self::ENGINES, true)) {
                continue;
            }
            $newRuns[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
        }

        $revision++;
        $lab['name'] = self::labName($payload['name'] ?? $lab['name']);
        $lab['description'] = $this->text($payload['description'] ?? '', 'description', LabLimits::MAX_DESCRIPTION_BYTES);
        $lab['body'] = $this->text($payload['body'] ?? '', 'body', LabLimits::MAX_BODY_BYTES);
        $yamlAuthor = $payload['author'] ?? null;
        if (is_string($yamlAuthor) && $yamlAuthor !== '') {
            $lab['author'] = $yamlAuthor;
        }
        $lab['node_list'] = $nodes;
        $lab['network_list'] = $networks;
        if (!is_array($lab['attributes'] ?? null)) {
            $lab['attributes'] = [];
        }
        $tags = $this->tags($payload['tags'] ?? []);
        if ($tags === '') {
            unset($lab['attributes']['tags']);
        } else {
            $lab['attributes']['tags'] = $tags;
        }
        $extensions = is_array($lab['extensions'] ?? null) ? $lab['extensions'] : [];
        $hadCompose = array_key_exists('compose', $extensions);
        $hadWorkingCopy = $this->projectWorkingCopyStore()->manifest((string) $lab['id']) !== null;
        unset($extensions['compose']);
        $extensions['source'] = [
            'kind' => 'yaml',
            'name' => $sourceName,
            'sha256' => hash('sha256', $contents),
            'revision' => $revision,
            'text' => $contents,
        ];
        $lab['extensions'] = $extensions;
        $lab['revision'] = $revision;
        $lab['attributes']['updated_at'] = gmdate('c');

        // Write (and validate) the new lab before touching any run state, so
        // a failed write cannot wipe a node that is still referenced.
        $lab = $this->write($path, $lab, $userId, (string) $lab['id']);
        if ($hadWorkingCopy) {
            $this->projectWorkingCopyStore()->deleteForLab((string) $lab['id']);
        }
        $mappingPreserved = $this->cleanupRunState((string) $lab['id'], $oldRuns, $newRuns, $lab);
        if (!$mappingPreserved && $oldRuns !== []) {
            $lab['warnings'][] = [
                'type' => 'run_state_reset',
                'message' => 'Node ids no longer map to the same names; all previous node run state was wiped.',
            ];
        }
        if ($hadCompose || $hadWorkingCopy) {
            $lab['warnings'][] = [
                'type' => 'compose_metadata_cleared',
                'message' => 'Applying schema 1 YAML cleared the composed lab metadata; the stable node identity mapping was removed.',
            ];
        }
        if ($compiled['warnings'] !== []) {
            $existingWarnings = is_array($lab['warnings'] ?? null) ? $lab['warnings'] : [];
            $lab['warnings'] = array_merge($existingWarnings, $compiled['warnings']);
        }

        return $this->metadata($lab, $path);
    }

    /**
     * Replace a lab from a composed project snapshot, preserving stored node
     * IDs for surviving logical devices when ownership is unambiguous.
     *
     * @param array<string, mixed> $lab
     * @param list<array<string, mixed>> $oldNetworks
     * @param array<string, mixed>|null $savedManifest
     * @return array<string, mixed>
     */
    private function applyComposedSnapshot(
        array $lab,
        string $path,
        ProjectSnapshot $snapshot,
        ?string $root,
        int $revision,
        array $oldNetworks,
        ?string $userId,
        bool $isAdmin,
        ?string $uploadId = null,
        ?string $uploadOwnerId = null,
        ?array $savedManifest = null,
        bool $replaceWorkingCopy = true,
    ): array {
        $oldCompose = is_array($lab['extensions']['compose'] ?? null) ? $lab['extensions']['compose'] : [];
        $previousNodeIds = [];
        if (is_array($oldCompose['node_ids'] ?? null)) {
            $previousNodeIds = NodeIdAllocator::normalizeMap($oldCompose['node_ids']);
        }
        $trustPrevious = $previousNodeIds !== []
            && $this->composedMappingTrusted($lab, $oldCompose, $previousNodeIds);
        $previousAllocations = is_array($oldCompose['allocations'] ?? null)
            ? $oldCompose['allocations']
            : null;
        $plan = $this->composePlanner()->plan(
            $snapshot,
            $root,
            $previousNodeIds,
            $trustPrevious,
            $previousAllocations,
        );
        if (!$plan->valid) {
            throw $this->planFailure($plan);
        }
        $payload = $plan->payload;
        [$nodes, $networks] = $this->pruneLinks(
            $this->normalizeNodes($payload['nodes'] ?? []),
            $this->normalizeNetworks($payload['networks'] ?? []),
        );
        $this->demoGuard?->assertCanAuthor($userId, $nodes, (string) $lab['id']);
        $this->uplinkPolicy()->assertAdminOnly($networks, $isAdmin, 'yaml.apply');
        $this->uplinkPolicy()->assertSave($oldNetworks, $networks, $isAdmin);
        $this->demoGuard?->assertNoHostNetworks(
            isset($lab['attributes']['owner']) && is_string($lab['attributes']['owner'])
                ? $lab['attributes']['owner']
                : $userId,
            $networks,
        );
        $this->assertNodeTemplatePolicy($nodes, $isAdmin);

        $oldRuns = [];
        foreach ($this->engineNodes($lab) as $node) {
            $oldRuns[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
        }
        $newRuns = [];
        foreach ($nodes as $node) {
            if (!in_array((string) ($node['type'] ?? 'qemu'), self::ENGINES, true)) {
                continue;
            }
            $newRuns[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
        }

        $planRoot = (string) ($plan->composition['root'] ?? $root ?? $snapshot->root() ?? 'lab.yaml');
        $existingWorking = $replaceWorkingCopy
            ? $this->projectWorkingCopyStore()->manifest((string) $lab['id'])
            : null;
        $projectRevision = 0;
        $projectHash = '';
        if (!$replaceWorkingCopy) {
            $projectRevision = (int) ($savedManifest['projectRevision'] ?? 1);
            $projectHash = (string) ($savedManifest['hash'] ?? ProjectWorkingCopyStore::snapshotHash($snapshot, $planRoot));
        }

        $revision++;
        $lab['name'] = self::labName($payload['name'] ?? $lab['name']);
        $lab['description'] = $this->text($payload['description'] ?? '', 'description', LabLimits::MAX_DESCRIPTION_BYTES);
        $lab['body'] = $this->text($payload['body'] ?? '', 'body', LabLimits::MAX_BODY_BYTES);
        $yamlAuthor = $payload['author'] ?? null;
        if (is_string($yamlAuthor) && $yamlAuthor !== '') {
            $lab['author'] = $yamlAuthor;
        }
        $lab['node_list'] = $nodes;
        $lab['network_list'] = $networks;
        if (!is_array($lab['attributes'] ?? null)) {
            $lab['attributes'] = [];
        }
        $tags = $this->tags($payload['tags'] ?? []);
        if ($tags === '') {
            unset($lab['attributes']['tags']);
        } else {
            $lab['attributes']['tags'] = $tags;
        }
        $composition = $plan->composition;
        $composition['root'] = $planRoot;
        $composition['applied_revision'] = $revision;
        $composition['node_ids'] = NodeIdAllocator::forOutput(
            is_array($composition['node_ids'] ?? null) ? $composition['node_ids'] : [],
        );
        $extensions = is_array($lab['extensions'] ?? null) ? $lab['extensions'] : [];
        unset($extensions['source']);
        $lab['revision'] = $revision;
        $lab['attributes']['updated_at'] = gmdate('c');

        if ($replaceWorkingCopy) {
            $priorLabBytes = @file_get_contents($path);
            if ($priorLabBytes === false) {
                throw new HttpException(500, 'Cannot read the current lab file before applying.');
            }
            $expectedProjectRevision = $existingWorking !== null
                ? (int) ($existingWorking['projectRevision'] ?? 0)
                : 0;
            $commit = function (array $manifest) use (&$lab, $composition, $extensions, $path, $userId): void {
                $composition['project_revision'] = (int) $manifest['projectRevision'];
                $composition['project_hash'] = (string) $manifest['hash'];
                $extensionCopy = $extensions;
                $extensionCopy['compose'] = $composition;
                $lab['extensions'] = $extensionCopy;
                $lab = $this->write($path, $lab, $userId, (string) $lab['id']);
            };
            $rollback = function () use ($path, $priorLabBytes): void {
                $this->restoreLabFile($path, $priorLabBytes);
            };
            $this->projectWorkingCopyStore()->replaceTransactional(
                (string) $lab['id'],
                $snapshot,
                $planRoot,
                $expectedProjectRevision,
                $commit,
                $rollback,
            );
        } else {
            $composition['project_revision'] = $projectRevision;
            $composition['project_hash'] = $projectHash;
            $extensions['compose'] = $composition;
            $lab['extensions'] = $extensions;
            $lab = $this->write($path, $lab, $userId, (string) $lab['id']);
        }
        if ($uploadId !== null && $uploadOwnerId !== null) {
            try {
                $this->projectUploads()->consume($uploadId, $uploadOwnerId);
            } catch (\Throwable) {
            }
        }
        if ($trustPrevious) {
            $newLogical = $plan->nodeIds;
            $surviving = [];
            foreach ($previousNodeIds as $logicalId => $oldStoredId) {
                if (isset($newLogical[$logicalId]) && $newLogical[$logicalId] === $oldStoredId) {
                    $surviving[$oldStoredId] = true;
                }
            }
            foreach (array_keys($oldRuns) as $oldStoredId) {
                $oldStoredId = (string) $oldStoredId;
                if (!isset($surviving[$oldStoredId])) {
                    try {
                        $this->stopAndWipeRunState((string) $lab['id'], $oldStoredId);
                    } catch (\Throwable $exception) {
                        throw $this->postWriteCleanupFailure(
                            $lab,
                            $oldStoredId,
                            (string) ($oldRuns[$oldStoredId] ?? $oldStoredId),
                            $exception,
                        );
                    }
                }
            }
        } else {
            $mappingPreserved = $this->cleanupRunState((string) $lab['id'], $oldRuns, $newRuns, $lab);
            if (!$mappingPreserved && $oldRuns !== []) {
                $lab['warnings'][] = [
                    'type' => 'run_state_reset',
                    'message' => 'Node ids no longer map to the same names; all previous node run state was wiped.',
                ];
            }
        }

        return $this->metadata($lab, $path);
    }

    /**
     * The previous compose mapping is trusted only when the lab revision is
     * still the composed apply revision and the stored nodes exactly match the
     * mapped stored IDs. Any canvas save, snapshot restore or manual edit makes
     * the mapping conservative-stale.
     *
     * @param array<string, mixed> $lab
     * @param array<string, mixed> $oldCompose
     * @param array<string, string> $mapping
     */
    private function composedMappingTrusted(array $lab, array $oldCompose, array $mapping): bool
    {
        $appliedRevision = $oldCompose['applied_revision'] ?? null;
        if (!is_int($appliedRevision) || $appliedRevision !== (int) $lab['revision']) {
            return false;
        }
        $mappedIds = [];
        foreach ($mapping as $storedId) {
            if (isset($mappedIds[$storedId])) {
                return false;
            }
            $mappedIds[$storedId] = true;
        }
        $currentIds = [];
        foreach ($this->labNodes($lab) as $node) {
            $id = (string) ($node['id'] ?? '');
            if ($id === '' || isset($currentIds[$id])) {
                return false;
            }
            $currentIds[$id] = true;
        }
        if (count($currentIds) !== count($mappedIds)) {
            return false;
        }
        foreach (array_keys($currentIds) as $id) {
            if (!isset($mappedIds[(string) $id])) {
                return false;
            }
        }

        return true;
    }

    private function planFailure(ResolvedPlan $plan): HttpException
    {
        $diagnostic = $plan->firstError();
        $message = $diagnostic === null ? 'The composed project is invalid.' : $diagnostic->message;

        return new HttpException(422, $message, [
            'diagnostics' => array_map(
                static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                $plan->diagnostics,
            ),
        ]);
    }

    /**
     * Transport-neutral plan entry point used by the JSON plan route.
     *
     * @param array<string, string>|null $previousNodeIds
     */
    public function planSnapshot(
        ProjectSnapshot $snapshot,
        ?string $root = null,
        ?array $previousNodeIds = null,
        bool $trustPreviousIds = false,
    ): ResolvedPlan {
        return $this->composePlanner()->plan($snapshot, $root, $previousNodeIds, $trustPreviousIds);
    }

    /**
     * Replace a lab from a completed staged upload, consuming it only after
     * the lab and working-copy writes succeed.
     *
     * @return array<string, mixed>
     */
    public function applyProjectUpload(
        string $id,
        string $uploadId,
        ?string $root,
        ?int $expectedRevision,
        ?string $userId,
        bool $isAdmin,
        string $uploadOwnerId,
    ): array {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $userId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->applyProjectUploadLocked(
                        $labId,
                        $uploadId,
                        $root,
                        $expectedRevision,
                        $userId,
                        $isAdmin,
                        $uploadOwnerId,
                    ),
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applyProjectUploadLocked(
        string $id,
        string $uploadId,
        ?string $root,
        ?int $expectedRevision,
        ?string $userId,
        bool $isAdmin,
        string $uploadOwnerId,
    ): array {
        [$lab, $path] = $this->loadById($id);
        $oldNetworks = $this->labNetworks($lab);
        if ($userId !== null) {
            $this->locks->assertEditable((string) $lab['id'], $userId, $isAdmin);
        }
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $revision = (int) $lab['revision'];
        if ($expectedRevision !== null && $expectedRevision !== $revision) {
            throw new HttpException(409, 'The lab was modified by another session.', [
                'revision' => $revision,
            ]);
        }
        $this->assertApplyStopped($lab);
        $snapshot = $this->projectUploads()->snapshot($uploadId, $uploadOwnerId);

        return $this->applyComposedSnapshot(
            $lab,
            $path,
            $snapshot,
            $root,
            $revision,
            $oldNetworks,
            $userId,
            $isAdmin,
            $uploadId,
            $uploadOwnerId,
            null,
            true,
        );
    }

    /**
     * Replace a lab from an immutable JSON `{root, files}` project snapshot.
     *
     * @param array<array-key, mixed> $files
     * @return array<string, mixed>
     */
    public function applyProjectFiles(
        string $id,
        array $files,
        ?string $root,
        ?int $expectedRevision,
        ?string $userId,
        bool $isAdmin,
    ): array {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $userId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->applyProjectFilesLocked(
                        $labId,
                        $files,
                        $root,
                        $expectedRevision,
                        $userId,
                        $isAdmin,
                    ),
                ),
            ),
        );
    }

    /**
     * @param array<array-key, mixed> $files
     * @return array<string, mixed>
     */
    private function applyProjectFilesLocked(
        string $id,
        array $files,
        ?string $root,
        ?int $expectedRevision,
        ?string $userId,
        bool $isAdmin,
    ): array {
        [$lab, $path] = $this->loadById($id);
        $oldNetworks = $this->labNetworks($lab);
        if ($userId !== null) {
            $this->locks->assertEditable((string) $lab['id'], $userId, $isAdmin);
        }
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $revision = (int) $lab['revision'];
        if ($expectedRevision !== null && $expectedRevision !== $revision) {
            throw new HttpException(409, 'The lab was modified by another session.', [
                'revision' => $revision,
            ]);
        }
        $this->assertApplyStopped($lab);
        try {
            $snapshot = ProjectSnapshot::fromMap($files, $root);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage(), [
                'diagnostics' => array_map(
                    static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                    $exception->diagnostics,
                ),
            ]);
        }

        return $this->applyComposedSnapshot(
            $lab,
            $path,
            $snapshot,
            $root,
            $revision,
            $oldNetworks,
            $userId,
            $isAdmin,
        );
    }

    /**
     * Replace a lab by compiling the exact saved working-copy revision.
     *
     * @return array<string, mixed>
     */
    public function applySavedProject(
        string $id,
        int $expectedProjectRevision,
        ?int $expectedRevision,
        ?string $userId,
        bool $isAdmin,
    ): array {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $userId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->applySavedProjectLocked(
                        $labId,
                        $expectedProjectRevision,
                        $expectedRevision,
                        $userId,
                        $isAdmin,
                    ),
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function applySavedProjectLocked(
        string $id,
        int $expectedProjectRevision,
        ?int $expectedRevision,
        ?string $userId,
        bool $isAdmin,
    ): array {
        [$lab, $path] = $this->loadById($id);
        $oldNetworks = $this->labNetworks($lab);
        if ($userId !== null) {
            $this->locks->assertEditable((string) $lab['id'], $userId, $isAdmin);
        }
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $revision = (int) $lab['revision'];
        if ($expectedRevision !== null && $expectedRevision !== $revision) {
            throw new HttpException(409, 'The lab was modified by another session.', [
                'revision' => $revision,
            ]);
        }
        $this->assertApplyStopped($lab);
        $loaded = $this->projectWorkingCopyStore()->load($id, $expectedProjectRevision);
        $root = is_string($loaded['manifest']['root'] ?? null) ? $loaded['manifest']['root'] : null;

        return $this->applyComposedSnapshot(
            $lab,
            $path,
            $loaded['snapshot'],
            $root,
            $revision,
            $oldNetworks,
            $userId,
            $isAdmin,
            null,
            null,
            $loaded['manifest'],
            false,
        );
    }

    /**
     * @return array{filename: string, xml: string}
     */
    public function export(string $id): array
    {
        [$lab] = $this->loadById($id);
        // Exported XML is user-facing: never truncate a malformed stored RAM
        // value through the writer's int cast. Accepted values are canonical.
        $this->validateEngineRam($lab);

        // EVE-NG has no host-network object: map host segments to pnet0..pnet9
        // on a copy, keep uplink so an admin can restore the binding on
        // re-import, and warn in the exported file that it is not portable.
        $export = $lab;
        $hostCount = 0;
        foreach ($this->labNetworks($lab) as $network) {
            if ($this->uplinkPolicy()->isHost($network)) {
                $hostCount++;
            }
        }
        if ($hostCount > 10) {
            throw new HttpException(
                422,
                'At most 10 host networks can be exported to EVE-NG (pnet0..pnet9); this lab has ' . $hostCount . '.',
            );
        }
        $exportNetworks = [];
        $pnet = 0;
        foreach ($this->labNetworks($lab) as $network) {
            if ($this->uplinkPolicy()->isHost($network)) {
                $network['type'] = 'pnet' . $pnet++;
            }
            $exportNetworks[] = $network;
        }
        $export['network_list'] = $exportNetworks;
        $xml = $this->writer->write($export);
        if ($hostCount > 0) {
            $comment = '<!-- TeraLab: host networks are exported as EVE-NG pnet0..pnet9. '
                . 'The uplink attribute is TeraLab-only and is not active in EVE-NG; '
                . 'an administrator must re-bind it after importing back into TeraLab. -->';
            $xml = (string) preg_replace(
                '/^(<\?xml[^>]*\?>\s*)/',
                '$1' . $comment . "\n",
                $xml,
                1,
            );
        }

        return [
            'filename' => $this->slug((string) $lab['name']) . '.unl',
            'xml' => $xml,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function snapshots(string $id): array
    {
        [$lab] = $this->loadById($id);
        $repository = $this->snapshotRepository();

        return $repository->all((string) $lab['id']);
    }

    /**
     * @return array<string, mixed>
     */
    public function createSnapshot(string $id, string $name, ?string $userId): array
    {
        $labId = RouteId::lab($id);

        return $this->withLabMutationLock($labId, fn (): array => $this->createSnapshotLocked($labId, $name, $userId));
    }

    /**
     * @return array<string, mixed>
     */
    private function createSnapshotLocked(string $id, string $name, ?string $userId): array
    {
        [$lab] = $this->loadById($id);
        $name = trim($name);
        if ($name === ''
            || strlen($name) > LabLimits::MAX_NAME_BYTES
            || preg_match('//u', $name) !== 1
            || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $name) === 1
        ) {
            throw new HttpException(422, 'Snapshot name is required.');
        }
        // Snapshot XML is persisted too; ambiguous node identity or a
        // truncated RAM must not enter the snapshot store.
        NodeIdentity::assertValid((string) $lab['id'], $lab);
        $this->validateEngineRam($lab);

        $repository = $this->snapshotRepository();
        $labID = (string) $lab['id'];
        $stats = $repository->stats($labID);
        $countCap = $this->settings?->int('demo_max_snapshots_per_lab', self::DEFAULT_SNAPSHOT_COUNT_CAP)
            ?? self::DEFAULT_SNAPSHOT_COUNT_CAP;
        if ($stats['count'] >= $countCap) {
            throw new HttpException(
                422,
                'At most ' . $countCap . ' snapshots are kept per lab; delete one before creating another.',
            );
        }

        $xml = $this->writer->write($this->normaliseReferences($lab));
        $byteCap = $this->settings?->int('demo_max_lab_bytes_per_guest', self::DEFAULT_SNAPSHOT_BYTES_CAP)
            ?? self::DEFAULT_SNAPSHOT_BYTES_CAP;
        if ($stats['bytes'] + strlen($xml) > $byteCap) {
            throw new HttpException(
                422,
                'Snapshot storage for this lab would exceed the ' . $byteCap . '-byte demo limit; delete a snapshot first.',
            );
        }

        return $repository->create(
            $labID,
            $name,
            (int) $lab['revision'],
            $xml,
            $userId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function restoreSnapshot(string $id, string $snapshotID, ?string $userId = null, bool $isAdmin = false): array
    {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $userId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->restoreSnapshotLocked($labId, $snapshotID, $userId, $isAdmin),
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreSnapshotLocked(string $id, string $snapshotID, ?string $userId = null, bool $isAdmin = false): array
    {
        $snapshotID = RouteId::snapshot($snapshotID);
        [$lab, $path] = $this->loadById($id);
        if ($userId !== null) {
            $this->locks->assertEditable((string) $lab['id'], $userId, $isAdmin);
        }
        $snapshot = $this->snapshotRepository()->find((string) $lab['id'], $snapshotID);
        if ($snapshot === null) {
            throw new HttpException(404, 'Snapshot not found.');
        }
        $restored = $this->parser->parseXml((string) $snapshot['xml'], true);
        $restoredNetworks = $this->labNetworks($restored);
        if (!$isAdmin) {
            $this->demoGuard?->assertCanAuthor($userId, $this->labNodes($restored), (string) $lab['id']);
        }
        $this->uplinkPolicy()->assertAdminOnly($restoredNetworks, $isAdmin, 'snapshot.restore');
        // Restoring a pre-host snapshot is a deletion of the binding for the
        // same reason as a host-free YAML apply: editors may not do it.
        $this->uplinkPolicy()->assertSave($this->labNetworks($lab), $restoredNetworks, $isAdmin);
        $this->demoGuard?->assertNoHostNetworks(
            isset($lab['attributes']['owner']) && is_string($lab['attributes']['owner'])
                ? $lab['attributes']['owner']
                : $userId,
            $restoredNetworks,
        );
        $this->assertNodeTemplatePolicy($this->labNodes($restored), $isAdmin);
        $this->assertApplyStopped($lab, 'Stop and wipe the lab before restoring a snapshot.');
        $oldRuns = $this->engineRunMap($lab);
        $newRuns = $this->engineRunMap($restored);
        $restored['id'] = $lab['id'];
        $restored['revision'] = (int) $lab['revision'] + 1;
        $restored['attributes']['updated_at'] = gmdate('c');
        $restored = $this->write($path, $restored, $userId, (string) $lab['id']);
        $mappingPreserved = $this->cleanupRunState((string) $lab['id'], $oldRuns, $newRuns, $restored);
        if (!$mappingPreserved && $oldRuns !== []) {
            $restored['warnings'][] = [
                'type' => 'run_state_reset',
                'message' => 'Node ids no longer map to the same names; all previous node run state was wiped.',
            ];
        }

        return $this->metadata($restored, $path);
    }

    public function deleteSnapshot(string $id, string $snapshotID): void
    {
        $snapshotID = RouteId::snapshot($snapshotID);
        [$lab] = $this->loadById($id);
        if (!$this->snapshotRepository()->delete((string) $lab['id'], $snapshotID)) {
            throw new HttpException(404, 'Snapshot not found.');
        }
    }

    private function snapshotRepository(): SnapshotRepository
    {
        if ($this->snapshots === null) {
            throw new HttpException(500, 'Snapshot storage is not configured.');
        }

        return $this->snapshots;
    }

    /**
     * @return array<string, mixed>
     */
    public function duplicate(string $id, ?string $ownerId = null, bool $isAdmin = false): array
    {
        $labId = RouteId::lab($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withGuestQuotaLock(
                $ownerId,
                fn (): array => $this->withLabMutationLock(
                    $labId,
                    fn (): array => $this->duplicateLocked($labId, $ownerId, $isAdmin),
                ),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function duplicateLocked(string $id, ?string $ownerId = null, bool $isAdmin = false): array
    {
        [$lab] = $this->loadById($id);
        $sourceLabId = (string) $lab['id'];
        $this->demoGuard?->assertCanAuthor($ownerId, $this->labNodes($lab));
        $this->uplinkPolicy()->assertAdminOnly($this->labNetworks($lab), $isAdmin, 'duplicate');
        $this->assertNodeTemplatePolicy($this->labNodes($lab), $isAdmin);
        $lab['id'] = $this->uuid();
        $lab['name'] = self::labName($lab['name'] . ' copy');
        $lab['revision'] = 1;
        if (is_array($lab['extensions']['compose'] ?? null)) {
            // The duplicate starts at revision 1 with the copied topology and
            // identity map, so its composition marker is current for the new lab.
            $lab['extensions']['compose']['applied_revision'] = 1;
        }
        $lab['attributes']['owner'] = $ownerId;
        $lab['attributes']['created_at'] = gmdate('c');
        $lab['attributes']['updated_at'] = gmdate('c');

        $path = $this->targetPath($this->slug((string) $lab['name']), null);
        $hasWorkingCopy = $sourceLabId !== '' && $this->projectWorkingCopyStore()->manifest($sourceLabId) !== null;
        $lab = $this->write($path, $lab, $ownerId);
        if ($hasWorkingCopy) {
            try {
                $this->projectWorkingCopyStore()->copy($sourceLabId, (string) $lab['id']);
            } catch (\Throwable $exception) {
                if (is_file($path)) {
                    @unlink($path);
                }
                try {
                    $this->projectWorkingCopyStore()->deleteForLab((string) $lab['id']);
                } catch (\Throwable) {
                }
                throw $exception;
            }
        }

        return $this->metadata($lab, $path);
    }

    /**
     * @return array<string, mixed>
     */
    public function move(string $id, string $folder, ?string $ownerId = null): array
    {
        $labId = RouteId::lab($id);

        return $this->withGuestQuotaLock(
            $ownerId,
            fn (): array => $this->withLabMutationLock($labId, fn (): array => $this->moveLocked($labId, $folder, $ownerId)),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function moveLocked(string $id, string $folder, ?string $ownerId = null): array
    {
        [$lab, $oldPath] = $this->loadById($id);
        $folder = trim($folder, '/');
        if ($folder !== '' && preg_match('#^[A-Za-z0-9][A-Za-z0-9_./-]{0,127}\z#', $folder) !== 1) {
            throw new HttpException(422, 'Invalid lab folder.');
        }
        if (str_contains($folder, '..')) {
            throw new HttpException(422, 'Invalid lab folder.');
        }
        $directory = $this->config->labsDir . ($folder !== '' ? '/' . $folder : '');
        $path = $this->targetPath($this->slug((string) $lab['name']), $folder === '' ? null : $folder);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the lab folder.');
        }
        $lab['attributes']['updated_at'] = gmdate('c');
        if ($ownerId !== null && !isset($lab['attributes']['owner'])) {
            $lab['attributes']['owner'] = $ownerId;
        }
        $lab = $this->write($path, $lab);
        if ($oldPath !== $path) {
            @unlink($oldPath);
        }

        return $this->metadata($lab, $path);
    }

    public function delete(string $id, ?string $userId = null): void
    {
        $labId = RouteId::lab($id);
        $this->withGuestQuotaLock($userId, function () use ($labId, $userId): void {
            $this->withLabMutationLock($labId, function () use ($labId, $userId): void {
                $this->deleteLocked($labId, $userId);
            });
        });
    }

    private function deleteLocked(string $id, ?string $userId = null): void
    {
        [$lab, $path] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        // A running lab is never a delete candidate: stop retention is
        // deliberate and stopping alone must not release a runtime slot.
        $this->assertNoRunningNodes($lab);

        // Reclaim this lab's stopped runtime before any durable change. A
        // failure here leaves topology/config live; the error names how many
        // nodes were already wiped and makes no rollback claim. There is no
        // global reconcile and no kill of any other lab on this path.
        $wiped = [];
        try {
            $this->stopAndWipeLabRuntime($lab, $wiped);
        } catch (\Throwable $exception) {
            $total = count($this->engineNodes($lab));
            $partial = $wiped !== [] && count($wiped) < $total;
            throw new HttpException(
                $exception instanceof HttpException ? $exception->status : 500,
                'Deletion stopped before the lab was moved to Trash: runtime cleanup failed'
                    . ($partial
                        ? ' after ' . count($wiped) . ' of ' . $total . ' node runtimes were wiped; the remaining runtime is still live'
                        : ($wiped !== [] ? ' after all node runtimes were wiped' : ' before any runtime was wiped'))
                    . '. No rollback was attempted; retry after resolving the agent error. '
                    . $exception->getMessage(),
                [
                    'runtime_cleanup_failed' => true,
                    'partial_runtime_cleanup' => $partial,
                    'wiped_nodes' => array_column($wiped, 'node_id'),
                    'lab_id' => (string) $lab['id'],
                ],
            );
        }
        if ($wiped !== []) {
            $this->safeCleanupLab((string) $lab['id']);
        }

        $this->purgeExpiredTrash();

        $trash = $this->trashDir();
        if (!is_dir($trash) && !mkdir($trash, 0770, true) && !is_dir($trash)) {
            throw new RuntimeException('Cannot create the trash directory.');
        }
        $token = bin2hex(random_bytes(8));
        $target = $trash . '/' . $token . '.unl';
        $metadataPath = $trash . '/' . $token . '.json';
        $metadata = [
            'id' => (string) $lab['id'],
            'name' => (string) $lab['name'],
            'original_path' => ltrim(str_replace($this->config->labsDir, '', $path), '/'),
            'deleted_by' => $userId,
            'deleted_at' => time(),
        ];
        // Publish the metadata before moving the lab: a metadata failure then
        // leaves the original live rather than an invisible orphan in trash.
        $metadataJson = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        $temporaryMetadata = $trash . '/.metadata-' . $token . '.tmp';
        if (@file_put_contents($temporaryMetadata, $metadataJson) === false
            || !@rename($temporaryMetadata, $metadataPath)
        ) {
            @unlink($temporaryMetadata);
            throw new RuntimeException('Cannot write the trash metadata.');
        }
        if (!@rename($path, $target)) {
            @unlink($metadataPath);
            throw new RuntimeException('Cannot move the lab to trash.');
        }
        // Snapshots belong to the live lab; a trashed lab must not leave an
        // orphaned copy behind if it is never restored. If cleanup fails,
        // recover the original when possible; otherwise keep the published
        // metadata so the trash entry remains discoverable and restorable.
        try {
            $this->snapshots?->deleteForLab((string) $lab['id']);
        } catch (\Throwable $exception) {
            $rolledBack = !file_exists($path) && @rename($target, $path);
            if ($rolledBack) {
                @unlink($metadataPath);
            }
            throw $exception;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function trash(): array
    {
        $this->purgeExpiredTrash();
        $directory = $this->trashDir();
        if (!is_dir($directory)) {
            return [];
        }
        $entries = [];
        foreach (glob($directory . '/*.json') ?: [] as $metadataFile) {
            $metadata = json_decode((string) file_get_contents($metadataFile), true);
            if (!is_array($metadata)) {
                continue;
            }
            $token = basename($metadataFile, '.json');
            $labFile = $directory . '/' . $token . '.unl';
            if (!is_file($labFile)) {
                continue;
            }
            try {
                $lab = $this->parser->parse($labFile);
            } catch (\Throwable) {
                continue;
            }
            $entries[] = [
                'id' => (string) $lab['id'],
                'name' => (string) ($metadata['name'] ?? $lab['name']),
                'original_path' => (string) ($metadata['original_path'] ?? ''),
                'deleted_at' => (int) ($metadata['deleted_at'] ?? 0),
                'deleted_by' => $metadata['deleted_by'] ?? null,
                'expires_at' => (int) ($metadata['deleted_at'] ?? 0) + self::TRASH_TTL,
                'trash_token' => $token,
            ];
        }
        usort($entries, static fn (array $a, array $b): int => $b['deleted_at'] <=> $a['deleted_at']);

        return $entries;
    }

    /**
     * Resolve one trash entry by canonical lab id first, then by a unique
     * display name. Ambiguous names are refused instead of picking a token.
     *
     * @return array<string, mixed>
     */
    public function resolveTrashEntry(string $reference): array
    {
        $entries = $this->trash();
        $byId = [];
        foreach ($entries as $entry) {
            if ((string) ($entry['id'] ?? '') === $reference) {
                $byId[] = $entry;
            }
        }
        if (count($byId) === 1) {
            return $byId[0];
        }
        if (count($byId) > 1) {
            throw new HttpException(409, 'Ambiguous trash lab id; use the trash entry list.');
        }

        $byName = [];
        foreach ($entries as $entry) {
            if ((string) ($entry['name'] ?? '') === $reference) {
                $byName[] = $entry;
            }
        }
        if (count($byName) === 1) {
            return $byName[0];
        }
        if (count($byName) > 1) {
            throw new HttpException(409, 'Ambiguous lab name in trash; restore or purge by canonical lab id.');
        }

        throw new HttpException(404, 'Lab not found in trash.');
    }

    /**
     * @return array<string, mixed>
     */
    public function restore(string $id): array
    {
        $entry = $this->resolveTrashEntry($id);

        return $this->withImageUsageShared(
            fn (): array => $this->withLabMutationLock(
                (string) $entry['id'],
                fn (): array => $this->restoreTrashEntry($entry),
            ),
        );
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function restoreTrashEntry(array $entry): array
    {
        $directory = $this->trashDir();
        $token = (string) $entry['trash_token'];
        $labFile = $directory . '/' . $token . '.unl';
        $lab = $this->parser->parse($labFile);
        // Trash restore moves the same lab back; it does not introduce a
        // new binding, so editors stay allowed. Demo guests still may not
        // get a host network back into their labs.
        $networks = $this->labNetworks($lab);
        $this->uplinkPolicy()->assertNetworks($networks);
        $this->demoGuard?->assertNoHostNetworks($lab['attributes']['owner'] ?? null, $networks);
        $folder = dirname((string) $entry['original_path']);
        $folder = $folder === '.' ? '' : $folder;
        $path = $this->targetPath($this->slug((string) $lab['name']), $folder === '' ? null : $folder);
        if (!rename($labFile, $path)) {
            throw new RuntimeException('Cannot restore the lab.');
        }
        @unlink($directory . '/' . $token . '.json');

        return $this->metadata($lab, $path);
    }

    public function purge(string $id): void
    {
        $entry = $this->resolveTrashEntry($id);
        $this->withLabMutationLock((string) $entry['id'], function () use ($entry): void {
            $directory = $this->trashDir();
            $token = (string) $entry['trash_token'];
            $labFile = $directory . '/' . $token . '.unl';
            if (is_file($labFile)) {
                try {
                    $trashedLab = $this->parser->parse($labFile);
                    $this->projectWorkingCopyStore()->deleteForLab((string) ($trashedLab['id'] ?? ''));
                } catch (\Throwable) {
                }
            }
            @unlink($labFile);
            @unlink($directory . '/' . $token . '.json');
        });
    }

    private function trashDir(): string
    {
        return $this->config->labsDir . '/.trash';
    }

    /**
     * Remove trash entries past their retention window.
     *
     * Public so the maintenance service can run the same idempotent cleanup on
     * its schedule. Returns the number of lab entries removed.
     */
    public function purgeExpiredTrash(): int
    {
        $directory = $this->trashDir();
        if (!is_dir($directory)) {
            return 0;
        }
        $removed = 0;
        $cutoff = time() - self::TRASH_TTL;
        foreach (glob($directory . '/*.json') ?: [] as $metadataFile) {
            $metadata = json_decode((string) file_get_contents($metadataFile), true);
            if (!is_array($metadata) || (int) ($metadata['deleted_at'] ?? 0) > $cutoff) {
                continue;
            }
            $token = basename($metadataFile, '.json');
            $labFile = $directory . '/' . $token . '.unl';
            if (is_file($labFile)) {
                try {
                    $trashedLab = $this->parser->parse($labFile);
                    $this->projectWorkingCopyStore()->deleteForLab((string) ($trashedLab['id'] ?? ''));
                } catch (\Throwable) {
                }
            }
            @unlink($labFile);
            @unlink($metadataFile);
            $removed++;
        }

        return $removed;
    }

    /**
     * Permanently remove one lab owned by a purged guest, without using the
     * trash. Snapshots and now-empty folders are removed as well.
     *
     * Returns the number of snapshots deleted. A lab file that is already gone
     * is idempotent; a failed unlink throws so the sweeper can keep the guest
     * row for the next attempt.
     */
    public function deletePermanently(string $id): int
    {
        try {
            [$lab, $path] = $this->loadById($id);
        } catch (HttpException $exception) {
            if ($exception->status === 404) {
                return 0;
            }

            throw $exception;
        }
        $snapshots = $this->snapshots?->deleteForLab((string) $lab['id']) ?? 0;
        if (is_file($path) && !@unlink($path)) {
            throw new RuntimeException('Cannot delete the guest lab file.');
        }
        $this->projectWorkingCopyStore()->deleteForLab((string) $lab['id']);
        $this->removeEmptyParents(dirname($path));

        return $snapshots;
    }

    /**
     * Discard every trash entry created by one account and return how many lab
     * entries were removed. Used when an expired guest is purged: its deleted
     * labs must not outlive the identity that owned them.
     */
    public function purgeTrashForUser(string $userId): int
    {
        $directory = $this->trashDir();
        if (!is_dir($directory)) {
            return 0;
        }
        $removed = 0;
        foreach (glob($directory . '/*.json') ?: [] as $metadataFile) {
            $metadata = json_decode((string) file_get_contents($metadataFile), true);
            if (!is_array($metadata) || (string) ($metadata['deleted_by'] ?? '') !== $userId) {
                continue;
            }
            $token = basename($metadataFile, '.json');
            $labFile = $directory . '/' . $token . '.unl';
            if (is_file($labFile)) {
                try {
                    $trashedLab = $this->parser->parse($labFile);
                    $this->projectWorkingCopyStore()->deleteForLab((string) ($trashedLab['id'] ?? ''));
                } catch (\Throwable) {
                }
            }
            if (is_file($labFile) && !@unlink($labFile)) {
                throw new RuntimeException('Cannot delete the guest trash lab file.');
            }
            if (is_file($metadataFile) && !@unlink($metadataFile)) {
                throw new RuntimeException('Cannot delete the guest trash entry.');
            }
            $removed++;
        }

        return $removed;
    }

    private function removeEmptyParents(string $directory): void
    {
        $root = rtrim((string) realpath($this->config->labsDir), DIRECTORY_SEPARATOR);
        if ($root === '') {
            return;
        }
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        while ($directory !== $root && str_starts_with($directory, $root . DIRECTORY_SEPARATOR)) {
            if (!is_dir($directory)) {
                $directory = dirname($directory);
                continue;
            }
            $entries = scandir($directory);
            if ($entries === false || count($entries) > 2) {
                break;
            }
            if (!@rmdir($directory)) {
                break;
            }
            $directory = dirname($directory);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function start(string $id, ?string $userId = null, bool $isAdmin = false): array
    {
        return $this->withImageUsageShared(
            fn (): array => $this->startWithImageUsageLock($id, $userId, $isAdmin),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function startWithImageUsageLock(string $id, ?string $userId, bool $isAdmin): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        // Validate stored RAM before locks, bridges or any agent call so a
        // malformed file cannot reach the agent as a truncated value.
        $this->validateEngineRam($lab);
        // A guest with an edit grant on a non-guest lab must not get L2 access
        // through an administrator's host binding. The check uses the actor and
        // runs before the generic demo caps so the boundary is unambiguous.
        $this->demoGuard?->assertNoHostNetworks($userId, $this->labNetworks($lab));
        $this->demoGuard?->assertCanAuthor($userId, $this->labNodes($lab));
        $this->demoGuard?->assertMemoryFloor($userId);
        // Re-resolve the selected templates at start: a template edit after
        // save, or a lab written before this policy existed, must not bypass
        // the invariant. This precedes locks, bridges, UIDs, pulls and agents.
        $this->assertNodeTemplatePolicyForStart($this->labNodes($lab), $isAdmin);
        $nodes = $this->engineNodes($lab);
        if ($nodes === []) {
            throw new HttpException(422, 'The lab has no engine nodes.');
        }

        $lease = null;
        if ($userId !== null) {
            $lease = $this->locks->acquireLease((string) $lab['id'], $userId, $isAdmin);
        }
        try {
            $bridges = $this->ensureNetworks($lab);
        } catch (\Throwable $exception) {
            $this->releaseFailedLease((string) $lab['id'], $userId, $isAdmin, $lease, true);
            throw $exception;
        }

        // Reconcile against the live runtime before starting anything: a lab
        // start repairs stopped nodes and must never restart a healthy one.
        // A missing record means "never started"; a status failure or an
        // untrustworthy state is surfaced before any start side effect.
        try {
            $pending = $this->nodesNeedingStart($lab, $nodes);
        } catch (HttpException $exception) {
            // Nothing was started. Remove bridges only when every node is
            // definitively stopped: an untrusted state must keep live links.
            $this->cleanupLabIfStopped((string) $lab['id']);
            $this->releaseFailedLease((string) $lab['id'], $userId, $isAdmin, $lease, true);
            throw $exception;
        }

        $started = [];
        foreach ($pending as $node) {
            $agentID = $this->agentNodeID((string) $lab['id'], (string) $node['id']);
            try {
                $started[] = $this->agent->start($this->spec($lab, $node, $bridges, $isAdmin));
            } catch (HttpException $exception) {
                // Status/start race: another caller may have started this node
                // between the preflight and this call. Only a fresh status that
                // genuinely reports running may turn the failure into success.
                if ($this->runtimeRunning($agentID)) {
                    continue;
                }
                foreach ($started as $info) {
                    $this->safeStop($this->stringValue($info, 'id'));
                }
                $this->cleanupLabIfStopped((string) $lab['id']);
                $this->releaseFailedLease((string) $lab['id'], $userId, $isAdmin, $lease, false);
                throw new HttpException(
                    $exception->status,
                    'Node ' . $this->nodeLabel($node) . ': ' . $exception->getMessage(),
                );
            }
        }

        return ['lab_id' => $lab['id'], 'nodes' => $started];
    }

    /**
     * Engine nodes that still need a start, without touching any of them.
     *
     * A 404 from the agent means the node has no runtime record (never started
     * or already wiped) and must be started. A stopped record must be started.
     * Active and intermediate states are skipped so a duplicate process is
     * never launched. Any other status failure, or a response whose state
     * TeraLab does not understand, is surfaced before anything starts.
     *
     * @param array<string, mixed> $lab
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private function nodesNeedingStart(array $lab, array $nodes): array
    {
        $pending = [];
        foreach ($nodes as $node) {
            $agentID = $this->agentNodeID((string) $lab['id'], (string) $node['id']);
            try {
                $info = $this->agent->nodeStatus($agentID);
            } catch (HttpException $exception) {
                if ($exception->status === 404) {
                    $pending[] = $node;
                    continue;
                }
                throw new HttpException(
                    $exception->status,
                    'Node ' . $this->nodeLabel($node) . ': ' . $exception->getMessage(),
                );
            }
            $state = $this->stringValue($info, 'state');
            if ($state === 'stopped') {
                $pending[] = $node;
                continue;
            }
            if (in_array($state, self::ACTIVE_RUNTIME_STATES, true)) {
                continue;
            }
            throw new HttpException(
                502,
                'Node ' . $this->nodeLabel($node) . ': the agent reported an unknown runtime state.',
            );
        }

        return $pending;
    }

    /**
     * Confirm from a fresh status read that a node is genuinely running.
     *
     * Any status failure is unconfirmed, so the caller follows its normal
     * error and rollback path instead of suppressing an arbitrary start error.
     */
    private function runtimeRunning(string $agentID): bool
    {
        try {
            $info = $this->agent->nodeStatus($agentID);
        } catch (HttpException) {
            return false;
        }

        return $this->stringValue($info, 'state') === 'running';
    }

    /**
     * @param array<string, mixed> $node
     */
    private function nodeLabel(array $node): string
    {
        $name = (string) ($node['name'] ?? '');

        return $name !== '' ? $name : (string) ($node['id'] ?? '');
    }

    /**
     * Running node counts keyed by lab id, from the agent's in-memory state.
     *
     * @return array<string, int>
     */
    public function runningLabs(): array
    {
        try {
            $status = $this->agent->status();
        } catch (HttpException) {
            return [];
        }

        $counts = [];
        foreach ((array) ($status['nodes'] ?? []) as $node) {
            if (!is_array($node) || ($node['state'] ?? '') !== 'running') {
                continue;
            }
            $labID = (string) ($node['lab_id'] ?? '');
            if ($labID === '') {
                continue;
            }
            $counts[$labID] = ($counts[$labID] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    public function stop(string $id, ?string $userId = null, bool $isAdmin = false): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $lease = $userId !== null ? $this->locks->current((string) $lab['id']) : null;
        $stopped = [];
        foreach ($this->engineNodes($lab) as $node) {
            $agentID = $this->agentNodeID((string) $lab['id'], (string) $node['id']);
            try {
                $result = $this->agent->stop($agentID);
                $stopped[] = ['node_id' => $node['id'], 'agent_id' => $agentID, 'result' => $result];
            } catch (HttpException $exception) {
                if ($exception->status !== 404) {
                    throw $exception;
                }
            }
        }
        $this->safeCleanupLab((string) $lab['id']);
        if ($userId !== null && $lease !== null) {
            $this->locks->release((string) $lab['id'], $userId, $isAdmin, $lease);
        }

        return ['lab_id' => $lab['id'], 'stopped' => $stopped];
    }

    /**
     * @return array<string, mixed>
     */
    public function wipe(string $id, ?string $userId = null, bool $isAdmin = false): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $lease = $userId !== null ? $this->locks->current((string) $lab['id']) : null;
        $wiped = [];
        $this->stopAndWipeLabRuntime($lab, $wiped);
        $this->safeCleanupLab((string) $lab['id']);
        if ($userId !== null && $lease !== null) {
            $this->locks->release((string) $lab['id'], $userId, $isAdmin, $lease);
        }

        return ['lab_id' => $lab['id'], 'wiped' => $wiped];
    }

    /**
     * @return array<string, mixed>
     */
    public function startNode(string $id, string $nodeID, ?string $userId = null, bool $isAdmin = false): array
    {
        return $this->withImageUsageShared(
            fn (): array => $this->startNodeWithImageUsageLock($id, $nodeID, $userId, $isAdmin),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function startNodeWithImageUsageLock(string $id, string $nodeID, ?string $userId, bool $isAdmin): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $this->validateEngineRam($lab);
        // A guest with an edit grant on a non-guest lab must not get L2 access
        // through an administrator's host binding. The check uses the actor and
        // runs before the generic demo caps so the boundary is unambiguous.
        $this->demoGuard?->assertNoHostNetworks($userId, $this->labNetworks($lab));
        $this->demoGuard?->assertCanAuthor($userId, $this->labNodes($lab));
        $this->demoGuard?->assertMemoryFloor($userId);
        $this->assertNodeTemplatePolicyForStart($this->labNodes($lab), $isAdmin);
        $node = $this->findNode($lab, $nodeID);
        $lease = null;
        if ($userId !== null) {
            $lease = $this->locks->acquireLease((string) $lab['id'], $userId, $isAdmin);
        }
        try {
            $bridges = $this->ensureNetworks($lab);
        } catch (\Throwable $exception) {
            $this->releaseFailedLease((string) $lab['id'], $userId, $isAdmin, $lease, true);
            throw $exception;
        }
        try {
            return $this->agent->start($this->spec($lab, $node, $bridges, $isAdmin));
        } catch (HttpException $exception) {
            // A failed single-node start must not touch the lab's links: the node
            // may still be running and other nodes of the lab may be running too.
            $this->releaseFailedLease((string) $lab['id'], $userId, $isAdmin, $lease, false);
            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function stopNode(string $id, string $nodeID, ?string $userId = null, bool $isAdmin = false): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $node = $this->findNode($lab, $nodeID);
        $lease = $userId !== null ? $this->locks->current((string) $lab['id']) : null;
        $result = $this->agent->stop($this->agentNodeID((string) $lab['id'], (string) $node['id']));
        if ($userId !== null && $lease !== null && !$this->runtimeStillNeedsLock($lab)) {
            $this->locks->release((string) $lab['id'], $userId, $isAdmin, $lease);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function wipeNode(string $id, string $nodeID, ?string $userId = null, bool $isAdmin = false): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $node = $this->findNode($lab, $nodeID);
        $lease = $userId !== null ? $this->locks->current((string) $lab['id']) : null;
        $agentID = $this->agentNodeID((string) $lab['id'], (string) $node['id']);
        try {
            $this->agent->stop($agentID);
        } catch (HttpException $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
        }

        $result = $this->agent->wipe($agentID);
        if ($userId !== null && $lease !== null && !$this->runtimeStillNeedsLock($lab)) {
            $this->locks->release((string) $lab['id'], $userId, $isAdmin, $lease);
        }

        return $result;
    }

    /**
     * Open a console for a lab-scoped node.
     *
     * The caller has already authorized the lab; this resolves the node inside
     * that lab and derives the agent id server-side.
     *
     * @return array<string, mixed>
     */
    public function openConsole(string $id, string $nodeID, ?string $userId = null): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $node = $this->findNode($lab, $nodeID);

        try {
            return $this->agent->openConsole(
                $this->agentNodeID((string) $lab['id'], (string) $node['id']),
                $userId,
            );
        } catch (HttpException $exception) {
            // A declared lab node with no runtime record (agent 404) and a
            // stopped node (agent 409 "node is not running") mean the same
            // thing to the lab: start the lab before opening the console. The
            // distinction is internal, and exposing it would leak runtime
            // state. Everything else keeps its status and message: notably a
            // running VNC node whose RFB endpoint is unavailable is also 409
            // but must not be mislabelled as "start the lab", and capacity
            // (429) / transport (5xx) failures are not rewritten.
            if (
                $exception->status === 404
                || ($exception->status === 409 && $exception->getMessage() === self::AGENT_CONSOLE_NOT_RUNNING)
            ) {
                throw new HttpException(409, self::CONSOLE_NOT_RUNNING);
            }
            throw $exception;
        }
    }

    /**
     * Open a capture on one canonical stored interface.
     *
     * No client-supplied ifname, tap, bridge or agent node id reaches this
     * method: the lab+node pair is authorized before the call and the interface
     * is a zero-based position in the stored array. The agent revalidates the
     * running node and derives the actual capture point itself.
     *
     * @param array<string, mixed> $options Validated capture options
     * @param array<string, string> $desktop Desktop launch fields, empty for raw
     * @param array<string, mixed> $labels Client labels, empty for stored names
     * @return array<string, mixed>
     */
    public function openCapture(
        string $id,
        string $nodeID,
        int $interfaceIndex,
        string $userId,
        array $options,
        array $desktop = [],
        array $labels = [],
    ): array {
        [$lab, $node, $agentID, $interfaces] = $this->captureTarget($id, $nodeID, $interfaceIndex);

        // A declared but stopped node cannot be captured. Asking the agent first
        // keeps this a 409 conflict rather than conflating it with a missing
        // capture program (503); the agent repeats the check before issuing a
        // capability, so this read is only a friendly early answer.
        try {
            $info = $this->agent->nodeStatus($agentID);
        } catch (HttpException $exception) {
            if ($exception->status === 404) {
                throw new HttpException(409, 'Node is not running; start the node before capturing.');
            }
            throw $exception;
        }
        if ($this->stringValue($info, 'state') !== 'running') {
            throw new HttpException(409, 'Node is not running; start the node before capturing.');
        }

        $interfaceName = $this->stringValue($interfaces[$interfaceIndex], 'name');
        if ($interfaceName === '') {
            $interfaceName = 'ethernet' . $interfaceIndex;
        }
        $payload = [
            'lab_id' => (string) $lab['id'],
            'node_id' => $agentID,
            'interface_index' => $interfaceIndex,
            'user_id' => $userId,
            'delivery' => $desktop === [] ? 'raw' : 'desktop',
            'capture_filter' => $options['capture_filter'],
            'snaplen' => $options['snaplen'],
            'max_packets' => $options['max_packets'],
            'max_bytes' => $options['max_bytes'],
            'max_seconds' => $options['max_seconds'],
            'labels' => [
                'lab' => $this->captureLabel($labels, 'lab', $this->stringValue($lab, 'name')),
                'node' => $this->captureLabel(
                    $labels,
                    'node',
                    $this->stringValue($node, 'name') ?: (string) $node['id'],
                ),
                'interface' => $this->captureLabel($labels, 'interface', $interfaceName),
            ],
        ];
        if ($desktop !== []) {
            $payload['launch_id'] = $desktop['launch_id'];
            $payload['code_challenge'] = $desktop['code_challenge'];
            $payload['code_challenge_method'] = 'S256';
        }

        try {
            $result = $this->agent->openCapture($payload);
        } catch (HttpException $exception) {
            throw $this->captureError($exception, 'open');
        }

        return [
            'result' => $result,
            'meta' => [
                'lab_id' => (string) $lab['id'],
                'node_id' => (string) $node['id'],
                'interface_index' => $interfaceIndex,
                'user_id' => $userId,
            ],
        ];
    }

    /**
     * Redeem a desktop launch code. There is deliberately no lab lookup here:
     * the only authorization is the launch binding the agent validated when
     * the authenticated browser created the launch.
     *
     * @return array<string, mixed>
     */
    public function exchangeCapture(string $launchID, string $launchCode, string $codeVerifier): array
    {
        return $this->agent->exchangeCapture([
            'launch_id' => $launchID,
            'launch_code' => $launchCode,
            'code_verifier' => $codeVerifier,
        ]);
    }

    /**
     * Stop one capture by its canonical binding.
     *
     * @return array<string, mixed>
     */
    public function stopCapture(
        string $id,
        string $nodeID,
        int $interfaceIndex,
        string $captureID,
        string $userId,
    ): array {
        // Stop is allowed even if the topology changed while the capture was
        // running; the agent checks the original binding and ownership.
        [$lab, $node, $agentID] = $this->captureTarget($id, $nodeID, $interfaceIndex, false);

        try {
            $result = $this->agent->stopCapture([
                'id' => $captureID,
                'node_id' => $agentID,
                'interface_index' => $interfaceIndex,
                'user_id' => $userId,
            ]);
        } catch (HttpException $exception) {
            throw $this->captureError($exception, 'stop');
        }

        return [
            'result' => $result,
            'meta' => [
                'lab_id' => (string) $lab['id'],
                'node_id' => (string) $node['id'],
                'interface_index' => $interfaceIndex,
                'user_id' => $userId,
            ],
        ];
    }

    /**
     * Resolve one capturable interface from the stored topology.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string, 3: list<mixed>}
     */
    private function captureTarget(
        string $id,
        string $nodeID,
        int $interfaceIndex,
        bool $requireConnected = true,
    ): array {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $node = $this->findNode($lab, $nodeID);
        $interfaces = is_array($node['interfaces'] ?? null) ? array_values($node['interfaces']) : [];
        if ($requireConnected) {
            if (!in_array((string) ($node['type'] ?? ''), self::ENGINES, true)) {
                throw new HttpException(422, 'This node type has no capturable interface.');
            }
            if (!isset($interfaces[$interfaceIndex])) {
                throw new HttpException(422, 'Interface index is out of range.');
            }
            if ((string) ($interfaces[$interfaceIndex]['network_id'] ?? '') === '') {
                throw new HttpException(409, 'Connect the interface to a network before capturing.');
            }
        }

        return [$lab, $node, $this->agentNodeID((string) $lab['id'], (string) $node['id']), $interfaces];
    }

    /**
     * @param array<string, mixed> $labels
     */
    private function captureLabel(array $labels, string $key, string $fallback): string
    {
        $value = $labels[$key] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= 128
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1
            ? $value
            : $fallback;
    }

    /**
     * Translate internal capture failures without leaking host paths, program
     * output or the reason a binding failed.
     */
    private function captureError(HttpException $exception, string $operation): HttpException
    {
        $message = match ($exception->status) {
            400 => $operation === 'stop' ? 'Invalid stop request.' : 'Invalid capture options.',
            404 => 'Capture not found.',
            409 => 'Capture is already active on this interface.',
            429 => 'Capture capacity is full.',
            503 => 'Capture is unavailable on this node.',
            500 => 'The capture request failed.',
            default => $exception->status >= 500
                ? 'The capture request failed.'
                : 'The capture request was rejected.',
        };
        $status = match ($exception->status) {
            400 => 422,
            500 => 502,
            default => $exception->status,
        };

        return new HttpException($status, $message);
    }

    /**
     * Agent state and usage for one lab-scoped node.
     *
     * @return array<string, mixed>
     */
    public function nodeStatus(string $id, string $nodeID): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $node = $this->findNode($lab, $nodeID);
        $info = $this->agent->nodeStatus($this->agentNodeID((string) $lab['id'], (string) $node['id']));
        // The versioned runtime image inventory is internal deletion data.
        // Public lab-scoped node status never projects internal image paths.
        foreach (['image', 'images', 'iso', 'kernel', 'initrd', 'disks', 'backing_file', 'image_inventory_version'] as $key) {
            unset($info[$key]);
        }

        return $info;
    }

    /**
     * @return array<string, mixed>
     */
    public function nodes(string $id): array
    {
        [$lab] = $this->loadById($id);
        NodeIdentity::assertRuntimeReady((string) $lab['id'], $lab);
        $result = [];
        foreach ($this->engineNodes($lab) as $node) {
            $agentID = $this->agentNodeID((string) $lab['id'], (string) $node['id']);
            $state = 'stopped';
            $ready = false;
            $lastActivity = null;
            try {
                $info = $this->agent->nodeStatus($agentID);
                $state = $this->stringValue($info, 'state') ?: 'unknown';
                $ready = ($info['ready'] ?? false) === true;
                $lastActivity = $this->timestampValue($info['last_activity'] ?? null);
            } catch (HttpException $exception) {
                if ($exception->status !== 404) {
                    $state = 'unknown';
                }
            }
            $result[] = [
                'node_id' => $node['id'],
                'agent_id' => $agentID,
                'name' => $node['name'],
                'type' => $node['type'],
                'state' => $state,
                'ready' => $ready,
                'last_activity' => $lastActivity,
            ];
        }

        return ['lab_id' => $lab['id'], 'nodes' => $result];
    }

    /**
     * Resolve exactly one lab by canonical id.
     *
     * Basenames are deliberately not accepted here: two labs in different
     * folders can share one, so the authorization check and the write must
     * resolve the same unique lab.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function loadById(string $id): array
    {
        $id = RouteId::lab($id);
        $root = realpath($this->config->labsDir);
        if ($root === false || !is_dir($root)) {
            throw new HttpException(404, 'Lab not found.');
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        $match = null;
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'unl') {
                continue;
            }
            $path = $file->getRealPath();
            if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                continue;
            }
            if (str_contains($path, DIRECTORY_SEPARATOR . '.trash' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            try {
                $lab = $this->parser->parse($path);
            } catch (\Throwable) {
                continue;
            }
            if ((string) $lab['id'] !== $id) {
                continue;
            }
            if ($match !== null) {
                throw new HttpException(409, 'Ambiguous lab id.');
            }
            $match = [$this->normaliseReferences($lab), $path];
        }
        if ($match !== null) {
            return $match;
        }

        throw new HttpException(404, 'Lab not found.');
    }

    /**
     * @param array<string, mixed> $lab
     * @return list<array<string, mixed>>
     */
    private function engineNodes(array $lab): array
    {
        return array_values(array_filter(
            $this->labNodes($lab),
            static fn (array $node): bool => in_array($node['type'] ?? '', self::ENGINES, true),
        ));
    }

    /**
     * @param array<string, mixed> $lab
     * @return list<array<string, mixed>>
     */
    private function labNodes(array $lab): array
    {
        $nodes = [];
        foreach (($lab['node_list'] ?? []) as $node) {
            if (is_array($node)) {
                /** @var array<string, mixed> $node */
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $lab
     * @return list<array<string, mixed>>
     */
    private function labNetworks(array $lab): array
    {
        $networks = [];
        foreach (($lab['network_list'] ?? []) as $network) {
            if (is_array($network)) {
                $networks[] = $network;
            }
        }

        return $networks;
    }

    /**
     * Validate the shape of a lab parsed from an uploaded .unl without
     * rewriting it. Legacy fields are preserved; only the bounds that protect
     * the compiler, the writer and the agent are enforced.
     *
     * @param array<string, mixed> $lab
     */
    private function assertLabBounds(array $lab): void
    {
        self::labName($lab['name'] ?? '');
        $this->text($lab['description'] ?? '', 'description', LabLimits::MAX_DESCRIPTION_BYTES);
        $this->text($lab['body'] ?? '', 'body', LabLimits::MAX_BODY_BYTES);

        $networks = $this->labNetworks($lab);
        $networkIDs = [];
        foreach ($networks as $network) {
            $id = (string) ($network['id'] ?? '');
            if ($id === '') {
                continue;
            }
            if (strlen($id) > LabLimits::MAX_FIELD_BYTES
                || preg_match('//u', $id) !== 1
                || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $id) === 1
            ) {
                throw new HttpException(422, 'Invalid network id.');
            }
            if (isset($networkIDs[$id])) {
                throw new HttpException(422, 'Duplicate network id: ' . mb_strcut($id, 0, 64, 'UTF-8'));
            }
            $networkIDs[$id] = true;
            $this->label($network['name'] ?? ('Net-' . $id), 'Net-' . $id, 'Network "' . mb_strcut($id, 0, 64, 'UTF-8') . '"');
        }

        $nodes = $this->labNodes($lab);
        NodeIdentity::assertEngineNodeIds($lab);
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            if ($id !== '' && (strlen($id) > LabLimits::MAX_FIELD_BYTES
                || preg_match('//u', $id) !== 1
                || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $id) === 1)) {
                throw new HttpException(422, 'Invalid node id.');
            }
            $context = 'Node "' . ($id !== '' ? mb_strcut($id, 0, 64, 'UTF-8') : 'unnamed') . '"';
            $this->label($node['name'] ?? $id, $id !== '' ? $id : 'node', $context);
            $this->text($node['config'] ?? '', $context . ' config', LabLimits::MAX_CONFIG_BYTES);

            $interfaces = is_array($node['interfaces'] ?? null) ? $node['interfaces'] : [];
            foreach ($interfaces as $interface) {
                if (!is_array($interface)) {
                    continue;
                }
                $this->field($interface['network_id'] ?? '', $context . ' interface network id');
            }
        }
    }

    /**
     * Enforce the authoring RAM policy on every engine node of a lab before it
     * is written or started. This is the central gate for all persistence paths
     * (save/create/import/apply/duplicate/move/restore-snapshot) and the start
     * preflight. Text/picture annotations have no engine RAM and are skipped.
     * Accepted integer-form strings are canonicalized to int for the writer.
     *
     * @param array<string, mixed> $lab
     */
    private function validateEngineRam(array &$lab): void
    {
        $nodes = $lab['node_list'] ?? [];
        if (!is_array($nodes)) {
            return;
        }
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = (string) ($node['type'] ?? 'qemu');
            if (!NodeResourcePolicy::isEngineType($type)) {
                continue;
            }
            $id = (string) ($node['id'] ?? '');
            // The reader preserves malformed attributes for this policy to
            // reject; accepted integer-form strings become ints before write.
            $nodes[$index]['ram'] = NodeResourcePolicy::ram(
                $node['ram'] ?? null,
                $id !== '' ? $id : null,
                $type,
            );
        }
        $lab['node_list'] = $nodes;
    }

    /**
     * Keep every declared network, including networks with no attached
     * interface or a single one, and only detach references to networks the
     * lab does not declare.
     *
     * Rules, in order: `""`/`"0"` without a matching network is unconnected and
     * left alone; a reference to a missing network is dangling and cleared.
     * A network object lives until it is explicitly deleted, so a standalone
     * segment and a shared segment both survive a node deletion with their
     * remaining members.
     *
     * @param list<array<string, mixed>> $nodes
     * @param list<array<string, mixed>> $networks
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function pruneLinks(array $nodes, array $networks): array
    {
        $known = [];
        foreach ($networks as $network) {
            if (isset($network['id']) && is_string($network['id']) && $network['id'] !== '') {
                $known[$network['id']] = true;
            }
        }

        foreach ($nodes as $index => $node) {
            if (!is_array($node['interfaces'] ?? null)) {
                continue;
            }
            foreach ($node['interfaces'] as $port => $interface) {
                if (!is_array($interface)) {
                    continue;
                }
                $networkID = (string) ($interface['network_id'] ?? '');
                if ($networkID === '' || isset($known[$networkID])) {
                    continue;
                }
                if ($networkID !== '0') {
                    $nodes[$index]['interfaces'][$port]['network_id'] = '';
                }
            }
        }

        return [$nodes, $networks];
    }

    /**
     * QEMU parameters for a node: node attribute, then the template `options`
     * mapping, then nothing (the agent applies its own fallback).
     *
     * @param array<string, mixed> $node
     * @return array<string, string>
     */
    private function qemuParameters(array $node): array
    {
        $parameters = $this->templateParameters((string) ($node['template'] ?? ''));
        $attributes = is_array($node['attributes'] ?? null) ? $node['attributes'] : [];
        foreach (QemuOptions::MAPPING as $option => $field) {
            $override = $node[$field] ?? null;
            if (is_string($override) && $override !== '') {
                // Stored labs may carry legacy values (virtio-net-pci, i386,
                // …): the engine only ever sees the canonical form.
                $override = QemuOptions::value($option, $override);
            } else {
                $candidate = $attributes[$option] ?? null;
                $override = is_string($candidate) && trim($candidate) !== ''
                    ? QemuOptions::value($option, $candidate)
                    : null;
            }
            if (is_string($override) && $override !== '') {
                $parameters[$field] = $override;
            }
        }
        $raw = $attributes[QemuOptions::RAW_KEY] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            $parameters['extra_options'] = QemuOptions::rawValue($raw);
        }

        return $parameters;
    }

    /**
     * @return array<string, string>
     */
    private function templateParameters(string $templateID): array
    {
        if ($templateID === '') {
            return [];
        }
        if (isset($this->templateOptions[$templateID])) {
            return $this->templateOptions[$templateID];
        }
        $repository = $this->templates ?? new TemplateRepository($this->config);
        $template = $repository->find($templateID);
        $options = $template !== null && is_array($template['options'] ?? null) ? $template['options'] : [];

        return $this->templateOptions[$templateID] = QemuOptions::spec($options);
    }

    /**
     * Extra QEMU disks declared by the node's template, with image references
     * resolved to absolute store paths.
     *
     * @param array<string, mixed> $node
     * @return list<array<string, string|int>>
     */
    private function nodeDisks(array $node): array
    {
        $templateID = (string) ($node['template'] ?? '');
        if ($templateID === '') {
            return [];
        }
        $entries = $this->templateDisks($templateID);
        if ($entries === []) {
            return [];
        }
        if (isset($this->resolvedTemplateDisks[$templateID])) {
            return $this->resolvedTemplateDisks[$templateID];
        }

        $disks = [];
        foreach ($entries as $entry) {
            if (isset($entry['image'])) {
                $path = $this->imagePath($entry['image']);
                // A store row may outlive its backing file; the extra disks
                // must exist before the engine is asked to attach them. The
                // lab-start caller prefixes the node name, so it is not
                // repeated here.
                if ($path === '' || !is_file($path)) {
                    throw new HttpException(
                        422,
                        'template "' . $templateID . '" disk ' . $entry['slot']
                            . ' references image "' . $entry['image']
                            . '", which is not available in the image store.',
                    );
                }
                $disks[] = ['slot' => $entry['slot'], 'image' => $path];
                continue;
            }
            $disks[] = ['slot' => $entry['slot'], 'size_gb' => $entry['size_gb']];
        }

        return $this->resolvedTemplateDisks[$templateID] = $disks;
    }

    /**
     * @return list<array{slot: string, image: string}|array{slot: string, size_gb: int}>
     */
    private function templateDisks(string $templateID): array
    {
        if (isset($this->templateDiskEntries[$templateID])) {
            return $this->templateDiskEntries[$templateID];
        }
        $repository = $this->templates ?? new TemplateRepository($this->config);
        $template = $repository->find($templateID);
        $options = $template !== null && is_array($template['options'] ?? null) ? $template['options'] : [];

        return $this->templateDiskEntries[$templateID] = QemuDisks::disks($options);
    }

    /**
     * Docker templates contribute a raw container reference (never an image
     * store lookup) and the bounded `docker` agent block. The console is always
     * telnet, because the agent exposes a `docker exec` PTY.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function dockerSpec(array $spec, array $node, bool $isAdmin): array
    {
        // Re-resolve the catalogue here, not a cached template snapshot: the
        // agent's override metadata must describe the template actually
        // selected by this start request.
        $docker = $this->dockerTemplate((string) ($node['template'] ?? ''));
        $image = trim((string) ($node['image'] ?? ''));
        if ($image === '') {
            $image = $docker['image'];
        }
        $label = (string) ($node['name'] ?? $node['id'] ?? '');
        if ($image === '') {
            throw new HttpException(
                422,
                'Docker node "' . $label . '" has no container image reference.',
            );
        }
        if ($docker['image'] === '') {
            // The agent requires template_image metadata for every Docker
            // spec. Never invent it from the node image: that would turn an
            // arbitrary client reference into an approved template default.
            throw new HttpException(
                422,
                'Docker node "' . $label . '" has no administrator-authored template image. '
                    . 'Select a container template with options.docker.image or ask an administrator to configure one.',
            );
        }
        $spec['image'] = $image;
        $spec['docker'] = $docker['docker'];
        // Defense-in-depth metadata for the agent. Both values come solely
        // from the resolved template and the authenticated global role; no
        // lab, XML or client field can set them.
        $spec['template_image'] = $docker['image'];
        $spec['allow_image_override'] = $isAdmin;
        // A docker console is an exec PTY, so the engine only ever speaks
        // telnet. Stored nodes may still carry another mode (old labs, manual
        // edits); normalise instead of letting the agent reject the start.
        $spec['console'] = 'telnet';
        // Node startup configs are generic: the agent injects them wherever
        // the template's `config_path` points and enforces the size/NUL caps.
        // The docker spec carries no iso/kernel/initrd/image-store lookups.
        if (($node['config'] ?? '') !== '') {
            $spec['config'] = (string) $node['config'];
        }

        return $spec;
    }

    /**
     * @return array{image: string, docker: array<string, mixed>}
     */
    private function dockerTemplate(string $templateID): array
    {
        return $this->policy()->dockerTemplate($templateID);
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, string>
     */
    private function ensureNetworks(array $lab): array
    {
        $specs = [];
        foreach (($lab['network_list'] ?? []) as $network) {
            if (!is_array($network) || !isset($network['id']) || !is_string($network['id'])) {
                continue;
            }
            // One authority builds the agent payload for both this start path
            // and NetworkController::ensure: imported types run as bridges.
            $specs[] = $this->uplinkPolicy()->agentSpec($network);
        }
        if ($specs === []) {
            return [];
        }
        try {
            $result = $this->agent->ensureLab((string) $lab['id'], $specs);
        } catch (HttpException $exception) {
            // A stale or unavailable binding must read as an authored error,
            // not as an opaque agent failure. Transport failures keep 503.
            throw $this->uplinkPolicy()->ensureError($specs, $exception);
        }
        $bridges = $result['bridges'] ?? [];
        $map = [];
        if (is_array($bridges)) {
            $first = $bridges[array_key_first($bridges)] ?? null;
            if (array_is_list($bridges) && is_array($first)) {
                foreach ($bridges as $entry) {
                    if (is_array($entry) && isset($entry['id'], $entry['bridge'])) {
                        $map[(string) $entry['id']] = (string) $entry['bridge'];
                    }
                }
            } else {
                foreach ($bridges as $key => $value) {
                    if (is_string($value)) {
                        $map[(string) $key] = $value;
                    }
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $lab
     * @param array<string, mixed> $node
     * @param array<string, string> $bridges
     * @return array<string, mixed>
     */
    private function spec(array $lab, array $node, array $bridges, bool $isAdmin = false): array
    {
        $type = (string) ($node['type'] ?? 'qemu');
        if (!in_array($type, self::ENGINES, true)) {
            throw new HttpException(422, 'Unsupported node type: ' . $type);
        }
        $nodeID = (string) ($node['id'] ?? '');
        $ram = NodeResourcePolicy::ram(
            $node['ram'] ?? null,
            $nodeID !== '' ? $nodeID : null,
            $type,
        );
        $interfaces = is_array($node['interfaces'] ?? null) ? $node['interfaces'] : [];
        $networks = [];
        foreach ($interfaces as $interface) {
            if (!is_array($interface)) {
                continue;
            }
            $networkID = (string) ($interface['network_id'] ?? '');
            $networks[] = $bridges[$networkID] ?? '';
        }

        $spec = [
            'id' => $this->agentNodeID((string) $lab['id'], (string) $node['id']),
            'lab_id' => (string) $lab['id'],
            'name' => (string) ($node['name'] ?? $node['id']),
            'engine' => $type,
            'cpu' => (int) ($node['cpu'] ?? 1),
            'ram' => $ram,
            'ethernet' => count($networks),
            'networks' => $networks,
            'console' => (string) ($node['console'] ?? 'telnet'),
        ];
        if ($type === 'docker') {
            return $this->dockerSpec($spec, $node, $isAdmin);
        }
        if (($node['uuid'] ?? '') !== '') {
            $spec['uuid'] = (string) $node['uuid'];
        }
        if (($node['platform'] ?? '') !== '') {
            $spec['platform'] = (string) $node['platform'];
        }
        if ($type === 'qemu') {
            $spec = array_merge($spec, $this->qemuParameters($node));
        }
        $spec['serial'] = (int) ($node['serial'] ?? 0);
        if ((int) ($node['nvram'] ?? 0) > 0) {
            $spec['nvram'] = (int) $node['nvram'];
        }
        if (($node['config'] ?? '') !== '') {
            $spec['config'] = (string) $node['config'];
        }
        foreach (['image', 'iso', 'kernel', 'initrd'] as $key) {
            $value = (string) ($node[$key] ?? '');
            $path = $this->imagePath($value);
            if ($path === '' && trim($value) !== '') {
                throw new HttpException(
                    422,
                    $key . ' "' . $value . '" is not available in the image store.',
                );
            }
            if ($path !== '') {
                $spec[$key] = $path;
            }
        }
        if (($node['append'] ?? '') !== '') {
            $spec['append'] = (string) $node['append'];
        }
        if ($type === 'qemu') {
            // Template-level extra disks; a template without `qemu_disks`
            // leaves the payload exactly as before.
            $disks = $this->nodeDisks($node);
            if ($disks !== []) {
                $spec['disks'] = $disks;
            }
        }

        return $spec;
    }

    /**
     * Import/runtime warnings: unsupported engines, unmapped images and
     * networks TeraLab cannot realise (clouds, NAT, OVS).
     *
     * @param array<string, mixed> $lab
     * @return list<array<string, string>>
     */
    private function warningsFor(array $lab): array
    {
        $warnings = is_array($lab['warnings'] ?? null) ? $lab['warnings'] : [];
        foreach ((array) ($lab['node_list'] ?? []) as $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = (string) ($node['type'] ?? 'qemu');
            if ($type === 'picture') {
                $image = $node['image'] ?? '';
                if (!$this->picturePolicy()->isValid($image)) {
                    $warnings[] = [
                        'type' => 'picture_blocked',
                        'node' => (string) ($node['name'] ?? $node['id'] ?? ''),
                        'value' => is_string($image) ? $image : '',
                        'message' => 'Picture "' . (string) ($node['name'] ?? $node['id'] ?? '')
                            . '" uses an image source TeraLab will not load; replace it with a local '
                            . '/images/ file or a small image data URI before saving.',
                    ];
                }
                continue;
            }
            if ($type === 'text') {
                continue;
            }
            if (!in_array($type, self::ENGINES, true)) {
                $warnings[] = [
                    'type' => 'node_unsupported',
                    'node' => (string) ($node['name'] ?? $node['id'] ?? ''),
                    'message' => 'Node type "' . $type . '" is not supported by the engine and will not start.',
                ];
            }
            if ($type === 'docker') {
                // Container references never go through the image store.
                $image = trim((string) ($node['image'] ?? ''));
                if ($image === '') {
                    $image = $this->dockerTemplate((string) ($node['template'] ?? ''))['image'];
                }
                if ($image === '') {
                    $warnings[] = [
                        'type' => 'image_missing',
                        'node' => (string) ($node['name'] ?? $node['id'] ?? ''),
                        'message' => 'Docker node "' . (string) ($node['name'] ?? $node['id'] ?? '')
                            . '" has no container image reference and will not start.',
                    ];
                }
                continue;
            }
            foreach (['image', 'iso', 'kernel', 'initrd'] as $key) {
                $value = (string) ($node[$key] ?? '');
                if ($value === '' || $this->images->resolve($value) !== null) {
                    continue;
                }
                $warnings[] = [
                    'type' => 'image_unmapped',
                    'node' => (string) ($node['name'] ?? $node['id'] ?? ''),
                    'value' => $value,
                    'message' => $key . ' "' . $value . '" is not mapped to a stored image.',
                ];
            }
        }
        foreach ((array) ($lab['network_list'] ?? []) as $network) {
            if (!is_array($network)) {
                continue;
            }
            $type = (string) ($network['type'] ?? 'bridge');
            if ($type === 'bridge' || $type === 'host' || $type === '') {
                continue;
            }
            $warnings[] = [
                'type' => 'network_unsupported',
                'network' => (string) ($network['id'] ?? ''),
                'value' => $type,
                'message' => 'Network "' . (string) ($network['name'] ?? $network['id'] ?? '')
                    . '" uses type "' . $type . '"; it will run as an isolated bridge.',
            ];
        }

        $unique = [];
        foreach ($warnings as $warning) {
            if (!is_array($warning)) {
                continue;
            }
            $key = json_encode($warning, JSON_THROW_ON_ERROR);
            $unique[$key] = array_map(static fn (mixed $value): string => (string) $value, $warning);
        }

        return array_values($unique);
    }

    private function imagePath(string $image): string
    {
        if ($image === '') {
            return '';
        }

        return $this->images->resolve($image) ?? '';
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function postWriteCleanupFailure(
        array $lab,
        string $nodeID,
        string $nodeName,
        \Throwable $exception,
    ): HttpException {
        return new HttpException(
            500,
            'New revision ' . $lab['revision'] . ' was saved, but runtime cleanup failed for node "'
                . $nodeName . '" (id ' . $nodeID . '): '
                . $exception->getMessage()
                . ' The lab file was not rolled back; stop/wipe the node or reconcile run state.',
            [
                'saved' => true,
                'revision' => $lab['revision'],
                'node' => $nodeID,
                'node_name' => $nodeName,
                'runtime_cleanup_failed' => true,
            ],
        );
    }

    /**
     * @param array{lock?: array<string, mixed>, created?: bool}|null $lease
     */
    private function releaseFailedLease(
        string $labID,
        ?string $userId,
        bool $isAdmin,
        ?array $lease,
        bool $beforeAnyStart,
    ): void {
        if ($userId === null || $lease === null || ($lease['created'] ?? false) !== true) {
            return;
        }
        $lock = is_array($lease['lock'] ?? null) ? $lease['lock'] : null;
        if ($lock === null) {
            return;
        }
        if (!$beforeAnyStart && $this->runtimeStillNeedsLock($this->loadById($labID)[0])) {
            return;
        }
        $this->locks->release($labID, $userId, $isAdmin, $lock);
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function runtimeStillNeedsLock(array $lab): bool
    {
        foreach ($this->engineNodes($lab) as $node) {
            $agentID = $this->agentNodeID((string) $lab['id'], (string) $node['id']);
            try {
                $info = $this->agent->nodeStatus($agentID);
            } catch (HttpException $exception) {
                if ($exception->status === 404) {
                    continue;
                }

                return true;
            }
            $state = $this->stringValue($info, 'state');
            if ($state !== 'stopped') {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLabMutationLock(string $labId, callable $callback): mixed
    {
        return LabFileLocks::withLab($this->config->labsDir, $labId, $callback);
    }

    /**
     * Hold the shared image-usage lock across mutations that can introduce a
     * new image reference, so image deletion's final check cannot miss it.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withImageUsageShared(callable $callback): mixed
    {
        $lock = $this->imageUsageLock ??= new ImageUsageLock($this->config);

        return $lock->withShared($callback);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withGuestQuotaLock(?string $userId, callable $callback): mixed
    {
        if ($this->demoGuard === null) {
            return $callback();
        }

        return $this->demoGuard->withMutationLock($userId, $callback);
    }

    private function projectSnapshotFromYaml(string $contents, string $filename): ProjectSnapshot
    {
        try {
            return ProjectSnapshot::fromSingleYaml($contents, $filename);
        } catch (ComposeException $exception) {
            throw new HttpException(422, $exception->getMessage(), [
                'diagnostics' => array_map(
                    static fn (Diagnostic $diagnostic): array => $diagnostic->toArray(),
                    $exception->diagnostics,
                ),
            ]);
        }
    }

    private function agentNodeID(string $labID, string $nodeID): string
    {
        return NodeIdentity::agentNodeID($labID, $nodeID);
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, mixed>
     */
    private function findNode(array $lab, string $nodeID): array
    {
        $reference = RouteId::node($nodeID);
        $all = $this->labNodes($lab);
        $engine = array_values(array_filter($all, static fn (array $node): bool => NodeIdentity::isEngineNode($node)));

        // Prefer engine nodes so a display-only text/picture element cannot
        // shadow a runtime node with its generic id or name namespace.
        foreach ([$engine, $all] as $nodes) {
            $byId = [];
            foreach ($nodes as $node) {
                if ((string) ($node['id'] ?? '') === $reference) {
                    $byId[] = $node;
                }
            }
            if (count($byId) === 1) {
                return $byId[0];
            }
            if (count($byId) > 1) {
                throw new HttpException(409, 'Ambiguous node reference; use a unique node id.');
            }

            $byName = [];
            foreach ($nodes as $node) {
                if ((string) ($node['name'] ?? '') === $reference) {
                    $byName[] = $node;
                }
            }
            if (count($byName) === 1) {
                return $byName[0];
            }
            if (count($byName) > 1) {
                throw new HttpException(409, 'Ambiguous node reference; use the node id.');
            }
        }

        throw new HttpException(404, 'Node not found.');
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function assertNoRunningNodes(array $lab): void
    {
        foreach ($this->nodes((string) $lab['id'])['nodes'] as $node) {
            if (($node['state'] ?? '') === 'running') {
                throw new HttpException(409, 'Stop the lab before deleting it.');
            }
        }
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function assertApplyStopped(array $lab, string $message = 'Stop and wipe the lab before applying YAML.'): void
    {
        foreach ($this->nodes((string) $lab['id'])['nodes'] as $node) {
            if (($node['state'] ?? '') !== 'stopped') {
                throw new HttpException(409, $message);
            }
        }
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, string>
     */
    private function engineRunMap(array $lab): array
    {
        $runs = [];
        foreach ($this->engineNodes($lab) as $node) {
            $runs[(string) $node['id']] = (string) ($node['name'] ?? $node['id']);
        }

        return $runs;
    }

    /**
     * Reconcile run dirs after an in-place rebuild.
     *
     * Run dirs are keyed by `<lab id>-<node id>`, so reusing a numeric id for a
     * different node would inherit its disk. The rule is:
     *  - every surviving id keeps its name -> wipe only the removed ids;
     *  - any surviving id maps to a different name (or the mapping otherwise
     *    changes) -> wipe ALL old ids, because no old run dir can be trusted.
     * A missing agent node is already clean and is tolerated (404).
     *
     * @param array<string, string> $oldNodes Old engine node id => name.
     * @param array<string, string> $newNodes New engine node id => name.
     * @param array<string, mixed>|null $savedLab Persisted lab for saved-true failure details.
     * @return bool True when the id -> name mapping was preserved.
     */
    private function cleanupRunState(string $labID, array $oldNodes, array $newNodes, ?array $savedLab = null): bool
    {
        $mappingPreserved = true;
        foreach ($oldNodes as $nodeID => $name) {
            $nodeID = (string) $nodeID;
            if (isset($newNodes[$nodeID]) && $newNodes[$nodeID] !== $name) {
                $mappingPreserved = false;
                break;
            }
        }

        $wipe = [];
        if ($mappingPreserved) {
            foreach (array_keys($oldNodes) as $nodeID) {
                $nodeID = (string) $nodeID;
                if (!isset($newNodes[$nodeID])) {
                    $wipe[] = $nodeID;
                }
            }
        } else {
            foreach (array_keys($oldNodes) as $nodeID) {
                $wipe[] = (string) $nodeID;
            }
        }

        foreach ($wipe as $nodeID) {
            $nodeID = (string) $nodeID;
            try {
                $this->stopAndWipeRunState($labID, $nodeID);
            } catch (\Throwable $exception) {
                if ($savedLab === null) {
                    throw $exception;
                }
                throw $this->postWriteCleanupFailure(
                    $savedLab,
                    $nodeID,
                    (string) ($oldNodes[$nodeID] ?? $nodeID),
                    $exception,
                );
            }
        }

        return $mappingPreserved;
    }

    /**
     * Stopped-lab runtime reclamation shared by wipe() and delete().
     *
     * Only definitive agent 404s mean "already clean"; any other agent error
     * aborts the caller before it writes, renames or deletes anything. $wiped
     * accumulates successful wipes in call order so a failed caller can report
     * partial cleanup honestly instead of claiming a rollback.
     *
     * @param array<string, mixed> $lab
     * @param list<array{node_id: mixed, agent_id: string, result: mixed}> $wiped
     */
    private function stopAndWipeLabRuntime(array $lab, array &$wiped): void
    {
        $labID = (string) $lab['id'];
        foreach ($this->engineNodes($lab) as $node) {
            $agentID = $this->agentNodeID($labID, (string) $node['id']);
            try {
                $this->agent->stop($agentID);
            } catch (HttpException $exception) {
                if ($exception->status !== 404) {
                    throw $exception;
                }
            }
            try {
                $result = $this->agent->wipe($agentID);
            } catch (HttpException $exception) {
                if ($exception->status !== 404) {
                    throw $exception;
                }
                continue;
            }
            $wiped[] = ['node_id' => $node['id'], 'agent_id' => $agentID, 'result' => $result];
        }
    }

    /**
     * Low-level stop/wipe for explicit runtime node ids. A missing agent node
     * is already clean, so agent 404s are tolerated on both calls; every other
     * failure propagates to the caller for an honest error response.
     */
    private function stopAndWipeRunState(string $labID, string $nodeID): void
    {
        $agentID = $this->agentNodeID($labID, $nodeID);
        try {
            $this->agent->stop($agentID);
        } catch (HttpException $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
        }
        try {
            $this->agent->wipe($agentID);
        } catch (HttpException $exception) {
            if ($exception->status !== 404) {
                throw $exception;
            }
        }
    }

    /**
     * @param array<string, mixed> $lab
     */
    private function sourceName(array $lab, ?string $filename): string
    {
        if ($filename !== null && trim($filename) !== '') {
            return $this->safeSourceName($filename);
        }
        $extensions = is_array($lab['extensions'] ?? null) ? $lab['extensions'] : [];
        $source = is_array($extensions['source'] ?? null) ? $extensions['source'] : [];
        $name = $source['name'] ?? '';
        if (!is_string($name) || trim($name) === '') {
            $compose = is_array($extensions['compose'] ?? null) ? $extensions['compose'] : [];
            $composeSource = is_array($compose['source'] ?? null) ? $compose['source'] : [];
            $name = $composeSource['name'] ?? '';
        }
        if (is_string($name) && trim($name) !== '') {
            return $this->safeSourceName($name);
        }

        return 'lab.yaml';
    }

    private function safeSourceName(string $filename): string
    {
        $name = basename(trim($filename));
        if ($name === '' || $name === '.' || $name === '..') {
            return 'lab.yaml';
        }
        if (preg_match('//u', $name) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            || str_contains($name, "\u{FFFE}")
            || str_contains($name, "\u{FFFF}")
        ) {
            return 'lab.yaml';
        }

        return $name;
    }

    private function yamlCompiler(): LabYamlCompiler
    {
        return $this->yamlCompiler ?? new LabYamlCompiler($this->templates ?? new TemplateRepository($this->config));
    }

    private function composePlanner(): PlanService
    {
        return $this->composePlanner ??= new PlanService(
            $this->templates ?? new TemplateRepository($this->config),
            $this->icons,
            $this->pictures,
        );
    }

    private function projectUploads(): ProjectUploadStore
    {
        return $this->projectUploadStore ??= new ProjectUploadStore($this->config);
    }

    private function projectWorkingCopyStore(): ProjectWorkingCopyStore
    {
        return $this->workingCopyStore ??= new ProjectWorkingCopyStore($this->config);
    }

    private function policy(): NodeTemplatePolicy
    {
        return $this->policy ??= new NodeTemplatePolicy(
            $this->templates ?? new TemplateRepository($this->config)
        );
    }

    private function uplinkPolicy(): NetworkUplinkPolicy
    {
        return $this->uplinkPolicy ??= new NetworkUplinkPolicy();
    }

    /**
     * Audit detail for host binding changes. The controller compares the
     * authorized (pre-write) lab with the returned (post-write) metadata.
     *
     * @param list<array<string, mixed>> $previous
     * @param list<array<string, mixed>> $next
     * @return list<array{network: string, uplink: string, change: string}>
     */
    public function hostUplinkAuditDetails(array $previous, array $next): array
    {
        return $this->uplinkPolicy()->auditDetails($previous, $next);
    }

    /**
     * Admin save-time allowlist read. Only new or changed bindings are checked:
     * an unchanged binding keeps offline saves working, and the agent repeats
     * validation at start.
     *
     * @param list<string> $uplinks
     */
    private function assertUplinkAllowlist(array $uplinks): void
    {
        if ($uplinks === []) {
            return;
        }
        try {
            $status = $this->agent->status();
        } catch (HttpException $exception) {
            if ($exception->status >= 500) {
                throw new HttpException(
                    503,
                    'The TeraLab agent is unavailable; the host uplink cannot be validated.',
                );
            }
            throw $exception;
        }
        $allowed = $status['host_uplinks'] ?? [];
        $allowed = is_array($allowed) ? array_values(array_filter($allowed, 'is_string')) : [];
        foreach ($uplinks as $uplink) {
            if (!in_array($uplink, $allowed, true)) {
                throw new HttpException(422, 'Host uplink "' . $uplink . '" is not configured on the agent.');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $nodes
     */
    private function assertNodeTemplatePolicy(array $nodes, bool $isAdmin): void
    {
        $this->policy()->assertAuthorable($nodes, $isAdmin);
    }

    /**
     * @param list<array<string, mixed>> $nodes
     */
    private function assertNodeTemplatePolicyForStart(array $nodes, bool $isAdmin): void
    {
        $this->policy()->assertStartable($nodes, $isAdmin);
    }

    private function safeStop(string $agentID): void
    {
        if ($agentID === '') {
            return;
        }
        try {
            $this->agent->stop($agentID);
        } catch (\Throwable) {
        }
    }

    private function safeCleanupLab(string $labID): void
    {
        try {
            $this->agent->cleanupLab($labID);
        } catch (\Throwable) {
        }
    }

    /**
     * Remove the lab's links only when nothing of the lab is running.
     *
     * A failed start must never tear down bridges or taps that a running node
     * still uses: the engine keeps running, but its data path is destroyed.
     */
    private function cleanupLabIfStopped(string $labID): void
    {
        try {
            $nodes = $this->nodes($labID)['nodes'] ?? [];
        } catch (\Throwable) {
            return;
        }
        foreach ($nodes as $node) {
            // Only a definitive "stopped" is safe: an unknown state may hide a
            // node that is still running, and an agent hiccup must not cost the
            // links of a live lab.
            if (!is_array($node) || ($node['state'] ?? '') !== 'stopped') {
                return;
            }
        }
        $this->safeCleanupLab($labID);
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, mixed>
     */
    private function metadata(array $lab, string $path): array
    {
        $lab['path'] = ltrim(str_replace($this->config->labsDir, '', $path), '/');
        $lab['filename'] = basename($path);
        $lab['modified'] = filemtime($path) ?: time();
        $lab['nodes'] = is_array($lab['node_list'] ?? null) ? count($lab['node_list']) : 0;
        $lab['networks'] = is_array($lab['network_list'] ?? null) ? count($lab['network_list']) : 0;
        $lab['owner'] = $lab['attributes']['owner'] ?? null;
        $tags = $lab['attributes']['tags'] ?? '';
        $lab['tags'] = is_string($tags) && $tags !== '' ? array_values(array_filter(explode(',', $tags))) : [];
        $lab['created_at'] = $lab['attributes']['created_at'] ?? null;
        $lab['updated_at'] = $lab['attributes']['updated_at'] ?? null;
        $lab['format'] = (string) ($lab['format'] ?? 'legacy');
        $lab['warnings'] = $this->warningsFor($lab);
        unset($lab['attributes'], $lab['extra_xml'], $lab['objects_extra'], $lab['extensions']);

        return $lab;
    }

    /**
     * Client-facing view of a stored lab: portable image references, the file
     * format and import/runtime warnings.
     *
     * @param array<string, mixed> $lab
     * @return array<string, mixed>
     */
    public function present(array $lab): array
    {
        $lab = $this->normaliseReferences($lab);
        if (is_array($lab['extensions']['compose'] ?? null)) {
            $lab['extensions']['compose'] = $this->compositionOutput($lab['extensions']['compose']);
        }
        $lab['format'] = (string) ($lab['format'] ?? 'legacy');
        $lab['warnings'] = $this->warningsFor($lab);

        return $lab;
    }

    /**
     * @param array<string, mixed> $lab
     * @return array<string, mixed>
     */
    private function write(
        string $path,
        array $lab,
        ?string $quotaOwner = null,
        ?string $quotaExcludeLabId = null,
    ): array {
        // Every persisted lab must have unambiguous engine node ids and derived
        // agent ids before any writer output or file is produced.
        NodeIdentity::assertValid((string) ($lab['id'] ?? ''), $lab);
        // Every persisted revision passes the same RAM gate before the writer
        // can cast an attribute to int. This also covers metadata-only saves,
        // duplicate/move and snapshot restores, which never normalize nodes.
        $this->validateEngineRam($lab);
        if (is_array($lab['extensions']['compose'] ?? null)) {
            $lab['extensions']['compose'] = $this->compositionOutput($lab['extensions']['compose']);
        }
        $lab = $this->normaliseReferences($lab);
        $lab['format'] = 'teralab-2';
        $xml = $this->writer->write($lab);
        // Never commit output the parser would refuse to read back. This runs
        // before tempnam(), so a rejected lab leaves no partial file behind.
        if (strlen($xml) > self::MAX_UNL_BYTES) {
            throw new HttpException(
                422,
                'Compiled lab exceeds the 10 MB .unl limit; reduce node configs or description size.'
            );
        }
        // The demo byte budget is enforced on the compiled size, before the
        // temporary file is created, so a rejected write leaves nothing behind.
        $this->demoGuard?->assertCanWriteLab($quotaOwner, strlen($xml), $quotaExcludeLabId);
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $wellFormed = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$wellFormed) {
            throw new HttpException(422, 'The compiled lab is not well-formed XML.');
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the lab directory.');
        }
        $temporary = tempnam($directory, '.lab-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary lab file.');
        }
        if (file_put_contents($temporary, $xml) === false) {
            @unlink($temporary);
            throw new RuntimeException('Cannot write the lab file.');
        }
        @chmod($temporary, 0640);
        if (!rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot move the lab file into place.');
        }

        return $lab;
    }

    private function restoreLabFile(string $path, string $contents): void
    {
        $directory = dirname($path);
        $temporary = @tempnam($directory, '.lab-restore-');
        if ($temporary !== false) {
            if (@file_put_contents($temporary, $contents) !== false && @rename($temporary, $path)) {
                @chmod($path, 0640);

                return;
            }
            @unlink($temporary);
        }
        @file_put_contents($path, $contents, LOCK_EX);
        @chmod($path, 0640);
    }

    /**
     * Lab files never contain absolute paths. Convert image/iso/kernel/initrd
     * values to portable references, resolving known store paths.
     *
     * @param array<string, mixed> $lab
     * @return array<string, mixed>
     */
    private function normaliseReferences(array $lab): array
    {
        if (!is_array($lab['node_list'] ?? null)) {
            return $lab;
        }
        foreach ($lab['node_list'] as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            // A docker node stores a container reference in `image`; a picture
            // node stores a data URI or a static /images/ path. Neither is an
            // image-store lookup, so their values must survive unchanged.
            if (in_array(($node['type'] ?? ''), ['docker', 'picture'], true)) {
                continue;
            }
            foreach (['image', 'iso', 'kernel', 'initrd'] as $key) {
                $value = $node[$key] ?? '';
                if (!is_string($value) || trim($value) === '') {
                    continue;
                }
                $node[$key] = $this->images->portableValue($value);
            }
            $lab['node_list'][$index] = $node;
        }

        return $lab;
    }

    private function targetPath(string $name, ?string $directory): string
    {
        return $this->targetAndSuffix($name, $directory)[0];
    }

    /**
     * The available path plus the numeric suffix selected while avoiding
     * filename collisions. Other callers keep using targetPath()'s path-only
     * behaviour; import additionally mirrors the suffix in its display name.
     *
     * @return array{0: string, 1: int}
     */
    private function targetAndSuffix(string $name, ?string $directory): array
    {
        $slug = $this->slug($name);
        $base = $this->config->labsDir . ($directory !== null ? '/' . trim($directory, '/') : '');
        $path = $base . '/' . $slug . '.unl';
        $suffix = 1;
        while (file_exists($path)) {
            $suffix++;
            $path = $base . '/' . $slug . '-' . $suffix . '.unl';
        }

        return [$path, $suffix];
    }

    /**
     * Append `-N` to a display name without exceeding the byte cap or cutting
     * a UTF-8 character. The result is still passed through labName().
     */
    private function suffixedName(string $name, int $suffix): string
    {
        $tail = '-' . $suffix;
        $base = mb_strcut($name, 0, LabLimits::MAX_NAME_BYTES - strlen($tail), 'UTF-8');

        return $base . $tail;
    }

    public static function labName(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            throw new HttpException(422, 'Lab name is required.');
        }
        $name = trim($value);
        if (strlen($name) > LabLimits::MAX_NAME_BYTES
            || preg_match('//u', $name) !== 1
            || preg_match('/[\/\\\\\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw new HttpException(422, 'Invalid lab name.');
        }

        return $name;
    }

    private function slug(string $name): string
    {
        $slug = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
        $slug = trim($slug, '.-');

        return $slug !== '' ? substr($slug, 0, 64) : 'lab';
    }

    private function tags(mixed $value): string
    {
        if (!is_array($value)) {
            return '';
        }
        $tags = [];
        foreach ($value as $tag) {
            if (is_string($tag) && trim($tag) !== '') {
                $tags[] = mb_strcut(trim($tag), 0, LabLimits::MAX_TAG_BYTES, 'UTF-8');
            }
        }

        return implode(',', array_slice($tags, 0, LabLimits::MAX_TAG_COUNT));
    }

    private function text(mixed $value, string $context, int $maxBytes): string
    {
        if (!is_string($value)) {
            return '';
        }
        if (strlen($value) > $maxBytes) {
            throw new HttpException(
                422,
                ucfirst($context) . ' is larger than ' . intdiv($maxBytes, 1024) . ' KiB.',
            );
        }
        if (preg_match('//u', $value) !== 1
            || preg_match(LabLimits::FORBIDDEN_TEXT_PATTERN, $value) === 1
        ) {
            throw new HttpException(422, ucfirst($context) . ' contains unsupported control characters.');
        }

        return $value;
    }

    /**
     * A bounded label, falling back to a server-generated value when absent.
     */
    private function label(mixed $value, string $fallback, string $context): string
    {
        if (!is_string($value) || trim($value) === '') {
            return mb_strcut($fallback, 0, LabLimits::MAX_NAME_BYTES, 'UTF-8');
        }
        if (strlen($value) > LabLimits::MAX_NAME_BYTES
            || preg_match('//u', $value) !== 1
            || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $value) === 1
        ) {
            throw new HttpException(422, $context . ' name is invalid.');
        }

        return $value;
    }

    /**
     * Short, control-free metadata fields (types, console modes, references).
     */
    private function field(mixed $value, string $context, int $maxBytes = LabLimits::MAX_FIELD_BYTES): string
    {
        if (!is_string($value)) {
            return '';
        }
        if (strlen($value) > $maxBytes
            || preg_match('//u', $value) !== 1
            || preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $value) === 1
        ) {
            throw new HttpException(422, $context . ' is invalid.');
        }

        return $value;
    }

    private function iconPolicy(): IconPolicy
    {
        return $this->icons ?? new IconPolicy($this->config->root);
    }

    private function picturePolicy(): PicturePolicy
    {
        return $this->pictures ?? new PicturePolicy($this->config->root);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeNodes(mixed $input): array
    {
        if (!is_array($input)) {
            throw new HttpException(422, 'nodes must be a list.');
        }
        $nodes = [];
        $seen = [];
        foreach ($input as $raw) {
            if (!is_array($raw)) {
                throw new HttpException(422, 'Each node must be an object.');
            }
            $id = isset($raw['id']) ? (string) $raw['id'] : '';
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}\z/', $id) !== 1) {
                throw new HttpException(422, 'Invalid node id.');
            }
            if (isset($seen[$id])) {
                throw new HttpException(422, 'Duplicate node id: ' . $id);
            }
            $seen[$id] = true;
            $context = 'Node "' . $id . '"';
            $type = $this->field($raw['type'] ?? 'qemu', $context . ' type', LabLimits::MAX_TYPE_BYTES);
            if ($type === '') {
                $type = 'qemu';
            }
            $name = $this->label($raw['name'] ?? $id, $id, $context);
            $template = $this->field($raw['template'] ?? '', $context . ' template', 64);
            if ($template !== '' && preg_match(LabLimits::ID_PATTERN, $template) !== 1) {
                throw new HttpException(422, $context . ' template is invalid.');
            }
            $icon = $this->iconPolicy()->validate($raw['icon'] ?? '', 'Node "' . $name . '" icon');
            $image = $this->field($raw['image'] ?? '', $context . ' image');
            if ($type === 'picture') {
                $image = $this->picturePolicy()->validate($raw['image'] ?? '', 'Node "' . $name . '" image');
            }

            $rawInterfaces = $raw['interfaces'] ?? [];
            if (!is_array($rawInterfaces)) {
                throw new HttpException(422, $context . ' interfaces must be a list.');
            }
            $interfaces = [];
            foreach ($rawInterfaces as $interface) {
                if (!is_array($interface)) {
                    continue;
                }
                $interfaces[] = [
                    'id' => (int) ($interface['id'] ?? 0),
                    'name' => $this->field(
                        $interface['name'] ?? '',
                        $context . ' interface name',
                        LabLimits::MAX_NAME_BYTES,
                    ),
                    'type' => $this->field(
                        $interface['type'] ?? 'ethernet',
                        $context . ' interface type',
                        LabLimits::MAX_TYPE_BYTES,
                    ),
                    'network_id' => $this->field(
                        $interface['network_id'] ?? '',
                        $context . ' interface network id',
                        LabLimits::MAX_FIELD_BYTES,
                    ),
                    'attributes' => $this->normalizeAttributes($interface['attributes'] ?? [], ['id', 'name', 'type', 'network_id']),
                ];
            }
            $attributes = $this->normalizeAttributes($raw['attributes'] ?? [], [
                'id', 'name', 'type', 'template', 'icon', 'image', 'iso', 'kernel', 'initrd', 'append',
                'console', 'cpu', 'ram', 'ethernet', 'nvram', 'serial', 'uuid', 'platform', 'nic',
                'machine', 'delay', 'sat', 'config', 'left', 'top',
            ]);
            foreach (QemuOptions::NODE_FIELDS as $field => $option) {
                $value = $raw[$field] ?? null;
                if (!is_string($value) || trim($value) === '') {
                    continue;
                }
                $attributes[$option] = QemuOptions::value($option, $value);
            }
            $nodes[] = [
                'id' => $id,
                'name' => $name,
                'type' => $type,
                'template' => $template,
                'icon' => $icon,
                'image' => $image,
                'iso' => $this->field($raw['iso'] ?? '', $context . ' iso'),
                'kernel' => $this->field($raw['kernel'] ?? '', $context . ' kernel'),
                'initrd' => $this->field($raw['initrd'] ?? '', $context . ' initrd'),
                'append' => $this->field($raw['append'] ?? '', $context . ' append', LabLimits::MAX_APPEND_BYTES),
                'console' => $this->field($raw['console'] ?? 'telnet', $context . ' console', LabLimits::MAX_TYPE_BYTES),
                'cpu' => max(1, (int) ($raw['cpu'] ?? 1)),
                'ram' => NodeResourcePolicy::ram($raw['ram'] ?? null, $id, $type),
                'ethernet' => count($interfaces),
                'serial' => max(0, min(8, (int) ($raw['serial'] ?? 0))),
                'uuid' => $this->field($raw['uuid'] ?? '', $context . ' uuid', 64),
                'platform' => $this->field($raw['platform'] ?? '', $context . ' platform', LabLimits::MAX_TYPE_BYTES),
                'nic' => $this->field($raw['nic'] ?? '', $context . ' nic', LabLimits::MAX_TYPE_BYTES),
                'machine' => $this->field($raw['machine'] ?? '', $context . ' machine', LabLimits::MAX_TYPE_BYTES),
                'nvram' => max(0, min(4096, (int) ($raw['nvram'] ?? 0))),
                'delay' => max(0, min(3600, (int) ($raw['delay'] ?? 0))),
                'sat' => max(-1, min(1024, (int) ($raw['sat'] ?? -1))),
                'config' => $this->text($raw['config'] ?? '', $context . ' config', LabLimits::MAX_CONFIG_BYTES),
                'left' => max(0, min(1000000, (int) ($raw['left'] ?? 0))),
                'top' => max(0, min(1000000, (int) ($raw['top'] ?? 0))),
                'interfaces' => $interfaces,
                'extra_xml' => $this->normalizeFragments($raw['extra_xml'] ?? []),
                'attributes' => $attributes,
            ];
        }

        return $nodes;
    }

    /**
     * @param array<string, array<string, mixed>> $storedById Stored definitions, used to keep an existing binding when a client omits type/uplink
     * @return list<array<string, mixed>>
     */
    private function normalizeNetworks(mixed $input, array $storedById = []): array
    {
        if (!is_array($input)) {
            throw new HttpException(422, 'networks must be a list.');
        }
        $networks = [];
        $seen = [];
        foreach ($input as $raw) {
            if (!is_array($raw)) {
                throw new HttpException(422, 'Each network must be an object.');
            }
            $id = isset($raw['id']) ? (string) $raw['id'] : '';
            if ($id === '') {
                continue;
            }
            if (preg_match(LabLimits::ID_PATTERN, $id) !== 1) {
                throw new HttpException(422, 'Invalid network id.');
            }
            if (isset($seen[$id])) {
                throw new HttpException(422, 'Duplicate network id: ' . $id);
            }
            $seen[$id] = true;
            $context = 'Network "' . $id . '"';
            $attributes = $this->normalizeAttributes($raw['attributes'] ?? [], ['id', 'name', 'type', 'uplink', 'left', 'top']);
            $networkLabel = $this->label($raw['name'] ?? ('Net-' . $id), 'Net-' . $id, $context);
            if (array_key_exists('icon', $raw) || array_key_exists('icon', $attributes)) {
                $icon = $this->iconPolicy()->validate(
                    $raw['icon'] ?? $attributes['icon'] ?? '',
                    'Network "' . $networkLabel . '" icon',
                );
                if ($icon === '') {
                    unset($attributes['icon']);
                } else {
                    $attributes['icon'] = $icon;
                }
            }
            $previous = $storedById[$id] ?? null;
            $rawType = array_key_exists('type', $raw)
                ? $raw['type']
                : ($previous['type'] ?? 'bridge');
            $type = strtolower($this->field($rawType, $context . ' type', LabLimits::MAX_TYPE_BYTES)) ?: 'bridge';
            // Preserve an existing binding when the client does not send a
            // network type at all (legacy canvas clients). An explicit retype
            // never inherits the old uplink, so retyping stays a real change.
            $uplink = '';
            if ($type === 'host') {
                $rawUplink = array_key_exists('uplink', $raw)
                    ? $raw['uplink']
                    : ($previous['uplink'] ?? '');
                $uplink = is_string($rawUplink) ? $rawUplink : '';
            } elseif (array_key_exists('uplink', $raw) && is_string($raw['uplink'])) {
                $uplink = $raw['uplink'];
            }
            $network = [
                'id' => $id,
                'name' => $networkLabel,
                'type' => $type,
                'left' => max(0, min(1000000, (int) ($raw['left'] ?? 0))),
                'top' => max(0, min(1000000, (int) ($raw['top'] ?? 0))),
                'attributes' => $attributes,
            ];
            if ($uplink !== '') {
                $network['uplink'] = $uplink;
            }
            $networks[] = $network;
        }

        return $networks;
    }

    /**
     * Preserve EVE-NG attributes the editor does not model (link styling,
     * keepalive, qemu options, …).
     *
     * @param mixed $input
     * @param list<string> $managed
     * @return array<string, string>
     */
    private function normalizeAttributes(mixed $input, array $managed): array
    {
        if (!is_array($input)) {
            return [];
        }
        $attributes = [];
        foreach ($input as $name => $value) {
            if (!is_string($name)
                || preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]{0,63}\z/', $name) !== 1
                || in_array($name, $managed, true)
                || !is_scalar($value)
            ) {
                continue;
            }
            $text = (string) $value;
            if (strlen($text) <= 255 && preg_match(LabLimits::FORBIDDEN_NAME_PATTERN, $text) !== 1) {
                $attributes[$name] = $text;
            }
        }

        return $attributes;
    }

    /**
     * @param mixed $input
     * @return list<string>
     */
    private function normalizeFragments(mixed $input): array
    {
        if (!is_array($input)) {
            return [];
        }
        $fragments = [];
        foreach ($input as $xml) {
            if (!is_string($xml) || trim($xml) === '' || strlen($xml) > 65536) {
                continue;
            }
            if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
                continue;
            }
            $fragments[] = $xml;
            if (count($fragments) >= 64) {
                break;
            }
        }

        return $fragments;
    }

    private function stringValue(mixed $value, string $key): string
    {
        if (is_array($value) && isset($value[$key]) && is_string($value[$key])) {
            return $value[$key];
        }

        return '';
    }

    /**
     * Agent timestamps are RFC3339 strings; expose them as Unix seconds.
     * Missing, malformed or legacy values are reported as unknown (null).
     */
    private function timestampValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_float($value)) {
            return $value > 0 ? (int) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value > 0 ? (int) $value : null;
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
        $timestamp = $date->getTimestamp();

        return $timestamp > 0 ? $timestamp : null;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
