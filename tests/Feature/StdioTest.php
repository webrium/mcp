<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Feature;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\McpServer;
use Webrium\Mcp\Tests\Support\Mcp;

#[CoversClass(McpServer::class)]
final class StdioTest extends TestCase
{
    public function testServerAnswersOverStdio(): void
    {
        // The transport closes both streams when it finishes, so use files
        // that can be read back afterwards.
        $inputFile = (string) tempnam(sys_get_temp_dir(), 'mcp-in');
        $outputFile = (string) tempnam(sys_get_temp_dir(), 'mcp-out');

        $lines = array_map(static fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR), [
            Mcp::initializeMessage(),
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            Mcp::request('tools/call', ['name' => 'add', 'arguments' => ['a' => 20, 'b' => 22]]),
        ]);
        file_put_contents($inputFile, implode("\n", $lines) . "\n");

        $input = fopen($inputFile, 'rb');
        $output = fopen($outputFile, 'wb');
        $this->assertIsResource($input);
        $this->assertIsResource($output);

        $exitCode = McpServer::create('Stdio')
            ->tool(fn (int $a, int $b): int => $a + $b, 'add', 'Add two integers')
            ->serveStdio($input, $output);

        $written = (string) file_get_contents($outputFile);
        unlink($inputFile);
        unlink($outputFile);

        $responses = array_map(
            static fn (string $line): array => json_decode($line, true),
            array_values(array_filter(explode("\n", $written))),
        );
        $byId = array_column($responses, null, 'id');

        $this->assertSame(0, $exitCode);
        $this->assertSame('Stdio', $byId[1]['result']['serverInfo']['name']);
        $this->assertSame('42', $byId[2]['result']['content'][0]['text']);
    }
}
