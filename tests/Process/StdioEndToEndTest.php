<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tests\Process;

use PHPUnit\Framework\TestCase;

final class StdioEndToEndTest extends TestCase
{
    public function testBinaryHandlesFullMcpSessionOverStdioPipes(): void
    {
        $root = dirname(__DIR__, 2);
        $bin = $root . '/bin/gouveatech-mcp';

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open([PHP_BINARY, $bin, '--project-root=' . $root], $descriptorSpec, $pipes, $root);
        self::assertIsResource($process);

        $messages = [
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}',
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '{"jsonrpc":"2.0","id":2,"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"project_info","arguments":{}}}',
            '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"list_dev_commands","arguments":{"source":"composer"}}}',
            '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"list_routes","arguments":{"file":".env"}}}',
        ];

        foreach ($messages as $message) {
            fwrite($pipes[0], $message . "\n");
        }
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', trim($stderr));

        $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), static fn (string $line): bool => $line !== ''));
        self::assertCount(5, $lines);

        /** @var array<string, mixed> $info */
        $info = json_decode($lines[2], true, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $infoResult */
        $infoResult = $info['result'];
        /** @var array<string, mixed> $infoStructured */
        $infoStructured = $infoResult['structuredContent'];
        self::assertSame('gouveatech/devtools-mcp', $infoStructured['name']);

        /** @var array<string, mixed> $blocked */
        $blocked = json_decode($lines[4], true, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $blockedError */
        $blockedError = $blocked['error'];
        self::assertSame(-32602, $blockedError['code']);
    }

    public function testBinaryRejectsOutOfOrderCallsAndMalformedJsonAndExitsCleanlyOnEof(): void
    {
        $root = dirname(__DIR__, 2);
        $bin = $root . '/bin/gouveatech-mcp';

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open([PHP_BINARY, $bin, '--project-root=' . $root], $descriptorSpec, $pipes, $root);
        self::assertIsResource($process);

        fwrite($pipes[0], "{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n");
        fwrite($pipes[0], "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\"}\n");
        fwrite($pipes[0], "{malformed\n");
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', trim($stderr));

        $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout)), static fn (string $line): bool => $line !== ''));
        self::assertCount(2, $lines);

        /** @var array<string, mixed> $outOfOrder */
        $outOfOrder = json_decode($lines[0], true, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $outOfOrderError */
        $outOfOrderError = $outOfOrder['error'];
        self::assertSame(-32600, $outOfOrderError['code']);

        /** @var array<string, mixed> $parseError */
        $parseError = json_decode($lines[1], true, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $parseErrorBody */
        $parseErrorBody = $parseError['error'];
        self::assertSame(-32700, $parseErrorBody['code']);
    }
}
