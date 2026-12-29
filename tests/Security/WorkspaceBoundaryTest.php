<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tests\Security;

use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WorkspaceBoundaryTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/gt-mcp-boundary-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/vendor/pkg', 0777, true);
        file_put_contents($this->tempDir . '/composer.json', '{"name":"demo/app"}');
        file_put_contents($this->tempDir . '/.env', 'SECRET=123');
        file_put_contents($this->tempDir . '/.env.example', 'SECRET=');
        file_put_contents($this->tempDir . '/server.key', 'PRIVATE KEY');
        file_put_contents($this->tempDir . '/config/app.php', '<?php return [];');
        file_put_contents($this->tempDir . '/vendor/pkg/index.php', '<?php');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testReadsRegularFileInsideWorkspaceAndAllowsEnvExample(): void
    {
        $boundary = new WorkspaceBoundary($this->tempDir);

        self::assertSame('{"name":"demo/app"}', $boundary->readTextFile('composer.json'));
        self::assertSame('SECRET=', $boundary->readTextFile('.env.example'));
    }

    public function testBlocksPathTraversalAbsolutePathsAndNullBytes(): void
    {
        $boundary = new WorkspaceBoundary($this->tempDir);

        $rejected = 0;
        $badPaths = [
            '../composer.json',
            '..\\composer.json',
            'config/../../etc/passwd',
            'config\\..\\..\\etc\\passwd',
            '/etc/passwd',
            'C:/Windows/win.ini',
            "composer.json\0.txt",
        ];
        foreach ($badPaths as $badPath) {
            try {
                $boundary->resolveExistingFile($badPath);
                self::fail(sprintf('Caminho inseguro deveria ter sido rejeitado: %s', $badPath));
            } catch (InvalidArgumentException) {
                $rejected++;
            }
        }
        self::assertSame(count($badPaths), $rejected);
    }

    public function testBlocksAdditionalProtectedFilesAndExternalSymlinkWhenSupported(): void
    {
        mkdir($this->tempDir . '/.git', 0777, true);
        file_put_contents($this->tempDir . '/.env.local', 'APP_SECRET=1');
        file_put_contents($this->tempDir . '/.env.production', 'APP_SECRET=2');
        file_put_contents($this->tempDir . '/auth.json', '{"http-basic":{}}');
        file_put_contents($this->tempDir . '/cert.pem', 'CERT');
        file_put_contents($this->tempDir . '/keystore.jks', 'JKS');
        file_put_contents($this->tempDir . '/id_rsa', 'KEY');
        file_put_contents($this->tempDir . '/.git/config', '[core]');

        $boundary = new WorkspaceBoundary($this->tempDir);
        foreach (['.env.local', '.env.production', 'auth.json', 'cert.pem', 'keystore.jks', 'id_rsa', '.git/config'] as $secret) {
            self::assertFalse($boundary->fileExists($secret), sprintf('Arquivo protegido não deveria ser acessível: %s', $secret));
        }

        $outsideDir = sys_get_temp_dir() . '/gt-mcp-outside-' . bin2hex(random_bytes(4));
        mkdir($outsideDir, 0777, true);
        $outsideFile = $outsideDir . '/secret.txt';
        file_put_contents($outsideFile, 'OUTSIDE_SECRET');
        $linkPath = $this->tempDir . '/escape.txt';

        try {
            $linkCreated = @symlink($outsideFile, $linkPath);
            if ($linkCreated) {
                self::assertFalse($boundary->fileExists('escape.txt'));
                $paths = array_column($boundary->listDirectory('.', 3), 'path');
                self::assertNotContains('escape.txt', $paths);
            }
        } finally {
            if (is_link($linkPath) || file_exists($linkPath)) {
                @unlink($linkPath);
            }
            @unlink($outsideFile);
            @rmdir($outsideDir);
        }
    }

    public function testBlocksSensitiveFilesAndExcludesVendorAndSecretsFromListing(): void
    {
        $boundary = new WorkspaceBoundary($this->tempDir);

        self::assertFalse($boundary->fileExists('.env'));
        self::assertFalse($boundary->fileExists('server.key'));

        $entries = $boundary->listDirectory('.', 3);
        $paths = array_column($entries, 'path');

        self::assertContains('composer.json', $paths);
        self::assertContains('config/app.php', $paths);
        self::assertContains('.env.example', $paths);
        self::assertNotContains('.env', $paths);
        self::assertNotContains('server.key', $paths);
        self::assertNotContains('vendor/pkg/index.php', $paths);
    }

    public function testRejectsFileLargerThanMaxFileBytes(): void
    {
        $largeFile = $this->tempDir . '/large.txt';
        file_put_contents($largeFile, str_repeat('x', WorkspaceBoundary::MAX_FILE_BYTES + 1));

        $boundary = new WorkspaceBoundary($this->tempDir);
        $this->expectException(InvalidArgumentException::class);
        $boundary->readTextFile('large.txt');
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
