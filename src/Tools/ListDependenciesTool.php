<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tools;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;

/** Ferramenta MCP somente leitura: lista dependências declaradas e versões travadas. */
final class ListDependenciesTool implements ToolInterface
{
    public function __construct(
        private readonly ComposerInspector $composer,
    ) {
    }

    public function name(): string
    {
        return 'list_dependencies';
    }

    public function description(): string
    {
        return 'Lista dependências de composer.json combinadas com as versões exatas de composer.lock, com filtros por escopo e fornecedor.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => [
                    'type' => 'string',
                    'enum' => ['all', 'require', 'require-dev'],
                    'description' => 'Escopo das dependências (padrão: all).',
                ],
                'vendor' => [
                    'type' => 'string',
                    'description' => 'Filtra pelo prefixo de fornecedor (ex.: gouveatech, psr).',
                ],
                'only_gouveatech' => [
                    'type' => 'boolean',
                    'description' => 'Quando verdadeiro, retorna apenas pacotes gouveatech/*.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return ToolAnnotations::readOnly();
    }

    public function execute(array $arguments): ToolResult
    {
        ParameterValidator::rejectUnknownKeys($arguments, ['scope', 'vendor', 'only_gouveatech']);

        $scope = ParameterValidator::optionalEnum($arguments, 'scope', ['all', 'require', 'require-dev'], 'all');
        $vendor = ParameterValidator::optionalString($arguments, 'vendor');
        $onlyGouveaTech = ParameterValidator::optionalBool($arguments, 'only_gouveatech', false);
        $vendorPrefix = $vendor !== null ? strtolower(rtrim($vendor, '/')) . '/' : null;

        $composer = $this->composer->readComposerJson() ?? [];
        $locked = $this->composer->readLockedVersions();
        $dependencies = [];

        $sections = match ($scope) {
            'require' => ['require' => false],
            'require-dev' => ['require-dev' => true],
            default => ['require' => false, 'require-dev' => true],
        };

        foreach ($sections as $sectionName => $isDev) {
            $entries = $composer[$sectionName] ?? null;
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $name => $constraint) {
                if (!is_string($name) || !is_string($constraint)) {
                    continue;
                }
                if ($onlyGouveaTech && !str_starts_with(strtolower($name), 'gouveatech/')) {
                    continue;
                }
                if ($vendorPrefix !== null && !str_starts_with(strtolower($name), $vendorPrefix)) {
                    continue;
                }
                $dependencies[] = [
                    'name' => $name,
                    'constraint' => $constraint,
                    'lockedVersion' => $locked[$name]['version'] ?? null,
                    'scope' => $isDev ? 'require-dev' : 'require',
                ];
            }
        }

        usort(
            $dependencies,
            static fn (array $left, array $right): int => strcmp($left['name'], $right['name']),
        );

        return ToolResult::fromData([
            'count' => count($dependencies),
            'scope' => $scope,
            'hasComposerLock' => $locked !== [],
            'dependencies' => $dependencies,
        ]);
    }
}
