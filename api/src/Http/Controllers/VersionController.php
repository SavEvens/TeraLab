<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Http\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TeraLab\Api\Config;
use TeraLab\Api\Http\Json;

final class VersionController
{
    public function __construct(private readonly Config $config)
    {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Json::response($response, [
            'product' => 'TeraLab',
            'version' => $this->config->version(),
            'license' => 'AGPL-3.0-or-later',
            'source' => 'https://github.com/SavEvens/TeraLab/tree/v' . $this->config->version(),
            'warranty' => 'NO WARRANTY',
            'components' => [
                ['name' => 'TeraLab', 'license' => 'AGPL-3.0-or-later', 'separate' => false],
                ['name' => 'UNetLab-derived files', 'license' => 'BSD-3-Clause', 'separate' => false],
                ['name' => 'QEMU', 'license' => 'GPL-2.0', 'separate' => true],
                ['name' => 'Dynamips', 'license' => 'GPL-2.0', 'separate' => true],
                ['name' => 'VPCS', 'license' => 'BSD-3-Clause', 'separate' => true],
                ['name' => 'Open vSwitch (optional)', 'license' => 'Apache-2.0', 'separate' => true],
                ['name' => 'TShark/dumpcap/Wireshark', 'license' => 'GPL-2.0', 'separate' => true],
                ['name' => 'libpcap', 'license' => 'BSD-3-Clause', 'separate' => true],
                ['name' => 'Docker', 'license' => 'Apache-2.0', 'separate' => true],
                ['name' => 'FRRouting (FRR)', 'license' => 'GPL-2.0', 'separate' => true],
                ['name' => 'Linux kernel', 'license' => 'GPL-2.0', 'separate' => true],
            ],
            'upstream' => [
                'name' => 'UNetLab',
                'version' => '1.0.2-2',
                'license' => 'BSD-3-Clause',
            ],
        ]);
    }
}
