<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tools;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;

/** Ferramenta MCP somente leitura: metadados gerais do projeto GouveaTech. */
final class ProjectInfoTool implements ToolInterface
{
    public function __construct(
        private readonly WorkspaceBoundary $workspace,
        private readonly ComposerInspector $composer,
    ) {
    }

    public function name(): string
    {
        return 'project_info';
    }

    public function description(): string
    {
        return 'Retorna informações gerais do projeto PHP GouveaTech (nome, tipo, licença, versão PHP requerida, namespaces PSR-4 e componentes detectados).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            'additionalProperties' => false,
        ];
    }

    public function annotations(): ToolAnnotations
    {
        return ToolAnnotations::readOnly();
    }

    public function execute(array $arguments): ToolResult
    {
        ParameterValidator::rejectUnknownKeys($arguments, []);

        $composer = $this->composer->readComposerJson() ?? [];
        $require = is_array($composer['require'] ?? null) ? $composer['require'] : [];
        $requireDev = is_array($composer['require-dev'] ?? null) ? $composer['require-dev'] : [];
        $autoload = is_array($composer['autoload'] ?? null) ? $composer['autoload'] : [];
        $autoloadDev = is_array($composer['autoload-dev'] ?? null) ? $composer['autoload-dev'] : [];

        $gouveaTechPackages = [];
        foreach (array_merge(array_keys($require), array_keys($requireDev)) as $package) {
            if (is_string($package) && str_starts_with($package, 'gouveatech/')) {
                $gouveaTechPackages[] = $package;
            }
        }
        $gouveaTechPackages = array_values(array_unique($gouveaTechPackages));
        sort($gouveaTechPackages);

        return ToolResult::fromData([
            'projectRoot' => $this->workspace->rootPath(),
            'name' => is_string($composer['name'] ?? null) ? $composer['name'] : null,
            'description' => is_string($composer['description'] ?? null) ? $composer['description'] : null,
            'type' => is_string($composer['type'] ?? null) ? $composer['type'] : null,
            'license' => is_string($composer['license'] ?? null) ? $composer['license'] : null,
            'phpConstraint' => is_string($require['php'] ?? null) ? $require['php'] : null,
            'runtimePhpVersion' => PHP_VERSION,
            'psr4' => is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : new \stdClass(),
            'psr4Dev' => is_array($autoloadDev['psr-4'] ?? null) ? $autoloadDev['psr-4'] : new \stdClass(),
            'hasComposerJson' => $composer !== [],
            'hasComposerLock' => $this->workspace->fileExists('composer.lock'),
            'hasPhpUnitConfig' => $this->workspace->fileExists('phpunit.xml.dist') || $this->workspace->fileExists('phpunit.xml'),
            'hasPhpStanConfig' => $this->workspace->fileExists('phpstan.neon.dist') || $this->workspace->fileExists('phpstan.neon'),
            'hasGitHubWorkflows' => $this->workspace->directoryExists('.github/workflows'),
            'gouveaTechPackages' => $gouveaTechPackages,
        ]);
    }
}
