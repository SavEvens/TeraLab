<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Auth\AccessService;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Http\Json;
use TeraLab\Api\Labs\NetworkUplinkPolicy;

final class NetworkController
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly AccessService $access,
        private readonly NetworkUplinkPolicy $uplinks,
    ) {
    }

    /**
     * @param array<string, string> $args
     */
    public function ensure(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $declared = $this->declaredNetworks($lab);
        $body = Json::body($request);
        $networks = $body['networks'] ?? null;
        if (!is_array($networks)) {
            throw new HttpException(422, 'networks must be a list.');
        }

        $payload = [];
        foreach ($networks as $network) {
            if (!is_array($network) || !isset($network['id']) || !is_string($network['id']) || $network['id'] === '') {
                throw new HttpException(422, 'Each network needs a string id.');
            }
            if (array_key_exists('bridge', $network)) {
                throw new HttpException(422, 'Bridge names are derived by the agent and are not accepted.');
            }
            if (array_key_exists('type', $network) || array_key_exists('uplink', $network)) {
                throw new HttpException(422, 'Network types and host uplinks are derived from the stored lab and are not accepted.');
            }
            $stored = $declared[$network['id']] ?? null;
            if ($stored === null) {
                throw new HttpException(422, 'Network id is not declared in this lab.');
            }
            // Same canonical payload builder as LabService::start(): imported
            // types run as bridges and only host networks carry an uplink.
            // Neither a client name nor a client binding can change it.
            $payload[] = $this->uplinks->agentSpec($stored);
        }

        $labID = (string) $lab['id'];
        try {
            $result = $this->agent->ensureLab($labID, $payload);
        } catch (HttpException $exception) {
            throw $this->uplinks->ensureError($payload, $exception);
        }
        $bridges = $result['bridges'] ?? [];
        $list = [];
        if (is_array($bridges)) {
            foreach ($bridges as $id => $name) {
                if (is_string($name)) {
                    $list[] = ['id' => (string) $id, 'bridge' => $name];
                }
            }
        }

        return Json::response($response, [
            'status' => 'success',
            'data' => ['lab_id' => $labID, 'bridges' => $list],
        ]);
    }

    /**
     * @param array<string, string> $args
     */
    public function cleanup(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->access->user($request);
        $lab = $this->access->assertLabAccessWithRole($user, $args['id'] ?? '', 'editor');
        $labID = (string) $lab['id'];

        return Json::response($response, [
            'status' => 'success',
            'data' => $this->agent->cleanupLab($labID),
        ]);
    }

    /**
     * Stored network definitions, keyed by id. The agent payload is built from
     * these values only (including type/uplink for host networks).
     *
     * @param array<string, mixed> $lab
     * @return array<string, array<string, mixed>>
     */
    private function declaredNetworks(array $lab): array
    {
        $declared = [];
        foreach (($lab['network_list'] ?? []) as $network) {
            if (is_array($network) && isset($network['id']) && is_string($network['id']) && $network['id'] !== '') {
                $declared[$network['id']] = $network;
            }
        }

        return $declared;
    }
}
