<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tools;

use GouveaTech\DevToolsMcp\Inspector\StaticRouteInspector;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\McpServer\Contract\ToolInterface;
use GouveaTech\McpServer\Exception\ToolInputException;
use GouveaTech\McpServer\Protocol\ToolAnnotations;
use GouveaTech\McpServer\Protocol\ToolResult;
use GouveaTech\McpServer\Validation\ParameterValidator;
use InvalidArgumentException;

/** Ferramenta MCP somente leitura: lista rotas declaradas por análise estática. */
final class ListRoutesTool implements ToolInterface
{
    /** @var list<string> */
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    public function __construct(
        private readonly WorkspaceBoundary $workspace,
        private readonly StaticRouteInspector $inspector,
    ) {
    }

    public function name(): string
    {
        return 'list_routes';
    }

    public function description(): string
    {
        return 'Extrai estaticamente (via token_get_all, sem executar PHP) as rotas declaradas em routes/*.php ou em um arquivo específico do projeto.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'method' => [
                    'type' => 'string',
                    'enum' => self::METHODS,
                    'description' => 'Filtra pelo método HTTP (ex.: GET, POST).',
                ],
                'path_prefix' => [
                    'type' => 'string',
                    'description' => 'Filtra rotas cujo caminho começa com este prefixo (ex.: /account).',
                ],
                'file' => [
                    'type' => 'string',
                    'description' => 'Caminho relativo para inspecionar um arquivo de rotas específico (ex.: routes/web.php).',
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
        ParameterValidator::rejectUnknownKeys($arguments, ['method', 'path_prefix', 'file']);

        $rawMethod = ParameterValidator::optionalString($arguments, 'method');
        $methodFilter = null;
        if ($rawMethod !== null) {
            $upper = strtoupper($rawMethod);
            if (!in_array($upper, self::METHODS, true)) {
                throw new ToolInputException(
                    sprintf('Método HTTP inválido: %s. Permitidos: %s.', $rawMethod, implode(', ', self::METHODS)),
                );
            }
            $methodFilter = $upper;
        }

        $pathPrefix = ParameterValidator::optionalString($arguments, 'path_prefix');
        $fileFilter = ParameterValidator::optionalString($arguments, 'file');

        $routeFiles = $this->resolveRouteFiles($fileFilter);
        $routes = [];
        foreach ($routeFiles as $relativeFile) {
            $code = $this->workspace->readTextFile($relativeFile);
            foreach ($this->inspector->inspect($code, $relativeFile) as $route) {
                if ($methodFilter !== null && $route['method'] !== $methodFilter) {
                    continue;
                }
                if ($pathPrefix !== null && !str_starts_with($route['path'], $pathPrefix)) {
                    continue;
                }
                $routes[] = $route;
            }
        }

        return ToolResult::fromData([
            'filesInspected' => $routeFiles,
            'count' => count($routes),
            'routes' => $routes,
        ]);
    }

    /**
     * @return list<string>
     */
    private function resolveRouteFiles(?string $fileFilter): array
    {
        if ($fileFilter !== null) {
            try {
                $resolved = $this->workspace->resolveExistingFile($fileFilter);
            } catch (InvalidArgumentException $exception) {
                throw new ToolInputException($exception->getMessage(), 0, $exception);
            }

            return [$this->workspace->relativePath($resolved)];
        }

        if (!$this->workspace->directoryExists('routes')) {
            return [];
        }

        $files = [];
        foreach ($this->workspace->listDirectory('routes', 2) as $entry) {
            if ($entry['type'] === 'file' && str_ends_with(strtolower($entry['path']), '.php')) {
                $files[] = $entry['path'];
            }
        }

        return $files;
    }
}
