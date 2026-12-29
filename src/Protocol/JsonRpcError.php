<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Protocol;

/** Códigos e formatação de erros JSON-RPC 2.0 usados pelo servidor MCP. */
final class JsonRpcError
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    /**
     * @return array{jsonrpc: '2.0', id: int|string|null, error: array<string, mixed>}
     */
    public static function toArray(int|string|null $id, int $code, string $message, mixed $data = null): array
    {
        $error = [
            'code' => $code,
            'message' => $message,
        ];
        if ($data !== null) {
            $error['data'] = $data;
        }

        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $error,
        ];
    }
}
