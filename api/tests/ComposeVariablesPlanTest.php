<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Tests;

use PHPUnit\Framework\TestCase;
use TeraLab\Api\Config;
use TeraLab\Api\Labs\Compose\Diagnostic;
use TeraLab\Api\Labs\Compose\CidrValue;
use TeraLab\Api\Labs\Compose\PlanService;
use TeraLab\Api\Labs\Compose\ProjectSnapshot;
use TeraLab\Api\Labs\Compose\ResolvedPlan;
use TeraLab\Api\Labs\Compose\TemplateValue;
use TeraLab\Api\Labs\Compose\VariableEngine;
use TeraLab\Api\Templates\TemplateRepository;
use TeraLab\Api\Tests\Support\StaticAssets;

final class ComposeVariablesPlanTest extends TestCase
{
    use StaticAssets;

    private string $root;
    private Config $config;
    private PlanService $planner;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/teralab-variables-plan-' . bin2hex(random_bytes(6));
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

    public function testVariablesRenderAllowlistedFieldsMetadataConfigAndCidrOps(): void
    {
        $files = [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata:
              id: var-lab
              name: "Lab {{ lab_suffix }}"
              description: "Site {{ site }}"
              author: "{{ author }}"
              tags: ["{{ tag1 }}", static]
            variables:
              lab_suffix: Template
              site: lab.example
              author: TeraLab
              tag1: composed
              "*.domain": lab.example
              R1.hostname: CORE-EDGE
              unused_value: ignored
            topology:
              source: ./topologies/root.yaml
            YAML,
            'topologies/root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata:
              id: var-root
              name: "Root {{ root_name }}"
            variables:
              root_name: Topology
              "*.ntp_server": "{{ ntp_fallback }}"
              ntp_fallback: 10.0.0.10
              R2.hostname: SPINE-R2
              mem: 2048
              port_count: 3
              display: "{{ site }}"
            devices:
              - id: R1
                name: "{{ hostname }}"
                template: iol
                ports: "{{ port_count }}"
                variables:
                  hostname: R1-default
                  domain: device.example
                  prefix: R1
                  subnet: 10.0.0.0/24
                  multi: "line1\nline2\n"
                config:
                  startup:
                    - inline: |
                        hostname {{ hostname }}
                        domain {{ domain }}
                        ip {{ subnet.host(1) }} {{ subnet.networkAddress() }} {{ subnet.broadcastAddress() }}
                        prefix {{ subnet.prefixLength() }}
                        sub {{ subnet.subnet(26, 3) }}
                        escaped {{{{literal}}
                        multi A {{ multi }} B
              - id: R2
                source: ../devices/r2.yaml
                overrides:
                  ram: "{{ mem }}"
                  icon: Router.png
                  config:
                    startup:
                      - source: ./configs/r2.cfg
              - id: R3
                name: "{{ display }}-r3"
                template: vpcs
                variables:
                  domain: r3.example
                  ntp_server: 10.9.9.9
                config:
                  startup:
                    - inline: "ntp {{ ntp_server }}"
            networks:
              lan-a:
                name: "LAN {{ site }}"
            links:
              - endpoints:
                  - {device: R1, interface: e0/0}
                  - {device: R3, interface: eth0}
                name: "link {{ root_name }}"
            YAML,
            'devices/r2.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata:
              id: r2
              name: "ROUTER-{{ hostname }}"
              description: "Device at {{ site }}"
              annotations:
                inventory: "asset-{{ hostname }}"
              provenance:
                source: "{{ site }}"
            template: vpcs
            variables:
              hostname: R2-default
              domain: r2.example
              ntp_server: 10.0.0.1
            YAML,
            'topologies/configs/r2.cfg' => "hostname {{ hostname }}\ndomain {{ domain }}\nntp {{ ntp_server }}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame('Lab Template', $plan->payload['name']);
        self::assertSame('Site lab.example', $plan->payload['description']);
        self::assertSame('TeraLab', $plan->payload['author']);
        self::assertSame(['composed', 'static'], $plan->payload['tags']);

        $nodes = $plan->payload['nodes'];
        self::assertSame(['CORE-EDGE', 'ROUTER-SPINE-R2', 'lab.example-r3'], array_column($nodes, 'name'));
        self::assertSame([512, 2048, 512], array_column($nodes, 'ram'));
        self::assertSame(3, count($nodes[0]['interfaces']));
        self::assertSame('Router.png', $nodes[1]['icon']);

        $r1Config = (string) $nodes[0]['config'];
        self::assertStringContainsString("hostname CORE-EDGE\n", $r1Config);
        self::assertStringContainsString("domain lab.example\n", $r1Config);
        self::assertStringContainsString("ip 10.0.0.1 10.0.0.0 10.0.0.255\n", $r1Config);
        self::assertStringContainsString("prefix 24\n", $r1Config);
        self::assertStringContainsString("sub 10.0.0.192/26\n", $r1Config);
        self::assertStringContainsString("escaped {{literal}}\n", $r1Config);
        self::assertStringContainsString("multi A line1\nline2\n B", $r1Config);

        // Override config resolves relative to the overriding topology file
        // and sees the overridden device defaults/authorities.
        self::assertSame(
            "hostname SPINE-R2\ndomain lab.example\nntp 10.0.0.10\n",
            (string) $nodes[1]['config'],
        );
        // R3 declares domain and ntp_server: Lab and Topology wildcards apply.
        self::assertSame('ntp 10.0.0.10', (string) $nodes[2]['config']);

        $instance = $plan->instances[1];
        self::assertSame('ROUTER-SPINE-R2', $instance['metadata']['name']);
        self::assertSame('Device at lab.example', $instance['metadata']['description']);
        self::assertSame('asset-SPINE-R2', $instance['metadata']['annotations']['inventory']);
        self::assertSame('lab.example', $instance['metadata']['provenance']['source']);

        $networks = $plan->payload['networks'];
        self::assertSame('LAN lab.example', $networks[0]['name']);
        self::assertSame('link Topology', $networks[1]['name']);

        self::assertSame([
            'lab_suffix' => 'Template',
            'site' => 'lab.example',
            'author' => 'TeraLab',
            'tag1' => 'composed',
            'unused_value' => 'ignored',
            'root_name' => 'Topology',
            'ntp_fallback' => '10.0.0.10',
            'mem' => 2048,
            'port_count' => 3,
            'display' => 'lab.example',
            'R1.hostname' => 'CORE-EDGE',
            'R1.domain' => 'lab.example',
            'R1.prefix' => 'R1',
            'R1.subnet' => '10.0.0.0/24',
            'R1.multi' => "line1\nline2\n",
            'R2.hostname' => 'SPINE-R2',
            'R2.domain' => 'lab.example',
            'R2.ntp_server' => '10.0.0.10',
            'R3.domain' => 'lab.example',
            'R3.ntp_server' => '10.0.0.10',
        ], $plan->variables);
        $withResolved = $plan->toArray(true);
        self::assertSame($plan->variables, $withResolved['resolved']['variables']);
        self::assertSame($plan->variables, $plan->toArray()['variables']);
        self::assertSame(count($plan->variables), $withResolved['summary']['variables']);

        // Config result metadata carries the rendered hash while retaining the
        // original source hash.
        $fragment = $plan->instances[1]['configFragments'][0];
        self::assertSame('topologies/configs/r2.cfg', $fragment['path']);
        self::assertSame(hash('sha256', $files['topologies/configs/r2.cfg']), $fragment['sha256']);
        self::assertNotSame($fragment['sha256'], $fragment['result']['sha256']);
        self::assertSame(hash('sha256', (string) $nodes[1]['config']), $fragment['result']['sha256']);
    }

    public function testPrecedenceMatrix(): void
    {
        $files = [
            'lab.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Lab
            metadata: {id: precedence, name: Precedence}
            variables:
              "*.domain": lab.example
              "*.site": LAB-WILD
              R1.hostname: LAB-R1
            topology:
              source: ./root.yaml
            YAML,
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: root}
            variables:
              "*.domain": topo.example
              "*.hostname": TOPO-WILDCARD
              R1.hostname: TOPO-R1
              "*.R2.hostname": NARROW-R2
              R3.hostname: TOPO-R3
              R1.site: TOPO-EXACT
            devices:
              - id: R1
                template: vpcs
                variables: {hostname: R1-default, domain: r1.example, site: r1-site}
              - id: R2
                template: vpcs
                variables: {hostname: R2-default, domain: r2.example, site: r2-site}
              - id: R3
                template: vpcs
                variables: {hostname: R3-default, domain: r3.example, site: r3-site}
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files));
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        // Outer Lab authority wins over inner Topology exact/wildcard.
        self::assertSame('LAB-R1', $plan->variables['R1.hostname']);
        self::assertSame('lab.example', $plan->variables['R1.domain']);
        // Narrow wildcard beats broader wildcard within the same authority.
        self::assertSame('NARROW-R2', $plan->variables['R2.hostname']);
        self::assertSame('lab.example', $plan->variables['R2.domain']);
        // Exact beats wildcard within the same authority.
        self::assertSame('TOPO-R3', $plan->variables['R3.hostname']);
        self::assertSame('lab.example', $plan->variables['R3.domain']);
        // Outer Lab wildcard still beats inner Topology exact.
        self::assertSame('LAB-WILD', $plan->variables['R1.site']);

        // Sibling device defaults stay independent; aliases are isolated.
        $files2 = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: siblings}
            devices:
              - id: A
                name: "{{ hostname }}"
                template: vpcs
                variables: {hostname: alpha}
              - id: B
                name: "{{ hostname }}"
                template: vpcs
                variables: {hostname: beta}
            YAML,
        ];
        $plan2 = $this->planner->plan(ProjectSnapshot::fromMap($files2), 'root.yaml');
        self::assertTrue($plan2->valid, $this->diagnostics($plan2));
        self::assertSame(['alpha', 'beta'], array_column($plan2->payload['nodes'], 'name'));
        self::assertSame('alpha', $plan2->variables['A.hostname']);
        self::assertSame('beta', $plan2->variables['B.hostname']);
    }

    public function testWildcardNeverCreatesVariablesAndNonDeclaringDevicesAreUnaffected(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: wild}
            variables:
              "*.domain": lab.example
              "*.unused": never
            devices:
              - id: A
                template: vpcs
                variables: {domain: a.example}
              - id: B
                template: vpcs
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame('lab.example', $plan->variables['A.domain']);
        self::assertArrayNotHasKey('B.domain', $plan->variables);
        self::assertArrayNotHasKey('A.unused', $plan->variables);
        self::assertArrayNotHasKey('B.unused', $plan->variables);

        // A config referencing a wildcard-only name is still undefined.
        $invalidYaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata: {id: wild}
        variables:
          "*.unused": never
        devices:
          - id: B
            template: vpcs
            config:
              startup:
                - inline: "{{ unused }}"
        YAML;
        $invalid = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $invalidYaml]), 'root.yaml');
        self::assertFalse($invalid->valid);
        self::assertSame('undefined_variable', $invalid->diagnostics[0]->code);
        self::assertStringContainsString('unused', $invalid->diagnostics[0]->message);
    }

    public function testNamespaceCollisionShadowingAndUndeclaredExactSelectorErrors(): void
    {
        // Variable name colliding with a device resource id.
        $collision = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  R1: bad\ndevices:\n  - {id: R1, template: vpcs}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($collision), 'root.yaml');
        self::assertSame('namespace_collision', $plan->diagnostics[0]->code);
        self::assertStringContainsString('R1', $plan->diagnostics[0]->message);

        // Variable name colliding with a network resource id.
        $networkCollision = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  lan: bad\ndevices:\n  - {id: R1, template: vpcs}\nnetworks:\n  lan: {}\n",
        ];
        self::assertSame(
            'namespace_collision',
            $this->planner->plan(ProjectSnapshot::fromMap($networkCollision), 'root.yaml')->diagnostics[0]->code,
        );

        // Ancestor shadowing Lab -> Topology and Topology -> Device.
        $shadow = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\nvariables:\n  domain: lab\n  Thing: bad\ntopology:\n  source: ./root.yaml\n",
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  domain: topo\ndevices:\n  - {id: R1, template: vpcs}\n",
        ];
        // Namespace collision with device id uses lowercase id; avoid unrelated
        // collision here by renaming the lab variable.
        $shadow['lab.yaml'] = str_replace("  Thing: bad\n", '', (string) $shadow['lab.yaml']);
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($shadow));
        self::assertSame('variable_shadowing', $plan->diagnostics[0]->code);
        self::assertStringContainsString('domain', $plan->diagnostics[0]->message);
        self::assertStringContainsString('lab.yaml', $plan->diagnostics[0]->message);

        $deviceShadow = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  hostname: topo\ndevices:\n  - id: R1\n    template: vpcs\n    variables: {hostname: dev}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($deviceShadow), 'root.yaml');
        self::assertSame('variable_shadowing', $plan->diagnostics[0]->code);

        // Exact selector targeting an undeclared variable names the result address.
        $exact = [
            'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: l, name: L}\nvariables:\n  \"T1.SP1.hostname\": nope\ntopology:\n  source: ./root.yaml\n",
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\ndevices:\n  - {id: R1, template: vpcs}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($exact));
        self::assertSame('undeclared_selector_target', $plan->diagnostics[0]->code);
        self::assertStringContainsString('T1.SP1.hostname', $plan->diagnostics[0]->message);

        // Invalid variable names/selectors.
        foreach ([
            "variables:\n  \".bad\": 1" => 'invalid_selector',
            "variables:\n  \"a.*.b\": 1" => 'invalid_selector',
            "variables:\n  \"1bad\": 1" => 'invalid_variable_name',
            "variables:\n  \"*.\": 1" => 'invalid_selector',
        ] as $variables => $code) {
            $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\n" . $variables . "\ndevices:\n  - {id: R1, template: vpcs}\n";
            $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
            self::assertSame($code, $plan->diagnostics[0]->code, $variables);
        }
        // A wildcard selector alone is invalid; "*.<var>" is required.
        $wild = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  \"*\": x\ndevices:\n  - {id: R1, template: vpcs}\n";
        self::assertSame('invalid_selector', $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $wild]), 'root.yaml')->diagnostics[0]->code);
    }

    public function testVariableDeclarationValueValidation(): void
    {
        foreach ([
            'null value' => ["a: null", 'invalid_variable_value'],
            'empty value' => ["a: \"\"", 'invalid_variable_value'],
            'list value' => ["a: [1, 2]", 'unsupported_value_type'],
            'map value' => ["a: {b: 1}", 'unsupported_value_type'],
            'float value' => ["a: 1.5", 'unsupported_value_type'],
        ] as $label => [$entry, $code]) {
            $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  $entry\ndevices:\n  - {id: R1, template: vpcs}\n";
            $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
            self::assertFalse($plan->valid, $label);
            self::assertSame($code, $plan->diagnostics[0]->code, $label);
            self::assertStringNotContainsString('null', strtolower($plan->diagnostics[0]->message));
        }
        // Non-mapping variables block.
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables: [a, b]\ndevices:\n  - {id: R1, template: vpcs}\n";
        self::assertSame('invalid_type', $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml')->diagnostics[0]->code);
    }

    public function testDerivedGraphOrderCycleTypedValuesAndInjectionSafety(): void
    {
        $validYaml = <<<'YAML'
        apiVersion: teralab.io/v2
        kind: Topology
        metadata:
          id: derived
          name: "{{ computed }}"
        variables:
          computed: "{{ b }}-{{ flag }}"
          b: "{{ a }}-x"
          a: 42
          flag: true
          whole_ref: "{{ a }}"
          cidr: 10.0.0.0/24
          cidr_text: "{{ cidr }}"
          cidr_copy: "{{ cidr_text }}"
          host_from_copy: "{{ cidr_copy.host(1) }}"
          c: supersecret
          literal_braces: "{{{{ c }}"
        devices:
          - id: R1
            template: vpcs
            ports: "{{ whole_ref }}"
            variables:
              multi: "line1\nline2\n"
            config:
              startup:
                - inline: |
                    port={{ whole_ref }}
                    literal {{ b }}
                    inject {{ literal_braces }}
                    multi A {{ multi }} B
        YAML;
        $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $validYaml]), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame('42-x-true', $plan->payload['name']);
        self::assertSame(42, $plan->variables['whole_ref']);
        self::assertSame('42-x-true', $plan->variables['computed']);
        self::assertSame('10.0.0.0/24', $plan->variables['cidr']);
        self::assertSame('10.0.0.0/24', $plan->variables['cidr_text']);
        self::assertSame('10.0.0.0/24', $plan->variables['cidr_copy']);
        self::assertSame('10.0.0.1', $plan->variables['host_from_copy']);
        // ports from a whole integer reference expands to 42 interfaces.
        self::assertCount(42, $plan->payload['nodes'][0]['interfaces']);
        $config = (string) $plan->payload['nodes'][0]['config'];
        self::assertStringContainsString('port=42', $config);
        self::assertStringContainsString('literal 42-x', $config);
        // b's value was inserted once; the resulting literal braces are not rescanned.
        self::assertStringContainsString('inject {{ c }}', $config);
        self::assertStringNotContainsString('supersecret', $config);
        self::assertStringContainsString("multi A line1\nline2\n B", $config);

        // Dependency cycle with full chain.
        $cycle = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  a: \"{{ b }}\"\n  b: \"{{ c }}\"\n  c: \"{{ a }}\"\ndevices:\n  - {id: R1, template: vpcs}\n";
        $cyclePlan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $cycle]), 'root.yaml');
        self::assertFalse($cyclePlan->valid);
        self::assertSame('variable_cycle', $cyclePlan->diagnostics[0]->code);
        self::assertStringContainsString('a → b → c → a', $cyclePlan->diagnostics[0]->message);
        self::assertSame('root.yaml', $cyclePlan->diagnostics[0]->sourceFile);
        self::assertStringContainsString('variables.a', (string) $cyclePlan->diagnostics[0]->fieldPath);

        // Typed whole-reference string in an integer field is rejected.
        $badTyped = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  p: \"4\"\ndevices:\n  - id: R1\n    template: vpcs\n    ports: \"{{ p }}\"\n";
        $badPlan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $badTyped]), 'root.yaml');
        self::assertFalse($badPlan->valid);
        self::assertSame('invalid_property', $badPlan->diagnostics[0]->code);
        self::assertSame('devices[0].ports', $badPlan->diagnostics[0]->fieldPath);

        $v6 = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  net: 2001:db8::/32\n  bad: \"{{ net.broadcastAddress() }}\"\ndevices:\n  - {id: R1, template: vpcs}\n";
        $v6Plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $v6]), 'root.yaml');
        self::assertFalse($v6Plan->valid);
        self::assertSame('invalid_cidr_operation', $v6Plan->diagnostics[0]->code);
        self::assertSame('root.yaml', $v6Plan->diagnostics[0]->sourceFile);
        self::assertSame('variables.bad', $v6Plan->diagnostics[0]->fieldPath);
        self::assertStringContainsString('IPv6', $v6Plan->diagnostics[0]->message);
    }

    public function testUndefinedVariableDiagnosticsAndConfigLineNumbers(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: t}
            variables:
              secret: supersecret
              broken: "{{ missing_definition }}"
            devices:
              - {id: R1, template: vpcs}
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertSame('undefined_variable', $plan->diagnostics[0]->code);
        self::assertStringContainsString('missing_definition', $plan->diagnostics[0]->message);
        self::assertStringNotContainsString('supersecret', $plan->diagnostics[0]->message);
        self::assertSame('root.yaml', $plan->diagnostics[0]->sourceFile);
        self::assertSame('variables.broken', $plan->diagnostics[0]->fieldPath);
        self::assertSame('t', $plan->diagnostics[0]->resourceId);

        $configFiles = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: t}
            variables:
              secret: supersecret
            devices:
              - id: R1
                template: vpcs
                config:
                  startup:
                    - inline: |
                        line one ok
                        line two ok
                        port {{ missing_config }}
            YAML,
        ];
        $configPlan = $this->planner->plan(ProjectSnapshot::fromMap($configFiles), 'root.yaml');
        self::assertFalse($configPlan->valid);
        $diagnostic = $configPlan->diagnostics[0];
        self::assertSame('undefined_variable', $diagnostic->code);
        self::assertSame('root.yaml', $diagnostic->sourceFile);
        self::assertSame(3, $diagnostic->line);
        self::assertSame('R1', $diagnostic->resourceId);
        self::assertStringContainsString('missing_config', $diagnostic->message);
        self::assertStringNotContainsString('supersecret', $diagnostic->message);
        self::assertStringContainsString('config.startup', (string) $diagnostic->fieldPath);
    }

    public function testRenderedConfigFragmentsPreserveOrderNewlinesAndSourceDiagnostics(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: fragments}
            devices:
              - id: R1
                template: vpcs
                variables:
                  host: edge
                config:
                  startup:
                    - inline: "first {{ host }}\n"
                    - source: ./configs/second.cfg
                    - inline: "third {{ host }}"
            YAML,
            'configs/second.cfg' => "second {{ host }}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        $node = $plan->payload['nodes'][0];
        self::assertSame(
            "first edge\n\nsecond edge\n\nthird edge",
            (string) $node['config'],
        );
        $fragments = $plan->instances[0]['configFragments'];
        self::assertCount(3, $fragments);
        self::assertSame(['inline', 'source', 'inline'], array_column($fragments, 'kind'));
        self::assertSame('configs/second.cfg', $fragments[1]['path']);
        self::assertSame(hash('sha256', $files['configs/second.cfg']), $fragments[1]['sha256']);
        self::assertSame(hash('sha256', 'second edge' . "\n"), $fragments[1]['result']['sha256']);
        self::assertSame('fragment:1', $fragments[1]['result']['ref']);

        // Diagnostics from a source fragment identify the config file and its line.
        $files['configs/second.cfg'] = "line one\nline two\n{{ missing_from_file }}\n";
        $invalid = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertFalse($invalid->valid);
        $diagnostic = $invalid->diagnostics[0];
        self::assertSame('undefined_variable', $diagnostic->code);
        self::assertSame('configs/second.cfg', $diagnostic->sourceFile);
        self::assertSame(3, $diagnostic->line);
        self::assertSame('R1', $diagnostic->resourceId);
        self::assertStringContainsString('missing_from_file', $diagnostic->message);
    }

    public function testConfigLimitAfterRenderingAndNonTemplatableStructuralFields(): void
    {
        $big = str_repeat('x', 65537);
        $yaml = "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  big: \"$big\"\ndevices:\n  - id: R1\n    template: vpcs\n    config:\n      startup:\n        - inline: \"{{ big }}\"\n";
        $plan = $this->planner->plan(ProjectSnapshot::fromMap(['root.yaml' => $yaml]), 'root.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('config_too_large', $plan->diagnostics[0]->code);

        $structural = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata: {id: t}
            variables:
              tmpl: vpcs
              dev: R1
            devices:
              - id: R1
                template: "{{ tmpl }}"
            YAML,
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($structural), 'root.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('unknown_template', $plan->diagnostics[0]->code);
        self::assertStringContainsString('{{ tmpl }}', $plan->diagnostics[0]->message);

        $metadataTooLong = [
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: t}\nvariables:\n  n: \"" . str_repeat('a', 129) . "\"\ndevices:\n  - id: R1\n    name: \"{{ n }}\"\n    template: vpcs\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($metadataTooLong), 'root.yaml');
        self::assertFalse($plan->valid);
        self::assertSame('invalid_rendered_value', $plan->diagnostics[0]->code);
    }

    public function testRenderedMetadataNamesRejectXmlNonCharacters(): void
    {
        $nonCharacters = ["\xEF\xBF\xBE", "\xEF\xBF\xBF"];
        foreach ($nonCharacters as $bad) {
            $cases = [
                'lab metadata name' => [
                    'files' => [
                        'lab.yaml' => "apiVersion: teralab.io/v2\nkind: Lab\nmetadata: {id: xml-lab, name: \"Lab {{ suffix }}\"}\n"
                            . "variables:\n  suffix: \"$bad\"\ntopology: {source: ./root.yaml}\n",
                        'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: xml-root}\n"
                            . "devices:\n  - {id: R1, template: vpcs}\n",
                    ],
                    'root' => 'lab.yaml',
                    'fieldPath' => 'metadata.name',
                ],
                'topology metadata name' => [
                    'files' => [
                        'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: xml-topo, name: \"Topo {{ suffix }}\"}\n"
                            . "variables:\n  suffix: \"$bad\"\ndevices:\n  - {id: R1, template: vpcs}\n",
                    ],
                    'root' => 'root.yaml',
                    'fieldPath' => 'metadata.name',
                ],
                'inline device name' => [
                    'files' => [
                        'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: xml-inline}\n"
                            . "variables:\n  suffix: \"$bad\"\ndevices:\n"
                            . "  - id: R1\n    name: \"DEV {{ suffix }}\"\n    template: vpcs\n",
                    ],
                    'root' => 'root.yaml',
                    'fieldPath' => 'devices[0].name',
                ],
                'device definition name' => [
                    'files' => [
                        'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: xml-device}\n"
                            . "devices:\n  - {id: R1, source: ./devices/r1.yaml}\n",
                        'devices/r1.yaml' => "apiVersion: teralab.io/v2\nkind: Device\nmetadata: {id: r1, name: \"DEV {{ suffix }}\"}\n"
                            . "variables:\n  suffix: \"$bad\"\ntemplate: vpcs\n",
                    ],
                    'root' => 'root.yaml',
                    'fieldPath' => 'metadata.name',
                ],
            ];
            foreach ($cases as $label => $case) {
                $plan = $this->planner->plan(ProjectSnapshot::fromMap($case['files']), $case['root']);
                self::assertFalse($plan->valid, $label);
                self::assertSame('invalid_rendered_value', $plan->diagnostics[0]->code, $label);
                self::assertSame($case['fieldPath'], $plan->diagnostics[0]->fieldPath, $label);
            }
        }

        $rawInline = "\xEF\xBF\xBE";
        $rawPlan = $this->planner->plan(ProjectSnapshot::fromMap([
            'root.yaml' => "apiVersion: teralab.io/v2\nkind: Topology\nmetadata: {id: xml-raw}\n"
                . "devices:\n  - id: R1\n    name: \"DEV $rawInline\"\n    template: vpcs\n",
        ]), 'root.yaml');
        self::assertFalse($rawPlan->valid);
        self::assertSame('invalid_rendered_value', $rawPlan->diagnostics[0]->code);
    }

    public function testRootTopologyMetadataAndLexicalReusableDefinition(): void
    {
        $files = [
            'root.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Topology
            metadata:
              id: lexical
              name: "Root {{ label }}"
              description: "Uses {{ label }}"
            variables:
              label: lexical
              image_name: node.bin
            devices:
              - id: R1
                source: ./router.yaml
              - id: R2
                source: ./router.yaml
            YAML,
            'router.yaml' => <<<'YAML'
            apiVersion: teralab.io/v2
            kind: Device
            metadata:
              id: router
              name: "{{ hostname }}.example"
            template: vpcs
            image: "{{ image_name }}"
            variables:
              hostname: "{{ prefix }}-default"
              prefix: node
              upper: "{{ hostname }}-upper"
            config:
              startup:
                - source: ./base.cfg
            YAML,
            'base.cfg' => "host {{ hostname }}\n",
        ];
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame('Root lexical', $plan->payload['name']);
        self::assertSame('Uses lexical', $plan->payload['description']);
        // Device definition expressions resolve lexically inside each instance.
        self::assertSame(
            ['node-default.example', 'node-default.example'],
            array_column($plan->payload['nodes'], 'name'),
        );
        self::assertSame('node-default-upper', $plan->variables['R1.upper']);
        self::assertSame('node-default-upper', $plan->variables['R2.upper']);
        self::assertSame(['node.bin', 'node.bin'], array_column($plan->payload['nodes'], 'image'));
        self::assertSame("host node-default\n", (string) $plan->payload['nodes'][0]['config']);
        self::assertSame('base.cfg', $plan->instances[0]['configFragments'][0]['path']);

        // Override one instance's device default via topology selector.
        $files['root.yaml'] = str_replace(
            "variables:\n  label: lexical\n",
            "variables:\n  label: lexical\n  R2.hostname: custom\n",
            (string) $files['root.yaml'],
        );
        $plan = $this->planner->plan(ProjectSnapshot::fromMap($files), 'root.yaml');
        self::assertTrue($plan->valid, $this->diagnostics($plan));
        self::assertSame(['node-default.example', 'custom.example'], array_column($plan->payload['nodes'], 'name'));
        self::assertSame('node-default-upper', $plan->variables['R1.upper']);
        self::assertSame('custom-upper', $plan->variables['R2.upper']);
        self::assertSame("host node-default\n", (string) $plan->payload['nodes'][0]['config']);
        self::assertSame("host custom\n", (string) $plan->payload['nodes'][1]['config']);
        // Definition expressions do not see sibling/descendant scopes.
        self::assertSame('node-default', $plan->variables['R1.hostname']);
    }

    public function testVariableEngineConflictReadOnlyAndNestedPathDesign(): void
    {
        // Direct engine check for equal-specificity conflict.
        $engine = new VariableEngine();
        $lab = $engine->addScope('Lab', [], 'lab', 'lab.yaml', null);
        $topology = $engine->addScope('Topology', ['T1'], 'T1', 'topo.yaml', $lab);
        $device = $engine->addScope('Device', ['T1', 'SP1'], 'SP1', 'device.yaml', $topology);
        $engine->addVariables($device, ['hostname' => 'default'], 'devices[0].variables', 'device.yaml', 'SP1');
        $engine->addVariables($topology, ['*.hostname' => 'one'], 'variables', 'topo.yaml', 'T1');
        $engine->addVariables($topology, ['*.hostname' => 'two'], 'other.variables', 'other.yaml', 'T1');
        try {
            $engine->resolve();
            self::fail('expected same-authority equal-specificity conflict');
        } catch (\TeraLab\Api\Labs\Compose\ComposeException $exception) {
            self::assertSame('conflicting_variable_assignment', $exception->diagnostic()->code);
            self::assertStringContainsString('T1.SP1.hostname', $exception->diagnostic()->message);
            self::assertStringContainsString('topo.yaml:variables.*.hostname', $exception->diagnostic()->message);
            self::assertStringContainsString('other.yaml:other.variables.*.hostname', $exception->diagnostic()->message);
            self::assertStringNotContainsString('one', $exception->diagnostic()->message);
            self::assertStringNotContainsString('two', $exception->diagnostic()->message);
        }

        // Read-only allocation binding hook rejects ordinary selectors.
        $readOnly = new VariableEngine();
        $top = $readOnly->addScope('Topology', ['T1'], 'T1', 'topo.yaml', null);
        $dev = $readOnly->addScope('Device', ['T1', 'SP1'], 'SP1', 'device.yaml', $top);
        $readOnly->bindReadOnly($dev, 'allocated', TemplateValue::cidr(CidrValue::parse('10.0.0.0/24')));
        $readOnly->addVariables($top, ['SP1.allocated' => '10.1.0.0/24'], 'variables', 'topo.yaml', 'T1');
        try {
            $readOnly->resolve();
            self::fail('expected read-only rejection');
        } catch (\TeraLab\Api\Labs\Compose\ComposeException $exception) {
            self::assertSame('read_only_variable', $exception->diagnostic()->code);
            self::assertStringContainsString('T1.SP1.allocated', $exception->diagnostic()->message);
        }

        // Structured paths and lexical lookup design for future nested scopes.
        $nested = new VariableEngine();
        $rootLab = $nested->addScope('Lab', [], 'lab', 'lab.yaml', null);
        $child = $nested->addScope('Topology', ['T1'], 'T1', 'child.yaml', $rootLab);
        $leaf = $nested->addScope('Device', ['T1', 'SP1'], 'SP1', 'device.yaml', $child);
        $nested->addVariables(
            $rootLab,
            ['T1.SP1.hostname' => 'ROOT-EDGE'],
            'variables',
            'lab.yaml',
            'lab',
        );
        $nested->addVariables(
            $child,
            ['*.domain' => 'parent.example'],
            'variables',
            'child.yaml',
            'T1',
        );
        $nested->addVariables(
            $leaf,
            [
                'hostname' => 'default',
                'domain' => 'device.example',
                'fqdn' => '{{ hostname }}.{{ domain }}',
            ],
            'devices[0].variables',
            'device.yaml',
            'SP1',
        );
        $nested->addVariables(
            $child,
            ['SP1.hostname' => 'PARENT-EXACT'],
            'variables',
            'child.yaml',
            'T1',
        );
        $nested->resolve();
        self::assertSame([
            'T1.SP1.hostname' => 'ROOT-EDGE',
            'T1.SP1.domain' => 'parent.example',
            'T1.SP1.fqdn' => 'ROOT-EDGE.parent.example',
        ], $nested->resolvedValueMap());

        // Duplicate device-local declarations are rejected directly.
        $duplicate = new VariableEngine();
        $top3 = $duplicate->addScope('Topology', [], 't', 'topo.yaml', null);
        $dev3 = $duplicate->addScope('Device', ['R1'], 'R1', 'device.yaml', $top3);
        $duplicate->addVariables($dev3, ['hostname' => 'one'], 'variables', 'device.yaml', 'R1');
        try {
            $duplicate->addVariables($dev3, ['hostname' => 'two'], 'variables', 'device.yaml', 'R1');
            self::fail('expected duplicate device variable rejection');
        } catch (\TeraLab\Api\Labs\Compose\ComposeException $exception) {
            self::assertSame('duplicate_variable', $exception->diagnostic()->code);
        }

        // Shadowing along a nested ancestor chain is rejected.
        $shadowed = new VariableEngine();
        $rootLab2 = $shadowed->addScope('Lab', [], 'lab', 'lab.yaml', null);
        $child2 = $shadowed->addScope('Topology', ['T1'], 'T1', 'child.yaml', $rootLab2);
        $shadowed->addVariables($rootLab2, ['domain' => 'lab.example'], 'variables', 'lab.yaml', 'lab');
        $shadowed->addVariables($child2, ['domain' => 'child.example'], 'variables', 'child.yaml', 'T1');
        try {
            $shadowed->resolve();
            self::fail('expected shadowing across nested scopes');
        } catch (\TeraLab\Api\Labs\Compose\ComposeException $exception) {
            self::assertSame('variable_shadowing', $exception->diagnostic()->code);
        }
    }

    private function diagnostics(ResolvedPlan $plan): string
    {
        return implode('; ', array_map(
            static fn (Diagnostic $diagnostic): string => $diagnostic->code . ': ' . $diagnostic->message,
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
