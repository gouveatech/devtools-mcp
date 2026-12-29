<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Tests\Transport;

use GouveaTech\DevToolsMcp\Protocol\McpServer;
use GouveaTech\DevToolsMcp\Transport\StdioTransport;
use PHPUnit\Framework\TestCase;

final class StdioTransportTest extends TestCase
{
    public function testProcessesLineDelimitedMessagesAndSkipsBlankLinesAndNotifications(): void
    {
        $input = fopen('php://temp', 'r+');
        $output = fopen('php://temp', 'r+');
        self::assertNotFalse($input);
        self::assertNotFalse($output);

        fwrite($input, "\n");
        fwrite($input, "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"initialize\"}\n");
        fwrite($input, "{\"jsonrpc\":\"2.0\",\"method\":\"notifications/initialized\"}\n");
        fwrite($input, "{\"jsonrpc\":\"2.0\",\"id\":2,\"method\":\"ping\"}\n");
        rewind($input);

        $transport = new StdioTransport($input, $output);
        $exitCode = $transport->run(new McpServer());
        self::assertSame(0, $exitCode);

        rewind($output);
        $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($output))));
        fclose($input);
        fclose($output);

        self::assertCount(2, $lines);
        self::assertStringContainsString('"id":1', $lines[0]);
        self::assertSame('{"jsonrpc":"2.0","id":2,"result":{}}', $lines[1]);
    }
}
