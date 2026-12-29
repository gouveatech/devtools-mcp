<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tests\Tools;

use GouveaTech\DevToolsMcp\Inspector\ComposerInspector;
use GouveaTech\DevToolsMcp\Inspector\StaticRouteInspector;
use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use GouveaTech\DevToolsMcp\Tools\ListDependenciesTool;
use GouveaTech\DevToolsMcp\Tools\ListDevCommandsTool;
use GouveaTech\DevToolsMcp\Tools\ListModulesTool;
use GouveaTech\DevToolsMcp\Tools\ListRoutesTool;
use GouveaTech\DevToolsMcp\Tools\ProjectInfoTool;
use GouveaTech\McpServer\Exception\ToolInputException;
use GouveaTech\McpServer\Protocol\ToolResult;
use PHPUnit\Framework\TestCase;

final class DevToolsToolsTest extends TestCase
{
    private string $fixtureDir;

    protected function setUp(): void
    {
        $this->fixtureDir = sys_get_temp_dir() . '/gt-mcp-fixture-' . bin2hex(random_bytes(4));
        mkdir($this->fixtureDir . '/app/Http/Controllers', 0777, true);
        mkdir($this->fixtureDir . '/bootstrap', 0777, true);
        mkdir($this->fixtureDir . '/config', 0777, true);
        mkdir($this->fixtureDir . '/routes', 0777, true);
        mkdir($this->fixtureDir . '/scripts', 0777, true);
        mkdir($this->fixtureDir . '/bin', 0777, true);

        file_put_contents($this->fixtureDir . '/composer.json', (string) json_encode([
            'name' => 'gouveatech/sample-app',
            'description' => 'Projeto de teste',
            'type' => 'project',
            'license' => 'MIT',
            'require' => [
                'php' => '>=8.1 <8.6',
                'gouveatech/framework' => '^0.1.0',
                'psr/log' => '^3.0',
            ],
            'require-dev' => [
                'phpunit/phpunit' => '^11.5',
            ],
            'autoload' => [
                'psr-4' => ['App\\' => 'app/'],
            ],
            'scripts' => [
                'test' => 'phpunit',
            ],
            'scripts-descriptions' => [
                'test' => 'Executa testes unitários.',
            ],
        ]));

        file_put_contents($this->fixtureDir . '/composer.lock', (string) json_encode([
            'packages' => [
                ['name' => 'gouveatech/framework', 'version' => '0.1.2'],
                ['name' => 'psr/log', 'version' => '3.0.2'],
            ],
            'packages-dev' => [
                ['name' => 'phpunit/phpunit', 'version' => '11.5.50'],
            ],
        ]));

        file_put_contents($this->fixtureDir . '/bootstrap/providers.php', <<<'PHP'
<?php
declare(strict_types=1);
use App\Providers\AppServiceProvider;
return [
    new AppServiceProvider(),
];
PHP);

        file_put_contents($this->fixtureDir . '/config/app.php', '<?php return [];');
        file_put_contents($this->fixtureDir . '/scripts/lint.php', '<?php');
        file_put_contents($this->fixtureDir . '/bin/cli', '#!/usr/bin/env php');

        file_put_contents($this->fixtureDir . '/routes/web.php', <<<'PHP'
<?php
declare(strict_types=1);
use App\Http\Controllers\HomeController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\AdminController;
use GouveaTech\Http\Routing\ControllerAction;
use GouveaTech\Http\Routing\Router;

return static function (Router $router, mixed $protect): void {
    $router->get('/', new ControllerAction(HomeController::class, 'index'))->name('home');
    $router->post('/login', new ControllerAction(HomeController::class, 'login'))->middleware($protect->csrf());

    foreach ([
        '/account/security/2fa/start' => 'start',
        '/account/security/2fa/confirm' => 'confirm',
    ] as $path => $method) {
        $router->post($path, new ControllerAction(SecurityController::class, $method))
            ->middleware($protect->signedIn(), $protect->csrf());
    }

    foreach (['/admin', '/admin/{first}'] as $path) {
        $router->get($path, new ControllerAction(AdminController::class, 'handle'));
        $router->post($path, new ControllerAction(AdminController::class, 'handle'));
    }
};
PHP);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->fixtureDir);
    }

    public function testProjectInfoReturnsMetadataAndRejectsUnknownArguments(): void
    {
        $boundary = new WorkspaceBoundary($this->fixtureDir);
        $tool = new ProjectInfoTool($boundary, new ComposerInspector($boundary));

        self::assertTrue($tool->annotations()->readOnlyHint);
        $result = $this->dataFrom($tool->execute([]));
        self::assertSame('gouveatech/sample-app', $result['name']);
        self::assertSame('>=8.1 <8.6', $result['phpConstraint']);
        self::assertSame(['gouveatech/framework'], $result['gouveaTechPackages']);
        self::assertTrue($result['hasComposerLock']);

        $this->expectException(ToolInputException::class);
        $tool->execute(['unexpected' => true]);
    }

    public function testListDependenciesCombinesComposerJsonAndLockWithFilters(): void
    {
        $boundary = new WorkspaceBoundary($this->fixtureDir);
        $tool = new ListDependenciesTool(new ComposerInspector($boundary));

        self::assertTrue($tool->annotations()->readOnlyHint);
        $all = $this->dataFrom($tool->execute([]));
        self::assertSame(4, $all['count']);

        $gtOnly = $this->dataFrom($tool->execute(['only_gouveatech' => true]));
        self::assertSame(1, $gtOnly['count']);
        /** @var list<array<string, mixed>> $deps */
        $deps = $gtOnly['dependencies'];
        self::assertSame('0.1.2', $deps[0]['lockedVersion']);
        self::assertSame('require', $deps[0]['scope']);

        $devOnly = $this->dataFrom($tool->execute(['scope' => 'require-dev']));
        self::assertSame(1, $devOnly['count']);

        $this->expectException(ToolInputException::class);
        $tool->execute(['scope' => 'invalid']);
    }

    public function testListModulesExtractsStructureConfigNamesAndProviders(): void
    {
        $boundary = new WorkspaceBoundary($this->fixtureDir);
        $tool = new ListModulesTool($boundary, new ComposerInspector($boundary), new StaticRouteInspector());

        self::assertTrue($tool->annotations()->readOnlyHint);
        $result = $this->dataFrom($tool->execute(['max_depth' => 3]));
        self::assertSame(['App\\Providers\\AppServiceProvider'], $result['providers']);
        self::assertSame(['config/app.php'], $result['configFiles']);
        /** @var array<string, list<string>> $modules */
        $modules = $result['modules'];
        self::assertContains('app/Http/Controllers', $modules['app']);
    }

    public function testListRoutesParsesDirectAndForeachRoutesWithoutExecutingPhp(): void
    {
        $boundary = new WorkspaceBoundary($this->fixtureDir);
        $tool = new ListRoutesTool($boundary, new StaticRouteInspector());

        self::assertTrue($tool->annotations()->readOnlyHint);
        $all = $this->dataFrom($tool->execute([]));
        self::assertSame(8, $all['count']);

        $security = $this->dataFrom($tool->execute(['method' => 'POST', 'path_prefix' => '/account/security']));
        self::assertSame(2, $security['count']);
        /** @var list<array<string, mixed>> $secRoutes */
        $secRoutes = $security['routes'];
        // Ordenado alfabeticamente por path quando originados na mesma linha do foreach.
        self::assertSame('App\\Http\\Controllers\\SecurityController::confirm', $secRoutes[0]['handler']);
        self::assertSame('App\\Http\\Controllers\\SecurityController::start', $secRoutes[1]['handler']);

        $this->expectException(ToolInputException::class);
        $tool->execute(['file' => '../outside.php']);
    }

    public function testListDevCommandsListsComposerScriptsFilesAndBinsWithoutExecuting(): void
    {
        $boundary = new WorkspaceBoundary($this->fixtureDir);
        $tool = new ListDevCommandsTool($boundary, new ComposerInspector($boundary));

        self::assertTrue($tool->annotations()->readOnlyHint);
        $result = $this->dataFrom($tool->execute(['source' => 'all']));
        self::assertFalse($result['executionEnabled']);
        self::assertSame(['scripts/lint.php'], $result['scriptFiles']);
        self::assertSame(['bin/cli'], $result['binFiles']);
        /** @var list<array<string, mixed>> $scripts */
        $scripts = $result['composerScripts'];
        self::assertSame('Executa testes unitários.', $scripts[0]['description']);
    }

    public function testInspectsStarterKitWebReadOnlyWhenPresent(): void
    {
        $starterKit = dirname(__DIR__, 3) . '/gouveatech-starter-kit-web';
        if (!is_dir($starterKit)) {
            self::markTestSkipped('Starter Kit Web não está presente ao lado deste diretório.');
        }

        $boundary = new WorkspaceBoundary($starterKit);
        $routesTool = new ListRoutesTool($boundary, new StaticRouteInspector());
        $routes = $this->dataFrom($routesTool->execute([]));

        self::assertGreaterThanOrEqual(20, $routes['count']);
        $infoTool = new ProjectInfoTool($boundary, new ComposerInspector($boundary));
        $info = $this->dataFrom($infoTool->execute([]));
        self::assertSame('gouveatech/starter-kit-web', $info['name']);
    }

    /**
     * @return array<string, mixed>
     */
    private function dataFrom(ToolResult $result): array
    {
        self::assertFalse($result->isError);
        self::assertNotNull($result->structuredContent);

        return $result->structuredContent;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
