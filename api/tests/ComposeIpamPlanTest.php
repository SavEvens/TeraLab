<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\AllocationLock;
use TeraLab\Api\Labs\Compose\CidrValue;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ResolvedPlan;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ComposeIpamPlanTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private PlanService $planner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-ipam-plan-' . bin2hex(random_bytes(6));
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

    public function testRepeatedInstancesReceiveUniqueDeterministicBlocksAndDerivedConfigs(): void
    {
        $files = $this->instancePoolFiles(range(1, 10));
        $snapshot = ProjectSnapshot::fromMap($files);
        $plan = $this->planner->plan($snapshot, 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertCount(10, $plan->allocations);
        $expected = [];
        for ($i = 0; $i < 10; $i++) {
            $id = sprintf('T%02d', $i + 1);
            $expected[$id . '.transit'] = '10.10.0.' . ($i * 16) . '/28';
        }
        $byIdentity = $this->allocationsByIdentity($plan);
        self::assertSame($expected, array_map(
            static fn (array $allocation): string => $allocation['cidr'],
            $byIdentity,
        ));
        foreach ($plan->allocations as $allocation) {
            self::assertTrue($allocation['new']);
            self::assertFalse($allocation['retained']);
            self::assertFalse($allocation['changed']);
            self::assertFalse($allocation['explicit']);
            self::assertFalse($allocation['lock']);
            self::assertTrue($allocation['allocated']);
            self::assertSame('new', $allocation['status']);
            self::assertSame('lan', $allocation['pool_name']);
            self::assertSame([], $allocation['pool_scope_segments']);
        }
        self::assertSame('10.10.0.1', $plan->variables['T01.transit'] === '10.10.0.0/28' ? '10.10.0.1' : 'bad');
        $nodes = $plan->payload['nodes'];
        self::assertSame('D-10.10.0.0', $nodes[0]['name']);
        self::assertSame('host 10.10.0.1 net 10.10.0.0 p 28', $nodes[0]['config']);
        self::assertSame('D-10.10.0.144', $nodes[9]['name']);
        self::assertSame('host 10.10.0.145 net 10.10.0.144 p 28', $nodes[9]['config']);
        self::assertCount(10, $plan->composition['allocations']);
        self::assertSame(['path' => 'teralab.lock.yaml', 'records' => $plan->composition['allocations']], [
            'path' => $plan->lock['path'],
            'records' => $plan->lock['records'],
        ]);
        self::assertSame(hash('sha256', (string) $plan->lock['content']), $plan->lock['sha256']);
        self::assertSame($plan->composition['allocations'], AllocationLock::parse((string) $plan->lock['content'], 'teralab.lock.yaml'));
        self::assertSame($plan->lock, $plan->toArray()['lock']);
        self::assertSame($plan->lock, $plan->toArray(true)['resolved']['lock']);

        $again = $this->planner->plan($snapshot, 'root.yaml');
        self::assertTrue($again->valid, $this->diagnostics($again));
        self::assertSame($plan->allocations, $again->allocations);
        self::assertSame($plan->lock, $again->lock);

        // Adding an eleventh instance preserves the first ten.
        $eleventh = $this->planner->plan(
            ProjectSnapshot::fromMap($this->instancePoolFiles(range(1, 11))),
            'root.yaml',
            null,
            false,
            $plan->composition['allocations'],
        );
        self::assertTrue($eleventh->valid, $this->diagnostics($eleventh));
        $byIdentity = $this->allocationsByIdentity($eleventh);
        for ($i = 0; $i < 10; $i++) {
            $id = sprintf('T%02d', $i + 1);
            $allocation = $byIdentity[$id . '.transit'];
            self::assertSame('10.10.0.' . ($i * 16) . '/28', $allocation['cidr']);
            self::assertTrue($allocation['retained']);
            self::assertFalse($allocation['new']);
            self::assertFalse($allocation['changed']);
            self::assertSame('retained', $allocation['status']);
        }
        self::assertSame('10.10.0.160/28', $byIdentity['T11.transit']['cidr']);
        self::assertTrue($byIdentity['T11.transit']['new']);
    }

    public function testLedgerReconcilesReorderRemovalInsertionAndPrefixChange(): void
    {
        $files = $this->instancePoolFiles(['A', 'B', 'C'], '10.20.0.0/24');
        $first = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($first->valid, $this->diagnostics($first));
        self::assertSame(['10.20.0.0/28', '10.20.0.16/28', '10.20.0.32/28'], array_column($first->allocations, 'cidr'));

        $reordered = $this->planner->plan(
            ProjectSnapshot::fromMap($this->instancePoolFiles(['C', 'A', 'D', 'B'], '10.20.0.0/24')),
            'root.yaml',
            null,
            false,
            $first->composition['allocations'],
        );
        self::assertTrue($reordered->valid, $this->diagnostics($reordered));
        $byIdentity = $this->allocationsByIdentity($reordered);
        self::assertSame('10.20.0.0/28', $byIdentity['A.transit']['cidr']);
        self::assertSame('10.20.0.16/28', $byIdentity['B.transit']['cidr']);
        self::assertSame('10.20.0.32/28', $byIdentity['C.transit']['cidr']);
        self::assertSame('10.20.0.48/28', $byIdentity['D.transit']['cidr']);
        self::assertTrue($byIdentity['A.transit']['retained']);
        self::assertTrue($byIdentity['D.transit']['new']);

        // Removed B's range stays unavailable for this apply; the new ledger
        // releases it only after the successful apply.
        $removed = $this->planner->plan(
            ProjectSnapshot::fromMap($this->instancePoolFiles(['A', 'C', 'D', 'E'], '10.20.0.0/24')),
            'root.yaml',
            null,
            false,
            $reordered->composition['allocations'],
        );
        self::assertTrue($removed->valid, $this->diagnostics($removed));
        $byIdentity = $this->allocationsByIdentity($removed);
        self::assertArrayNotHasKey('B.transit', $byIdentity);
        self::assertSame('10.20.0.64/28', $byIdentity['E.transit']['cidr']);
        $released = $this->planner->plan(
            ProjectSnapshot::fromMap($this->instancePoolFiles(['A', 'C', 'D', 'E', 'F'], '10.20.0.0/24')),
            'root.yaml',
            null,
            false,
            $removed->composition['allocations'],
        );
        self::assertTrue($released->valid, $this->diagnostics($released));
        self::assertSame('10.20.0.16/28', $this->allocationsByIdentity($released)['F.transit']['cidr']);

        // Changing one request's prefix invalidates its old record and reports
        // the change while survivors stay retained.
        $mixedFiles = [
            'root.yaml' => $this->rootPoolTopology([
                ['id' => 'A', 'source' => './leaf28.yaml'],
                ['id' => 'B', 'source' => './leaf28.yaml'],
                ['id' => 'C', 'source' => './leaf29.yaml'],
            ], '10.20.0.0/24', 28),
            'leaf28.yaml' => $this->leafWithRequest(28),
            'leaf29.yaml' => $this->leafWithRequest(29),
        ];
        $mixedFirst = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $this->rootPoolTopology([
                ['id' => 'A', 'source' => './leaf28.yaml'],
                ['id' => 'B', 'source' => './leaf28.yaml'],
                ['id' => 'C', 'source' => './leaf28.yaml'],
            ], '10.20.0.0/24', 28),
            'leaf28.yaml' => $this->leafWithRequest(28),
            'leaf29.yaml' => $this->leafWithRequest(29),
        ]), 'root.yaml');
        self::assertTrue($mixedFirst->valid, $this->diagnostics($mixedFirst));
        $changed = $this->planner->plan(
            ProjectSnapshot::fromMap($mixedFiles),
            'root.yaml',
            null,
            false,
            $mixedFirst->composition['allocations'],
        );
        self::assertTrue($changed->valid, $this->diagnostics($changed));
        $byIdentity = $this->allocationsByIdentity($changed);
        self::assertTrue($byIdentity['A.transit']['retained']);
        self::assertTrue($byIdentity['B.transit']['retained']);
        self::assertTrue($byIdentity['C.transit']['changed']);
        self::assertFalse($byIdentity['C.transit']['retained']);
        self::assertSame('changed', $byIdentity['C.transit']['status']);
        self::assertSame('10.20.0.32/28', $byIdentity['C.transit']['previous_cidr']);
        self::assertSame('10.20.0.32/29', $byIdentity['C.transit']['cidr']);
        self::assertSame('prefix_changed', $byIdentity['C.transit']['change_reason']);
        $warning = $changed->diagnostics[0] ?? null;
        self::assertNotNull($warning);
        self::assertSame('warning', $warning->severity);
        self::assertSame('allocation_changed', $warning->code);
        self::assertStringContainsString('10.20.0.32/28', $warning->message);
        self::assertStringContainsString('10.20.0.32/29', $warning->message);
    }

    public function testPoolChangeKeepsValidCidrOrReallocates(): void
    {
        $first = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => $this->rootPoolTopology(
                [['id' => 'A', 'source' => './leaf.yaml']],
                '10.30.0.0/16',
                28,
                'old_pool',
            ),
            'leaf.yaml' => $this->leafWithRequest(null, 'old_pool'),
        ]), 'root.yaml');
        self::assertTrue($first->valid, $this->diagnostics($first));
        self::assertSame('10.30.0.0/28', $first->allocations[0]['cidr']);

        $kept = $this->planner->plan(
            ProjectSnapshot::fromMap([
                'root.yaml' => $this->rootPoolTopology(
                    [['id' => 'A', 'source' => './leaf.yaml']],
                    '10.30.0.0/24',
                    28,
                    'new_pool',
                ),
                'leaf.yaml' => $this->leafWithRequest(null, 'new_pool'),
            ]),
            'root.yaml',
            null,
            false,
            $first->composition['allocations'],
        );
        self::assertTrue($kept->valid, $this->diagnostics($kept));
        $allocation = $kept->allocations[0];
        self::assertSame('10.30.0.0/28', $allocation['cidr']);
        self::assertTrue($allocation['changed']);
        self::assertFalse($allocation['retained']);
        self::assertFalse($allocation['new']);
        self::assertSame('changed', $allocation['status']);
        self::assertSame('pool_changed', $allocation['change_reason']);
        self::assertSame('new_pool', $allocation['pool_name']);
        self::assertSame('allocation_changed', $kept->diagnostics[0]->code);

        $reallocated = $this->planner->plan(
            ProjectSnapshot::fromMap([
                'root.yaml' => $this->rootPoolTopology(
                    [['id' => 'A', 'source' => './leaf.yaml']],
                    '10.31.0.0/24',
                    28,
                    'new_pool',
                ),
                'leaf.yaml' => $this->leafWithRequest(null, 'new_pool'),
            ]),
            'root.yaml',
            null,
            false,
            $first->composition['allocations'],
        );
        self::assertTrue($reallocated->valid, $this->diagnostics($reallocated));
        self::assertSame('10.31.0.0/28', $reallocated->allocations[0]['cidr']);
        self::assertSame('10.30.0.0/28', $reallocated->allocations[0]['previous_cidr']);
        self::assertSame('pool_changed', $reallocated->allocations[0]['change_reason']);
    }

    public function testExplicitPinsInstanceAssignmentsPrecedenceCollisionsAndReadOnly(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: pins}
            address_pools:
              lan: {cidr: 10.40.0.0/24, default_prefix: 28}
            address_allocations:
              rootpin: {pool: lan, cidr: 10.40.0.128/28}
            topologies:
              - id: T1
                source: ./leaf.yaml
                address_assignments:
                  transit: 10.40.0.64/28
            YAML,
            'leaf.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: pin-leaf}
            address_allocations:
              transit: {pool: lan, cidr: 10.40.0.32/28}
            devices:
              - id: D
                template: vpcs
                config:
                  startup:
                    - inline: "net {{ transit.host(1) }} root {{ rootpin.networkAddress() }}"
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $byIdentity = $this->allocationsByIdentity($plan);
        self::assertSame('10.40.0.64/28', $byIdentity['T1.transit']['cidr']);
        self::assertTrue($byIdentity['T1.transit']['explicit']);
        self::assertSame('explicit', $byIdentity['T1.transit']['status']);
        self::assertSame('10.40.0.128/28', $byIdentity['rootpin']['cidr']);
        self::assertTrue($byIdentity['rootpin']['explicit']);
        self::assertSame('net 10.40.0.65 root 10.40.0.128', $plan->payload['nodes'][0]['config']);

        // A pinned CIDR can supply the effective prefix when the pool has no
        // default_prefix and the request omits prefix.
        $pinOnly = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: pinonly}\n"
                . "address_pools:\n  lan: {cidr: 10.40.0.0/24}\n"
                . "address_allocations:\n  p: {pool: lan, cidr: 10.40.0.0/28}\n"
                . "devices:\n  - {id: D, template: vpcs}\n",
        ];
        $pinOnlyPlan = $this->planner->plan(ProjectSnapshot::fromMap($pinOnly), 'root.yaml');
        self::assertTrue($pinOnlyPlan->valid, $this->diagnostics($pinOnlyPlan));
        self::assertSame('10.40.0.0/28', $pinOnlyPlan->allocations[0]['cidr']);
        self::assertSame(28, $pinOnlyPlan->allocations[0]['prefix']);
        self::assertTrue($pinOnlyPlan->allocations[0]['explicit']);

        // Two explicit pins overlapping must fail.
        $overlap = $files;
        $overlap['root.yaml'] = str_replace(
            "address_assignments:\n      transit: 10.40.0.64/28",
            "address_assignments:\n      transit: 10.40.0.128/28",
            (string) $overlap['root.yaml'],
        );
        $overlapPlan = $this->planner->plan(ProjectSnapshot::fromMap($overlap), 'root.yaml');
        self::assertFalse($overlapPlan->valid);
        self::assertSame('allocation_conflict', $overlapPlan->diagnostics[0]->code);

        $outside = $files;
        $outside['root.yaml'] = str_replace('10.40.0.64/28', '10.41.0.0/28', (string) $outside['root.yaml']);
        $outsidePlan = $this->planner->plan(ProjectSnapshot::fromMap($outside), 'root.yaml');
        self::assertFalse($outsidePlan->valid);
        self::assertSame('invalid_allocation', $outsidePlan->diagnostics[0]->code);

        $unknown = $files;
        $unknown['root.yaml'] = str_replace('transit: 10.40.0.64/28', 'nope: 10.40.0.64/28', (string) $unknown['root.yaml']);
        $unknownPlan = $this->planner->plan(ProjectSnapshot::fromMap($unknown), 'root.yaml');
        self::assertFalse($unknownPlan->valid);
        self::assertSame('unknown_allocation', $unknownPlan->diagnostics[0]->code);

        $wildcard = $files;
        $wildcard['root.yaml'] = str_replace('transit: 10.40.0.64/28', '"*.transit": 10.40.0.64/28', (string) $wildcard['root.yaml']);
        $wildcardPlan = $this->planner->plan(ProjectSnapshot::fromMap($wildcard), 'root.yaml');
        self::assertFalse($wildcardPlan->valid);
        self::assertSame('invalid_selector', $wildcardPlan->diagnostics[0]->code);

        // Ordinary selectors cannot assign allocation-bound variables.
        $readOnly = $files;
        $readOnly['root.yaml'] = str_replace(
            "topologies:\n  - id: T1\n",
            "variables:\n  T1.transit: 10.40.0.96/28\ntopologies:\n  - id: T1\n",
            (string) $readOnly['root.yaml'],
        );
        $readOnlyPlan = $this->planner->plan(ProjectSnapshot::fromMap($readOnly), 'root.yaml');
        self::assertFalse($readOnlyPlan->valid);
        self::assertSame('read_only_variable', $readOnlyPlan->diagnostics[0]->code);
        self::assertStringContainsString('T1.transit', $readOnlyPlan->diagnostics[0]->message);

        // Instance variable shorthand also targets the child allocation and is
        // rejected as read-only.
        $instanceReadOnly = $files;
        $instanceReadOnly['root.yaml'] = str_replace(
            "address_assignments:\n      transit: 10.40.0.64/28",
            "variables:\n      transit: 10.40.0.96/28",
            (string) $instanceReadOnly['root.yaml'],
        );
        $instanceReadOnlyPlan = $this->planner->plan(ProjectSnapshot::fromMap($instanceReadOnly), 'root.yaml');
        self::assertFalse($instanceReadOnlyPlan->valid);
        self::assertSame('read_only_variable', $instanceReadOnlyPlan->diagnostics[0]->code);
    }

    public function testScopedPoolOwnershipNearestLookupAndValidation(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: scoped}
            address_pools:
              shared: {cidr: 10.50.0.0/24, default_prefix: 28}
              local: {cidr: 10.49.0.0/24, default_prefix: 28}
            address_allocations:
              rootnet: {pool: shared}
            topologies:
              - id: T1
                source: ./mid.yaml
                address_assignments:
                  SUB.shared: 10.50.0.64/28
            YAML,
            'mid.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: mid}
            address_pools:
              local: {cidr: 10.51.0.0/24, default_prefix: 28}
            address_allocations:
              transit: {pool: local}
              inherited: {pool: shared}
            topologies:
              - id: SUB
                source: ./sub.yaml
            YAML,
            'sub.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: sub}
            address_allocations:
              subtransit: {pool: local}
              shared: {pool: shared}
            devices:
              - id: D
                template: vpcs
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $byIdentity = $this->allocationsByIdentity($plan);
        self::assertSame('10.50.0.0/28', $byIdentity['rootnet']['cidr']);
        self::assertSame('10.51.0.0/28', $byIdentity['T1.transit']['cidr']);
        self::assertSame(['T1'], $byIdentity['T1.transit']['pool_scope_segments']);
        self::assertSame('10.50.0.16/28', $byIdentity['T1.inherited']['cidr']);
        self::assertSame([], $byIdentity['T1.inherited']['pool_scope_segments']);
        self::assertSame('10.51.0.16/28', $byIdentity['T1.SUB.subtransit']['cidr']);
        self::assertSame(['T1'], $byIdentity['T1.SUB.subtransit']['pool_scope_segments']);
        self::assertSame('10.50.0.64/28', $byIdentity['T1.SUB.shared']['cidr']);
        self::assertTrue($byIdentity['T1.SUB.shared']['explicit']);
        self::assertSame([], $byIdentity['T1.SUB.shared']['pool_scope_segments']);

        $missing = $files;
        $missing['sub.yaml'] = str_replace('pool: shared', 'pool: nowhere', (string) $missing['sub.yaml']);
        $missingPlan = $this->planner->plan(ProjectSnapshot::fromMap($missing), 'root.yaml');
        self::assertFalse($missingPlan->valid);
        self::assertSame('pool_not_found', $missingPlan->diagnostics[0]->code);
        self::assertStringContainsString('nowhere', $missingPlan->diagnostics[0]->message);
        self::assertStringContainsString('T1.SUB', $missingPlan->diagnostics[0]->message);

        $overlap = $files;
        $overlap['mid.yaml'] = str_replace('10.51.0.0/24', '10.50.0.0/24', (string) $overlap['mid.yaml']);
        $overlapPlan = $this->planner->plan(ProjectSnapshot::fromMap($overlap), 'root.yaml');
        self::assertFalse($overlapPlan->valid);
        self::assertSame('overlapping_pools', $overlapPlan->diagnostics[0]->code);

        foreach ([
            ['10.50.0.0/24, default_prefix: 25', 'invalid_prefix'],
            ['10.50.0.1/24', 'invalid_cidr'],
        ] as [$mutation, $code]) {
            $bad = [
                'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: bad}\naddress_pools:\n"
                    . "  lan: {cidr: " . $mutation . "}\ndevices:\n  - {id: D, template: vpcs}\n",
            ];
            if ($code === 'invalid_prefix') {
                // default_prefix 25 is valid for /24; use 23 instead.
                $bad['root.yaml'] = str_replace('default_prefix: 25', 'default_prefix: 23', $bad['root.yaml']);
            }
            $badPlan = $this->planner->plan(ProjectSnapshot::fromMap($bad), 'root.yaml');
            self::assertFalse($badPlan->valid, $mutation);
            self::assertSame($code, $badPlan->diagnostics[0]->code, $mutation);
        }
    }

    public function testIpv6AllocationsMixedPrefixesAndCidrAllocatorBoundaries(): void
    {
        $pool = CidrValue::parse('2001:db8::/120');
        self::assertTrue($pool->contains(CidrValue::parse('2001:db8::/124')));
        self::assertFalse($pool->contains(CidrValue::parse('2001:db8::100/124')));
        self::assertTrue($pool->overlaps(CidrValue::parse('2001:db8::80/121')));
        self::assertFalse($pool->overlaps(CidrValue::parse('2001:db8:1::/120')));
        $first = $pool->findFreeSubnet(124, [CidrValue::parse('2001:db8::/122')]);
        self::assertNotNull($first);
        self::assertSame('2001:db8::40/124', (string) $first);

        $allV6 = CidrValue::parse('::/0');
        self::assertSame('::/128', (string) $allV6->findFreeSubnet(128, [
            CidrValue::parse('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff/128'),
        ]));
        self::assertSame('8000::/2', (string) $allV6->findFreeSubnet(2, [
            CidrValue::parse('::/1'),
        ]));
        $allV4 = CidrValue::parse('0.0.0.0/0');
        self::assertSame('128.0.0.0/32', (string) $allV4->findFreeSubnet(32, [
            CidrValue::parse('0.0.0.0/1'),
        ]));
        self::assertNull($allV4->findFreeSubnet(32, [
            CidrValue::parse('0.0.0.0/1'),
            CidrValue::parse('128.0.0.0/1'),
        ]));

        $high = CidrValue::parse('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ff00/120');
        $highFree = $high->findFreeSubnet(124, [CidrValue::parse('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ff00/121')]);
        self::assertNotNull($highFree);
        self::assertSame('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ff80/124', (string) $highFree);
        self::assertNull($high->findFreeSubnet(124, [
            CidrValue::parse('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ff00/121'),
            CidrValue::parse('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ff80/121'),
        ]));

        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: v6}
            address_pools:
              v6: {cidr: 2001:db8:1::/48, default_prefix: 64}
            address_allocations:
              small: {pool: v6, prefix: 80}
            topologies:
              - id: A
                source: ./leaf.yaml
              - id: B
                source: ./leaf.yaml
            YAML,
            'leaf.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: v6-leaf}
            address_allocations:
              transit: {pool: v6, prefix: 64}
            devices:
              - id: D
                template: vpcs
                config:
                  startup:
                    - inline: "host {{ transit.host(1) }} net {{ transit.networkAddress() }} p {{ transit.prefixLength() }} sub {{ transit.subnet(66, 1) }}"
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $byIdentity = $this->allocationsByIdentity($plan);
        self::assertSame('2001:db8:1::/80', $byIdentity['small']['cidr']);
        self::assertSame('2001:db8:1:1::/64', $byIdentity['A.transit']['cidr']);
        self::assertSame('2001:db8:1:2::/64', $byIdentity['B.transit']['cidr']);
        self::assertSame(
            'host 2001:db8:1:1::1 net 2001:db8:1:1:: p 64 sub 2001:db8:1:1:4000::/66',
            $plan->payload['nodes'][0]['config'],
        );
    }

    public function testPoolExhaustionReportsDetailsAndFailsAtomically(): void
    {
        $plan = $this->planner->plan(
            ProjectSnapshot::fromMap($this->instancePoolFiles(['A', 'B', 'C'], '10.60.0.0/27', 28, 'small')),
            'root.yaml',
        );
        self::assertFalse($plan->valid);
        $diagnostic = $plan->diagnostics[0];
        self::assertSame('pool_exhausted', $diagnostic->code);
        self::assertStringContainsString('(root):small', $diagnostic->message);
        self::assertStringContainsString('/28', $diagnostic->message);
        self::assertStringContainsString('10.60.0.0/28', $diagnostic->message);
        self::assertStringContainsString('10.60.0.16/28', $diagnostic->message);
        self::assertStringContainsString('C:transit', $diagnostic->message);
        self::assertSame([], $plan->allocations);
        self::assertSame([], $plan->lock);
    }

    public function testLockSeedingAgreementConflictsAndDeterministicFreshImport(): void
    {
        $files = $this->instancePoolFiles(['A', 'B'], '10.70.0.0/24', 28, 'lan');
        $first = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($first->valid, $this->diagnostics($first));
        $lockContent = (string) $first->lock['content'];

        $withLock = $files;
        $withLock['teralab.lock.yaml'] = $lockContent;
        $seeded = $this->planner->plan(ProjectSnapshot::fromMap($withLock), 'root.yaml');
        self::assertTrue($seeded->valid, $this->diagnostics($seeded));
        $byIdentity = $this->allocationsByIdentity($seeded);
        self::assertSame('10.70.0.0/28', $byIdentity['A.transit']['cidr']);
        self::assertSame('10.70.0.16/28', $byIdentity['B.transit']['cidr']);
        self::assertTrue($byIdentity['A.transit']['lock']);
        self::assertTrue($byIdentity['A.transit']['new']);
        self::assertSame('lock', $byIdentity['A.transit']['status']);
        self::assertContains('teralab.lock.yaml', array_column($seeded->manifest, 'path'));

        // A valid lock entry can shift an automatic allocation; lock is exact.
        $shiftedLock = str_replace('cidr: 10.70.0.0/28', 'cidr: 10.70.0.64/28', $lockContent);
        $shiftedFiles = $files;
        $shiftedFiles['teralab.lock.yaml'] = $shiftedLock;
        $shifted = $this->planner->plan(ProjectSnapshot::fromMap($shiftedFiles), 'root.yaml');
        self::assertTrue($shifted->valid, $this->diagnostics($shifted));
        self::assertSame('10.70.0.64/28', $this->allocationsByIdentity($shifted)['A.transit']['cidr']);

        // Existing ledger is authoritative; a supplied lock must agree.
        $agreeing = $this->planner->plan(
            ProjectSnapshot::fromMap($withLock),
            'root.yaml',
            null,
            false,
            $first->composition['allocations'],
        );
        self::assertTrue($agreeing->valid, $this->diagnostics($agreeing));
        self::assertTrue($this->allocationsByIdentity($agreeing)['A.transit']['retained']);
        $disagree = $this->planner->plan(
            ProjectSnapshot::fromMap($shiftedFiles),
            'root.yaml',
            null,
            false,
            $first->composition['allocations'],
        );
        self::assertFalse($disagree->valid);
        self::assertSame('lock_conflict', $disagree->diagnostics[0]->code);
        self::assertStringContainsString('disagrees with the retained ledger', $disagree->diagnostics[0]->message);

        foreach ([
            'outside pool' => str_replace('cidr: 10.70.0.0/28', 'cidr: 10.71.0.0/28', $lockContent),
            'prefix mismatch' => str_replace('prefix: 28', 'prefix: 29', $lockContent),
            'overlap each other' => str_replace('cidr: 10.70.0.16/28', 'cidr: 10.70.0.0/28', $lockContent),
            'unknown pool' => str_replace('pool_name: lan', 'pool_name: missing', $lockContent),
        ] as $label => $badLock) {
            $badFiles = $files;
            $badFiles['teralab.lock.yaml'] = $badLock;
            $bad = $this->planner->plan(ProjectSnapshot::fromMap($badFiles), 'root.yaml');
            self::assertFalse($bad->valid, $label);
            self::assertSame('lock_conflict', $bad->diagnostics[0]->code, $label);
        }

        // Lock records must agree with explicit pins too.
        $explicitFiles = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: pinlock}\n"
                . "address_pools:\n  lan: {cidr: 10.72.0.0/24, default_prefix: 28}\n"
                . "address_allocations:\n  pin: {pool: lan, cidr: 10.72.0.128/28}\n"
                . "devices:\n  - {id: D, template: vpcs}\n",
        ];
        $pinPlan = $this->planner->plan(ProjectSnapshot::fromMap($explicitFiles), 'root.yaml');
        self::assertTrue($pinPlan->valid, $this->diagnostics($pinPlan));
        $badPinLock = str_replace('cidr: 10.72.0.128/28', 'cidr: 10.72.0.144/28', (string) $pinPlan->lock['content']);
        $explicitFiles['teralab.lock.yaml'] = $badPinLock;
        $pinConflict = $this->planner->plan(ProjectSnapshot::fromMap($explicitFiles), 'root.yaml');
        self::assertFalse($pinConflict->valid);
        self::assertSame('lock_conflict', $pinConflict->diagnostics[0]->code);
    }

    public function testEmittedLockRoundTripsReservedNamesAndNumericPaths(): void
    {
        $records = [
            [
                'scope_segments' => ['123', 'true'],
                'name' => 'true',
                'pool_scope_segments' => ['123'],
                'pool_name' => 'null',
                'prefix' => 28,
                'cidr' => '10.30.0.0/28',
            ],
            [
                'scope_segments' => ['0x10', '2020-01-01'],
                'name' => 'false',
                'pool_scope_segments' => [],
                'pool_name' => 'off',
                'prefix' => 64,
                'cidr' => '2001:db8:0:1::/64',
            ],
        ];
        $content = AllocationLock::emit($records);
        self::assertSame($records, AllocationLock::parse($content, 'teralab.lock.yaml'));

        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: lock-round-trip}
            address_pools:
              lan: {cidr: 10.31.0.0/24, default_prefix: 28}
            topologies:
              - {id: "123", source: ./leaf.yaml}
            YAML,
            'leaf.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: lock-leaf}
            address_allocations:
              "true": {pool: lan}
            devices:
              - {id: D, template: vpcs}
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame(['123'], $plan->allocations[0]['scope_segments']);
        self::assertSame('true', $plan->allocations[0]['name']);
        $lockContent = (string) $plan->lock['content'];
        self::assertSame($plan->composition['allocations'], AllocationLock::parse($lockContent, 'teralab.lock.yaml'));

        $withLock = $files;
        $withLock['teralab.lock.yaml'] = $lockContent;
        $replanned = $this->planner->plan(ProjectSnapshot::fromMap($withLock), 'root.yaml');
        self::assertTrue($replanned->valid, $this->diagnostics($replanned));
        self::assertSame('10.31.0.0/28', $this->allocationsByIdentity($replanned)['123.true']['cidr']);

        $retained = $this->planner->plan(
            ProjectSnapshot::fromMap($withLock),
            'root.yaml',
            null,
            false,
            $plan->composition['allocations'],
        );
        self::assertTrue($retained->valid, $this->diagnostics($retained));
        self::assertSame('10.31.0.0/28', $this->allocationsByIdentity($retained)['123.true']['cidr']);
    }

    public function testAddressPoolOverlapChecksAreBudgeted(): void
    {
        // 1449 pools require 1449*1448/2 = 1,049,076 pairwise checks,
        // crossing the 1,048,576 address-overlap budget.
        $count = 1449;
        $pools = "address_pools:\n";
        for ($i = 0; $i < $count; $i++) {
            $pools .= '  p' . $i . ': {cidr: 10.'
                . intdiv($i, 65536) . '.'
                . intdiv($i % 65536, 256) . '.'
                . ($i % 256) . "/32}\n";
        }
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: pool-budget}\n"
            . $pools . "devices:\n  - {id: D, template: vpcs}\n";
        $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('budget_exceeded', $plan->diagnostics[0]->code);
        self::assertStringContainsString('overlap', strtolower($plan->diagnostics[0]->message));
    }

    public function testLabDeclaredPoolAndDuplicatePoolIdentity(): void
    {
        $labFiles = [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata: {id: lab-pool, name: Lab Pool}
            address_pools:
              lan: {cidr: 10.52.0.0/24, default_prefix: 28}
            topology:
              source: ./root.yaml
            YAML,
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: lab-pool-root}
            address_allocations:
              transit: {pool: lan}
            devices:
              - id: D
                template: vpcs
                config:
                  startup:
                    - inline: "addr {{ transit.host(2) }}"
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($labFiles), 'lab.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame('10.52.0.0/28', $plan->allocations[0]['cidr']);
        self::assertSame([], $plan->allocations[0]['pool_scope_segments']);
        self::assertSame('(lab):lan', $plan->allocations[0]['pool']['display']);
        self::assertSame('addr 10.52.0.2', $plan->payload['nodes'][0]['config']);
        self::assertSame('lan', $plan->lock['records'][0]['pool_name']);

        $duplicate = $labFiles;
        $duplicate['root.yaml'] = str_replace(
            "address_allocations:",
            "address_pools:
  lan: {cidr: 10.53.0.0/24, default_prefix: 28}
address_allocations:",
            (string) $duplicate['root.yaml'],
        );
        $dupPlan = $this->planner->plan(ProjectSnapshot::fromMap($duplicate), 'lab.yaml');
        self::assertFalse($dupPlan->valid);
        self::assertSame('duplicate_pool', $dupPlan->diagnostics[0]->code);
    }

    public function testAllocationValidationAndVariableConflicts(): void
    {
        $validRoot = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: invalid-ipam}
        address_pools:
          lan: {cidr: 10.80.0.0/24, default_prefix: 28}
        address_allocations:
          transit: {pool: lan}
        devices:
          - {id: D, template: vpcs}
        YAML;
        $cases = [
            'missing pool' => [str_replace('{pool: lan}', '{}', $validRoot), 'missing_field', 'address_allocations.transit.pool'],
            'unknown pool' => [str_replace('{pool: lan}', '{pool: other}', $validRoot), 'pool_not_found', 'address_allocations.transit.pool'],
            'prefix shorter than pool' => [str_replace('{pool: lan}', '{pool: lan, prefix: 20}', $validRoot), 'invalid_prefix', 'address_allocations.transit.prefix'],
            'pin prefix mismatch' => [str_replace('{pool: lan}', '{pool: lan, cidr: 10.80.0.0/29}', $validRoot), 'invalid_allocation', 'address_allocations.transit.cidr'],
            'pin outside pool' => [str_replace('{pool: lan}', '{pool: lan, cidr: 10.81.0.0/28}', $validRoot), 'invalid_allocation', 'address_allocations.transit.cidr'],
            'missing prefix and default' => [
                "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: nop}\naddress_pools:\n  lan: {cidr: 10.80.0.0/24}\n"
                    . "address_allocations:\n  transit: {pool: lan}\ndevices:\n  - {id: D, template: vpcs}\n",
                'invalid_allocation',
                'address_allocations.transit.prefix',
            ],
        ];
        foreach ($cases as $label => [$yaml, $code, $fieldPath]) {
            $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
            self::assertFalse($plan->valid, $label);
            self::assertSame($code, $plan->diagnostics[0]->code, $label);
            self::assertSame($fieldPath, $plan->diagnostics[0]->fieldPath, $label);
        }

        // Allocation names join the variable namespace and cannot be
        // redeclared, shadow an ancestor variable, or collide with a device id.
        $duplicateVar = str_replace(
            'devices:',
            "variables:\n  transit: 10.99.0.0/28\ndevices:",
            $validRoot,
        );
        $dupPlan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $duplicateVar]), 'root.yaml');
        self::assertFalse($dupPlan->valid);
        self::assertSame('duplicate_variable', $dupPlan->diagnostics[0]->code);

        $collision = str_replace('- {id: D, template: vpcs}', '- {id: transit, template: vpcs}', $validRoot);
        $collisionPlan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $collision]), 'root.yaml');
        self::assertFalse($collisionPlan->valid);
        self::assertSame('namespace_collision', $collisionPlan->diagnostics[0]->code);

        $shadow = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: sh, name: Shadow}\n"
                . "variables:\n  transit: 10.99.0.0/28\ntopology: {source: ./root.yaml}\n",
            'root.yaml' => $validRoot,
        ];
        $shadowPlan = $this->planner->plan(ProjectSnapshot::fromMap($shadow), 'lab.yaml');
        self::assertFalse($shadowPlan->valid);
        self::assertSame('variable_shadowing', $shadowPlan->diagnostics[0]->code);
    }

    /**
     * @param list<int|string> $instances
     * @return array<string, string>
     */
    private function instancePoolFiles(
        array $instances,
        string $poolCidr = '10.10.0.0/24',
        int $defaultPrefix = 28,
        string $poolName = 'lan',
    ): array {
        $children = [];
        foreach ($instances as $instance) {
            $id = is_int($instance) ? sprintf('T%02d', $instance) : (string) $instance;
            $children[] = ['id' => $id, 'source' => './leaf.yaml'];
        }
        $leaf = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: pool-leaf}\n"
            . "address_allocations:\n  transit: {pool: " . $poolName . "}\n"
            . "devices:\n  - id: D\n    name: \"D-{{ transit.networkAddress() }}\"\n"
            . "    template: vpcs\n    config:\n      startup:\n"
            . "        - inline: \"host {{ transit.host(1) }} net {{ transit.networkAddress() }} p {{ transit.prefixLength() }}\"\n";
        return [
            'root.yaml' => $this->rootPoolTopology($children, $poolCidr, $defaultPrefix, $poolName),
            'leaf.yaml' => $leaf,
        ];
    }

    /**
     * @param list<array{id: string, source: string}> $children
     */
    private function rootPoolTopology(
        array $children,
        string $poolCidr,
        int $defaultPrefix,
        string $poolName = 'lan',
    ): string {
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: pool-root}\naddress_pools:\n"
            . "  " . $poolName . ": {cidr: " . $poolCidr . ", default_prefix: " . $defaultPrefix . "}\ntopologies:\n";
        foreach ($children as $child) {
            $yaml .= "  - {id: " . $child['id'] . ", source: " . $child['source'] . "}\n";
        }
        return $yaml;
    }

    private function leafWithRequest(?int $prefix, string $poolName = 'lan'): string
    {
        $request = '{pool: ' . $poolName . ($prefix !== null ? ', prefix: ' . $prefix : '') . '}';
        return "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: leaf-" . ($prefix ?? 'default') . "}\n"
            . "address_allocations:\n  transit: " . $request . "\ndevices:\n  - {id: D, template: vpcs}\n";
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function allocationsByIdentity(ResolvedPlan $plan): array
    {
        $byIdentity = [];
        foreach ($plan->allocations as $allocation) {
            $scope = $allocation['scope_segments'] === []
                ? ''
                : implode('.', $allocation['scope_segments']);
            $key = ($scope === '' ? '' : $scope . '.') . $allocation['name'];
            $byIdentity[$key] = $allocation;
        }

        return $byIdentity;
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
