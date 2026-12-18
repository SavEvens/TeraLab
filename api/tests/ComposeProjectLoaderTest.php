<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ResolvedPlan;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ComposeProjectLoaderTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private PlanService $planner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-project-loader-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['iol', 'vpcs'] as $id) {
            $this->template($id, (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'));
        }
        $this->planner = new PlanService(new TemplateRepository($this->config));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testMultiFileLabTopologyDeviceOverridesAndConfigFragments(): void
    {
        $files = $this->projectFiles();
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));

        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame(['nodes' => 2, 'networks' => 2, 'links' => 2], $plan->counts);
        self::assertSame('Lab', $plan->kind);
        self::assertSame('enterprise-network', $plan->composition['definition_id']);
        self::assertSame('lab.yaml', $plan->composition['root']);
        self::assertSame('spine-template', $plan->composition['topology_definition_id']);
        self::assertSame('topologies/root.yaml', $plan->composition['topology_source']['path']);
        $manifestPaths = array_column($plan->manifest, 'path');
        self::assertSame(
            ['lab.yaml', 'topologies/root.yaml', 'devices/core-r1.yaml', 'topologies/configs/r1-site.cfg'],
            $manifestPaths,
        );

        $nodes = $plan->payload['nodes'];
        self::assertSame(['CORE-R1', 'Access Switch 1'], array_column($nodes, 'name'));
        self::assertSame([2048, 512], array_column($nodes, 'ram'));
        // Override config resolves relative to the overriding topology file.
        self::assertSame("site config\n", $nodes[0]['config']);
        self::assertSame([300, 120], [$nodes[0]['left'], $nodes[0]['top']]);
        self::assertSame('1', $plan->nodeIds['R1']);
        self::assertSame('2', $plan->nodeIds['SW1']);
        self::assertSame('devices/core-r1.yaml', $plan->instances[0]['definitionSource']);
        self::assertSame('core-r1', $plan->instances[0]['definitionId']);
        self::assertSame(
            'topologies/configs/r1-site.cfg',
            $plan->instances[0]['configFragments'][0]['path'],
        );
        self::assertSame(hash('sha256', "site config\n"), $plan->instances[0]['configFragments'][0]['sha256']);
        self::assertSame('fragment:0', $plan->instances[0]['configFragments'][0]['result']['ref']);
        self::assertArrayNotHasKey('config', $plan->instances[0]['configFragments'][0]);
    }

    public function testDeviceBaseConfigConcatenatesInlineAndSourceFragmentsWithOneNewline(): void
    {
        $files = $this->projectFiles();
        $files['topologies/root.yaml'] = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: spine-template}
        devices:
          - id: R1
            source: ../devices/core-r1.yaml
        YAML;
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $node = $plan->payload['nodes'][0];
        // Device base config: inline "hostname CORE\n" + "\n" + source "base line\n"
        self::assertSame("hostname CORE\n\nbase line\n", $node['config']);
        $fragments = $plan->instances[0]['configFragments'];
        self::assertCount(2, $fragments);
        self::assertSame('inline', $fragments[0]['kind']);
        self::assertSame('devices/base.cfg', $fragments[1]['path']);
        self::assertSame('base line' . "\n", $files['devices/base.cfg']);
        self::assertContains('devices/base.cfg', array_column($plan->manifest, 'path'));
    }

    public function testOneDeviceDefinitionCanBeReusedWithPerInstanceOverrides(): void
    {
        $files = [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata: {id: reuse, name: Reuse}
            topology:
              source: ./topologies/root.yaml
            YAML,
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: reuse-root}
            devices:
              - id: R1
                source: ../devices/router.yaml
              - id: R2
                source: ../devices/router.yaml
                overrides:
                  ram: 4096
                  console: vnc
                  config:
                    startup:
                      - inline: |
                          hostname R2
            YAML,
            'devices/router.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata: {id: router, name: ROUTER}
            template: iol
            ram: 1024
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $nodes = $plan->payload['nodes'];
        self::assertSame(['ROUTER', 'ROUTER'], array_column($nodes, 'name'));
        self::assertSame([1024, 4096], array_column($nodes, 'ram'));
        self::assertSame(['telnet', 'vnc'], array_column($nodes, 'console'));
        self::assertSame('', $nodes[0]['config']);
        self::assertSame('hostname R2', trim($nodes[1]['config']));
        // Definition file is used once in the manifest even for two instances.
        self::assertSame(1, count(array_keys(array_column($plan->manifest, 'path'), 'devices/router.yaml')));
    }

    public function testDeviceFileReuseAcrossUnrelatedTopologies(): void
    {
        $files = [
            'devices/router.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata: {id: router, name: ROUTER}
            template: vpcs
            YAML,
            'topologies/a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: topo-a}\ndevices:\n  - {id: A, source: ../devices/router.yaml}\n",
            'topologies/b.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: topo-b}\ndevices:\n  - {id: B, source: ../devices/router.yaml}\n",
        ];
        $snapshot = ProjectSnapshot::fromMap($files);
        $first = $this->planner->plan($snapshot, 'topologies/a.yaml');
        $second = $this->planner->plan($snapshot, 'topologies/b.yaml');
        self::assertTrue($first->valid, $this->diagnostics($first));
        self::assertTrue($second->valid, $this->diagnostics($second));
        self::assertSame('A', $first->instances[0]['id']);
        self::assertSame('B', $second->instances[0]['id']);
        self::assertSame('router', $first->instances[0]['definitionId']);
        self::assertSame('router', $second->instances[0]['definitionId']);
    }

    public function testLabCannotDuplicateTopologyContentAndStrictSchema(): void
    {
        $labWithDevices = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ndevices:\n  - {id: A, template: vpcs}\n";
        $plan = $this->planner->planYaml($labWithDevices, 'lab.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('unknown_field', $plan->diagnostics[0]->code);
        self::assertSame('devices', $plan->diagnostics[0]->fieldPath);

        $labWithTopologyFields = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology:\n  source: ./topo.yaml\n  devices: []\n";
        $plan = $this->planner->planYaml($labWithTopologyFields, 'lab.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('unknown_field', $plan->diagnostics[0]->code);
        self::assertSame('topology.devices', $plan->diagnostics[0]->fieldPath);

        $variables = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables: {a: b}\ndevices:\n  - {id: A, template: vpcs}\n";
        self::assertSame('unsupported_feature', $this->planner->planYaml($variables)->diagnostics[0]->code);
        $pools = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\naddress_pools: {}\ntopology: {source: ./t.yaml}\n";
        self::assertSame('unsupported_feature', $this->planner->planYaml($pools)->diagnostics[0]->code);
    }

    public function testSourceReferencesAndConfigPathsAreConfinedToSnapshot(): void
    {
        $base = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology: {source: ./topologies/root.yaml}\n",
        ];
        $cases = [
            'traversal' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: ../../outside.yaml}\n",
            'absolute' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: /etc/passwd}\n",
            'scheme' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: 'https://example.com/a.yaml'}\n",
            'backslash' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: '..\\\\device.yaml'}\n",
            'missing' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: ./missing.yaml}\n",
        ];
        foreach ($cases as $name => $topology) {
            $plan = $this->planner->plan(ProjectSnapshot::fromMap(['lab.yaml' => $base['lab.yaml'], 'topologies/root.yaml' => $topology]));
            self::assertFalse($plan->valid, $name);
            self::assertSame('error', $plan->diagnostics[0]->severity, $name);
            self::assertContains($plan->diagnostics[0]->code, ['invalid_reference', 'file_not_found'], $name);
            self::assertSame('topologies/root.yaml', $plan->diagnostics[0]->sourceFile, $name);
        }
        // Config asset traversal is rejected relative to the declaring file.
        $files = [
            'lab.yaml' => $base['lab.yaml'],
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: t}
            devices:
              - id: A
                template: vpcs
                config:
                  startup:
                    - source: ../../secret.cfg
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertFalse($plan->valid);
        self::assertSame('invalid_reference', $plan->diagnostics[0]->code);
    }

    public function testWrongKindsAndDuplicateDefinitionIds(): void
    {
        $wrongTopology = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology: {source: ./topologies/root.yaml}\n",
            'topologies/root.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: d}\ntemplate: vpcs\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($wrongTopology));
        self::assertFalse($plan->valid);
        self::assertSame('wrong_kind', $plan->diagnostics[0]->code);

        $wrongDevice = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology: {source: ./topologies/root.yaml}\n",
            'topologies/root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: ../devices/a.yaml}\n",
            'devices/a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: wrong}\ndevices:\n  - {id: X, template: vpcs}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($wrongDevice));
        self::assertFalse($plan->valid);
        self::assertSame('wrong_kind', $plan->diagnostics[0]->code);

        $duplicate = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology: {source: ./topologies/root.yaml}\n",
            'topologies/root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: ../devices/a.yaml}\n",
            'devices/a.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: same}\ntemplate: vpcs\n",
            'devices/b.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: same}\ntemplate: vpcs\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($duplicate));
        self::assertFalse($plan->valid);
        self::assertSame('duplicate_id', $plan->diagnostics[0]->code);
        self::assertSame('devices/b.yaml', $plan->diagnostics[0]->sourceFile);
    }

    public function testOverrideAllowlistAndConfigShapeErrors(): void
    {
        $files = $this->projectFiles();
        $files['topologies/root.yaml'] = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: root}
        devices:
          - id: R1
            source: ../devices/core-r1.yaml
            overrides:
              template: vpcs
        YAML;
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertSame('override_not_allowed', $plan->diagnostics[0]->code);
        self::assertSame('devices[0].overrides.template', $plan->diagnostics[0]->fieldPath);

        $files['topologies/root.yaml'] = str_replace('template: vpcs', 'bogus: 1', (string) $files['topologies/root.yaml']);
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertSame('unknown_field', $plan->diagnostics[0]->code);
        self::assertSame('devices[0].overrides.bogus', $plan->diagnostics[0]->fieldPath);

        $postStart = [
            'apiVersion' => 'teralab.io/v2',
        ];
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - id: A\n    template: vpcs\n    config:\n      postStart: []\n";
        $plan = $this->planner->planYaml($yaml);
        self::assertFalse($plan->valid);
        self::assertSame('unsupported_feature', $plan->diagnostics[0]->code);
        self::assertSame('devices[0].config.postStart', $plan->diagnostics[0]->fieldPath);
    }

    public function testConfigFragmentFinalSizeLimit(): void
    {
        $fragment = str_repeat('x', 40000);
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - id: A\n    template: vpcs\n    config:\n      startup:\n"
            . "        - inline: \"" . $fragment . "\"\n        - inline: \"" . $fragment . "\"\n";
        $plan = $this->planner->planYaml($yaml);
        self::assertFalse($plan->valid);
        self::assertSame('config_too_large', $plan->diagnostics[0]->code);
    }

    public function testProjectSnapshotRejectsArchivesInvalidUtf8AndLimits(): void
    {
        foreach ([
            ['lab.zip' => 'text'],
            ['lab.yaml' => "PK\x03\x04not really yaml"],
            ['lab.yaml' => "\x1f\x8bcompressed"],
        ] as $files) {
            try {
                ProjectSnapshot::fromMap($files);
                self::fail('archive content must be rejected');
            } catch (ComposeException $exception) {
                self::assertSame('archive_not_supported', $exception->diagnostic()->code);
            }
        }
        try {
            ProjectSnapshot::fromMap(['lab.yaml' => "\xff\xfe"]);
            self::fail('invalid UTF-8 must be rejected');
        } catch (ComposeException $exception) {
            self::assertSame('invalid_utf8', $exception->diagnostic()->code);
        }
        $tooMany = [];
        for ($i = 0; $i < 257; $i++) {
            $tooMany['f' . $i . '.txt'] = 'x';
        }
        try {
            ProjectSnapshot::fromMap($tooMany);
            self::fail('too many files must be rejected');
        } catch (ComposeException $exception) {
            self::assertSame('project_limit_exceeded', $exception->diagnostic()->code);
        }
        try {
            ProjectSnapshot::fromMap(['big.txt' => str_repeat('a', 10485761)]);
            self::fail('oversized file must be rejected');
        } catch (ComposeException $exception) {
            self::assertSame('project_limit_exceeded', $exception->diagnostic()->code);
        }
    }

    public function testRootDiscoveryScansOnlyLabHeaders(): void
    {
        $files = $this->projectFiles();
        $snapshot = ProjectSnapshot::fromMap($files);
        self::assertSame(['lab.yaml'], $snapshot->labRootCandidates());
        self::assertSame('lab.yaml', $snapshot->findRoot());

        // A root Topology project needs an explicit root: zero Lab headers is
        // not implicitly resolved.
        $topologyOnly = ProjectSnapshot::fromMap([
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: a}\ndevices:\n  - {id: A, template: vpcs}\n",
            'b.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: b}\ndevices:\n  - {id: B, template: vpcs}\n",
        ]);
        try {
            $topologyOnly->findRoot();
            self::fail('expected root_required');
        } catch (ComposeException $exception) {
            self::assertSame('root_required', $exception->diagnostic()->code);
        }
        self::assertSame('b.yaml', $topologyOnly->findRoot('b.yaml'));
    }

    /**
     * @return array<string, string>
     */
    private function projectFiles(): array
    {
        return [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata:
              id: enterprise-network
              name: Enterprise Network
            layout:
              mode: grid
            topology:
              source: ./topologies/root.yaml
            YAML,
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata:
              id: spine-template
              name: Root
            devices:
              - id: R1
                source: ../devices/core-r1.yaml
                overrides:
                  ram: 2048
                  position: {left: 300, top: 120}
                  config:
                    startup:
                      - source: ./configs/r1-site.cfg
              - id: SW1
                name: Access Switch 1
                template: vpcs
                ports: 2
            networks:
              lan-a:
                name: Branch LAN
            links:
              - endpoints:
                  - {device: R1, interface: Ethernet0/1}
                  - {device: SW1, interface: eth0}
            YAML,
            'devices/core-r1.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata:
              id: core-r1
              name: CORE-R1
              annotations:
                inventory.example.com/asset-id: R-1042
              provenance:
                source: ansible
                collectedAt: 2026-12-01T10:00:00Z
                externalId: edge-r1
                confidence: observed
            template: iol
            ram: 1024
            ports: 4
            config:
              startup:
                - inline: |
                    hostname CORE
                - source: ./base.cfg
            YAML,
            'devices/base.cfg' => "base line\n",
            'topologies/configs/r1-site.cfg' => "site config\n",
        ];
    }

    private function diagnostics(ResolvedPlan $plan): string
    {
        return implode('; ', array_map(
            static fn ($diagnostic): string => $diagnostic->code . ': ' . $diagnostic->message,
            $plan->diagnostics,
        ));
    }

    private function template(string $id, string $yaml): void
    {
        $directory = $this->config->templatesDir;
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        file_put_contents($directory . '/' . $id . '.yaml', $yaml);
    }

    private function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
