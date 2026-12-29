<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Protocol;

use JsonException;
use stdClass;
use Throwable;

/**
 * Servidor MCP (Model Context Protocol) mínimo baseado em JSON-RPC 2.0 sobre linhas UTF-8.
 * Na P1 expõe exclusivamente ferramentas de consulta (somente leitura).
 */
final class McpServer
{
    public const SERVER_NAME = 'gouveatech-devtools-mcp';
    public const SERVER_VERSION = '0.1.0';
    public const DEFAULT_PROTOCOL_VERSION = '2025-03-26';
    public const MAX_MESSAGE_BYTES = 262_144;

    /** @var list<string> */
    public const SUPPORTED_PROTOCOL_VERSIONS = [
        '2025-06-18',
        '2025-03-26',
        '2024-11-05',
    ];

    /** @var array<string, ToolInterface> */
    private array $tools = [];

    private bool $initialized = false;

    /**
     * @param iterable<ToolInterface> $tools
     */
    public function __construct(iterable $tools = [])
    {
        foreach ($tools as $tool) {
            $this->registerTool($tool);
        }
    }

    public function registerTool(ToolInterface $tool): void
    {
        $this->tools[$tool->name()] = $tool;
        ksort($this->tools);
    }

    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    /**
     * Processa uma mensagem JSON-RPC 2.0 bruta e retorna a resposta JSON ou null para notificações.
     */
    public function handleRawLine(string $line): ?string
    {
        $trimmed = trim($line);
        if ($trimmed === '') {
            return null;
        }
        if (strlen($trimmed) > self::MAX_MESSAGE_BYTES) {
            return $this->encode(
                JsonRpcError::toArray(null, JsonRpcError::INVALID_REQUEST, 'Mensagem excede o limite permitido.'),
            );
        }

        try {
            $decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->encode(
                JsonRpcError::toArray(null, JsonRpcError::PARSE_ERROR, 'JSON inválido.'),
            );
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            return $this->encode(
                JsonRpcError::toArray(null, JsonRpcError::INVALID_REQUEST, 'A requisição deve ser um objeto JSON-RPC 2.0.'),
            );
        }

        $response = $this->handleMessage($decoded);

        return $response === null ? null : $this->encode($response);
    }

    /**
     * @param array<mixed> $message
     * @return array<string, mixed>|null
     */
    public function handleMessage(array $message): ?array
    {
        $hasId = array_key_exists('id', $message);
        $rawId = $hasId ? $message['id'] : null;
        if ($hasId && !is_int($rawId) && !is_string($rawId) && $rawId !== null) {
            return JsonRpcError::toArray(null, JsonRpcError::INVALID_REQUEST, 'Campo "id" inválido.');
        }
        /** @var int|string|null $id */
        $id = $rawId;

        if (($message['jsonrpc'] ?? null) !== '2.0') {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_REQUEST, 'Versão JSON-RPC deve ser "2.0".');
        }

        $method = $message['method'] ?? null;
        if (!is_string($method) || $method === '') {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_REQUEST, 'Campo "method" ausente ou inválido.');
        }

        $params = $message['params'] ?? [];
        if (!is_array($params) || (count($params) > 0 && array_is_list($params))) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, 'Campo "params" deve ser um objeto JSON.');
        }
        /** @var array<string, mixed> $typedParams */
        $typedParams = $params;

        // Notificações (sem campo id) não devem produzir resposta JSON-RPC.
        if (!$hasId) {
            $this->handleNotification($method);

            return null;
        }

        return match ($method) {
            'initialize' => $this->handleInitialize($id, $typedParams),
            'ping' => $this->success($id, new stdClass()),
            'tools/list' => $this->handleToolsList($id, $typedParams),
            'tools/call' => $this->handleToolsCall($id, $typedParams),
            default => JsonRpcError::toArray($id, JsonRpcError::METHOD_NOT_FOUND, sprintf('Método não suportado: %s', $method)),
        };
    }

    private function handleNotification(string $method): void
    {
        // Notificações fora de ordem não devem inicializar o servidor sem um "initialize" prévio.
        if ($method === 'notifications/initialized' && $this->initialized) {
            $this->initialized = true;
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleInitialize(int|string|null $id, array $params): array
    {
        if ($this->initialized) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_REQUEST, 'Servidor já inicializado.');
        }

        $negotiatedVersion = self::DEFAULT_PROTOCOL_VERSION;
        if (array_key_exists('protocolVersion', $params)) {
            $requestedVersion = $params['protocolVersion'];
            if (!is_string($requestedVersion) || trim($requestedVersion) === '') {
                return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, 'Campo "params.protocolVersion" deve ser string não vazia.');
            }
            if (in_array($requestedVersion, self::SUPPORTED_PROTOCOL_VERSIONS, true)) {
                $negotiatedVersion = $requestedVersion;
            }
        }

        $this->initialized = true;

        return $this->success($id, [
            'protocolVersion' => $negotiatedVersion,
            'capabilities' => [
                'tools' => [
                    'listChanged' => false,
                ],
            ],
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
            'instructions' => 'Servidor MCP somente leitura da GouveaTech (P1). Operações de escrita, mutação ou execução de comandos estão desabilitadas.',
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolsList(int|string|null $id, array $params): array
    {
        if (!$this->initialized) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_REQUEST, 'Servidor não inicializado. Chame "initialize" primeiro.');
        }

        if (array_key_exists('cursor', $params) && $params['cursor'] !== null && !is_string($params['cursor'])) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, 'Campo "params.cursor" deve ser string.');
        }

        $items = [];
        foreach ($this->tools as $tool) {
            $items[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'inputSchema' => $tool->inputSchema(),
                'annotations' => [
                    'readOnlyHint' => true,
                    'destructiveHint' => false,
                    'idempotentHint' => true,
                    'openWorldHint' => false,
                ],
            ];
        }

        return $this->success($id, ['tools' => $items]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function handleToolsCall(int|string|null $id, array $params): array
    {
        if (!$this->initialized) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_REQUEST, 'Servidor não inicializado. Chame "initialize" primeiro.');
        }

        $toolName = $params['name'] ?? null;
        if (!is_string($toolName) || $toolName === '') {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, 'Campo "params.name" é obrigatório e deve ser string.');
        }

        if (!isset($this->tools[$toolName])) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, sprintf('Ferramenta desconhecida: %s', $toolName));
        }

        $rawArguments = $params['arguments'] ?? [];
        if (!is_array($rawArguments) || (count($rawArguments) > 0 && array_is_list($rawArguments))) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, 'Campo "params.arguments" deve ser um objeto JSON.');
        }
        /** @var array<string, mixed> $arguments */
        $arguments = $rawArguments;

        try {
            $result = $this->tools[$toolName]->execute($arguments);
        } catch (ToolInputException $exception) {
            return JsonRpcError::toArray($id, JsonRpcError::INVALID_PARAMS, $exception->getMessage());
        } catch (Throwable) {
            // Não expõe detalhes internos, caminhos ou segredos presentes em exceções inesperadas.
            return JsonRpcError::toArray($id, JsonRpcError::INTERNAL_ERROR, 'Erro interno ao executar a ferramenta.');
        }

        $textPayload = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if ($textPayload === false) {
            return JsonRpcError::toArray($id, JsonRpcError::INTERNAL_ERROR, 'Falha ao serializar o resultado da ferramenta.');
        }

        return $this->success($id, [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $textPayload,
                ],
            ],
            'structuredContent' => $result,
            'isError' => false,
        ]);
    }

    /**
     * @return array{jsonrpc: '2.0', id: int|string|null, result: mixed}
     */
    private function success(int|string|null $id, mixed $result): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
