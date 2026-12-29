<?php

declare(strict_types=1);

/**
 * Demonstração automatizada ponta a ponta do servidor MCP sobre stdio.
 * Inicia o binário real via proc_open e executa initialize, tools/list e tools/call
 * nas 5 ferramentas somente leitura da P1.
 */
$root = dirname(__DIR__);
$bin = $root . '/bin/gouveatech-mcp';
$defaultTarget = dirname($root) . '/gouveatech-starter-kit-web';
$rawArgv = $_SERVER['argv'] ?? [];
$argTarget = is_array($rawArgv) ? ($rawArgv[1] ?? null) : null;
$targetProject = is_string($argTarget) && $argTarget !== ''
    ? $argTarget
    : (is_dir($defaultTarget) ? $defaultTarget : $root);

$descriptorSpec = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];

$command = [PHP_BINARY, $bin, '--project-root=' . $targetProject];
$process = proc_open($command, $descriptorSpec, $pipes, $root);
if (!is_resource($process)) {
    fwrite(STDERR, "Não foi possível iniciar o subprocesso gouveatech-mcp.\n");
    exit(1);
}

$requests = [
    [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-03-26',
            'capabilities' => new stdClass(),
            'clientInfo' => ['name' => 'demo-client', 'version' => '0.1.0'],
        ],
    ],
    [
        'jsonrpc' => '2.0',
        'method' => 'notifications/initialized',
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => ['name' => 'project_info', 'arguments' => new stdClass()],
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 4,
        'method' => 'tools/call',
        'params' => ['name' => 'list_dependencies', 'arguments' => ['only_gouveatech' => true]],
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 5,
        'method' => 'tools/call',
        'params' => ['name' => 'list_modules', 'arguments' => ['max_depth' => 2]],
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 6,
        'method' => 'tools/call',
        'params' => ['name' => 'list_routes', 'arguments' => new stdClass()],
    ],
    [
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => 'tools/call',
        'params' => ['name' => 'list_dev_commands', 'arguments' => ['source' => 'all']],
    ],
];

foreach ($requests as $request) {
    fwrite($pipes[0], json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
}
fclose($pipes[0]);

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);

if ($exitCode !== 0 || !is_string($stdout)) {
    fwrite(STDERR, sprintf("Subprocesso falhou (exit=%d): %s\n", $exitCode, (string) $stderr));
    exit(1);
}

$lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), static fn (string $line): bool => $line !== ''));
echo sprintf("Projeto inspecionado: %s\n", $targetProject);
echo sprintf("Respostas recebidas: %d (esperado: 7; notificacao sem resposta)\n", count($lines));
if ($stderr !== false && trim($stderr) !== '') {
    echo "STDERR: " . trim($stderr) . "\n";
}

foreach ($lines as $index => $line) {
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
    $id = $decoded['id'] ?? null;
    $idLabel = is_int($id) || is_string($id) ? (string) $id : 'null';
    if (isset($decoded['error'])) {
        echo sprintf("  [%d] id=%s ERRO: %s\n", $index + 1, $idLabel, json_encode($decoded['error'], JSON_UNESCAPED_UNICODE));
        exit(1);
    }
    $result = is_array($decoded['result'] ?? null) ? $decoded['result'] : [];
    $structured = is_array($result['structuredContent'] ?? null) ? $result['structuredContent'] : [];

    if ($id === 1) {
        $serverInfo = is_array($result['serverInfo'] ?? null) ? $result['serverInfo'] : [];
        $proto = is_string($result['protocolVersion'] ?? null) ? $result['protocolVersion'] : '?';
        $srvName = is_string($serverInfo['name'] ?? null) ? $serverInfo['name'] : '?';
        $srvVer = is_string($serverInfo['version'] ?? null) ? $serverInfo['version'] : '?';
        echo sprintf("  [1] initialize -> protocolVersion=%s server=%s/%s\n", $proto, $srvName, $srvVer);
    } elseif ($id === 2) {
        $tools = is_array($result['tools'] ?? null) ? $result['tools'] : [];
        $names = [];
        foreach ($tools as $tool) {
            if (is_array($tool) && is_string($tool['name'] ?? null)) {
                $names[] = $tool['name'];
            }
        }
        echo sprintf("  [2] tools/list -> %d ferramentas: %s\n", count($names), implode(', ', $names));
    } elseif ($id === 3) {
        $pkgName = is_string($structured['name'] ?? null) ? $structured['name'] : '?';
        $phpReq = is_string($structured['phpConstraint'] ?? null) ? $structured['phpConstraint'] : '?';
        echo sprintf("  [3] project_info -> name=%s php=%s\n", $pkgName, $phpReq);
    } elseif ($id === 4) {
        $depCount = is_int($structured['count'] ?? null) ? $structured['count'] : 0;
        echo sprintf("  [4] list_dependencies (only_gouveatech=true) -> %d pacote(s)\n", $depCount);
    } elseif ($id === 5) {
        $structDirs = is_array($structured['structuralDirectories'] ?? null) ? $structured['structuralDirectories'] : [];
        $providers = is_array($structured['providers'] ?? null) ? $structured['providers'] : [];
        echo sprintf("  [5] list_modules -> %d dir(s) estruturais, %d provider(s)\n", count($structDirs), count($providers));
    } elseif ($id === 6) {
        $routeCount = is_int($structured['count'] ?? null) ? $structured['count'] : 0;
        echo sprintf("  [6] list_routes -> %d rota(s) extraida(s) estaticamente\n", $routeCount);
    } elseif ($id === 7) {
        $scripts = is_array($structured['composerScripts'] ?? null) ? $structured['composerScripts'] : [];
        $files = is_array($structured['scriptFiles'] ?? null) ? $structured['scriptFiles'] : [];
        echo sprintf("  [7] list_dev_commands -> %d script(s) composer, %d arquivo(s) em scripts/, executionEnabled=%s\n", count($scripts), count($files), ($structured['executionEnabled'] ?? true) ? 'true' : 'false');
    }
}

echo "DEMO MCP STDIO OK.\n";
exit(0);
