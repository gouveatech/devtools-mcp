<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\DevToolsMcp\Inspector\StaticRouteInspector;
use GouveaTech\DevToolsMcp\Protocol\McpServer;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\DevToolsMcp\Tools\ListDependenciesTool;
use GouveaTech\DevToolsMcp\Tools\ListDevCommandsTool;
use GouveaTech\DevToolsMcp\Tools\ListModulesTool;
use GouveaTech\DevToolsMcp\Tools\ListRoutesTool;
use GouveaTech\DevToolsMcp\Tools\ProjectInfoTool;

/** Fábrica padrão do servidor DevTools MCP (P1: apenas ferramentas somente leitura). */
final class ServerFactory
{
    public static function createForProject(string $projectRoot): McpServer
    {
        $workspace = new WorkspaceBoundary($projectRoot);
        $composer = new ComposerInspector($workspace);
        $routeInspector = new StaticRouteInspector();

        return new McpServer([
            new ProjectInfoTool($workspace, $composer),
            new ListDependenciesTool($composer),
            new ListModulesTool($workspace, $composer, $routeInspector),
            new ListRoutesTool($workspace, $routeInspector),
            new ListDevCommandsTool($workspace, $composer),
        ]);
    }
}
