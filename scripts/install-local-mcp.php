<?php

declare(strict_types=1);

/**
 * Instala gouveatech/mcp-server localmente via Composer path repository,
 * sem alterar o composer.json definitivo nem gravar caminhos absolutos no Git.
 *
 * Uso: php scripts/install-local-mcp.php [../gouveatech-mcp-server]
 */
$root = dirname(__DIR__);
$rawArgv = $_SERVER['argv'] ?? [];
$relativePath = is_array($rawArgv) && is_string($rawArgv[1] ?? null) && $rawArgv[1] !== ''
    ? $rawArgv[1]
    : '../gouveatech-mcp-server';

$candidate = $root . '/' . ltrim($relativePath, "\\/");
if (!is_dir($candidate) || !is_file($candidate . '/composer.json')) {
    fwrite(STDERR, sprintf("Repositório local gouveatech/mcp-server não encontrado em: %s\n", $relativePath));
    exit(1);
}

$composerRaw = file_get_contents($root . '/composer.json');
if ($composerRaw === false) {
    fwrite(STDERR, "Não foi possível ler composer.json.\n");
    exit(1);
}

$composerData = json_decode($composerRaw, false, 64, JSON_THROW_ON_ERROR);
if (!$composerData instanceof stdClass) {
    fwrite(STDERR, "composer.json inválido.\n");
    exit(1);
}

$composerData->repositories = [
    [
        'type' => 'path',
        'url' => str_replace('\\', '/', $relativePath),
        'options' => [
            'symlink' => false,
            'versions' => [
                'gouveatech/mcp-server' => '0.1.0',
            ],
        ],
    ],
];

$localManifest = $root . '/composer.local.json';
$localLock = $root . '/composer.local.lock';

try {
    file_put_contents(
        $localManifest,
        json_encode($composerData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
    );

    $env = array_merge(getenv(), ['COMPOSER' => 'composer.local.json']);
    $descriptors = [0 => STDIN, 1 => STDOUT, 2 => STDERR];
    $process = proc_open('composer update --no-interaction --prefer-dist', $descriptors, $pipes, $root, $env);
    if (!is_resource($process)) {
        fwrite(STDERR, "Falha ao executar Composer.\n");
        exit(1);
    }

    $exitCode = proc_close($process);
} finally {
    if (is_file($localManifest)) {
        unlink($localManifest);
    }
    if (is_file($localLock)) {
        unlink($localLock);
    }
}

exit($exitCode);
