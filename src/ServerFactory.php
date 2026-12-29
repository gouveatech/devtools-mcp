<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\DevToolsMcp\Inspector\StaticRouteInspector;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\DevToolsMcp\Tools\ListDependenciesTool;
use GouveaTech\DevToolsMcp\Tools\ListDevCommandsTool;
use GouveaTech\DevToolsMcp\Tools\ListModulesTool;
use GouveaTech\DevToolsMcp\Tools\ListRoutesTool;
use GouveaTech\DevToolsMcp\Tools\ProjectInfoTool;
use GouveaTech\McpServer\Protocol\ServerInfo;
use GouveaTech\McpServer\Registry\InMemoryToolRegistry;
use GouveaTech\McpServer\Server\McpServer;

/** Fábrica padrão do servidor DevTools MCP usando o núcleo reutilizável gouveatech/mcp-server. */
final class ServerFactory
{
    public const SERVER_NAME = 'gouveatech-devtools-mcp';
    public const SERVER_VERSION = '0.1.0';
    public const SERVER_INSTRUCTIONS = 'Servidor MCP somente leitura da GouveaTech. Operações de escrita, mutação ou execução de comandos estão desabilitadas.';

    public static function createForProject(string $projectRoot): McpServer
    {
        $workspace = new WorkspaceBoundary($projectRoot);
        $composer = new ComposerInspector($workspace);
        $routeInspector = new StaticRouteInspector();

        $registry = new InMemoryToolRegistry([
            new ProjectInfoTool($workspace, $composer),
            new ListDependenciesTool($composer),
            new ListModulesTool($workspace, $composer, $routeInspector),
            new ListRoutesTool($workspace, $routeInspector),
            new ListDevCommandsTool($workspace, $composer),
        ]);

        return new McpServer(
            new ServerInfo(self::SERVER_NAME, self::SERVER_VERSION, self::SERVER_INSTRUCTIONS),
            $registry,
        );
    }
}
