<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Labs\NetworkUplinkPolicy;

final class NetworkUplinkPolicyTest extends TestCase
{
    private NetworkUplinkPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new NetworkUplinkPolicy();
    }

    public function testCreateAllowsAdminHostNetworkAndRejectsEditorWithExactMessage(): void
    {
        $host = $this->net('3', 'host', 'br0', 'Uplink');

        $this->policy->assertCreate([$host], true);
        $this->policy->assertCreate([$this->net('1', 'bridge')], false);

        try {
            $this->policy->assertCreate([$host], false);
            self::fail('an editor must not create a host network');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
        }
    }

    public function testUplinkShapeIsValidatedForEveryRole(): void
    {
        foreach ([
            ['type' => 'host', 'uplink' => null, 'message' => 'Network "Uplink" of type "host" requires an uplink.'],
            ['type' => 'host', 'uplink' => '', 'message' => 'Network "Uplink" of type "host" requires an uplink.'],
            ['type' => 'host', 'uplink' => 'br 0', 'message' => 'Network "Uplink" has an invalid host uplink.'],
            ['type' => 'host', 'uplink' => 'lo', 'message' => 'Network "Uplink" has an invalid host uplink.'],
            ['type' => 'host', 'uplink' => 'tl-uplink', 'message' => 'Network "Uplink" has an invalid host uplink.'],
            ['type' => 'host', 'uplink' => str_repeat('a', 16), 'message' => 'Network "Uplink" has an invalid host uplink.'],
            ['type' => 'host', 'uplink' => '!br0', 'message' => 'Network "Uplink" has an invalid host uplink.'],
            ['type' => 'bridge', 'uplink' => 'br0', 'message' => 'Network "Uplink" may not set an uplink unless its type is "host".'],
        ] as $case) {
            $network = ['id' => '3', 'name' => 'Uplink', 'type' => $case['type']];
            if ($case['uplink'] !== null) {
                $network['uplink'] = $case['uplink'];
            }
            foreach ([true, false] as $isAdmin) {
                try {
                    $this->policy->assertCreate([$network], $isAdmin);
                    self::fail('expected rejection for ' . var_export($case['uplink'], true));
                } catch (HttpException $exception) {
                    self::assertSame(422, $exception->status);
                    self::assertSame($case['message'], $exception->getMessage());
                }
            }
        }

        $this->policy->assertCreate([$this->net('3', 'host', str_repeat('a', 15))], true);
    }

    public function testSavePreservesRenameMoveIconAndAttachDetachForEditors(): void
    {
        $previous = [$this->net('3', 'host', 'br0', 'Uplink')];
        $renamed = [
            [
                'id' => '3',
                'name' => 'WAN uplink',
                'type' => 'host',
                'uplink' => 'br0',
                'left' => 900,
                'top' => 40,
                'attributes' => ['icon' => 'cloud.png', 'visibility' => '1'],
            ],
            $this->net('4', 'bridge'),
        ];

        $this->policy->assertSave($previous, $renamed, false);
        $this->policy->assertSave($previous, $previous, false);
        // A metadata-only save passes the stored list unchanged.
        $this->policy->assertSave($previous, $previous, true);
        self::assertTrue($this->policy->isHost($renamed[0]));
        self::assertSame([], $this->policy->changedUplinks($previous, $renamed));
        self::assertSame('cloud.png', $renamed[0]['attributes']['icon']);
    }

    public function testSaveBlocksEditorAddRebindRetypeAndDeleteWithExactMessage(): void
    {
        $previous = [$this->net('3', 'host', 'br0', 'Uplink'), $this->net('4', 'bridge')];
        $cases = [
            'add' => [$previous, [$previous[0], $previous[1], $this->net('5', 'host', 'br1', 'Second')]],
            'rebind' => [$previous, [$this->net('3', 'host', 'br1', 'Uplink'), $previous[1]]],
            'retype to bridge' => [$previous, [$this->net('3', 'bridge', null, 'Uplink'), $previous[1]]],
            'retype to ovs' => [$previous, [$this->net('3', 'ovs', null, 'Uplink'), $previous[1]]],
            'delete' => [$previous, [$previous[1]]],
        ];
        foreach ($cases as $operation => [$before, $after]) {
            try {
                $this->policy->assertSave($before, $after, false);
                self::fail('editor must not ' . $operation . ' a host network');
            } catch (HttpException $exception) {
                self::assertSame(403, $exception->status, $operation);
                self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
            }
            $this->policy->assertSave($before, $after, true);
        }
    }

    public function testAdminOnlyOperationsRejectHostNetworksForEditors(): void
    {
        $host = [$this->net('3', 'host', 'br0', 'Uplink')];
        foreach (['import', 'yaml.apply', 'duplicate', 'snapshot.restore'] as $operation) {
            try {
                $this->policy->assertAdminOnly($host, false, $operation);
                self::fail('editor must not ' . $operation . ' a host network');
            } catch (HttpException $exception) {
                self::assertSame(403, $exception->status);
                self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
                self::assertSame($operation, $exception->details['operation']);
            }
            $this->policy->assertAdminOnly($host, true, $operation);
            $this->policy->assertAdminOnly([$this->net('1', 'bridge')], false, $operation);
        }
    }

    public function testChangedUplinksAndAuditDetailsDescribeOnlyBindingMutations(): void
    {
        $old = [$this->net('3', 'host', 'br0', 'Uplink'), $this->net('4', 'bridge')];
        $same = [$this->net('3', 'host', 'br0', 'Renamed'), $this->net('4', 'bridge')];
        self::assertSame([], $this->policy->changedUplinks($old, $same));
        self::assertSame([], $this->policy->auditDetails($old, $same));

        $rebind = [$this->net('3', 'host', 'br1', 'Uplink'), $this->net('4', 'bridge')];
        self::assertSame(['br1'], $this->policy->changedUplinks($old, $rebind));
        self::assertSame([[
            'network' => 'Uplink',
            'uplink' => 'br1',
            'change' => 'changed',
        ]], $this->policy->auditDetails($old, $rebind));

        $added = [$this->net('3', 'host', 'br0', 'Uplink'), $this->net('5', 'host', 'br2', 'LAN')];
        self::assertSame(['br2'], $this->policy->changedUplinks($old, $added));
        self::assertSame([[
            'network' => 'LAN',
            'uplink' => 'br2',
            'change' => 'added',
        ]], $this->policy->auditDetails([$old[0]], $added));

        self::assertSame([], $this->policy->changedUplinks($old, [$this->net('4', 'bridge')]));
        self::assertSame([[
            'network' => 'Uplink',
            'uplink' => 'br0',
            'change' => 'deleted',
        ]], $this->policy->auditDetails($old, [$this->net('4', 'bridge')]));
    }

    /**
     * @return array<string, mixed>
     */
    private function net(string $id, string $type, ?string $uplink = null, string $name = ''): array
    {
        $network = ['id' => $id, 'name' => $name !== '' ? $name : 'Net-' . $id, 'type' => $type];
        if ($uplink !== null) {
            $network['uplink'] = $uplink;
        }

        return $network;
    }
}
