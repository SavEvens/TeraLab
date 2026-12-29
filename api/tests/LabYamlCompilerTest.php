<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use TeraLab\Api\Agent\AgentClient;
use TeraLab\Api\Config;
use TeraLab\Api\Database\Database;
use TeraLab\Api\Database\Migrator;
use TeraLab\Api\Http\HttpException;
use TeraLab\Api\Image\ImageReferences;
use TeraLab\Api\Labs\LabLocks;
use TeraLab\Api\Labs\LabService;
use TeraLab\Api\Labs\LabYamlCompiler;
use TeraLab\Api\Labs\UnlParser;
use TeraLab\Api\Labs\UnlWriter;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class LabYamlCompilerTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private LabYamlCompiler $compiler;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-yaml-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/labs', 0770, true);
        mkdir($this->root . '/data', 0770, true);
        mkdir($this->root . '/data/templates', 0770, true);
        $this->installStaticAssets($this->root);
        $this->config = Config::forTests($this->root, $this->root . '/data');
        foreach (['iol', 'vpcs', 'docker', 'linux'] as $id) {
            $this->template($id, (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/' . $id . '.yaml'));
        }
        $this->compiler = new LabYamlCompiler(new TemplateRepository($this->config));
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testOspfTriangleFixtureCompilesDeterministically(): void
    {
        $yaml = $this->fixture('ospf-triangle.yaml');

        $first = $this->compiler->compile($yaml, 'ospf-triangle.yaml');
        $second = $this->compiler->compile($yaml, 'ospf-triangle.yaml');

        self::assertSame($first['payload'], $second['payload']);
        self::assertSame($first['source']['sha256'], hash('sha256', $yaml));
        self::assertSame('ospf-triangle.yaml', $first['source']['name']);
        self::assertSame(['nodes' => 3, 'networks' => 5, 'links' => 10], $first['counts']);

        $payload = $first['payload'];
        self::assertSame('OSPF triangle', $payload['name']);
        self::assertSame('TeraLab contributors', $payload['author']);
        self::assertSame(['ospf', 'ccna'], $payload['tags']);

        $nodes = $this->nodes($payload);
        self::assertSame(['1', '2', '3'], array_column($nodes, 'id'));
        self::assertSame(['R1', 'R2', 'R3'], array_column($nodes, 'name'));
        self::assertSame(['iol', 'iol', 'iol'], array_column($nodes, 'type'));
        self::assertSame(768, $nodes[0]['ram']);
        self::assertSame(512, $nodes[1]['ram']);
        self::assertStringContainsString('hostname R1', (string) $nodes[0]['config']);
        self::assertSame(4, count($this->interfaces($nodes[0])));

        $networks = $this->networks($payload);
        self::assertSame(['1', '2', '3', '4', '5'], array_column($networks, 'id'));
        self::assertSame(['lan-a', 'Branch LAN', 'mgmt', 'link-1', 'r2-r3'], array_column($networks, 'name'));
        self::assertSame('0', $networks[1]['attributes']['visibility']);

        // R1 keeps its authored position; the tree layout fills the rest.
        self::assertSame([480, 160], [$nodes[0]['left'], $nodes[0]['top']]);
        self::assertSame([320, 80], [$nodes[1]['left'], $nodes[1]['top']]);
        self::assertSame([320, 320], [$nodes[2]['left'], $nodes[2]['top']]);

        // The same payload writes byte-identical .unl output. The lab id and
        // timestamps are assigned by the service, so fix them here: topology,
        // configs, positions and extensions are what the compiler determines.
        $writer = new UnlWriter();
        $xml = $writer->write($this->labFor($first['payload']));
        self::assertSame($xml, $writer->write($this->labFor($second['payload'])));
        self::assertStringContainsString('<node id="1"', $xml);
        self::assertStringContainsString('name="R1"', $xml);
        self::assertStringContainsString('<config id="1">', $xml);
        self::assertStringContainsString('<network id="1"', $xml);
    }

    public function testMixedFixtureUsesTemplateDefaultsAndDeclaredNetworks(): void
    {
        $compiled = $this->compiler->compile($this->fixture('mixed-iol-vpcs.yaml'));
        $payload = $compiled['payload'];
        $nodes = $this->nodes($payload);
        $networks = $this->networks($payload);

        self::assertSame(['iol', 'iol', 'vpcs'], array_column($nodes, 'type'));
        // IOL template default ethernet is 2, but the YAML defaults say 4.
        self::assertSame(4, count($this->interfaces($nodes[0])));
        // VPCS keeps the template interface count.
        self::assertSame(1, count($this->interfaces($nodes[2])));
        self::assertSame(2, $nodes[0]['serial']);
        self::assertSame('telnet', $nodes[2]['console']);

        self::assertSame('Access LAN', $networks[0]['name']);
        self::assertSame('bridge', $networks[0]['type']);
        self::assertSame('wan', $networks[1]['name']);
        self::assertSame('link-1', $networks[2]['name']);
        self::assertSame(['nodes' => 3, 'networks' => 3, 'links' => 6], $compiled['counts']);
    }

    public function testDockerTemplateKindAndGenericImage(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Container lab
        defaults:
          template: docker
        nodes:
          C1:
            image: alpine:3.20
            config: |
              hostname c1
        YAML;
        $payload = $this->compiler->compile($yaml)['payload'];
        $node = $this->nodes($payload)[0];
        self::assertSame('docker', $node['type']);
        self::assertSame('alpine:3.20', $node['image']);
        self::assertSame(1, count($this->interfaces($node)));
    }

    public function testFrrBgpExampleCompilesWithTheBgpTemplateAndPolicy(): void
    {
        $this->template('frr-bgp', (string) file_get_contents(dirname(__DIR__) . '/templates/builtin/frr-bgp.yaml'));
        $path = dirname(__DIR__, 2) . '/docs/examples/frr-bgp.yaml';
        self::assertFileExists($path);
        $compiled = $this->compiler->compile((string) file_get_contents($path), 'frr-bgp.yaml');
        $payload = $compiled['payload'];
        $nodes = $this->nodes($payload);

        self::assertSame('FRR BGP two-node', $payload['name']);
        self::assertSame(['R1', 'R2'], array_column($nodes, 'name'));
        self::assertSame(['frr-bgp', 'frr-bgp'], array_column($nodes, 'template'));
        self::assertSame(['nodes' => 2, 'networks' => 1, 'links' => 2], $compiled['counts']);
        foreach ($nodes as $node) {
            $config = (string) $node['config'];
            self::assertStringContainsString('no bgp ebgp-requires-policy', $config);
            self::assertStringContainsString('address-family ipv4 unicast', $config);
            self::assertStringContainsString('activate', $config);
        }
    }

    public function testDefaultsMergeStillClampsNonRamFields(): void
    {
        $this->template('heavy', <<<'YAML'
        schema: 1
        id: heavy
        name: Heavy
        kind: qemu
        icon: Server.png
        defaults:
          cpu: 2
          ram: 2048
          ethernet: 3
          serial: 4
          console: telnet
        options: {}
        YAML);
        $yaml = <<<'YAML'
        schema: 1
        name: Merge
        defaults:
          template: heavy
          ram: 768
        nodes:
          A: {}
          B:
            cpu: 0
            serial: 99
            nvram: 99999
            delay: -5
        YAML;
        $nodes = $this->nodes($this->compiler->compile($yaml)['payload']);

        // YAML defaults override the template; node values override both.
        self::assertSame(2, $nodes[0]['cpu']);
        self::assertSame(768, $nodes[0]['ram']);
        self::assertSame(3, count($this->interfaces($nodes[0])));
        self::assertSame('Server.png', $nodes[0]['icon']);

        self::assertSame(1, $nodes[1]['cpu']);
        self::assertSame(768, $nodes[1]['ram']);
        self::assertSame(8, $nodes[1]['serial']);
        self::assertSame(4096, $nodes[1]['nvram']);
        self::assertSame(0, $nodes[1]['delay']);
    }

    public function testYamlRamUsesTheSharedBoundsInsteadOfClamping(): void
    {
        // The untouched fixture values are still accepted verbatim.
        $fixture = $this->nodes($this->compiler->compile($this->fixture('ospf-triangle.yaml'))['payload']);
        self::assertSame(768, $fixture[0]['ram']);
        self::assertSame(512, $fixture[1]['ram']);

        foreach ([0, 63, -1, 131073, 1048576, 1.5, 'abc'] as $invalid) {
            $yaml = "schema: 1\nname: Bad RAM\ndefaults: {template: vpcs}\nnodes:\n  A:\n    ram: "
                . Yaml::dump($invalid) . "\n";
            self::assertStringContainsString('Node "A" ram', $this->compileError($yaml));
        }

        foreach ([64, 131072, '512'] as $valid) {
            $yaml = "schema: 1\nname: Bounds\ndefaults: {template: vpcs}\nnodes:\n  A:\n    ram: "
                . Yaml::dump($valid) . "\n";
            $nodes = $this->nodes($this->compiler->compile($yaml)['payload']);
            self::assertSame((int) $valid, $nodes[0]['ram']);
        }

        $defaulted = "schema: 1\nname: Default\ndefaults: {template: vpcs}\nnodes: {A: {}}\n";
        self::assertSame(
            512,
            $this->nodes($this->compiler->compile($defaulted)['payload'])[0]['ram'],
        );

        $this->template('dyn', <<<'YAML'
        schema: 1
        id: dyn
        name: Dyn
        kind: dynamips
        defaults: {ram: 256}
        options: {}
        YAML);
        $accepted = "schema: 1\nname: Dyn RAM\ndefaults: {template: dyn}\nnodes:\n  A:\n    ram: 8192\n";
        self::assertSame(8192, $this->nodes($this->compiler->compile($accepted)['payload'])[0]['ram']);
        $rejected = "schema: 1\nname: Dyn RAM\ndefaults: {template: dyn}\nnodes:\n  A:\n    ram: 8193\n";
        $error = $this->compileError($rejected);
        self::assertStringContainsString('8192', $error);
        self::assertStringContainsString('Node "A" ram', $error);
    }

    public function testIconsMustBeStaticBasenames(): void
    {
        foreach ([
            '../../about.php',
            '../../../api/v2/x',
            '//evil',
            'https://x/y',
            'Router.png/..',
            'missing.png',
        ] as $icon) {
            $yaml = "schema: 1\nname: Icon\nnodes:\n  A:\n    template: vpcs\n    icon: "
                . Yaml::dump($icon) . "\n";
            self::assertStringContainsString('icon', $this->compileError($yaml), $icon);
        }

        $yaml = "schema: 1\nname: Icon\nnodes:\n  A:\n    template: vpcs\n    icon: "
            . Yaml::dump('Cisco ACS.png') . "\n";
        $nodes = $this->nodes($this->compiler->compile($yaml)['payload']);
        self::assertSame('Cisco ACS.png', $nodes[0]['icon']);
    }

    public function testNetworkIconsMustBeStaticBasenames(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Network icons
        defaults: {template: vpcs}
        networks:
          lan:
            icon: lan.png
          cloud:
            type: cloud
            icon: cloud.png
        nodes:
          A:
            links:
              eth0: lan
        YAML;
        $networks = $this->networks($this->compiler->compile($yaml)['payload']);
        self::assertSame('lan.png', $networks[0]['attributes']['icon']);
        self::assertSame('cloud.png', $networks[1]['attributes']['icon']);

        foreach (['../../about.php', 'https://x/y', 'Router.png/..', 'missing.png'] as $icon) {
            $yaml = "schema: 1\nname: Icon\ndefaults: {template: vpcs}\nnetworks:\n  lan:\n    icon: "
                . Yaml::dump($icon) . "\nnodes: {A: {}}\n";
            self::assertStringContainsString('Network "lan" icon', $this->compileError($yaml), $icon);
        }
    }

    public function testInterfaceGrammarExtendsTheInterfaceList(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Ports
        defaults:
          template: iol
          ports: 1
        networks:
          lan: {}
        nodes:
          R1:
            links:
              e0/0: lan
              "2": lan
              ethernet1: lan
          R2:
            template: vpcs
            links:
              eth0: lan
        YAML;
        $nodes = $this->nodes($this->compiler->compile($yaml)['payload']);

        $r1 = $this->interfaces($nodes[0]);
        self::assertCount(3, $r1);
        self::assertSame('e0/0', $r1[0]['name']);
        self::assertSame('1', $r1[0]['network_id']);
        self::assertSame('1', $r1[1]['network_id']);
        self::assertSame('1', $r1[2]['network_id']);

        // R2 asked for eth0 on a VPCS node: the canonical name is generated.
        $r2 = $this->interfaces($nodes[1]);
        self::assertCount(1, $r2);
        self::assertSame('eth0', $r2[0]['name']);
    }

    public function testDuplicatePortSpellingsAreRejected(): void
    {
        $error = $this->compileError(<<<'YAML'
        schema: 1
        name: Duplicate
        defaults: {template: vpcs}
        networks: {lan: {}}
        nodes:
          A:
            links:
              e0: lan
              eth0: lan
        YAML);
        self::assertStringContainsString('Node "A"', $error);
        self::assertStringContainsString('linked more than once', $error);
    }

    public function testUnknownAndUnparseablePortsAreRejected(): void
    {
        self::assertStringContainsString('cannot be parsed', $this->compileError(<<<'YAML'
        schema: 1
        name: Bad port
        defaults: {template: vpcs}
        networks: {lan: {}}
        nodes:
          A:
            links: {foo: lan}
        YAML));

    }

    public function testUnknownNetworkAndNodeReferencesAreRejected(): void
    {
        self::assertStringContainsString('network "missing" is not declared', $this->compileError(<<<'YAML'
        schema: 1
        name: Unknown network
        defaults: {template: vpcs}
        nodes:
          A:
            links: {e0: missing}
        YAML));

        self::assertStringContainsString('node "Z" is not declared', $this->compileError(<<<'YAML'
        schema: 1
        name: Unknown node
        defaults: {template: vpcs}
        nodes:
          A: {}
        links:
          - [A.e0, Z.e0]
        YAML));
    }

    public function testSelfLinksAndDuplicatePointToPointPortsAreRejected(): void
    {
        self::assertStringContainsString('cannot link to itself', $this->compileError(<<<'YAML'
        schema: 1
        name: Self link
        defaults: {template: vpcs}
        nodes:
          A: {}
        links:
          - [A.e0, A.e1]
        YAML));

        self::assertStringContainsString('linked more than once', $this->compileError(<<<'YAML'
        schema: 1
        name: Duplicate link
        defaults: {template: vpcs}
        nodes:
          A: {}
          B: {}
        links:
          - [A.e0, B.e0]
          - [A.e0, B.e0]
        YAML));
    }

    public function testUnknownTemplateNamesTheNode(): void
    {
        $error = $this->compileError(<<<'YAML'
        schema: 1
        name: Missing template
        nodes:
          R1:
            template: does-not-exist
        YAML);
        self::assertStringContainsString('Node "R1"', $error);
        self::assertStringContainsString('does-not-exist', $error);
    }

    public function testTemplateIsRequired(): void
    {
        $error = $this->compileError(<<<'YAML'
        schema: 1
        name: No template
        nodes:
          R1: {}
        YAML);
        self::assertStringContainsString('template is required', $error);
    }

    public function testStructureErrors(): void
    {
        $cases = [
            "{\n" => 'Invalid YAML',
            "schema: 2\nname: X\nnodes: {A: {template: vpcs}}\n" => 'schema: 1',
            "schema: 1\nname: X\nmystery: 1\nnodes: {A: {template: vpcs}}\n" => 'Unknown top-level field "mystery"',
            "schema: 1\nname: X\nnodes: []\n" => 'must be a mapping',
            "schema: 1\nname: \nnodes: {A: {template: vpcs}}\n" => 'Lab name is required',
            "schema: 1\nname: X\nnodes: {A: {template: vpcs, bogus: 1}}\n" => 'unknown field "bogus"',
            "schema: 1\nname: X\nlayout: {mode: organic}\nnodes: {A: {template: vpcs}}\n" => 'layout.mode',
            "schema: 1\nname: X\nlayout: {mode: tree, root: Z}\nnodes: {A: {template: vpcs}}\n" => 'layout root "Z"',
            "schema: 1\nname: X\ndefaults: {template: vpcs, ram: nope}\nnodes: {A: {}}\n" => 'defaults.ram',
            "schema: 1\nname: X\nnetworks: [{lan: {}}]\nnodes: {A: {template: vpcs}}\n" => 'networks must be a mapping',
            "schema: 1\nname: X\nnetworks: {lan: {visibility: 9}}\nnodes: {A: {template: vpcs}}\n" => 'visibility',
            "schema: 1\nname: X\ntags: nope\nnodes: {A: {template: vpcs}}\n" => 'tags must be a list',
            "schema: 1\nname: X\nlinks: nope\nnodes: {A: {template: vpcs}}\n" => 'links must be a list',
        ];
        foreach ($cases as $yaml => $needle) {
            self::assertStringContainsString($needle, $this->compileError($yaml), $yaml);
        }
    }

    public function testConfigAndInputCaps(): void
    {
        $large = str_repeat('x', 65537);
        $yaml = "schema: 1\nname: Big config\ndefaults: {template: vpcs}\nnodes:\n  A:\n    config: \""
            . $large . "\"\n";
        self::assertStringContainsString('larger than 64 KiB', $this->compileError($yaml));

        self::assertStringContainsString(
            'larger than 10 MB',
            $this->compileError(str_repeat('# padding', 1200000))
        );
    }

    public function testNonUtf8ConfigIsRejected(): void
    {
        $yaml = "schema: 1\nname: Binary\ndefaults: {template: vpcs}\nnodes:\n  A:\n    config: !!binary /w==\n";
        self::assertStringContainsString('UTF-8', $this->compileError($yaml));
    }

    public function testMoreThan64NetworksAnd16PortsAreAccepted(): void
    {
        $yaml = "schema: 1\nname: Many networks\ndefaults: {template: vpcs}\nnetworks:\n";
        for ($index = 0; $index < 100; $index++) {
            $yaml .= '  n' . $index . ": {}\n";
        }
        $yaml .= "nodes:\n  A: {ports: 20, links: {eth19: n99}}\n";
        $compiled = $this->compiler->compile($yaml, 'many-networks.yaml');

        self::assertSame(100, $compiled['counts']['networks']);
        $nodes = $this->nodes($compiled['payload']);
        self::assertCount(20, $this->interfaces($nodes[0]));
    }

    public function testAstronomicalPortsAndLinkedIndexesAreRejectedBeforeGeneration(): void
    {
        self::assertStringContainsString('too many interfaces to generate', $this->compileError(<<<'YAML'
        schema: 1
        name: Huge ports
        defaults: {template: vpcs}
        nodes: {A: {ports: 999999999}}
        YAML));

        // Plain linked indexes are grammar-bounded (each numeric component
        // at most 255), so an astronomical index is unparseable rather than
        // a generation vector.
        self::assertStringContainsString('cannot be parsed', $this->compileError(<<<'YAML'
        schema: 1
        name: Huge linked index
        defaults: {template: vpcs}
        networks: {lan: {}}
        nodes:
          A:
            links: {eth999999999: lan}
        YAML));
    }

    public function testLabTotalGeneratedInterfacesBeyondTheBoundAreRejected(): void
    {
        // Each node is individually under the generation bound (262144);
        // together they exceed the lab-total bound.
        self::assertStringContainsString('too many interfaces to generate', $this->compileError(<<<'YAML'
        schema: 1
        name: Aggregate ports
        defaults: {template: vpcs}
        nodes: {A: {ports: 131073}, B: {ports: 131073}}
        YAML));
    }

    public function testIolPortBeyondTheFormer16PortCapIsAccepted(): void
    {
        $compiled = $this->compiler->compile(<<<'YAML'
        schema: 1
        name: Wide IOL
        defaults: {template: iol}
        networks: {lan: {}}
        nodes:
          A:
            ports: 20
            links: {e4/0: lan}
        YAML, 'wide-iol.yaml');

        $nodes = $this->nodes($compiled['payload']);
        $interfaces = $this->interfaces($nodes[0]);
        self::assertCount(20, $interfaces);
        self::assertSame('1', (string) $interfaces[16]['network_id']);
    }

    public function testNoncanonicalSlottedAliasesResolveCanonicallyAndOutOfRangePortsAreRejected(): void
    {
        foreach (['e0/4', 'e1/4', 'e0/255', 'e1/2'] as $port) {
            $compiled = $this->compiler->compile(
                "schema: 1\nname: Alias slotted port\ndefaults: {template: iol}\nnetworks: {lan: {}}\n"
                    . "nodes:\n  A:\n    links:\n      \"" . $port . "\": lan\n"
            );
            $nodes = $this->nodes($compiled['payload']);
            $interfaces = $this->interfaces($nodes[0]);
            $index = (new \TeraLab\Api\Labs\Compose\InterfaceGrammar())->portIndex($port);
            self::assertIsInt($index, $port);
            self::assertSame('1', (string) $interfaces[$index]['network_id'], $port);
            self::assertSame(
                (new \TeraLab\Api\Labs\Compose\InterfaceGrammar())->interfaceName('iol', $index),
                $interfaces[$index]['name'],
                $port,
            );
        }

        foreach (['e64/0', 'e63/4', 'e255/255'] as $port) {
            $error = $this->compileError(
                "schema: 1\nname: Bad slotted port\ndefaults: {template: iol}\nnetworks: {lan: {}}\n"
                    . "nodes:\n  A:\n    links:\n      \"" . $port . "\": lan\n"
            );
            self::assertStringContainsString('Node "A"', $error, $port);
            self::assertStringContainsString('cannot be parsed', $error, $port);
        }
    }

    public function testAliasAndCanonicalSpellingForSamePhysicalPortAreRejectedAsDuplicate(): void
    {
        $error = $this->compileError(
            "schema: 1\nname: Duplicate physical port\ndefaults: {template: iol}\nnetworks:\n  lan: {}\n  wan: {}\n"
                . "nodes:\n  A:\n    links:\n      e0/4: lan\n      e1/0: wan\n"
        );
        self::assertStringContainsString('Node "A"', $error);
        self::assertStringContainsString('linked more than once', $error);
    }

    public function testXmlUnsafeTextIsRejected(): void
    {
        $nonCharacter = "\xEF\xBF\xBE"; // U+FFFE
        $cases = [
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes: {A: {}}\nauthor: \"\\x01\"\n" => 'author',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes: {A: {}}\ntags: [\"\\x01\"]\n" => 'tags',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnetworks:\n  lan:\n    name: \"\\x01\"\nnodes: {A: {}}\n" => 'Network "lan" name',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes:\n  A:\n    image: \"\\x01\"\n" => 'Node "A": image',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes:\n  A:\n    icon: \"\\x01\"\n" => 'Node "A": icon',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes:\n  A:\n    console: \"\\x01\"\n" => 'Node "A": console',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnetworks:\n  lan:\n    type: \"\\x01\"\nnodes: {A: {}}\n" => 'Network "lan" type',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnetworks:\n  lan:\n    icon: \"\\x01\"\nnodes: {A: {}}\n" => 'Network "lan" icon',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes: {A: {}}\nbody: \"\\x01\"\n" => 'body',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes: {A: {}}\nauthor: !!binary /w==\n" => 'author',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes: {A: {}}\ndescription: \"" . $nonCharacter . "\"\n" => 'description',
            "schema: 1\nname: Unsafe\ndefaults: {template: vpcs}\nnodes:\n  \"" . $nonCharacter . "\": {}\n" => 'Node name',
        ];
        foreach ($cases as $yaml => $needle) {
            self::assertStringContainsString($needle, $this->compileError($yaml), $yaml);
        }
    }

    public function testSpacingIsCapped(): void
    {
        $yaml = "schema: 1\nname: Spacing\nlayout: {mode: grid, spacing: 10001}\n"
            . "defaults: {template: vpcs}\nnodes: {A: {}}\n";
        self::assertStringContainsString('between 1 and 10000', $this->compileError($yaml));

        $accepted = $this->compiler->compile(
            "schema: 1\nname: Spacing\nlayout: {mode: grid, spacing: 10000}\ndefaults: {template: vpcs}\nnodes: {A: {}, B: {}}\n"
        );
        self::assertSame(10080, $this->nodes($accepted['payload'])[1]['left']);
    }

    public function testLargeAliasBombIsRejected(): void
    {
        $yaml = "schema: 1\nname: Big alias bomb\ndefaults:\n  template: vpcs\nnodes:\n  A: &node\n    template: vpcs\n";
        for ($index = 0; $index < 160; $index++) {
            $yaml .= '  N' . $index . ": *node\n";
        }
        self::assertStringContainsString('aliases', $this->compileError($yaml));
    }

    public function testYamlWithMoreThan64NodesCompiles(): void
    {
        $yaml = "schema: 1\nname: Alias bomb\ndefaults:\n  template: vpcs\nnodes:\n  A: &node\n    template: vpcs\n";
        for ($index = 0; $index < 99; $index++) {
            $yaml .= '  N' . $index . ": *node\n";
        }
        $compiled = $this->compiler->compile($yaml);
        self::assertCount(100, $this->nodes($compiled['payload']));
    }

    public function testYamlNestingDepthIsBounded(): void
    {
        $nested = "'x'";
        for ($index = 0; $index < LabYamlCompiler::MAX_YAML_DEPTH + 2; $index++) {
            $nested = '[' . $nested . ']';
        }
        $yaml = "schema: 1\nname: Deep\ndefaults: {template: vpcs}\nnodes: {A: {}}\ntags: " . $nested . "\n";
        self::assertStringContainsString('Invalid YAML', $this->compileError($yaml));
    }

    public function testGridLayoutIsDeterministic(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Grid
        layout:
          mode: grid
          spacing: 200
        defaults: {template: vpcs}
        nodes:
          A: {}
          B: {}
          C: {}
          D: {}
          E:
            position: {left: 1000, top: 1000}
        YAML;
        $first = $this->nodes($this->compiler->compile($yaml)['payload']);
        $second = $this->nodes($this->compiler->compile($yaml)['payload']);
        self::assertSame($first, $second);
        self::assertSame([80, 80], [$first[0]['left'], $first[0]['top']]);
        self::assertSame([680, 80], [$first[3]['left'], $first[3]['top']]);
        self::assertSame([1000, 1000], [$first[4]['left'], $first[4]['top']]);
    }

    public function testTreeLayoutUsesBfsAndATailRowForUnconnectedNodes(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Tree
        layout:
          mode: tree
          root: A
        defaults: {template: vpcs}
        networks: {lan: {}}
        links:
          - [A.e0, B.e0]
          - [A.e1, C.e0]
        nodes:
          A: {}
          B: {}
          C: {}
          D: {}
        YAML;
        $nodes = $this->nodes($this->compiler->compile($yaml)['payload']);
        self::assertSame([80, 80], [$nodes[0]['left'], $nodes[0]['top']]);
        self::assertSame([320, 80], [$nodes[1]['left'], $nodes[1]['top']]);
        self::assertSame([320, 320], [$nodes[2]['left'], $nodes[2]['top']]);
        // Unconnected D lands in the tail row below the two levels.
        self::assertSame([80, 560], [$nodes[3]['left'], $nodes[3]['top']]);
    }

    public function testNetworksSitAtTheCentroidOfTheirMembers(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Centroid
        layout:
          mode: grid
          spacing: 200
        defaults: {template: vpcs}
        networks:
          lan: {}
          placed:
            position: {left: 10, top: 20}
        nodes:
          A:
            links: {e0: lan}
          B:
            links: {e0: lan}
          C:
            links: {e0: lan}
        YAML;
        $payload = $this->compiler->compile($yaml)['payload'];
        $networks = $this->networks($payload);
        // A=(80,80), B=(280,80), C=(480,80): the centroid is B's position.
        self::assertSame([280, 80], [$networks[0]['left'], $networks[0]['top']]);
        self::assertSame([10, 20], [$networks[1]['left'], $networks[1]['top']]);
    }

    public function testAliasNormalizationReturnsWarningsForNodeAndP2pLinks(): void
    {
        $nodeLinks = $this->compiler->compile(
            "schema: 1\nname: Alias Node Links\ndefaults: {template: iol}\nnetworks: {lan: {}}\n"
                . "nodes:\n  A:\n    links:\n      e0/4: lan\n"
        );
        $warnings = $nodeLinks['warnings'];
        self::assertNotEmpty($warnings);
        self::assertSame('interface_normalized', $warnings[0]['type']);
        self::assertSame('A', $warnings[0]['node']);
        self::assertSame('e0/4', $warnings[0]['value']);
        self::assertStringContainsString('e1/0', $warnings[0]['message']);
        $nodeInterfaces = $this->interfaces($this->nodes($nodeLinks['payload'])[0]);
        self::assertCount(5, $nodeInterfaces);
        self::assertSame('e1/0', $nodeInterfaces[4]['name']);
        self::assertSame('1', (string) $nodeInterfaces[4]['network_id']);

        $p2pLinks = $this->compiler->compile(
            "schema: 1\nname: Alias P2P Links\ndefaults: {template: iol}\n"
                . "nodes: {A: {}, B: {}}\nlinks:\n  - [A.e0/4, B.e0/0]\n"
        );
        $p2pWarnings = $p2pLinks['warnings'];
        self::assertNotEmpty($p2pWarnings);
        self::assertSame('interface_normalized', $p2pWarnings[0]['type']);
        self::assertSame('A', $p2pWarnings[0]['node']);
        self::assertSame('e0/4', $p2pWarnings[0]['value']);
        $aInterfaces = $this->interfaces($this->nodes($p2pLinks['payload'])[0]);
        self::assertSame('e1/0', $aInterfaces[4]['name']);
    }

    public function testAliasNormalizationWarningsReachValidateImportApplyAndDuplicateRefusal(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Alias Feedback
        defaults: {template: iol, image: missing-image.bin}
        networks:
          lan: {}
        nodes:
          A:
            links: {e0/4: lan}
        YAML;
        $duplicateYaml = <<<'YAML'
        schema: 1
        name: Duplicate Alias Feedback
        defaults: {template: iol}
        networks:
          lan: {}
          wan: {}
        nodes:
          A:
            links: {e0/4: lan, e1/0: wan}
        YAML;

        $pdo = (new Database($this->config))->pdo();
        (new Migrator($pdo, $this->config->migrationsDir()))->migrate();
        $agent = new AgentClient(
            $this->config,
            static function (string $method, string $path, array $payload): array {
                if (str_starts_with($path, '/v1/node.status')) {
                    return [200, '{"ok":true,"result":{"state":"stopped","ready":false}}'];
                }

                return [200, '{"ok":true,"result":{}}'];
            },
        );
        $service = new LabService(
            $this->config,
            new UnlParser(),
            new UnlWriter(),
            $agent,
            new LabLocks($pdo),
            new ImageReferences($pdo, $this->config),
            null,
            new TemplateRepository($this->config),
            $this->compiler,
        );

        $validated = $service->validateYaml($yaml, 'alias.yaml');
        self::assertTrue($validated['valid']);
        $normalized = array_values(array_filter(
            $validated['warnings'],
            static fn (array $warning): bool => ($warning['type'] ?? '') === 'interface_normalized',
        ));
        self::assertNotEmpty($normalized);
        self::assertSame('A', $normalized[0]['node'] ?? null);
        self::assertSame('e0/4', $normalized[0]['value'] ?? null);
        self::assertStringContainsString('e1/0', (string) ($normalized[0]['message'] ?? ''));

        $duplicateValidation = $service->validateYaml($duplicateYaml, 'duplicate.yaml');
        self::assertFalse($duplicateValidation['valid']);
        self::assertNotEmpty($duplicateValidation['errors']);
        self::assertStringContainsString('linked more than once', implode(' ', $duplicateValidation['errors']));

        $imported = $service->importYaml($yaml, 'alias.yaml', 'TeraLab', null, true);
        $importWarnings = array_values(array_filter(
            $imported['warnings'] ?? [],
            static fn (array $warning): bool => ($warning['type'] ?? '') === 'interface_normalized',
        ));
        self::assertNotEmpty($importWarnings);
        self::assertSame('A', $importWarnings[0]['node'] ?? null);
        self::assertSame('e0/4', $importWarnings[0]['value'] ?? null);
        self::assertSame('e1/0', $imported['node_list'][0]['interfaces'][4]['name'] ?? null);

        $applied = $service->applyYaml((string) $imported['id'], $yaml, 'alias.yaml', 1, null, true);
        $applyWarnings = array_values(array_filter(
            $applied['warnings'] ?? [],
            static fn (array $warning): bool => ($warning['type'] ?? '') === 'interface_normalized',
        ));
        self::assertNotEmpty($applyWarnings);
        self::assertSame('A', $applyWarnings[0]['node'] ?? null);
        self::assertSame('e0/4', $applyWarnings[0]['value'] ?? null);
        self::assertSame('e1/0', $applied['node_list'][0]['interfaces'][4]['name'] ?? null);
    }

    public function testValidateYamlReusesImportWarnings(): void
    {
        $pdo = (new Database($this->config))->pdo();
        (new Migrator($pdo, $this->config->migrationsDir()))->migrate();
        $service = new LabService(
            $this->config,
            new UnlParser(),
            new UnlWriter(),
            new AgentClient($this->config, static fn (string $method, string $path, array $payload): array => [200, '{"ok":true,"result":{}}']),
            new LabLocks($pdo),
            new ImageReferences($pdo, $this->config),
            null,
            new TemplateRepository($this->config),
            $this->compiler,
        );

        $yaml = <<<'YAML'
        schema: 1
        name: Warnings
        defaults:
          template: vpcs
          image: missing-image.bin
        networks:
          cloud:
            type: cloud
        nodes:
          A:
            links: {e0: cloud}
          B:
            links: {e0: cloud}
        YAML;
        $result = $service->validateYaml($yaml, 'warnings.yaml');
        self::assertTrue($result['valid']);
        self::assertSame([], $result['errors']);
        self::assertSame(['nodes' => 2, 'networks' => 1, 'links' => 2], $result['counts']);
        $types = array_column($result['warnings'], 'type');
        self::assertContains('image_unmapped', $types);
        self::assertContains('network_unsupported', $types);

        $invalid = $service->validateYaml("schema: 1\nname: X\n", 'bad.yaml');
        self::assertFalse($invalid['valid']);
        self::assertSame([], $invalid['warnings']);
        self::assertNotEmpty($invalid['errors']);
        self::assertSame(['nodes' => 0, 'networks' => 0, 'links' => 0], $invalid['counts']);
    }

    public function testHostNetworkCompilesWithUplink(): void
    {
        $yaml = <<<'YAML'
        schema: 1
        name: Host YAML
        defaults: {template: vpcs}
        networks:
          wan:
            type: host
            uplink: br0
            icon: cloud.png
        nodes:
          A:
            links: {e0: wan}
          B:
            links: {e0: wan}
        YAML;
        $compiled = $this->compiler->compile($yaml, 'host.yaml');
        $networks = $this->networks($compiled['payload']);
        self::assertCount(1, $networks);
        self::assertSame('host', $networks[0]['type']);
        self::assertSame('br0', $networks[0]['uplink']);
        self::assertSame('cloud.png', $networks[0]['icon']);
        self::assertArrayNotHasKey('uplink', $this->networks($compiled['payload'])[0]['attributes']);
    }

    public function testHostUplinkIsRequiredAndForbiddenOnOtherTypes(): void
    {
        $base = <<<'YAML'
        schema: 1
        name: Invalid Uplink
        defaults: {template: vpcs}
        networks:
          wan:
            type: host
        nodes:
          A:
            links: {e0: wan}
          B:
            links: {e0: wan}
        YAML;
        self::assertSame(
            'Network "wan" of type "host" requires an uplink.',
            $this->compileError($base),
        );

        $invalid = <<<'YAML'
        schema: 1
        name: Invalid Uplink
        defaults: {template: vpcs}
        networks:
          wan:
            type: host
            uplink: "br 0"
        nodes:
          A:
            links: {e0: wan}
          B:
            links: {e0: wan}
        YAML;
        self::assertSame(
            'Network "wan" has an invalid host uplink.',
            $this->compileError($invalid),
        );
        $stray = str_replace('type: host', 'type: bridge', $this->hostYaml());
        self::assertSame(
            'Network "wan" may not set an uplink unless its type is "host".',
            $this->compileError($stray),
        );
    }

    public function testHostYamlImportAndApplyAreAdminOnly(): void
    {
        $pdo = (new Database($this->config))->pdo();
        (new Migrator($pdo, $this->config->migrationsDir()))->migrate();
        $templates = new TemplateRepository($this->config);
        $agent = new AgentClient($this->config, static function (string $method, string $path, array $payload): array {
            if (str_starts_with($path, '/v1/node.status')) {
                return [404, '{"ok":false,"error":{"code":"not_found","message":"node not found"}}'];
            }

            return [200, '{"ok":true,"result":{"nodes":[],"host_uplinks":["br0"]}}'];
        });
        $service = new LabService(
            $this->config,
            new UnlParser(),
            new UnlWriter(),
            $agent,
            new LabLocks($pdo),
            new ImageReferences($pdo, $this->config),
            null,
            $templates,
            $this->compiler,
        );
        $yaml = $this->hostYaml();

        try {
            $service->importYaml($yaml, 'host.yaml', 'editor', 'editor-id', false);
            self::fail('editor must not import host YAML');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
            self::assertSame('Only an administrator may add or change a host network.', $exception->getMessage());
        }
        $imported = $service->importYaml($yaml, 'host.yaml', 'admin', 'admin-id', true);
        self::assertSame('host', $imported['network_list'][0]['type']);
        self::assertSame('br0', $imported['network_list'][0]['uplink']);

        $id = (string) $imported['id'];
        try {
            $service->applyYaml($id, $yaml, 'host.yaml', 1, 'editor-id', false);
            self::fail('editor must not apply host YAML');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->status);
        }
        $applied = $service->applyYaml($id, $yaml, 'host.yaml', 1, 'admin-id', true);
        self::assertSame('br0', $applied['network_list'][0]['uplink']);
    }

    private function hostYaml(): string
    {
        return <<<'YAML'
        schema: 1
        name: Host YAML Lab
        defaults: {template: vpcs}
        networks:
          wan:
            type: host
            uplink: br0
        nodes:
          A:
            links: {e0: wan}
          B:
            links: {e0: wan}
        YAML;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function labFor(array $payload): array
    {
        return [
            'id' => '00000000-0000-4000-8000-000000000000',
            'name' => (string) ($payload['name'] ?? ''),
            'author' => (string) ($payload['author'] ?? ''),
            'description' => (string) ($payload['description'] ?? ''),
            'body' => (string) ($payload['body'] ?? ''),
            'version' => '1',
            'revision' => 1,
            'node_list' => $payload['nodes'] ?? [],
            'network_list' => $payload['networks'] ?? [],
            'attributes' => ['tags' => implode(',', (array) ($payload['tags'] ?? []))],
            'extra_xml' => [],
        ];
    }

    private function compileError(string $yaml): string
    {
        try {
            $this->compiler->compile($yaml);
            self::fail('expected the compiler to reject the YAML');
        } catch (HttpException $exception) {
            self::assertSame(422, $exception->status);

            return $exception->getMessage();
        }
    }

    private function fixture(string $name): string
    {
        $path = __DIR__ . '/fixtures/labs/' . $name;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function template(string $id, string $yaml): void
    {
        $directory = $this->config->templatesDir;
        if (!is_dir($directory)) {
            mkdir($directory, 0770, true);
        }
        file_put_contents($directory . '/' . $id . '.yaml', $yaml);
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function nodes(array $payload): array
    {
        $nodes = $payload['nodes'] ?? [];
        self::assertIsArray($nodes);

        /** @var list<array<string, mixed>> $nodes */
        return $nodes;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private function networks(array $payload): array
    {
        $networks = $payload['networks'] ?? [];
        self::assertIsArray($networks);

        /** @var list<array<string, mixed>> $networks */
        return $networks;
    }

    /**
     * @param array<string, mixed> $node
     * @return list<array<string, mixed>>
     */
    private function interfaces(array $node): array
    {
        $interfaces = $node['interfaces'] ?? [];
        self::assertIsArray($interfaces);

        /** @var list<array<string, mixed>> $interfaces */
        return $interfaces;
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
