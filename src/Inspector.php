<?php

declare(strict_types=1);

namespace Webrium\Mcp;

use Mcp\Schema\Enum\ProtocolVersion;
use Webrium\Mcp\Transport\CapturingTransport;

/**
 * Lists what an MCP server offers by talking to it in-process, without HTTP
 * or authorization. Used by the mcp:list command and handy in tests.
 */
final class Inspector
{
    /**
     * Upper bound on pages fetched per list, guarding against a cursor loop.
     */
    private const MAX_PAGES = 100;

    public function __construct(private readonly McpServer $server)
    {
    }

    /**
     * The server's identity and capabilities as reported on initialization.
     *
     * @return array<string, mixed>
     */
    public function initialize(): array
    {
        $responses = $this->exchange([]);

        return $responses[1]['result'] ?? [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function tools(): array
    {
        return $this->list('tools/list', 'tools');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function resources(): array
    {
        return $this->list('resources/list', 'resources');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function resourceTemplates(): array
    {
        return $this->list('resources/templates/list', 'resourceTemplates');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function prompts(): array
    {
        return $this->list('prompts/list', 'prompts');
    }

    /**
     * Call a tool and return the raw MCP result (content, structuredContent, isError).
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     *
     * @throws \RuntimeException If the server answers with a protocol error
     */
    public function callTool(string $name, array $arguments = []): array
    {
        $responses = $this->exchange([
            ['id' => 2, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $arguments]],
        ]);

        return $this->resultOf($responses, 2);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function list(string $method, string $key): array
    {
        $items = [];
        $cursor = null;

        for ($page = 0; $page < self::MAX_PAGES; ++$page) {
            $params = $cursor === null ? new \stdClass() : ['cursor' => $cursor];
            $result = $this->resultOf($this->exchange([['id' => 2, 'method' => $method, 'params' => $params]]), 2);

            foreach ($result[$key] ?? [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $cursor = $result['nextCursor'] ?? null;

            if (!is_string($cursor) || $cursor === '') {
                break;
            }
        }

        return $items;
    }

    /**
     * Run an initialized session with the given requests and return the
     * decoded responses keyed by request id.
     *
     * @param list<array{id: int, method: string, params?: mixed}> $requests
     * @return array<int, array<string, mixed>>
     */
    private function exchange(array $requests): array
    {
        $messages = [
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => ProtocolVersion::V2025_11_25->value,
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'webrium-mcp-inspector', 'version' => '1.0.0'],
                ],
            ],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ];

        foreach ($requests as $request) {
            $messages[] = ['jsonrpc' => '2.0'] + $request;
        }

        $transport = new CapturingTransport(array_map(
            static fn (array $message): string => json_encode($message, JSON_THROW_ON_ERROR),
            $messages,
        ));

        $this->server->server()->run($transport);

        $responses = [];

        foreach ($transport->getSentMessages() as $raw) {
            $decoded = json_decode($raw, true);

            if (is_array($decoded) && isset($decoded['id']) && is_int($decoded['id'])) {
                $responses[$decoded['id']] = $decoded;
            }
        }

        return $responses;
    }

    /**
     * @param array<int, array<string, mixed>> $responses
     * @return array<string, mixed>
     */
    private function resultOf(array $responses, int $id): array
    {
        $response = $responses[$id] ?? null;

        if ($response === null) {
            throw new \RuntimeException('The MCP server did not answer the request.');
        }

        if (isset($response['error']) && is_array($response['error'])) {
            throw new \RuntimeException(sprintf(
                'The MCP server answered with error %s: %s',
                (string) ($response['error']['code'] ?? '?'),
                (string) ($response['error']['message'] ?? 'unknown error'),
            ));
        }

        $result = $response['result'] ?? [];

        return is_array($result) ? $result : [];
    }
}
