<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

declare(strict_types=1);

namespace TeraLab\Api\Labs\Compose;

/**
 * Scoped variable tree, authority precedence, derived-value dependency graph
 * and single-pass template renderer.
 *
 * M4 supports the arbitrary Lab -> Topology instance -> Device scope tree,
 * including child-instance variable shorthand assignments. Allocation bindings
 * can be declared read-only ahead of M5.
 */
final class VariableEngine
{
    private const VARIABLE_NAME = '/^[A-Za-z_][A-Za-z0-9_-]*\z/';
    private const SEGMENT_NAME = '/^[A-Za-z0-9_][A-Za-z0-9_-]*\z/';

    /** @var list<VariableScope> */
    private array $scopes = [];

    /** @var array<string, VariableDefinition> */
    private array $byAddress = [];

    /** @var list<VariableDefinition> */
    private array $stack = [];

    private readonly TemplateParser $parser;
    private readonly ?CompositionBudget $budget;
    private bool $resolved = false;

    public function __construct(?TemplateParser $parser = null, ?CompositionBudget $budget = null)
    {
        $this->parser = $parser ?? new TemplateParser();
        $this->budget = $budget;
    }

    /**
     * @param list<string> $pathSegments
     */
    public function addScope(
        string $kind,
        array $pathSegments,
        string $resourceId,
        string $sourceFile,
        ?VariableScope $parent,
    ): VariableScope {
        if (!in_array($kind, ['Lab', 'Topology', 'Device'], true)) {
            throw new \InvalidArgumentException('Unknown variable scope kind.');
        }
        $scope = new VariableScope($kind, $pathSegments, $resourceId, $sourceFile, $parent);
        $this->scopes[] = $scope;

        return $scope;
    }

    public function registerResourceId(
        VariableScope $scope,
        string $id,
        string $kind,
        string $sourceFile,
        string $fieldPath = '',
    ): void {
        $scope->registerResourceId($id, $kind, $sourceFile, $fieldPath);
    }

    public function addVariables(
        VariableScope $scope,
        mixed $rawVariables,
        string $fieldPathBase,
        string $sourceFile,
        string $resourceId,
    ): void {
        if ($rawVariables === null) {
            return;
        }
        if (!is_array($rawVariables) || ($rawVariables !== [] && array_is_list($rawVariables))) {
            throw ComposeException::error(
                'invalid_type',
                'variables must be a mapping of variable names or selectors.',
                $sourceFile,
                $fieldPathBase,
                $resourceId,
            );
        }
        foreach ($rawVariables as $key => $rawValue) {
            if (!is_string($key)) {
                throw ComposeException::error(
                    'invalid_variable_name',
                    'Variable keys must be text.',
                    $sourceFile,
                    $fieldPathBase,
                    $resourceId,
                );
            }
            $fieldPath = $fieldPathBase . '.' . $key;
            $this->budget?->addObject('variable', $sourceFile, $fieldPath, $resourceId);
            $isSelector = str_contains($key, '.') || str_contains($key, '*');
            if ($scope->kind === 'Device') {
                if ($isSelector) {
                    throw ComposeException::error(
                        'invalid_variable_name',
                        'Device variables must use simple local names.',
                        $sourceFile,
                        $fieldPath,
                        $resourceId,
                    );
                }
                $this->assertVariableName($key, $sourceFile, $fieldPath, $resourceId);
                $this->assertRawShape($rawValue, $sourceFile, $fieldPath, $resourceId);
                if ($scope->variable($key) !== null) {
                    throw ComposeException::error(
                        'duplicate_variable',
                        'Duplicate variable "' . $key . '" in the same scope.',
                        $sourceFile,
                        $fieldPath,
                        $resourceId,
                    );
                }
                $scope->addVariable(new VariableDefinition(
                    $key,
                    $scope,
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                    $rawValue,
                ));
                continue;
            }
            if ($isSelector) {
                $pattern = $this->parseSelector($key, $sourceFile, $fieldPath, $resourceId);
                $this->assertRawShape($rawValue, $sourceFile, $fieldPath, $resourceId);
                $scope->addSelector([
                    'key' => $key,
                    'segments' => $pattern['segments'],
                    'baseSegments' => [],
                    'wildcard' => $pattern['wildcard'],
                    'value' => $rawValue,
                    'sourceFile' => $sourceFile,
                    'fieldPath' => $fieldPath,
                    'resourceId' => $resourceId,
                    'line' => null,
                ]);
                continue;
            }
            $this->assertVariableName($key, $sourceFile, $fieldPath, $resourceId);
            $this->assertRawShape($rawValue, $sourceFile, $fieldPath, $resourceId);
            if ($scope->variable($key) !== null) {
                throw ComposeException::error(
                    'duplicate_variable',
                    'Duplicate variable "' . $key . '" in the same scope.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $scope->addVariable(new VariableDefinition(
                $key,
                $scope,
                $sourceFile,
                $fieldPath,
                $resourceId,
                $rawValue,
            ));
        }
    }

    /**
     * Add an instance `variables` shorthand block. It contributes assignments
     * to the parent topology authority under the child instance's path:
     * simple keys target child-topology variables and dotted/wildcard keys
     * target declared device variables below that instance.
     */
    public function addInstanceVariables(
        VariableScope $authority,
        string $instanceId,
        mixed $rawVariables,
        string $fieldPathBase,
        string $sourceFile,
        string $resourceId,
    ): void {
        if ($rawVariables === null) {
            return;
        }
        if (!is_array($rawVariables) || ($rawVariables !== [] && array_is_list($rawVariables))) {
            throw ComposeException::error(
                'invalid_type',
                'Instance variables must be a mapping of variable assignments.',
                $sourceFile,
                $fieldPathBase,
                $resourceId,
            );
        }
        foreach ($rawVariables as $key => $rawValue) {
            if (!is_string($key)) {
                throw ComposeException::error(
                    'invalid_variable_name',
                    'Variable keys must be text.',
                    $sourceFile,
                    $fieldPathBase,
                    $resourceId,
                );
            }
            $fieldPath = $fieldPathBase . '.' . $key;
            $this->budget?->addObject('instance variable assignment', $sourceFile, $fieldPath, $resourceId);
            $this->assertRawShape($rawValue, $sourceFile, $fieldPath, $resourceId);
            $hasWildcard = str_contains($key, '*');
            $hasDot = str_contains($key, '.');
            if ($hasWildcard || $hasDot) {
                $pattern = $this->parseSelector($key, $sourceFile, $fieldPath, $resourceId);
                if ($pattern['wildcard']) {
                    $authority->addSelector([
                        'key' => $key,
                        'segments' => $pattern['segments'],
                        'baseSegments' => [$instanceId],
                        'wildcard' => true,
                        'value' => $rawValue,
                        'sourceFile' => $sourceFile,
                        'fieldPath' => $fieldPath,
                        'resourceId' => $resourceId,
                        'line' => null,
                    ]);
                    continue;
                }
                $authority->addSelector([
                    'key' => $key,
                    'segments' => array_merge([$instanceId], $pattern['segments']),
                    'baseSegments' => [],
                    'wildcard' => false,
                    'value' => $rawValue,
                    'sourceFile' => $sourceFile,
                    'fieldPath' => $fieldPath,
                    'resourceId' => $resourceId,
                    'line' => null,
                ]);
                continue;
            }
            $this->assertVariableName($key, $sourceFile, $fieldPath, $resourceId);
            $authority->addSelector([
                'key' => $key,
                'segments' => [$instanceId, $key],
                'baseSegments' => [],
                'wildcard' => false,
                'value' => $rawValue,
                'sourceFile' => $sourceFile,
                'fieldPath' => $fieldPath,
                'resourceId' => $resourceId,
                'line' => null,
            ]);
        }
    }

    /**
     * Bind a read-only allocation variable before ordinary variable resolution.
     * Ordinary selectors/wildcards cannot assign it; allocation reconciliation
     * is the only source of its CIDR value.
     */
    public function bindReadOnly(
        VariableScope $scope,
        string $name,
        TemplateValue $value,
        ?string $sourceFile = null,
        ?string $fieldPath = null,
        ?string $resourceId = null,
    ): VariableDefinition {
        $sourceFile ??= $scope->sourceFile;
        $fieldPath ??= 'variables.' . $name;
        $resourceId ??= $scope->resourceId;
        if ($scope->variable($name) !== null) {
            throw ComposeException::error(
                'duplicate_variable',
                'Duplicate variable "' . $name . '" in the same scope.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        $this->budget?->addObject('variable binding', $sourceFile, $fieldPath, $resourceId);
        $definition = new VariableDefinition(
            $name,
            $scope,
            $sourceFile,
            $fieldPath,
            $resourceId,
            $value->stringify(),
            true,
        );
        $definition->resolved = $value;
        $definition->state = 2;
        $scope->addVariable($definition);

        return $definition;
    }

    public function resolve(): void
    {
        if ($this->resolved) {
            return;
        }
        $this->byAddress = [];
        foreach ($this->scopes as $scope) {
            foreach ($scope->variables() as $name => $definition) {
                $address = implode('.', $definition->addressSegments());
                $this->byAddress[$address] = $definition;
                $this->checkScopeNamespaces($scope, $definition);
            }
        }
        $this->applySelectors();
        $this->stack = [];
        foreach ($this->byAddress as $definition) {
            $this->resolveNode($definition);
        }
        $this->resolved = true;
    }

    /**
     * @return array<string, TemplateValue>
     */
    public function resolvedVariables(): array
    {
        $this->resolve();
        $values = [];
        foreach ($this->byAddress as $address => $definition) {
            if ($definition->resolved !== null) {
                $values[$address] = $definition->resolved;
            }
        }

        return $values;
    }

    /**
     * @return array<string, string|int|bool>
     */
    public function resolvedValueMap(): array
    {
        $values = [];
        foreach ($this->resolvedVariables() as $address => $value) {
            $values[$address] = $value->toResolved();
        }

        return $values;
    }

    public function renderText(
        string $template,
        VariableScope $scope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $lineBase = null,
    ): string {
        $this->resolve();
        if (!str_contains($template, '{{')) {
            return $template;
        }
        try {
            return $this->evaluateTemplate(
                $template,
                $scope,
                $sourceFile,
                $fieldPath,
                $resourceId,
                $lineBase,
            )->stringify();
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, $resourceId, $lineBase);
        }
    }

    public function renderField(
        mixed $raw,
        VariableScope $scope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $lineBase = null,
    ): mixed {
        $this->resolve();
        if (!is_string($raw) || !str_contains($raw, '{{')) {
            return $raw;
        }
        try {
            return $this->evaluateTemplate(
                $raw,
                $scope,
                $sourceFile,
                $fieldPath,
                $resourceId,
                $lineBase,
            )->toFieldValue();
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, $resourceId, $lineBase);
        }
    }

    /**
     * @return array{0: TemplateValue, 1: list<array{kind: string, value?: string, variable?: string, operation?: ?string, args?: list<string>, offset?: int}>}
     */
    public function evaluateExpression(string $template, VariableScope $scope, string $sourceFile = 'value', string $fieldPath = ''): array
    {
        $this->resolve();
        try {
            $tokens = $this->parser->parse($template);
            $value = $this->evaluateTokens($tokens, $template, $scope, $sourceFile, $fieldPath, '', null);
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, '', null);
        }

        return [$value, $tokens];
    }

    private function checkScopeNamespaces(VariableScope $scope, VariableDefinition $definition): void
    {
        if (isset($scope->resourceIds()[$definition->name])) {
            $resource = $scope->resourceIds()[$definition->name];
            throw ComposeException::error(
                'namespace_collision',
                'Variable "' . $definition->name . '" collides with ' . $resource['kind']
                    . ' id "' . $definition->name . '" in the same scope.',
                $definition->declarationSourceFile,
                $definition->declarationFieldPath,
                $definition->declarationResourceId,
            );
        }
        $ancestor = $scope->parent();
        while ($ancestor !== null) {
            $shadowed = $ancestor->variable($definition->name);
            if ($shadowed !== null) {
                $label = $definition->label();
                throw ComposeException::error(
                    'variable_shadowing',
                    'Variable "' . $label . '" shadows the ancestor declaration at '
                        . $shadowed->declarationSourceFile . ':' . $shadowed->declarationFieldPath . '.',
                    $definition->declarationSourceFile,
                    $definition->declarationFieldPath,
                    $definition->declarationResourceId,
                );
            }
            $ancestor = $ancestor->parent();
        }
    }

    private function applySelectors(): void
    {
        /** @var array<string, list<array{authority: VariableScope, specificity: int, raw: mixed, sourceFile: string, fieldPath: string, resourceId: string, key: string}>> $candidates */
        $candidates = [];
        foreach ($this->scopes as $authority) {
            foreach ($authority->selectors() as $selector) {
                if (!$selector['wildcard']) {
                    $targetSegments = array_merge($authority->pathSegments, $selector['segments']);
                    $address = implode('.', $targetSegments);
                    $node = $this->byAddress[$address] ?? null;
                    if ($node === null) {
                        throw ComposeException::error(
                            'undeclared_selector_target',
                            'Exact selector "' . $selector['key'] . '" targets undeclared variable "' . $address . '".',
                            $selector['sourceFile'],
                            $selector['fieldPath'],
                            $selector['resourceId'],
                            $selector['line'],
                        );
                    }
                    if (!$authority->isAncestorOrSelf($node->scope)) {
                        throw ComposeException::error(
                            'undeclared_selector_target',
                            'Exact selector "' . $selector['key'] . '" targets undeclared variable "' . $address . '".',
                            $selector['sourceFile'],
                            $selector['fieldPath'],
                            $selector['resourceId'],
                            $selector['line'],
                        );
                    }
                    $candidates[$address][] = [
                        'authority' => $authority,
                        'specificity' => PHP_INT_MAX,
                        'raw' => $selector['value'],
                        'sourceFile' => $selector['sourceFile'],
                        'fieldPath' => $selector['fieldPath'],
                        'resourceId' => $selector['resourceId'],
                        'key' => $selector['key'],
                    ];
                    continue;
                }
                $suffix = $selector['segments'];
                $suffixCount = count($suffix);
                $baseSegments = $selector['baseSegments'];
                $prefix = array_merge($authority->pathSegments, $baseSegments);
                foreach ($this->byAddress as $address => $node) {
                    if ($node->scope->kind !== 'Device' || !$authority->isAncestorOrSelf($node->scope)) {
                        continue;
                    }
                    $nodeAddress = $node->addressSegments();
                    if (array_slice($nodeAddress, 0, count($prefix)) !== $prefix) {
                        continue;
                    }
                    $relative = array_slice($nodeAddress, count($prefix));
                    if (count($relative) < $suffixCount || array_slice($relative, -$suffixCount) !== $suffix) {
                        continue;
                    }
                    $candidates[$address][] = [
                        'authority' => $authority,
                        'specificity' => $suffixCount + count($baseSegments),
                        'raw' => $selector['value'],
                        'sourceFile' => $selector['sourceFile'],
                        'fieldPath' => $selector['fieldPath'],
                        'resourceId' => $selector['resourceId'],
                        'key' => $selector['key'],
                    ];
                }
            }
        }
        foreach ($candidates as $address => $list) {
            $node = $this->byAddress[$address];
            if ($node->readOnly) {
                $first = $list[0];
                throw ComposeException::error(
                    'read_only_variable',
                    'Variable "' . $address . '" is read-only and cannot be assigned by a selector.',
                    $first['sourceFile'],
                    $first['fieldPath'],
                    $first['resourceId'],
                );
            }
            /** @var array<int, list<array{authority: VariableScope, specificity: int, raw: mixed, sourceFile: string, fieldPath: string, resourceId: string, key: string}>> $groups */
            $groups = [];
            foreach ($list as $candidate) {
                $groups[spl_object_id($candidate['authority'])][] = $candidate;
            }
            $chosenByAuthority = [];
            foreach ($groups as $group) {
                $maxSpecificity = max(array_column($group, 'specificity'));
                $top = array_values(array_filter(
                    $group,
                    static fn (array $candidate): bool => $candidate['specificity'] === $maxSpecificity,
                ));
                $signatures = [];
                foreach ($top as $candidate) {
                    $signatures[self::rawSignature($candidate['raw'])][] = $candidate;
                }
                if (count($signatures) > 1) {
                    $all = array_values($signatures);
                    $first = $all[0][0];
                    $second = $all[1][0];
                    throw ComposeException::error(
                        'conflicting_variable_assignment',
                        'Conflicting assignments for variable "' . $address . '" from '
                            . $first['sourceFile'] . ':' . $first['fieldPath'] . ' and '
                            . $second['sourceFile'] . ':' . $second['fieldPath'] . '.',
                        $second['sourceFile'],
                        $second['fieldPath'],
                        $second['resourceId'],
                    );
                }
                $chosenByAuthority[] = $top[0];
            }
            usort(
                $chosenByAuthority,
                static fn (array $a, array $b): int => $a['authority']->depth() <=> $b['authority']->depth(),
            );
            $chosen = $chosenByAuthority[0];
            $node->setEffective(
                $chosen['raw'],
                $chosen['authority'],
                $chosen['sourceFile'],
                $chosen['fieldPath'],
                $chosen['resourceId'],
                null,
            );
        }
    }

    private function resolveNode(VariableDefinition $definition): TemplateValue
    {
        if ($definition->state === 2 && $definition->resolved !== null) {
            return $definition->resolved;
        }
        if ($definition->state === 1) {
            $label = $definition->label();
            $start = null;
            foreach ($this->stack as $index => $entry) {
                if ($entry === $definition) {
                    $start = $index;
                    break;
                }
            }
            $chain = [];
            if ($start !== null) {
                for ($i = $start; $i < count($this->stack); $i++) {
                    $chain[] = $this->stack[$i]->label();
                }
            }
            $chain[] = $label;
            throw ComposeException::error(
                'variable_cycle',
                'Variable dependency cycle: ' . implode(' → ', $chain) . '.',
                $definition->effectiveSourceFile,
                $definition->effectiveFieldPath,
                $definition->effectiveResourceId,
            );
        }
        $definition->state = 1;
        $this->stack[] = $definition;
        try {
            $value = $this->evaluateValue(
                $definition->effectiveRaw,
                $definition->effectiveExpressionScope,
                $definition->effectiveSourceFile,
                $definition->effectiveFieldPath,
                $definition->effectiveResourceId,
                $definition->effectiveLine,
            );
            $definition->resolved = $value;
            $definition->state = 2;
        } catch (\Throwable $exception) {
            $definition->state = 0;
            throw $exception;
        } finally {
            array_pop($this->stack);
        }

        return $value;
    }

    private function evaluateValue(
        mixed $raw,
        VariableScope $scope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $line,
    ): TemplateValue {
        if (is_string($raw) && str_contains($raw, '{{')) {
            return $this->evaluateTemplate($raw, $scope, $sourceFile, $fieldPath, $resourceId, $line);
        }
        try {
            return TemplateValue::fromYamlScalar($raw, $sourceFile, $fieldPath, $resourceId);
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, $resourceId, $line);
        }
    }

    /**
     * @param list<array{kind: string, value?: string, variable?: string, operation?: ?string, args?: list<string>, offset?: int}> $tokens
     */
    private function evaluateTokens(
        array $tokens,
        string $template,
        VariableScope $scope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $lineBase,
    ): TemplateValue {
        if (count($tokens) === 1 && $tokens[0]['kind'] === 'reference') {
            return $this->evaluateReference(
                $tokens[0],
                $template,
                $scope,
                $sourceFile,
                $fieldPath,
                $resourceId,
                $lineBase,
            );
        }
        $text = '';
        foreach ($tokens as $token) {
            if ($token['kind'] === 'literal') {
                $text .= (string) ($token['value'] ?? '');
                continue;
            }
            $value = $this->evaluateReference(
                $token,
                $template,
                $scope,
                $sourceFile,
                $fieldPath,
                $resourceId,
                $lineBase,
            );
            $text .= $value->stringify();
        }

        return TemplateValue::string($text);
    }

    private function evaluateTemplate(
        string $template,
        VariableScope $scope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $lineBase,
    ): TemplateValue {
        try {
            $tokens = $this->parser->parse($template);
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, $resourceId, $lineBase);
        }

        return $this->evaluateTokens($tokens, $template, $scope, $sourceFile, $fieldPath, $resourceId, $lineBase);
    }

    /**
     * @param array{kind: string, value?: string, variable?: string, operation?: ?string, args?: list<string>, offset?: int} $token
     */
    private function evaluateReference(
        array $token,
        string $template,
        VariableScope $scope,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $lineBase,
    ): TemplateValue {
        $name = (string) ($token['variable'] ?? '');
        $offset = (int) ($token['offset'] ?? 0);
        $line = $lineBase === null ? null : $lineBase + substr_count(substr($template, 0, $offset), "\n");
        try {
            $this->budget?->addVariableOperation($sourceFile, $fieldPath, $resourceId, $line);
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, $resourceId, $line);
        }
        $current = $scope;
        $definition = null;
        while ($current !== null) {
            $definition = $current->variable($name);
            if ($definition !== null) {
                break;
            }
            $current = $current->parent();
        }
        if ($definition === null) {
            throw ComposeException::error(
                'undefined_variable',
                'Undefined variable "' . $name . '".',
                $sourceFile,
                $fieldPath,
                $resourceId,
                $line,
            );
        }
        try {
            $value = $this->resolveNode($definition);
            $operation = $token['operation'] ?? null;
            if ($operation === null) {
                return $value;
            }
            $args = $token['args'] ?? [];
            switch ($operation) {
                case 'host':
                    return TemplateValue::string($value->cidrValue()->host($args[0]));
                case 'networkAddress':
                    return TemplateValue::string($value->cidrValue()->networkAddress());
                case 'broadcastAddress':
                    return TemplateValue::string($value->cidrValue()->broadcastAddress());
                case 'prefixLength':
                    return TemplateValue::integer($value->cidrValue()->prefixLength());
                case 'subnet':
                    return TemplateValue::cidr($value->cidrValue()->subnet($args[0], $args[1]));
                default:
                    throw ComposeException::error(
                        'invalid_expression',
                        'Unsupported template operation "' . (string) $operation . '".',
                    );
            }
        } catch (ComposeException $exception) {
            throw $this->withContext($exception, $sourceFile, $fieldPath, $resourceId, $line);
        }
    }

    private function withContext(
        ComposeException $exception,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
        ?int $line,
    ): ComposeException {
        $diagnostic = $exception->diagnostic();
        if ($diagnostic->sourceFile !== null && $diagnostic->fieldPath !== null) {
            return $exception;
        }

        return ComposeException::error(
            $diagnostic->code,
            $diagnostic->message,
            $diagnostic->sourceFile ?? $sourceFile,
            $diagnostic->fieldPath ?? ($fieldPath !== '' ? $fieldPath : null),
            $diagnostic->resourceId ?? ($resourceId !== '' ? $resourceId : null),
            $diagnostic->line ?? $line,
        );
    }

    private function assertVariableName(
        string $name,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
    ): void {
        if (preg_match(self::VARIABLE_NAME, $name) !== 1) {
            throw ComposeException::error(
                'invalid_variable_name',
                'Variable names must start with a letter or underscore and use letters, digits, "_" or "-".',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
    }

    /**
     * @return array{segments: list<string>, wildcard: bool}
     */
    private function parseSelector(
        string $key,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
    ): array {
        $segments = explode('.', $key);
        if (in_array('', $segments, true)) {
            throw ComposeException::error(
                'invalid_selector',
                'Variable selectors must be dotted relative paths.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        $wildcard = $segments[0] === '*';
        if ($wildcard) {
            if (count($segments) < 2) {
                throw ComposeException::error(
                    'invalid_selector',
                    'Wildcard selectors must target a variable after the leading "*.",',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            $segments = array_slice($segments, 1);
        } else {
            if (str_contains($key, '*.') || str_ends_with($key, '.*') || str_contains($key, '.*.')) {
                throw ComposeException::error(
                    'invalid_selector',
                    'Wildcards are only allowed as a leading "*.", selector segment.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
        }
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT_NAME, $segment) !== 1) {
                throw ComposeException::error(
                    'invalid_selector',
                    'Variable selector segments must use letters, digits, "_" or "-".',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
        }

        return ['segments' => $segments, 'wildcard' => $wildcard];
    }

    private function assertRawShape(
        mixed $raw,
        string $sourceFile,
        string $fieldPath,
        string $resourceId,
    ): void {
        if ($raw === null) {
            throw ComposeException::error(
                'invalid_variable_value',
                'Variable declarations require a usable value.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (is_array($raw)) {
            throw ComposeException::error(
                'unsupported_value_type',
                'Structured list/map variable values are not supported.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (is_float($raw) || (!is_string($raw) && !is_int($raw) && !is_bool($raw))) {
            throw ComposeException::error(
                'unsupported_value_type',
                'Variable values must be string, integer, boolean, or CIDR.',
                $sourceFile,
                $fieldPath,
                $resourceId,
            );
        }
        if (is_string($raw)) {
            if ($raw === '') {
                throw ComposeException::error(
                    'invalid_variable_value',
                    'Variable declarations require a usable value.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
            if (preg_match('//u', $raw) !== 1) {
                throw ComposeException::error(
                    'invalid_variable_value',
                    'Variable values must be valid UTF-8 text.',
                    $sourceFile,
                    $fieldPath,
                    $resourceId,
                );
            }
        }
    }

    private static function rawSignature(mixed $raw): string
    {
        return json_encode(['value' => $raw], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
