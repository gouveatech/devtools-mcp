<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Transport;

use GouveaTech\DevToolsMcp\Protocol\McpServer;
use InvalidArgumentException;

/**
 * Transporte local stdio (uma mensagem JSON-RPC por linha em UTF-8).
 * Garante que apenas respostas do protocolo sejam escritas no stream de saída.
 */
final class StdioTransport
{
    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    /** @var resource|null */
    private $error;

    /**
     * @param resource $input
     * @param resource $output
     * @param resource|null $error
     */
    public function __construct($input, $output, $error = null)
    {
        if (!is_resource($input) || !is_resource($output) || ($error !== null && !is_resource($error))) {
            throw new InvalidArgumentException('Os streams de transporte devem ser recursos válidos.');
        }
        $this->input = $input;
        $this->output = $output;
        $this->error = $error;
    }

    public function run(McpServer $server): int
    {
        while (!feof($this->input)) {
            $line = fgets($this->input);
            if ($line === false) {
                break;
            }
            $response = $server->handleRawLine($line);
            if ($response === null) {
                continue;
            }
            $written = fwrite($this->output, $response . "\n");
            if ($written === false) {
                $this->writeError('Falha ao gravar resposta MCP no stdout.');

                return 1;
            }
            fflush($this->output);
        }

        return 0;
    }

    private function writeError(string $message): void
    {
        if ($this->error !== null) {
            fwrite($this->error, $message . "\n");
            fflush($this->error);
        }
    }
}
