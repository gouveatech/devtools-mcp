<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tools;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\DevToolsMcp\Inspector\StaticRouteInspector;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;

/** Ferramenta MCP somente leitura: estrutura de diretórios, módulos, configs e providers. */
final class ListModulesTool implements ToolInterface
{
    /** @var list<string> */
    private const STRUCTURAL_DIRS = [
        'app',
        'src',
        'bootstrap',
        'config',
        'routes',
        'database/migrations',
        'scripts',
        'tests',
        'public',
        'bin',
    ];

    public function __construct(
        private readonly WorkspaceBoundary $workspace,
        private readonly ComposerInspector $composer,
        private readonly StaticRouteInspector $inspector,
    ) {
    }

    public function name(): string
    {
        return 'list_modules';
    }

    public function description(): string
    {
        return 'Retorna a estrutura de diretórios, módulos de domínio, nomes de arquivos de configuração, service providers e pacotes gouveatech/* disponíveis.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'max_depth' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 4,
                    'description' => 'Profundidade máxima da listagem de módulos sob app/ ou src/ (padrão: 2).',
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
        ParameterValidator::rejectUnknownKeys($arguments, ['max_depth']);
        $maxDepth = ParameterValidator::optionalInt($arguments, 'max_depth', 2, 1, 4);

        $structural = [];
        foreach (self::STRUCTURAL_DIRS as $dir) {
            if ($this->workspace->directoryExists($dir)) {
                $structural[] = $dir;
            }
        }

        $modules = [];
        foreach (['app', 'src'] as $codeDir) {
            if (!$this->workspace->directoryExists($codeDir)) {
                continue;
            }
            $entries = $this->workspace->listDirectory($codeDir, $maxDepth);
            $dirs = [];
            foreach ($entries as $entry) {
                if ($entry['type'] === 'dir') {
                    $dirs[] = $entry['path'];
                }
            }
            $modules[$codeDir] = $dirs;
        }

        $configFiles = [];
        if ($this->workspace->directoryExists('config')) {
            foreach ($this->workspace->listDirectory('config', 2) as $entry) {
                if ($entry['type'] === 'file' && str_ends_with(strtolower($entry['path']), '.php')) {
                    $configFiles[] = $entry['path'];
                }
            }
        }

        $providers = [];
        if ($this->workspace->fileExists('bootstrap/providers.php')) {
            $providers = $this->inspector->extractProviders(
                $this->workspace->readTextFile('bootstrap/providers.php'),
            );
        }

        $gouveaTechPackages = [];
        foreach (array_keys($this->composer->readLockedVersions()) as $packageName) {
            if (str_starts_with($packageName, 'gouveatech/')) {
                $gouveaTechPackages[] = $packageName;
            }
        }
        if ($gouveaTechPackages === []) {
            $composer = $this->composer->readComposerJson() ?? [];
            foreach (['require', 'require-dev'] as $section) {
                $entries = $composer[$section] ?? null;
                if (!is_array($entries)) {
                    continue;
                }
                foreach (array_keys($entries) as $packageName) {
                    if (is_string($packageName) && str_starts_with($packageName, 'gouveatech/')) {
                        $gouveaTechPackages[] = $packageName;
                    }
                }
            }
            $gouveaTechPackages = array_values(array_unique($gouveaTechPackages));
            sort($gouveaTechPackages);
        }

        return ToolResult::fromData([
            'structuralDirectories' => $structural,
            'modules' => $modules === [] ? new \stdClass() : $modules,
            'configFiles' => $configFiles,
            'providers' => $providers,
            'gouveaTechPackages' => $gouveaTechPackages,
        ]);
    }
}
