<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tools;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;

/** Ferramenta MCP somente leitura: lista comandos e scripts de desenvolvimento sem executá-los. */
final class ListDevCommandsTool implements ToolInterface
{
    public function __construct(
        private readonly WorkspaceBoundary $workspace,
        private readonly ComposerInspector $composer,
    ) {
    }

    public function name(): string
    {
        return 'list_dev_commands';
    }

    public function description(): string
    {
        return 'Lista scripts de composer.json, arquivos em scripts/*.php e executáveis em bin/* (somente consulta, nunca executa comandos).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'source' => [
                    'type' => 'string',
                    'enum' => ['all', 'composer', 'scripts', 'bin'],
                    'description' => 'Origem dos comandos listados (padrão: all).',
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
        ParameterValidator::rejectUnknownKeys($arguments, ['source']);
        $source = ParameterValidator::optionalEnum($arguments, 'source', ['all', 'composer', 'scripts', 'bin'], 'all');

        $composerCommands = [];
        if ($source === 'all' || $source === 'composer') {
            $composer = $this->composer->readComposerJson() ?? [];
            $scripts = is_array($composer['scripts'] ?? null) ? $composer['scripts'] : [];
            $descriptions = is_array($composer['scripts-descriptions'] ?? null) ? $composer['scripts-descriptions'] : [];

            foreach ($scripts as $name => $definition) {
                if (!is_string($name)) {
                    continue;
                }
                $composerCommands[] = [
                    'name' => $name,
                    'definition' => $definition,
                    'description' => is_string($descriptions[$name] ?? null) ? $descriptions[$name] : null,
                ];
            }
            usort($composerCommands, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        }

        $scriptFiles = [];
        if (($source === 'all' || $source === 'scripts') && $this->workspace->directoryExists('scripts')) {
            foreach ($this->workspace->listDirectory('scripts', 2) as $entry) {
                if ($entry['type'] === 'file' && str_ends_with(strtolower($entry['path']), '.php')) {
                    $scriptFiles[] = $entry['path'];
                }
            }
        }

        $binFiles = [];
        if (($source === 'all' || $source === 'bin') && $this->workspace->directoryExists('bin')) {
            foreach ($this->workspace->listDirectory('bin', 2) as $entry) {
                if ($entry['type'] === 'file') {
                    $binFiles[] = $entry['path'];
                }
            }
        }

        return ToolResult::fromData([
            'source' => $source,
            'composerScripts' => $composerCommands,
            'scriptFiles' => $scriptFiles,
            'binFiles' => $binFiles,
            'executionEnabled' => false,
        ]);
    }
}
