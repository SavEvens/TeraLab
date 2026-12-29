<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\ComposeException;
use TeraLab\Api\Labs\Compose\CompositionBudget;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ResolvedPlan;
use TeraLab\Api\Labs\LabLimits;
use TeraLab\Api\Labs\Compose\YamlReader;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ComposeTopologyExpansionTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private PlanService $planner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-topology-expansion-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['iol', 'vpcs'] as $id) {
            file_put_contents(
                $this->config->templatesDir . '/' . $id . '.yaml',
                (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'),
            );
        }
        $this->planner = new PlanService(new TemplateRepository($this->config));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testNestedTopologiesRepeatedInstancesVariablesLinksAndProvenance(): void
    {
        $files = [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata:
              id: nested-lab
              name: "Nested {{ lab_tag }}"
            variables:
              lab_tag: Lab
            topology:
              source: ./topologies/root.yaml
            YAML,
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata:
              id: root
              name: "Root {{ root_name }}"
            variables:
              root_name: Root
              "*.site": root-site
            topologies:
              - id: T1
                source: ./leaf.yaml
                variables:
                  domain: t1.example
                  SP1.hostname: T1-HOST
                  "*.site": t1-site
              - id: T2
                source: ./leaf.yaml
                variables:
                  domain: t2.example
                  SP1.hostname: T2-HOST
            devices:
              - id: R0
                name: "Root {{ hostname }}"
                template: vpcs
                variables:
                  hostname: R0
                  site: r0-site
            networks:
              core:
                name: "Core {{ root_name }}"
            links:
              - endpoints:
                  - {device: R0, interface: eth0}
                  - {device: T1.SP1, interface: eth0}
              - endpoints:
                  - {device: T1.SP1, interface: eth1}
                  - {device: T2.SP1, interface: eth1}
              - endpoints:
                  - {device: R0, interface: eth1}
                  - {network: core}
            YAML,
            'topologies/leaf.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata:
              id: leaf
              name: "Leaf {{ domain }}"
            variables:
              domain: leaf.example
            devices:
              - id: SP1
                source: ../devices/spine.yaml
            networks:
              lan:
                name: "LAN {{ domain }}"
            links:
              - endpoints:
                  - {device: SP1, interface: eth2}
                  - {network: lan}
            YAML,
            'devices/spine.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata:
              id: spine
              name: "SPINE-{{ hostname }}"
            template: iol
            ram: 512
            ports: 2
            variables:
              hostname: default
              site: dev-site
              subnet: 10.0.0.0/24
            config:
              startup:
                - inline: |
                    hostname {{ hostname }}
                    domain {{ domain }}
                    site {{ site }}
                    subnet {{ subnet.networkAddress() }}
            YAML,
        ];
        $snapshot = ProjectSnapshot::fromMap($files);
        $plan = $this->planner->plan($snapshot);
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame(['nodes' => 3, 'networks' => 5, 'links' => 7], $plan->counts);
        self::assertSame('Nested Lab', $plan->payload['name']);
        self::assertSame(['R0' => '1', 'T1.SP1' => '2', 'T2.SP1' => '3'], $plan->nodeIds);
        self::assertSame(
            ['Root R0', 'SPINE-T1-HOST', 'SPINE-T2-HOST'],
            array_column($plan->payload['nodes'], 'name'),
        );

        self::assertSame('Lab', $plan->variables['lab_tag']);
        self::assertSame('T1-HOST', $plan->variables['T1.SP1.hostname']);
        self::assertSame('T2-HOST', $plan->variables['T2.SP1.hostname']);
        self::assertSame('t1-site', $plan->variables['T1.SP1.site']);
        self::assertSame('root-site', $plan->variables['T2.SP1.site']);
        self::assertSame('root-site', $plan->variables['R0.site']);
        self::assertSame('t1.example', $plan->variables['T1.domain']);
        self::assertSame('t2.example', $plan->variables['T2.domain']);

        $nodes = $plan->payload['nodes'];
        self::assertSame("hostname T1-HOST\ndomain t1.example\nsite t1-site\nsubnet 10.0.0.0", $nodes[1]['config']);
        self::assertSame("hostname T2-HOST\ndomain t2.example\nsite root-site\nsubnet 10.0.0.0", $nodes[2]['config']);

        $networks = $plan->payload['networks'];
        self::assertSame(
            ['Core Root', 'link-1', 'link-2', 'LAN t1.example', 'LAN t2.example'],
            array_column($networks, 'name'),
        );
        self::assertSame('1', $nodes[0]['interfaces'][1]['network_id']);
        self::assertSame('2', $nodes[0]['interfaces'][0]['network_id']);
        self::assertSame('3', $nodes[1]['interfaces'][1]['network_id']);
        self::assertSame('4', $nodes[1]['interfaces'][2]['network_id']);
        self::assertSame('3', $nodes[2]['interfaces'][1]['network_id']);
        self::assertSame('5', $nodes[2]['interfaces'][2]['network_id']);

        $links = $plan->links;
        self::assertSame(['', '', '', 'T1', 'T2'], array_column($links, 'scope'));
        self::assertSame('T1.SP1', $links[0]['endpoints'][1]['device']);
        self::assertSame('T1.SP1', $links[1]['endpoints'][0]['device']);
        self::assertSame('T2.SP1', $links[1]['endpoints'][1]['device']);
        self::assertSame('T1.SP1', $links[3]['endpoints'][0]['device']);
        self::assertSame('T1', $links[3]['endpoints'][0]['declaredScope']);
        self::assertSame('SP1', $links[3]['originalEndpoints'][0]['device']);
        self::assertSame('4', $links[3]['flatNetworkId']);

        $instance = $plan->instances[1];
        self::assertSame('T1.SP1', $instance['path']);
        self::assertSame(['T1', 'SP1'], $instance['pathSegments']);
        self::assertSame('T1', $instance['topologyPath']);
        self::assertSame('spine', $instance['definitionId']);
        self::assertSame('devices/spine.yaml', $instance['definitionSource']);
        self::assertSame(512, $instance['properties']['ram']);
        self::assertSame('2', $instance['storedNodeId']);

        $tree = $plan->instanceTree;
        self::assertSame('', $tree['path']);
        self::assertSame('root', $tree['definitionId']);
        self::assertSame('Root Root', $tree['metadata']['name']);
        self::assertCount(2, $tree['children']);
        self::assertSame('T1', $tree['children'][0]['path']);
        self::assertSame('Leaf t1.example', $tree['children'][0]['metadata']['name']);
        self::assertSame('topologies/leaf.yaml', $tree['children'][0]['sourceFile']);
        self::assertSame('T1.SP1', $tree['children'][0]['devices'][0]['path']);
        self::assertSame('4', $tree['children'][0]['networks'][0]['flatNetworkId']);
        self::assertSame('Leaf t2.example', $tree['children'][1]['metadata']['name']);
        self::assertSame($tree, $plan->toArray(true)['resolved']['instance_tree']);

        // Re-planning the same immutable snapshot yields identical results,
        // proving shared definition cache entries are never mutated.
        $again = $this->planner->plan($snapshot);
        self::assertTrue($again->valid, $this->diagnostics($again));
        self::assertSame($plan->nodeIds, $again->nodeIds);
        self::assertSame($plan->variables, $again->variables);
        self::assertSame($plan->payload, $again->payload);
    }

    public function testOuterAuthoritiesBeatInnerAndInstanceVariablesTargetChildScope(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: outer-root}
            variables:
              "*.site": root-site
              T2.SP1.hostname: ROOT-T2
            topologies:
              - id: T1
                source: ./leaf.yaml
                variables:
                  domain: t1.example
                  SP1.hostname: INSTANCE-T1
                  "*.site": t1-site
              - id: T2
                source: ./leaf.yaml
                variables:
                  domain: t2.example
            YAML,
            'leaf.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: leaf}
            variables:
              domain: leaf.example
              SP1.hostname: LEAF-DEFAULT
            devices:
              - id: SP1
                template: vpcs
                variables: {hostname: default-host, site: dev-site}
            YAML,
        ];
        // Outer Lab authority beats the root topology and instance blocks.
        $files['lab.yaml'] = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Lab
        metadata: {id: outer-lab, name: Outer Lab}
        variables:
          "*.site": lab-site
          T1.SP1.hostname: LAB-T1
        topology:
          source: ./root.yaml
        YAML;
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'lab.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame('LAB-T1', $plan->variables['T1.SP1.hostname']);
        self::assertSame('ROOT-T2', $plan->variables['T2.SP1.hostname']);
        self::assertSame('lab-site', $plan->variables['T1.SP1.site']);
        self::assertSame('lab-site', $plan->variables['T2.SP1.site']);
        self::assertSame('t1.example', $plan->variables['T1.domain']);
        self::assertSame('t2.example', $plan->variables['T2.domain']);
    }

    public function testCrossTopologyLinksAtMultipleDepthsAndNetworkOrder(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: root}
            topologies:
              - id: mid
                source: ./mid.yaml
                variables:
                  sub.D1.hostname: MID-HOST
            devices:
              - id: R0
                template: vpcs
                ports: 1
            links:
              - endpoints:
                  - "R0:eth0"
                  - "mid.sub.D1:Ethernet0/0"
            YAML,
            'mid.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: mid}
            topologies:
              - id: sub
                source: ./sub.yaml
            networks:
              shared: {name: Shared}
            links:
              - endpoints:
                  - {device: sub.D1, interface: eth1}
                  - {network: shared}
            YAML,
            'sub.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: sub}
            devices:
              - id: D1
                name: "Dist {{ hostname }}"
                template: vpcs
                ports: 1
                variables:
                  hostname: default-host
            networks:
              local: {name: Local}
            links:
              - endpoints:
                  - "D1:eth2"
                  - {network: local}
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame(['R0' => '1', 'mid.sub.D1' => '2'], $plan->nodeIds);
        self::assertSame(['link-1', 'Shared', 'Local'], array_column($plan->payload['networks'], 'name'));
        $nodes = $plan->payload['nodes'];
        self::assertSame(['1', '2', '3'], array_map(
            static fn (array $interface): string => $interface['network_id'],
            $nodes[1]['interfaces'],
        ));
        self::assertSame('MID-HOST', $plan->variables['mid.sub.D1.hostname']);
        self::assertSame('Dist MID-HOST', $plan->payload['nodes'][1]['name']);
        self::assertSame(['', 'mid', 'mid.sub'], array_column($plan->links, 'scope'));
        self::assertSame('mid.sub.D1', $plan->links[0]['endpoints'][1]['device']);
        self::assertSame('mid.sub.D1', $plan->links[1]['endpoints'][0]['device']);
        self::assertSame('sub.D1', $plan->links[1]['originalEndpoints'][0]['device']);
        self::assertSame('mid.sub.D1', $plan->links[2]['endpoints'][0]['device']);
    }

    public function testNestedConfigPathsResolveRelativeToDeclaringFiles(): void
    {
        $leafWithOverride = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: cfg-leaf}
        devices:
          - id: SP1
            source: ../devices/node.yaml
            overrides:
              config:
                startup:
                  - source: ./configs/leaf.cfg
        YAML;
        $leafBase = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: cfg-leaf}
        devices:
          - id: SP1
            source: ../devices/node.yaml
        YAML;
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: cfg-root}
            topologies:
              - id: T1
                source: ./topologies/leaf.yaml
                variables:
                  SP1.hostname: T1-NODE
              - id: T2
                source: ./topologies/leaf.yaml
                variables:
                  SP1.hostname: T2-NODE
            YAML,
            'topologies/leaf.yaml' => $leafWithOverride,
            'devices/node.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata: {id: cfg-node}
            template: vpcs
            variables:
              hostname: default
            config:
              startup:
                - source: ./configs/base.cfg
            YAML,
            'devices/configs/base.cfg' => "base {{ hostname }}\n",
            'topologies/configs/leaf.cfg' => "leaf {{ hostname }}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame("leaf T1-NODE\n", $plan->payload['nodes'][0]['config']);
        self::assertSame("leaf T2-NODE\n", $plan->payload['nodes'][1]['config']);
        self::assertSame('topologies/configs/leaf.cfg', $plan->instances[0]['configFragments'][0]['path']);

        // Without the override, the Device definition's config resolves relative
        // to the Device file.
        $files['topologies/leaf.yaml'] = $leafBase;
        $basePlan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($basePlan->valid, $this->diagnostics($basePlan));
        self::assertSame("base T1-NODE\n", $basePlan->payload['nodes'][0]['config']);
        self::assertSame('devices/configs/base.cfg', $basePlan->instances[0]['configFragments'][0]['path']);
    }

    public function testTopologyExpansionErrorsCyclesWrongKindsMissingAndDuplicateIds(): void
    {
        $cycleFiles = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n  - {id: A, source: ./a.yaml}\n",
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: a}\ntopologies:\n  - {id: ROOT, source: ./root.yaml}\n",
        ];
        $cycle = $this->planner->plan(ProjectSnapshot::fromMap($cycleFiles), 'root.yaml');
        self::assertFalse($cycle->valid);
        self::assertSame('topology_cycle', $cycle->diagnostics[0]->code);
        self::assertStringContainsString('root.yaml → a.yaml → root.yaml', $cycle->diagnostics[0]->message);
        self::assertSame('a.yaml', $cycle->diagnostics[0]->sourceFile);
        self::assertSame('topologies[0].source', $cycle->diagnostics[0]->fieldPath);

        $traversal = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n  - {id: A, source: ../outside.yaml}\n",
        ]), 'root.yaml');
        self::assertFalse($traversal->valid);
        self::assertSame('invalid_reference', $traversal->diagnostics[0]->code);
        self::assertSame('topologies[0].source', $traversal->diagnostics[0]->fieldPath);

        $wrongKindFiles = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n  - {id: A, source: ./device.yaml}\n",
            'device.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: d}\ntemplate: vpcs\n",
        ];
        $wrongKind = $this->planner->plan(ProjectSnapshot::fromMap($wrongKindFiles), 'root.yaml');
        self::assertFalse($wrongKind->valid);
        self::assertSame('wrong_kind', $wrongKind->diagnostics[0]->code);
        self::assertSame('root.yaml', $wrongKind->diagnostics[0]->sourceFile);
        self::assertSame('topologies[0].source', $wrongKind->diagnostics[0]->fieldPath);

        $missingFiles = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n  - {id: A, source: ./missing.yaml}\n",
        ];
        $missing = $this->planner->plan(ProjectSnapshot::fromMap($missingFiles), 'root.yaml');
        self::assertFalse($missing->valid);
        self::assertSame('file_not_found', $missing->diagnostics[0]->code);
        self::assertSame('topologies[0].source', $missing->diagnostics[0]->fieldPath);

        $duplicateInstance = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n"
                . "  - {id: A, source: ./a.yaml}\n  - {id: A, source: ./a.yaml}\n",
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: a}\ndevices:\n  - {id: D, template: vpcs}\n",
        ];
        $dup = $this->planner->plan(ProjectSnapshot::fromMap($duplicateInstance), 'root.yaml');
        self::assertFalse($dup->valid);
        self::assertSame('duplicate_id', $dup->diagnostics[0]->code);
        self::assertSame('topologies[1].id', $dup->diagnostics[0]->fieldPath);

        $collideDevice = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n"
                . "  - {id: X, source: ./a.yaml}\ndevices:\n  - {id: X, template: vpcs}\n",
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: a}\ndevices:\n  - {id: D, template: vpcs}\n",
        ];
        $collision = $this->planner->plan(ProjectSnapshot::fromMap($collideDevice), 'root.yaml');
        self::assertFalse($collision->valid);
        self::assertSame('duplicate_id', $collision->diagnostics[0]->code);

        $collideVariable = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\nvariables:\n  X: bad\n"
                . "topologies:\n  - {id: X, source: ./a.yaml}\n",
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: a}\ndevices:\n  - {id: D, template: vpcs}\n",
        ];
        $varCollision = $this->planner->plan(ProjectSnapshot::fromMap($collideVariable), 'root.yaml');
        self::assertFalse($varCollision->valid);
        self::assertSame('namespace_collision', $varCollision->diagnostics[0]->code);
        self::assertStringContainsString('Topology', $varCollision->diagnostics[0]->message);

        $duplicateDefs = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ntopologies:\n"
                . "  - {id: A, source: ./a.yaml}\n  - {id: B, source: ./b.yaml}\n",
            'a.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: same}\ndevices:\n  - {id: D, template: vpcs}\n",
            'b.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: same}\ndevices:\n  - {id: D, template: vpcs}\n",
        ];
        $dupDef = $this->planner->plan(ProjectSnapshot::fromMap($duplicateDefs), 'root.yaml');
        self::assertFalse($dupDef->valid);
        self::assertSame('duplicate_id', $dupDef->diagnostics[0]->code);
        self::assertSame('b.yaml', $dupDef->diagnostics[0]->sourceFile);

        foreach ([
            'address_pools' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\naddress_pools: [bad]\ndevices:\n  - {id: D, template: vpcs}\n",
                'invalid_type',
                'address_pools',
            ],
            'address_allocations' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\naddress_allocations: [bad]\ndevices:\n  - {id: D, template: vpcs}\n",
                'invalid_type',
                'address_allocations',
            ],
            'address_assignments' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n"
                    . "  - {id: D, template: vpcs}\ntopologies:\n  - {id: C, source: ./c.yaml, address_assignments: {\"*\": 10.0.0.0/24}}\n",
                'invalid_selector',
                'topologies[0].address_assignments.*',
            ],
        ] as $field => [$yaml, $code, $fieldPath]) {
            $files = ['root.yaml' => $yaml];
            if ($field === 'address_assignments') {
                $files['c.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: c}\ndevices:\n  - {id: X, template: vpcs}\n";
            }
            $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
            self::assertFalse($plan->valid, $field);
            self::assertSame($code, $plan->diagnostics[0]->code, $field);
            self::assertSame($fieldPath, $plan->diagnostics[0]->fieldPath, $field);
        }
    }

    public function testLinkErrorsRejectParentChildNetworkUpwardSiblingAndSpellingConflicts(): void
    {
        $leaf = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: leaf}\ndevices:\n  - {id: SP1, template: vpcs}\n";
        $rootWithChild = static fn (string $links): string => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\n"
            . "topologies:\n  - {id: T1, source: ./leaf.yaml}\n  - {id: T2, source: ./leaf.yaml}\n"
            . "devices:\n  - {id: R0, template: vpcs}\n" . $links;
        // Upward reference from a child to the parent's device.
        $upLeaf = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: leaf}\ndevices:\n"
            . "  - {id: SP1, template: vpcs}\nlinks:\n  - endpoints:\n      - {device: SP1, interface: eth0}\n"
            . "      - {device: R0, interface: eth0}\n";
        $up = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $rootWithChild(''),
            'leaf.yaml' => $upLeaf,
        ]), 'root.yaml');
        self::assertFalse($up->valid);
        self::assertSame('unknown_reference', $up->diagnostics[0]->code);
        // Sibling reference is not visible from another instance's scope.
        $siblingLeaf = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: leaf}\ndevices:\n"
            . "  - {id: SP1, template: vpcs}\nlinks:\n  - endpoints:\n      - {device: SP1, interface: eth0}\n"
            . "      - {device: T2.SP1, interface: eth0}\n";
        $sibling = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $rootWithChild(''),
            'leaf.yaml' => $siblingLeaf,
        ]), 'root.yaml');
        self::assertFalse($sibling->valid);
        self::assertSame('unknown_reference', $sibling->diagnostics[0]->code);

        // Parent cannot attach a child-declared network.
        $childNetwork = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: leaf}\ndevices:\n"
            . "  - {id: SP1, template: vpcs}\nnetworks:\n  lan: {}\n";
        $networkLink = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\n"
            . "topologies:\n  - {id: T1, source: ./leaf.yaml}\nlinks:\n  - endpoints:\n"
            . "      - {device: T1.SP1, interface: eth0}\n      - {network: T1.lan}\n";
        $badNetwork = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $networkLink,
            'leaf.yaml' => $childNetwork,
        ]), 'root.yaml');
        self::assertFalse($badNetwork->valid);
        self::assertSame('invalid_link_endpoint', $badNetwork->diagnostics[0]->code);

        // Interface conflict through different spellings, including across the
        // parent and child topology scopes.
        $rootSpelling = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: root}\ndevices:\n"
            . "  - {id: A, template: iol, ports: 4}\n  - {id: B, template: iol, ports: 4}\nlinks:\n"
            . "  - endpoints:\n      - {device: A, interface: Ethernet0/0}\n      - {device: B, interface: eth0}\n"
            . "  - endpoints:\n      - {device: A, interface: e0}\n      - {device: B, interface: \"0\"}\n";
        $spelling = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $rootSpelling]), 'root.yaml');
        self::assertFalse($spelling->valid);
        self::assertSame('duplicate_attachment', $spelling->diagnostics[0]->code);
        self::assertSame('links[1]', $spelling->diagnostics[0]->fieldPath);

        $leafConflict = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: leaf}
        devices:
          - {id: SP1, template: iol, ports: 2}
        networks:
          lan: {}
        links:
          - endpoints:
              - {device: SP1, interface: e0}
              - {network: lan}
        YAML;
        $rootLink = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: root}
        topologies:
          - {id: T1, source: ./leaf.yaml}
        devices:
          - {id: R0, template: vpcs}
        links:
          - endpoints:
              - {device: R0, interface: eth0}
              - {device: T1.SP1, interface: Ethernet0/0}
        YAML;
        $conflict = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $rootLink,
            'leaf.yaml' => $leafConflict,
        ]), 'root.yaml');
        self::assertFalse($conflict->valid);
        self::assertSame('duplicate_attachment', $conflict->diagnostics[0]->code);
        self::assertSame('leaf.yaml', $conflict->diagnostics[0]->sourceFile);
        self::assertSame('links[0]', $conflict->diagnostics[0]->fieldPath);
    }

    public function testNestingDepthSixteenBoundary(): void
    {
        $files = [];
        for ($i = 0; $i <= 16; $i++) {
            if ($i === 16) {
                $files['t' . $i . '.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t" . $i
                    . "}\ndevices:\n  - {id: D, template: vpcs}\n";
            } else {
                $files['t' . $i . '.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t" . $i
                    . "}\ntopologies:\n  - {id: L" . ($i + 1) . ", source: ./t" . ($i + 1) . ".yaml}\n";
            }
        }
        $valid = $this->planner->plan(ProjectSnapshot::fromMap($files), 't0.yaml');
        self::assertTrue($valid->valid, $this->diagnostics($valid));
        $expectedPath = implode('.', array_merge(
            array_map(static fn (int $n): string => 'L' . $n, range(1, 16)),
            ['D'],
        ));
        self::assertSame([$expectedPath], array_keys($valid->nodeIds));

        $files['t16.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t16}\ndevices:\n"
            . "  - {id: D, template: vpcs}\ntopologies:\n  - {id: L17, source: ./t17.yaml}\n";
        $files['t17.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t17}\ndevices:\n"
            . "  - {id: D, template: vpcs}\n";
        $invalid = $this->planner->plan(ProjectSnapshot::fromMap($files), 't0.yaml');
        self::assertFalse($invalid->valid);
        self::assertSame('nesting_limit', $invalid->diagnostics[0]->code);
        self::assertStringContainsString('t17.yaml', $invalid->diagnostics[0]->message);
        self::assertSame('t16.yaml', $invalid->diagnostics[0]->sourceFile);
        self::assertSame('topologies[0].source', $invalid->diagnostics[0]->fieldPath);
    }

    public function testSlottedAliasIsPreservedNormalizedAndWarned(): void
    {
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: alias-port}\n"
            . "devices:\n  - {id: A, template: iol}\n  - {id: B, template: iol}\n"
            . "links:\n  - endpoints:\n"
            . "      - {device: A, interface: e0/4}\n"
            . "      - {device: B, interface: e0/0}\n";
        $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $interfaces = $plan->payload['nodes'][0]['interfaces'];
        self::assertCount(5, $interfaces);
        self::assertSame('e1/0', $interfaces[4]['name']);
        self::assertSame('1', $interfaces[4]['network_id']);
        $warnings = array_values(array_filter(
            $plan->diagnostics,
            static fn ($diagnostic): bool => $diagnostic->severity === 'warning',
        ));
        self::assertNotEmpty($warnings);
        self::assertSame('interface_normalized', $warnings[0]->code);
        self::assertStringContainsString('e0/4', $warnings[0]->message);
        self::assertStringContainsString('e1/0', $warnings[0]->message);
        self::assertSame('root.yaml', $warnings[0]->sourceFile);
        self::assertSame('links[0].endpoints[0].interface', $warnings[0]->fieldPath);

        foreach (['e64/0', 'e63/4', 'e255/255'] as $interface) {
            $invalidYaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: bad-port}\n"
                . "devices:\n  - {id: A, template: iol}\n  - {id: B, template: iol}\n"
                . "links:\n  - endpoints:\n"
                . "      - {device: A, interface: \"" . $interface . "\"}\n"
                . "      - {device: B, interface: e0/0}\n";
            $invalid = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $invalidYaml]), 'root.yaml');
            self::assertFalse($invalid->valid, $interface);
            self::assertSame('invalid_interface', $invalid->diagnostics[0]->code, $interface);
            self::assertStringContainsString('cannot be parsed', $invalid->diagnostics[0]->message, $interface);
        }
    }

    public function testAliasAndCanonicalSpellingForSamePhysicalPortAreRejectedAsDuplicate(): void
    {
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: duplicate-port}\n"
            . "devices:\n  - {id: A, template: iol}\n  - {id: B, template: iol}\n  - {id: C, template: iol}\n"
            . "links:\n  - endpoints:\n"
            . "      - {device: A, interface: e0/4}\n"
            . "      - {device: B, interface: e0/0}\n"
            . "  - endpoints:\n"
            . "      - {device: A, interface: e1/0}\n"
            . "      - {device: C, interface: e0/0}\n";
        $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('duplicate_attachment', $plan->diagnostics[0]->code);
        self::assertStringContainsString('linked more than once', $plan->diagnostics[0]->message);
    }

    public function testNumericOnlyProjectPathsRoundTripThroughSnapshotAndPlan(): void
    {
        $files = [
            '123' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: numeric-path}\n"
                . "devices:\n  - id: D\n    template: vpcs\n    config:\n      startup:\n"
                . "        - source: ./456\n",
            '456' => "hostname numeric\n",
        ];
        $snapshot = ProjectSnapshot::fromMap($files, '123');
        self::assertSame(['123', '456'], $snapshot->paths());
        self::assertSame('123', $snapshot->findRoot());
        $manifest = $snapshot->manifest();
        self::assertSame(['123', '456'], array_column($manifest, 'path'));
        self::assertSame("hostname numeric\n", $snapshot->content('456'));

        $plan = $this->planner->plan($snapshot, '123');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertStringContainsString('hostname numeric', (string) $plan->payload['nodes'][0]['config']);
        self::assertContains('123', array_column($plan->manifest, 'path'));
        self::assertContains('456', array_column($plan->manifest, 'path'));
    }

    public function testCompositionBudgetCountsAddressOverlapChecks(): void
    {
        $budget = new CompositionBudget(PHP_INT_MAX, 2);
        $budget->addAddressOverlapCheck();
        $budget->addAddressOverlapCheck();
        try {
            $budget->addAddressOverlapCheck();
            self::fail('third overlap check must exceed a two-check budget');
        } catch (ComposeException $exception) {
            self::assertSame('budget_exceeded', $exception->diagnostic()->code);
        }
    }

    public function testExpansionBudgetRejectsExponentialTreeBeforeMaterialization(): void
    {
        $files = [];
        for ($i = 0; $i <= 15; $i++) {
            $files['f' . $i . '.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: f" . $i
                . "}\ntopologies:\n  - {id: A, source: ./f" . ($i + 1) . ".yaml}\n"
                . "  - {id: B, source: ./f" . ($i + 1) . ".yaml}\n";
        }
        $files['f16.yaml'] = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: f16}\ndevices:\n"
            . "  - {id: D, template: vpcs}\n";
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'f0.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('budget_exceeded', $plan->diagnostics[0]->code);
        self::assertStringContainsString('budget', strtolower($plan->diagnostics[0]->message));
    }

    public function testInterfaceVariableAndConfigBudgets(): void
    {
        $maxInterfaces = LabLimits::maxGeneratedInterfaces(YamlReader::MAX_YAML_BYTES);
        $interfaceYaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: huge}\ndevices:\n"
            . "  - {id: D, template: vpcs, ports: " . ($maxInterfaces + 1) . "}\n";
        $interfacePlan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $interfaceYaml]), 'root.yaml');
        self::assertFalse($interfacePlan->valid);
        self::assertSame('interface_limit', $interfacePlan->diagnostics[0]->code);

        $references = str_repeat('{{ x }}', intdiv(CompositionBudget::MAX_VARIABLE_OPERATIONS, 2) + 1);
        $variableYaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: vars}\nvariables:\n  x: h\n"
            . "devices:\n  - id: A\n    template: vpcs\n    config:\n      startup:\n        - inline: |\n"
            . '            ' . $references . "\n"
            . "  - id: B\n    template: vpcs\n    config:\n      startup:\n        - inline: |\n"
            . '            ' . $references . "\n";
        $variablePlan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $variableYaml]), 'root.yaml');
        self::assertFalse($variablePlan->valid);
        self::assertSame('budget_exceeded', $variablePlan->diagnostics[0]->code);

        $configText = str_repeat('c', LabLimits::MAX_CONFIG_BYTES);
        $deviceCount = intdiv(CompositionBudget::MAX_RENDERED_CONFIG_BYTES, LabLimits::MAX_CONFIG_BYTES) + 1;
        $devices = '';
        for ($i = 0; $i < $deviceCount; $i++) {
            $devices .= "  - id: D" . $i . "\n    template: vpcs\n    config:\n      startup:\n"
                . "        - source: ./big.cfg\n";
        }
        $configYaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: cfgs}\ndevices:\n" . $devices;
        $configPlan = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $configYaml,
            'big.cfg' => $configText,
        ]), 'root.yaml');
        self::assertFalse($configPlan->valid);
        self::assertSame('budget_exceeded', $configPlan->diagnostics[0]->code);
    }

    public function testNestedStableNodeIdsAcrossReorderInsertionAndRemoval(): void
    {
        $leaf = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: leaf}\ndevices:\n  - {id: R1, template: vpcs}\n";
        $makeRoot = static function (array $instances): string {
            $lines = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: stable}\ntopologies:\n";
            foreach ($instances as $id) {
                $lines .= '  - {id: ' . $id . ', source: ./leaf.yaml}' . "\n";
            }
            return $lines;
        };
        $firstFiles = ['root.yaml' => $makeRoot(['A', 'B']), 'leaf.yaml' => $leaf];
        $first = $this->planner->plan(ProjectSnapshot::fromMap($firstFiles), 'root.yaml');
        self::assertTrue($first->valid, $this->diagnostics($first));
        self::assertSame(['A.R1' => '1', 'B.R1' => '2'], $first->nodeIds);

        // Reorder B/A, insert C; surviving logical paths keep stored IDs and
        // the new instance receives the next unused numeric ID.
        $secondFiles = ['root.yaml' => $makeRoot(['B', 'A', 'C']), 'leaf.yaml' => $leaf];
        $second = $this->planner->plan(
            ProjectSnapshot::fromMap($secondFiles),
            'root.yaml',
            $first->nodeIds,
            true,
        );
        self::assertTrue($second->valid, $this->diagnostics($second));
        self::assertSame(['B.R1' => '2', 'A.R1' => '1', 'C.R1' => '3'], $second->nodeIds);

        // Removing A must not immediately reuse its stored ID for a new device.
        $thirdFiles = ['root.yaml' => $makeRoot(['B', 'C', 'D']), 'leaf.yaml' => $leaf];
        $third = $this->planner->plan(
            ProjectSnapshot::fromMap($thirdFiles),
            'root.yaml',
            $second->nodeIds,
            true,
        );
        self::assertTrue($third->valid, $this->diagnostics($third));
        self::assertSame(['B.R1' => '2', 'C.R1' => '3', 'D.R1' => '4'], $third->nodeIds);
    }

    private function diagnostics(ResolvedPlan $plan): string
    {
        return implode('; ', array_map(
            static fn ($diagnostic): string => $diagnostic->code . ': ' . $diagnostic->message,
            $plan->diagnostics,
        ));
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
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
