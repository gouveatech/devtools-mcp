<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Security;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Impõe limites estritos de somente leitura ao diretório raiz do projeto alvo.
 * Bloqueia path traversal, symlinks externos, arquivos sensíveis e leituras excessivas.
 */
final class WorkspaceBoundary
{
    public const MAX_FILE_BYTES = 524_288;
    public const MAX_SCAN_FILES = 2_000;
    public const MAX_SCAN_DEPTH = 8;

    /** @var list<string> */
    private const IGNORED_SEGMENTS = [
        '.git',
        '.gt-agentes',
        '.phpstan-cache',
        '.phpunit.cache',
        'node_modules',
        'vendor',
    ];

    private readonly string $rootPath;

    public function __construct(string $projectRoot)
    {
        if (str_contains($projectRoot, "\0")) {
            throw new InvalidArgumentException('O caminho raiz do projeto contém byte nulo.');
        }
        $resolved = realpath($projectRoot);
        if ($resolved === false || !is_dir($resolved) || !is_readable($resolved)) {
            throw new InvalidArgumentException('O diretório raiz do projeto não existe ou não é legível.');
        }
        $this->rootPath = $this->normalizeSlashes(rtrim($resolved, "\\/"));
    }

    public function rootPath(): string
    {
        return $this->rootPath;
    }

    public function fileExists(string $relativePath): bool
    {
        try {
            $this->resolveExistingFile($relativePath);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function directoryExists(string $relativePath): bool
    {
        try {
            $this->resolveExistingDirectory($relativePath);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function resolveExistingFile(string $relativePath): string
    {
        $resolved = $this->resolveExistingPath($relativePath);
        if (!is_file($resolved) || !is_readable($resolved)) {
            throw new InvalidArgumentException('Arquivo inexistente ou não legível dentro do projeto.');
        }

        return $resolved;
    }

    public function resolveExistingDirectory(string $relativePath): string
    {
        if ($relativePath === '' || $relativePath === '.') {
            return $this->rootPath;
        }
        $resolved = $this->resolveExistingPath($relativePath);
        if (!is_dir($resolved) || !is_readable($resolved)) {
            throw new InvalidArgumentException('Diretório inexistente ou não legível dentro do projeto.');
        }

        return $resolved;
    }

    public function readTextFile(string $relativePath): string
    {
        $absolutePath = $this->resolveExistingFile($relativePath);
        $size = filesize($absolutePath);
        if ($size === false) {
            throw new RuntimeException('Não foi possível obter o tamanho do arquivo.');
        }
        if ($size > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException(
                sprintf('Arquivo excede o limite de leitura de %d bytes.', self::MAX_FILE_BYTES),
            );
        }
        $content = file_get_contents($absolutePath);
        if ($content === false) {
            throw new RuntimeException('Falha ao ler o arquivo.');
        }

        return $content;
    }

    public function relativePath(string $absolutePath): string
    {
        $normalized = $this->normalizeSlashes($absolutePath);
        if ($normalized === $this->rootPath) {
            return '.';
        }
        $prefix = $this->rootPath . '/';
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $matches = $isWindows
            ? strncasecmp($normalized, $prefix, strlen($prefix)) === 0
            : str_starts_with($normalized, $prefix);

        if (!$matches) {
            throw new InvalidArgumentException('O caminho está fora do diretório raiz permitido.');
        }

        return substr($normalized, strlen($prefix));
    }

    public function isSensitivePath(string $relativePath): bool
    {
        $normalized = $this->normalizeSlashes(ltrim($relativePath, '/'));
        $segments = array_values(array_filter(explode('/', $normalized), static fn (string $segment): bool => $segment !== ''));
        foreach ($segments as $segment) {
            $lower = strtolower($segment);
            if ($lower === '.git' || $lower === '.gt-agentes' || $lower === 'auth.json') {
                return true;
            }
            if ($lower === '.env' || (str_starts_with($lower, '.env.') && $lower !== '.env.example')) {
                return true;
            }
            if (str_starts_with($lower, 'id_rsa') || str_starts_with($lower, 'id_ed25519')) {
                return true;
            }
            if (
                str_ends_with($lower, '.key')
                || str_ends_with($lower, '.pem')
                || str_ends_with($lower, '.jks')
                || str_ends_with($lower, '.p12')
                || str_ends_with($lower, '.pfx')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{path: string, type: 'dir'|'file'}>
     */
    public function listDirectory(string $relativeDir, int $maxDepth = 2): array
    {
        if ($maxDepth < 1 || $maxDepth > self::MAX_SCAN_DEPTH) {
            throw new InvalidArgumentException(
                sprintf('Profundidade máxima deve estar entre 1 e %d.', self::MAX_SCAN_DEPTH),
            );
        }

        $absoluteDir = $this->resolveExistingDirectory($relativeDir);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absoluteDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $iterator->setMaxDepth($maxDepth - 1);

        $results = [];
        foreach ($iterator as $entry) {
            if (count($results) >= self::MAX_SCAN_FILES) {
                break;
            }
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            $realEntry = realpath($entry->getPathname());
            if ($realEntry === false || !$this->isInsideRoot($realEntry)) {
                continue;
            }
            $relative = $this->relativePath($realEntry);
            if ($this->hasIgnoredSegment($relative) || $this->isSensitivePath($relative)) {
                continue;
            }
            $results[] = [
                'path' => $relative,
                'type' => $entry->isDir() ? 'dir' : 'file',
            ];
        }

        usort(
            $results,
            static fn (array $left, array $right): int => strcmp($left['path'], $right['path']),
        );

        return $results;
    }

    private function resolveExistingPath(string $relativePath): string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            throw new InvalidArgumentException('Caminho relativo inválido.');
        }

        $normalizedInput = $this->normalizeSlashes($relativePath);
        if (str_starts_with($normalizedInput, '/') || preg_match('/^[A-Za-z]:/', $normalizedInput) === 1) {
            throw new InvalidArgumentException('Caminhos absolutos não são permitidos.');
        }

        $segments = explode('/', $normalizedInput);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new InvalidArgumentException('Segmentos ".." não são permitidos.');
            }
        }

        if ($this->isSensitivePath($normalizedInput)) {
            throw new InvalidArgumentException('Acesso negado a arquivo ou diretório sensível.');
        }

        $candidate = $this->rootPath . '/' . ltrim($normalizedInput, '/');
        $resolved = realpath($candidate);
        if ($resolved === false || !$this->isInsideRoot($resolved)) {
            throw new InvalidArgumentException('Caminho inexistente ou fora dos limites do projeto.');
        }

        $relative = $this->relativePath($resolved);
        if ($relative !== '.' && $this->isSensitivePath($relative)) {
            throw new InvalidArgumentException('Acesso negado a caminho sensível resolvido.');
        }

        return $this->normalizeSlashes($resolved);
    }

    private function isInsideRoot(string $absolutePath): bool
    {
        $normalized = $this->normalizeSlashes($absolutePath);
        $isWindows = DIRECTORY_SEPARATOR === '\\';
        if ($isWindows) {
            if (strcasecmp($normalized, $this->rootPath) === 0) {
                return true;
            }

            return strncasecmp($normalized, $this->rootPath . '/', strlen($this->rootPath) + 1) === 0;
        }

        return $normalized === $this->rootPath || str_starts_with($normalized, $this->rootPath . '/');
    }

    private function hasIgnoredSegment(string $relativePath): bool
    {
        foreach (explode('/', $relativePath) as $segment) {
            if (in_array(strtolower($segment), self::IGNORED_SEGMENTS, true)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeSlashes(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
