<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tests\Protocol;

use GouveaTech\DevToolsMcp\Protocol\JsonRpcError;
use GouveaTech\DevToolsMcp\Protocol\McpServer;
use GouveaTech\DevToolsMcp\Protocol\ToolInputException;
use GouveaTech\DevToolsMcp\Protocol\ToolInterface;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    public function testInitializeNegotiatesSupportedVersionAndMarksServerInitialized(): void
    {
        $server = new McpServer();
        self::assertFalse($server->isInitialized());

        $response = $this->decode($server->handleRawLine((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ])));

        self::assertTrue($server->isInitialized());
        $result = $this->arrayValue($response, 'result');
        self::assertSame('2025-06-18', $result['protocolVersion']);
        self::assertSame(McpServer::SERVER_NAME, $this->arrayValue($result, 'serverInfo')['name']);
    }

    public function testInitializeFallsBackToDefaultVersionWhenUnsupported(): void
    {
        $server = new McpServer();
        $response = $this->decode($server->handleRawLine((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 'init-1',
            'method' => 'initialize',
            'params' => ['protocolVersion' => '1999-01-01'],
        ])));

        $result = $this->arrayValue($response, 'result');
        self::assertSame(McpServer::DEFAULT_PROTOCOL_VERSION, $result['protocolVersion']);
    }

    public function testNotificationReturnsNullAndCannotInitializeBeforeHandshake(): void
    {
        $server = new McpServer();
        $raw = $server->handleRawLine('{"jsonrpc":"2.0","method":"notifications/initialized"}');

        self::assertNull($raw);
        self::assertFalse($server->isInitialized());

        $cancelled = $server->handleRawLine('{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":99}}');
        self::assertNull($cancelled);

        $listError = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($listError, 'error')['code']);
    }

    public function testDuplicateInitializeAndInvalidProtocolVersionReturnErrors(): void
    {
        $server = new McpServer();

        $invalidProto = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":123}}'));
        self::assertSame(JsonRpcError::INVALID_PARAMS, $this->arrayValue($invalidProto, 'error')['code']);
        self::assertFalse($server->isInitialized());

        $ok = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":2,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}'));
        self::assertSame('2025-03-26', $this->arrayValue($ok, 'result')['protocolVersion']);

        $dup = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":3,"method":"initialize","params":{"protocolVersion":"2025-03-26"}}'));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($dup, 'error')['code']);

        $badCursor = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":4,"method":"tools/list","params":{"cursor":42}}'));
        self::assertSame(JsonRpcError::INVALID_PARAMS, $this->arrayValue($badCursor, 'error')['code']);
    }

    public function testInternalToolFailureDoesNotExposeSensitiveExceptionMessage(): void
    {
        $tool = new class () implements ToolInterface {
            public function name(): string
            {
                return 'leaky';
            }

            public function description(): string
            {
                return 'Simula erro interno';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'additionalProperties' => false];
            }

            public function execute(array $arguments): array
            {
                throw new \RuntimeException('DB_PASSWORD=super-secret em /srv/private/.env');
            }
        };

        $server = new McpServer([$tool]);
        $server->handleRawLine('{"jsonrpc":"2.0","id":1,"method":"initialize"}');

        $raw = $server->handleRawLine('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"leaky","arguments":{}}}');
        $decoded = $this->decode($raw);
        $error = $this->arrayValue($decoded, 'error');

        self::assertSame(JsonRpcError::INTERNAL_ERROR, $error['code']);
        self::assertStringNotContainsString('super-secret', (string) $raw);
        self::assertStringNotContainsString('/srv/private', (string) $raw);
    }

    public function testToolsListAndCallRequireInitialization(): void
    {
        $server = new McpServer();

        $listError = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($listError, 'error')['code']);

        $callError = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"echo"}}'));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($callError, 'error')['code']);
    }

    public function testPingReturnsEmptyObjectAndUnknownMethodReturnsMethodNotFound(): void
    {
        $server = new McpServer();

        $pingRaw = $server->handleRawLine('{"jsonrpc":"2.0","id":1,"method":"ping"}');
        self::assertSame('{"jsonrpc":"2.0","id":1,"result":{}}', $pingRaw);

        $unknown = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":2,"method":"files/write"}'));
        self::assertSame(JsonRpcError::METHOD_NOT_FOUND, $this->arrayValue($unknown, 'error')['code']);
    }

    public function testInvalidJsonOversizedPayloadAndInvalidRequestReturnProtocolErrors(): void
    {
        $server = new McpServer();

        $parseError = $this->decode($server->handleRawLine('{invalid json'));
        self::assertSame(JsonRpcError::PARSE_ERROR, $this->arrayValue($parseError, 'error')['code']);

        $listPayload = $server->handleRawLine('[1,2,3]');
        $invalidRequest = $this->decode($listPayload);
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($invalidRequest, 'error')['code']);

        $wrongVersion = $this->decode($server->handleRawLine('{"jsonrpc":"1.0","id":1,"method":"ping"}'));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($wrongVersion, 'error')['code']);

        $oversized = $this->decode($server->handleRawLine(str_repeat('a', McpServer::MAX_MESSAGE_BYTES + 1)));
        self::assertSame(JsonRpcError::INVALID_REQUEST, $this->arrayValue($oversized, 'error')['code']);
    }

    public function testToolsCallReturnsReadOnlyAnnotationsAndHandlesValidationErrors(): void
    {
        $tool = new class () implements ToolInterface {
            public function name(): string
            {
                return 'sample';
            }

            public function description(): string
            {
                return 'Ferramenta de teste';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'additionalProperties' => false];
            }

            public function execute(array $arguments): array
            {
                if (($arguments['fail'] ?? false) === true) {
                    throw new ToolInputException('Parâmetro inválido de teste.');
                }

                return ['ok' => true];
            }
        };

        $server = new McpServer([$tool]);
        $server->handleRawLine('{"jsonrpc":"2.0","id":1,"method":"initialize"}');

        $list = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":2,"method":"tools/list"}'));
        /** @var list<array<string, mixed>> $tools */
        $tools = $this->arrayValue($list, 'result')['tools'];
        self::assertCount(1, $tools);
        $annotations = $this->arrayValue($tools[0], 'annotations');
        self::assertTrue($annotations['readOnlyHint']);
        self::assertFalse($annotations['destructiveHint']);

        $ok = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"sample","arguments":{}}}'));
        $result = $this->arrayValue($ok, 'result');
        self::assertFalse($result['isError']);
        self::assertSame(['ok' => true], $result['structuredContent']);

        $badArgs = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"sample","arguments":{"fail":true}}}'));
        self::assertSame(JsonRpcError::INVALID_PARAMS, $this->arrayValue($badArgs, 'error')['code']);

        $unknownTool = $this->decode($server->handleRawLine('{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"delete_file"}}'));
        self::assertSame(JsonRpcError::INVALID_PARAMS, $this->arrayValue($unknownTool, 'error')['code']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(?string $json): array
    {
        self::assertNotNull($json);
        $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function arrayValue(array $data, string $key): array
    {
        self::assertArrayHasKey($key, $data);
        self::assertIsArray($data[$key]);
        /** @var array<string, mixed> $value */
        $value = $data[$key];
        return $value;
    }
}
