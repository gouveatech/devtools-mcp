<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tests\Consumer;

use GouveaTech\DevToolsMcp\ServerFactory;
use GouveaTech\McpServer\Contract\ServerInterface;
use GouveaTech\McpServer\Protocol\JsonRpcError;
use GouveaTech\McpServer\Server\McpServer;
use GouveaTech\McpServer\Transport\StdioTransport;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Teste de consumidor comprovando que o DevTools MCP usa efetivamente
 * o núcleo compartilhado gouveatech/mcp-server sem classes duplicadas.
 */
final class McpServerIntegrationTest extends TestCase
{
    public function testServerFactoryUsesReusableMcpServerPackageWithoutDuplicatedCore(): void
    {
        $root = dirname(__DIR__, 2);
        $server = ServerFactory::createForProject($root);

        self::assertInstanceOf(ServerInterface::class, $server);
        self::assertInstanceOf(McpServer::class, $server);

        $reflection = new ReflectionClass($server);
        $fileName = str_replace('\\', '/', (string) $reflection->getFileName());
        self::assertStringContainsString('/vendor/gouveatech/mcp-server/src/Server/McpServer.php', $fileName);

        // Garante que as classes duplicadas antigas foram removidas do pacote consumidor.
        self::assertFalse(class_exists('GouveaTech\\DevToolsMcp\\Protocol\\McpServer'));
        self::assertFalse(class_exists('GouveaTech\\DevToolsMcp\\Protocol\\JsonRpcError'));
        self::assertFalse(class_exists('GouveaTech\\DevToolsMcp\\Transport\\StdioTransport'));
        self::assertFalse(class_exists('GouveaTech\\DevToolsMcp\\Tools\\ArgumentValidator'));
        self::assertFalse(interface_exists('GouveaTech\\DevToolsMcp\\Protocol\\ToolInterface'));
    }

    public function testFullSessionRunsThroughReusableStdioTransportAndServer(): void
    {
        $root = dirname(__DIR__, 2);
        $server = ServerFactory::createForProject($root);

        $input = fopen('php://temp', 'r+');
        $output = fopen('php://temp', 'r+');
        self::assertNotFalse($input);
        self::assertNotFalse($output);

        $messages = [
            '{"jsonrpc":"2.0","id":1,"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}',
            '{"jsonrpc":"2.0","method":"notifications/initialized"}',
            '{"jsonrpc":"2.0","id":3,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}',
            '{"jsonrpc":"2.0","id":4,"method":"ping"}',
            '{"jsonrpc":"2.0","id":5,"method":"tools/list"}',
            '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"project_info","arguments":{}}}',
            '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"list_routes","arguments":{"file":".env"}}}',
            '{malformed',
        ];
        foreach ($messages as $message) {
            fwrite($input, $message . "\n");
        }
        rewind($input);

        $exitCode = (new StdioTransport($input, $output))->run($server);
        self::assertSame(0, $exitCode);

        rewind($output);
        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) stream_get_contents($output))), static fn (string $line): bool => $line !== ''));
        fclose($input);
        fclose($output);

        self::assertCount(8, $lines);
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->errorCode($lines[0]));
        self::assertSame('2025-06-18', $this->resultValue($lines[1])['protocolVersion']);
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->errorCode($lines[2]));
        self::assertSame('{"jsonrpc":"2.0","id":4,"result":{}}', $lines[3]);

        /** @var list<array<string, mixed>> $tools */
        $tools = $this->resultValue($lines[4])['tools'];
        self::assertCount(5, $tools);
        foreach ($tools as $tool) {
            /** @var array<string, bool> $annotations */
            $annotations = $tool['annotations'];
            self::assertTrue($annotations['readOnlyHint']);
            self::assertFalse($annotations['destructiveHint']);
        }

        /** @var array<string, mixed> $info */
        $info = $this->resultValue($lines[5])['structuredContent'];
        self::assertSame('gouveatech/devtools-mcp', $info['name']);
        self::assertSame(JsonRpcError::INVALID_PARAMS, $this->errorCode($lines[6]));
        self::assertSame(JsonRpcError::PARSE_ERROR, $this->errorCode($lines[7]));
    }

    /**
     * @return array<string, mixed>
     */
    private function resultValue(string $json): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('result', $decoded);
        self::assertIsArray($decoded['result']);
        /** @var array<string, mixed> $result */
        $result = $decoded['result'];

        return $result;
    }

    private function errorCode(string $json): int
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $decoded);
        self::assertIsArray($decoded['error']);
        $code = $decoded['error']['code'] ?? null;
        self::assertIsInt($code);

        return $code;
    }
}
