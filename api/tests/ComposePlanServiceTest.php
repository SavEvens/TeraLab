<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\DeviceLoader;
use TeraLab\Api\Labs\Compose\Diagnostic;
use TeraLab\Api\Labs\Compose\NodeSpecResolver;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ResolvedPlan;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ComposePlanServiceTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private PlanService $planner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-compose-plan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['iol', 'vpcs', 'docker', 'linux'] as $id) {
            $this->template($id, (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'));
        }
        $this->planner = new PlanService(new TemplateRepository($this->config));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testFlatLabWithInlineDevicesNetworksLinksAndLayout(): void
    {
        $labYaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Lab
        metadata:
          id: enterprise-network
          name: Enterprise Network
          description: Flat lab
          author: TeraLab contributors
          tags: [v2, flat]
        layout:
          mode: grid
          spacing: 200
        topology:
          source: ./topologies/root.yaml
        YAML;
        $topologyYaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata:
          id: flat-root
          name: Flat root
        devices:
          - id: R1
            name: Core Router 1
            template: iol
            ram: 768
            ports: 2
          - id: R2
            template: vpcs
          - id: R3
            template: vpcs
        networks:
          lan-a:
            name: Branch LAN
            visibility: 0
          wan:
            type: bridge
        links:
          - endpoints:
              - device: R1
                interface: Ethernet0/0
              - device: R2
                interface: eth0
          - endpoints:
              - device: R1
                interface: e0/1
              - network: lan-a
          - endpoints:
              - device: R3
                interface: eth0
              - network: lan-a
        YAML;
        $snapshot = ProjectSnapshot::fromMap([
            'lab.yaml' => $labYaml,
            'topologies/root.yaml' => $topologyYaml,
        ]);
        $plan = $this->planner->plan($snapshot);

        self::assertTrue($plan->valid);
        self::assertSame([], $plan->diagnostics);
        self::assertSame(['nodes' => 3, 'networks' => 3, 'links' => 4], $plan->counts);
        self::assertSame('Lab', $plan->kind);
        self::assertSame('Enterprise Network', $plan->payload['name']);
        self::assertSame('Flat lab', $plan->payload['description']);
        self::assertSame('TeraLab contributors', $plan->payload['author']);
        self::assertSame(['v2', 'flat'], $plan->payload['tags']);
        self::assertSame(['R1' => '1', 'R2' => '2', 'R3' => '3'], $plan->nodeIds);

        $nodes = $plan->payload['nodes'];
        self::assertSame(['1', '2', '3'], array_column($nodes, 'id'));
        self::assertSame(['Core Router 1', 'R2', 'R3'], array_column($nodes, 'name'));
        self::assertSame(['iol', 'vpcs', 'vpcs'], array_column($nodes, 'type'));
        self::assertSame(768, $nodes[0]['ram']);
        self::assertSame(2, count($nodes[0]['interfaces']));
        self::assertSame('e0/0', $nodes[0]['interfaces'][0]['name']);
        self::assertSame('3', $nodes[0]['interfaces'][0]['network_id']);
        self::assertSame('1', $nodes[0]['interfaces'][1]['network_id']);
        self::assertSame('eth0', $nodes[1]['interfaces'][0]['name']);
        self::assertSame('3', $nodes[1]['interfaces'][0]['network_id']);
        self::assertSame('1', $nodes[2]['interfaces'][0]['network_id']);

        $networks = $plan->payload['networks'];
        self::assertSame(['1', '2', '3'], array_column($networks, 'id'));
        self::assertSame(['Branch LAN', 'wan', 'link-1'], array_column($networks, 'name'));
        self::assertSame('0', $networks[0]['attributes']['visibility']);
        self::assertSame('bridge', $networks[1]['type']);
        // Grid layout: four per row starting at 80, spacing 200.
        self::assertSame([80, 80], [$nodes[0]['left'], $nodes[0]['top']]);
        self::assertSame([480, 80], [$nodes[2]['left'], $nodes[2]['top']]);

        $composition = $plan->composition;
        self::assertSame('teralab.io/v2', $composition['api_version']);
        self::assertSame('Lab', $composition['kind']);
        self::assertSame('enterprise-network', $composition['definition_id']);
        self::assertSame('lab.yaml', $composition['source']['path']);
        self::assertSame('lab.yaml', $composition['root']);
        self::assertSame('flat-root', $composition['topology_definition_id']);
        self::assertSame(hash('sha256', $labYaml), $composition['source']['sha256']);
        self::assertSame(['R1' => '1', 'R2' => '2', 'R3' => '3'], $composition['node_ids']);
        self::assertSame([
            ['path' => 'lab.yaml', 'sha256' => hash('sha256', $labYaml)],
            ['path' => 'topologies/root.yaml', 'sha256' => hash('sha256', $topologyYaml)],
        ], $plan->manifest);
        self::assertSame('Core Router 1', $plan->instances[0]['name']);
        self::assertSame('R1', $plan->instances[0]['path']);

        $array = $plan->toArray();
        self::assertTrue($array['valid']);
        self::assertArrayHasKey('diagnostics', $array);
        self::assertArrayNotHasKey('resolved', $array);
        $withResolved = $plan->toArray(true);
        self::assertSame($nodes, $withResolved['resolved']['nodes']);
        self::assertSame(['R1' => '1', 'R2' => '2', 'R3' => '3'], $withResolved['resolved']['node_ids']);
    }

    public function testRootTopologyDocumentPlansDirectly(): void
    {
        $yaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata:
          id: flat-root
          name: Flat root topology
        devices:
          - id: PC1
            template: vpcs
          - id: SW1
            template: vpcs
            ports: 2
        networks:
          access: {}
        links:
          - endpoints:
              - device: PC1
                interface: eth0
              - network: access
          - endpoints:
              - device: SW1
                interface: eth0
              - network: access
        YAML;
        $plan = $this->planner->planYaml($yaml, 'root.yaml');
        self::assertTrue($plan->valid);
        self::assertSame('Topology', $plan->kind);
        self::assertSame('Flat root topology', $plan->payload['name']);
        self::assertSame(['nodes' => 2, 'networks' => 1, 'links' => 2], $plan->counts);
        self::assertSame(['PC1' => '1', 'SW1' => '2'], $plan->nodeIds);
        self::assertSame('1', $plan->payload['nodes'][0]['interfaces'][0]['network_id']);
        self::assertSame('1', $plan->payload['nodes'][1]['interfaces'][0]['network_id']);
    }

    public function testDirectInlineDevicePropertiesWorkWithoutNestedWrapper(): void
    {
        $yaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata:
          id: direct
        devices:
          - id: R1
            template: iol
            image: test.bin
            cpu: 2
            ram: 1024
            ports: 3
            console: vnc
            serial: 4
            nvram: 64
            delay: 5
            icon: Router.png
            iso: boot.iso
            kernel: kernel.bin
            initrd: initrd.bin
            append: quiet
            platform: pc
            nic: virtio-net-pci
            machine: q35
            uuid: 11111111-1111-1111-1111-111111111111
            sat: 2
        YAML;
        $plan = $this->planner->planYaml($yaml, 'direct.yaml');
        self::assertTrue($plan->valid);
        $node = $plan->payload['nodes'][0];
        self::assertSame('iol', $node['type']);
        self::assertSame('test.bin', $node['image']);
        self::assertSame(2, $node['cpu']);
        self::assertSame(1024, $node['ram']);
        self::assertCount(3, $node['interfaces']);
        self::assertSame('vnc', $node['console']);
        self::assertSame(4, $node['serial']);
        self::assertSame(64, $node['nvram']);
        self::assertSame(5, $node['delay']);
        self::assertSame('Router.png', $node['icon']);
        self::assertSame('boot.iso', $node['iso']);
        self::assertSame('kernel.bin', $node['kernel']);
        self::assertSame('initrd.bin', $node['initrd']);
        self::assertSame('quiet', $node['append']);
        self::assertSame('pc', $node['platform']);
        self::assertSame('virtio-net-pci', $node['nic']);
        self::assertSame('q35', $node['machine']);
        self::assertSame('11111111-1111-1111-1111-111111111111', $node['uuid']);
        self::assertSame(2, $node['sat']);
    }

    public function testDeviceLoaderStrictFlatSchemaAndMetadata(): void
    {
        $loader = new DeviceLoader(new NodeSpecResolver(new TemplateRepository($this->config)));
        $valid = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Device
        metadata:
          id: core-r1
          name: CORE-R1
          description: Core router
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
        variables:
          hostname: CORE
        YAML;
        $device = $loader->load($valid, 'devices/core-r1.yaml');
        self::assertSame('core-r1', $device['id']);
        self::assertSame('CORE-R1', $device['metadata']['name']);
        self::assertSame('R-1042', $device['metadata']['annotations']['inventory.example.com/asset-id']);
        self::assertSame('observed', $device['metadata']['provenance']['confidence']);
        self::assertSame('iol', $device['properties']['kind']);
        self::assertSame(1024, $device['properties']['ram']);
        self::assertSame(4, $device['properties']['ports']);
        self::assertSame('CORE', $device['variables']['hostname']);

        foreach ([
            "bogus: 1" => ['unknown_field', 'bogus'],
            "config: {postStart: []}" => ['unsupported_feature', 'config.postStart'],
        ] as $extra => [$code, $field]) {
            $yaml = "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: core-r1}\ntemplate: iol\n" . $extra . "\n";
            $error = $this->deviceError($loader, $yaml);
            self::assertSame($code, $error->code, $extra);
            self::assertSame('devices/core-r1.yaml', $error->sourceFile);
            self::assertSame($field, $error->fieldPath, $extra);
        }

        $withConfig = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Device
        metadata: {id: core-r1}
        template: vpcs
        config:
          startup:
            - inline: |
                hostname CORE
        YAML;
        $configured = $loader->load($withConfig, 'devices/core-r1.yaml');
        self::assertSame('inline', $configured['config']['startup'][0]['kind']);

        $spec = "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: x}\nspec:\n  template: iol\n";
        self::assertSame('unsupported_wrapper', $this->deviceError($loader, $spec)->code);
    }

    public function testStrictEnvelopeAndFieldErrors(): void
    {
        $validDevice = "template: vpcs";
        $cases = [
            'spec wrapper' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nspec: {devices: []}\n",
                'unsupported_wrapper',
                'spec',
            ],
            'unknown top-level' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nmystery: 1\ndevices:\n  - {id: A, $validDevice}\n",
                'unknown_field',
                'mystery',
            ],
            'mixed envelope' => [
                "schema: 1\napiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, $validDevice}\n",
                'mixed_envelope',
                null,
            ],
            'bad api version' => [
                "apiVersion: teralab.io/v3\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, $validDevice}\n",
                'unsupported_api_version',
                'apiVersion',
            ],
            'bad kind' => [
                "apiVersion: teralab.io/v2\nkind: Machine\nmetadata: {id: t}\ndevices:\n  - {id: A, $validDevice}\n",
                'invalid_kind',
                'kind',
            ],
            'invalid address pool cidr' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\naddress_pools: {lan: {cidr: \"10.0.0.1/24\"}}\ndevices:\n  - {id: A, $validDevice}\n",
                'invalid_cidr',
                'address_pools.lan.cidr',
            ],
            'empty topologies list rejected' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ntopologies: []\ndevices:\n  - {id: A, $validDevice}\n",
                'invalid_type',
                'topologies',
            ],
            'sourced device missing file' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: ./a.yaml}\n",
                'file_not_found',
                'devices[0].source',
            ],
            'sourced device with direct property' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, source: ./a.yaml, template: vpcs}\n",
                'invalid_device_entry',
                'devices[0].template',
            ],
            'lab inline devices rejected' => [
                "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: lab, name: L}\ndevices:\n  - {id: A, template: vpcs}\n",
                'unknown_field',
                'devices',
            ],
            'invalid device id' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A.B, $validDevice}\n",
                'invalid_identifier',
                'devices[0].id',
            ],
            'duplicate device id' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, $validDevice}\n  - {id: A, $validDevice}\n",
                'duplicate_id',
                'devices[1].id',
            ],
            'unknown device property' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, template: vpcs, bogus: 1}\n",
                'unknown_field',
                'devices[0].bogus',
            ],
            'unknown template' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, template: nope}\n",
                'unknown_template',
                'devices[0].template',
            ],
            'missing template' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A}\n",
                'missing_template',
                'devices[0].template',
            ],
            'unknown network' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nnetworks: {lan: {}}\nlinks:\n  - endpoints:\n      - {device: A, interface: e0}\n      - {network: missing}\ndevices:\n  - {id: A, $validDevice}\n",
                'unknown_reference',
                'links[0].endpoints[1].network',
            ],
            'network-network link' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nnetworks: {a: {}, b: {}}\nlinks:\n  - endpoints:\n      - {network: a}\n      - {network: b}\ndevices:\n  - {id: A, $validDevice}\n",
                'invalid_link',
                'links[0].endpoints',
            ],
            'self link' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nlinks:\n  - endpoints:\n      - {device: A, interface: e0}\n      - {device: A, interface: e1}\ndevices:\n  - {id: A, $validDevice}\n",
                'self_link',
                'links[0].endpoints',
            ],
            'bad interface' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nlinks:\n  - endpoints:\n      - {device: A, interface: foo}\n      - {device: B, interface: e0}\ndevices:\n  - {id: A, $validDevice}\n  - {id: B, $validDevice}\n",
                'invalid_interface',
                'links[0].endpoints[0].interface',
            ],
            'duplicate attachment' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nlinks:\n  - endpoints:\n      - {device: A, interface: e0}\n      - {device: B, interface: e0}\n  - endpoints:\n      - {device: A, interface: eth0}\n      - {device: B, interface: e1}\ndevices:\n  - {id: A, $validDevice}\n  - {id: B, $validDevice}\n",
                'duplicate_attachment',
                'links[1]',
            ],
            'unknown network option' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nnetworks: {lan: {bogus: 1}}\ndevices:\n  - {id: A, $validDevice}\n",
                'unknown_field',
                'networks.lan.bogus',
            ],
            'lab missing name' => [
                "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: lab}\ntopology: {source: ./missing.yaml}\n",
                'missing_field',
                'metadata.name',
            ],
            'lab missing topology source' => [
                "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: lab, name: L}\n",
                'missing_field',
                'topology',
            ],
            'topology layout rejected' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nlayout: {mode: grid}\ndevices:\n  - {id: A, $validDevice}\n",
                'unknown_field',
                'layout',
            ],
        ];
        foreach ($cases as $name => [$yaml, $code, $fieldPath]) {
            $plan = $this->planner->planYaml($yaml, 'test.yaml');
            self::assertFalse($plan->valid, $name);
            self::assertSame([], $plan->payload, $name);
            self::assertSame(['nodes' => 0, 'networks' => 0, 'links' => 0], $plan->counts, $name);
            $diagnostic = $plan->diagnostics[0] ?? null;
            self::assertInstanceOf(Diagnostic::class, $diagnostic, $name);
            self::assertSame('error', $diagnostic->severity, $name);
            self::assertSame($code, $diagnostic->code, $name);
            self::assertNotSame('', $diagnostic->message, $name);
            self::assertSame('test.yaml', $diagnostic->sourceFile, $name);
            self::assertSame($fieldPath, $diagnostic->fieldPath, $name);
            self::assertArrayHasKey('resourceId', $diagnostic->toArray(), $name);
            self::assertArrayHasKey('line', $diagnostic->toArray(), $name);
        }
    }

    public function testSyntaxDiagnosticHasStableShapeAndLine(): void
    {
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - id: A\n    template: [\n";
        $plan = $this->planner->planYaml($yaml, 'broken.yaml');
        self::assertFalse($plan->valid);
        $diagnostic = $plan->diagnostics[0];
        self::assertSame([
            'severity',
            'code',
            'message',
            'sourceFile',
            'fieldPath',
            'resourceId',
            'line',
        ], array_keys($diagnostic->toArray()));
        self::assertSame('error', $diagnostic->severity);
        self::assertSame('invalid_yaml', $diagnostic->code);
        self::assertSame('broken.yaml', $diagnostic->sourceFile);
        self::assertIsInt($diagnostic->line);
        self::assertGreaterThan(0, $diagnostic->line);
    }

    public function testNumericAnnotationKeysProduceStructuredErrors(): void
    {
        $loader = new DeviceLoader(new NodeSpecResolver(new TemplateRepository($this->config)));
        $deviceYaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Device
        metadata:
          id: core-r1
          annotations:
            123: numeric-key
        template: vpcs
        YAML;
        $error = $this->deviceError($loader, $deviceYaml);
        self::assertSame('invalid_type', $error->code);
        self::assertSame('metadata.annotations', $error->fieldPath);
        self::assertSame('devices/core-r1.yaml', $error->sourceFile);

        $plan = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: numeric-annotations}\n"
                . "devices:\n  - {id: R1, source: ./devices/core-r1.yaml}\n",
            'devices/core-r1.yaml' => $deviceYaml,
        ]), 'root.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('invalid_type', $plan->diagnostics[0]->code);
        self::assertSame('devices/core-r1.yaml', $plan->diagnostics[0]->sourceFile);
    }

    public function testDeviceDocumentCannotBePlannedAsRoot(): void
    {
        $yaml = "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: d}\ntemplate: vpcs\n";
        $plan = $this->planner->planYaml($yaml, 'device.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('unsupported_root_kind', $plan->diagnostics[0]->code);
    }

    public function testProjectSnapshotPathSafetyAndRootDiscovery(): void
    {
        foreach ([
            '../lab.yaml',
            '/etc/passwd',
            'dir\\lab.yaml',
            'http://example.com/lab.yaml',
            "dir//lab.yaml",
            "./lab.yaml",
            'dir/../lab.yaml',
        ] as $path) {
            try {
                ProjectSnapshot::fromMap([$path => 'x']);
                self::fail('expected invalid path: ' . $path);
            } catch (ComposeException $exception) {
                self::assertSame('invalid_path', $exception->diagnostic()->code, $path);
            }
        }
        try {
            ProjectSnapshot::fromMap(['a.yaml' => 1]);
            self::fail('non-string file content must be rejected');
        } catch (ComposeException $exception) {
            self::assertSame('invalid_file_content', $exception->diagnostic()->code);
        }

        $topologyYaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, template: vpcs}\n";
        $labYaml = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\ntopology:\n  source: ./topologies/root.yaml\n";
        $snapshot = ProjectSnapshot::fromMap([
            'devices/d1.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: d1}\ntemplate: vpcs\n",
            'topologies/root.yaml' => $topologyYaml,
            'lab.yaml' => $labYaml,
        ]);
        self::assertSame('lab.yaml', $snapshot->findRoot());
        $plan = $this->planner->plan($snapshot);
        self::assertTrue($plan->valid);
        self::assertSame([
            ['path' => 'lab.yaml', 'sha256' => $snapshot->sha256('lab.yaml')],
            ['path' => 'topologies/root.yaml', 'sha256' => $snapshot->sha256('topologies/root.yaml')],
        ], $plan->manifest);

        $ambiguous = ProjectSnapshot::fromMap([
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: a, name: A}\ndevices:\n  - {id: A, template: vpcs}\n",
            'b.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: b, name: B}\ndevices:\n  - {id: B, template: vpcs}\n",
        ]);
        try {
            $ambiguous->findRoot();
            self::fail('expected ambiguous root');
        } catch (ComposeException $exception) {
            self::assertSame('root_ambiguous', $exception->diagnostic()->code);
        }
        $rootRequired = ProjectSnapshot::fromMap([
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: a}\ndevices:\n  - {id: A, template: vpcs}\n",
            'b.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: b}\ndevices:\n  - {id: B, template: vpcs}\n",
        ]);
        try {
            $rootRequired->findRoot();
            self::fail('expected explicit root requirement');
        } catch (ComposeException $exception) {
            self::assertSame('root_required', $exception->diagnostic()->code);
        }
        self::assertSame('b.yaml', $rootRequired->findRoot('b.yaml'));
    }

    public function testPlanWritesNothing(): void
    {
        $before = glob($this->config->labsDir . '/*') ?: [];
        $plan = $this->planner->planYaml(
            "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: A, template: vpcs}\n",
            'dry.yaml',
        );
        self::assertTrue($plan->valid);
        self::assertSame($before, glob($this->config->labsDir . '/*') ?: []);
    }

    private function deviceError(DeviceLoader $loader, string $yaml): Diagnostic
    {
        try {
            $loader->load($yaml, 'devices/core-r1.yaml');
            self::fail('expected the device loader to reject the document');
        } catch (ComposeException $exception) {
            return $exception->diagnostic();
        }
    }

    public function testSnapshotRejectsPathPrefixCollisionsInBothInsertionOrders(): void
    {
        foreach ([['a', 'a/b'], ['a/b', 'a']] as $paths) {
            try {
                ProjectSnapshot::fromMap([$paths[0] => 'x', $paths[1] => 'y']);
                self::fail('expected path conflict for ' . implode(' / ', $paths));
            } catch (ComposeException $exception) {
                self::assertSame('path_conflict', $exception->diagnostic()->code);
            }
        }
    }

    public function testSnapshotRejectsNonAdjacentPathPrefixCollisionsInBothOrders(): void
    {
        $sets = [
            ['a', 'a-b', 'a/b'],
            ['a', 'a.yaml', 'a/b'],
        ];
        foreach ($sets as $set) {
            foreach ([$set, array_reverse($set)] as $order) {
                $files = [];
                foreach ($order as $index => $path) {
                    $files[$path] = 'value-' . $index;
                }
                try {
                    ProjectSnapshot::fromMap($files);
                    self::fail('expected non-adjacent path conflict for ' . implode(' / ', $order));
                } catch (ComposeException $exception) {
                    self::assertSame('path_conflict', $exception->diagnostic()->code);
                }
            }
        }
    }

    public function testDuplicateLabDefinitionIdsAreRejectedWhileRootAmbiguityStillApplies(): void
    {
        $lab = "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: duplicate-lab, name: Dup}\ntopology: {source: ./root.yaml}\n";
        $root = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ndevices:\n  - {id: R1, template: vpcs}\n";
        $snapshot = ProjectSnapshot::fromMap([
            'a.yaml' => $lab,
            'b.yaml' => $lab,
            'root.yaml' => $root,
        ]);
        $explicit = $this->planner->plan($snapshot, 'a.yaml');
        self::assertFalse($explicit->valid);
        self::assertSame('duplicate_id', $explicit->diagnostics[0]->code);
        self::assertStringContainsString('Lab definition id "duplicate-lab"', $explicit->diagnostics[0]->message);

        // Without an explicit root the normal ambiguity diagnostic still wins.
        $ambiguous = $this->planner->plan($snapshot);
        self::assertFalse($ambiguous->valid);
        self::assertSame('root_ambiguous', $ambiguous->diagnostics[0]->code);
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
