<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Support;

use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Webrium\Mcp\McpServer;

/**
 * Builds MCP JSON-RPC requests and reads responses in tests.
 */
final class Mcp
{
    public const PROTOCOL_VERSION = '2025-11-25';

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     */
    public static function post(array $message, array $headers = [], string $url = 'http://localhost/mcp'): ServerRequestInterface
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return new ServerRequest('POST', $url, $headers + [
            'Host' => $host,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], json_encode($message, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    public static function initializeMessage(int $id = 1): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    public static function request(string $method, ?array $params = null, int $id = 2): array
    {
        $message = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];

        if ($params !== null) {
            $message['params'] = $params;
        }

        return $message;
    }

    /**
     * Run the initialize handshake and return the session id (empty without sessions).
     *
     * @param array<string, string> $headers
     */
    public static function initialize(McpServer $server, array $headers = [], string $url = 'http://localhost/mcp'): string
    {
        $response = $server->handle(self::post(self::initializeMessage(), $headers, $url));
        $sessionId = $response->getHeaderLine('Mcp-Session-Id');

        $server->handle(self::post(
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            $headers + self::sessionHeaders($sessionId),
            $url,
        ));

        return $sessionId;
    }

    /**
     * @return array<string, string>
     */
    public static function sessionHeaders(string $sessionId): array
    {
        $headers = ['Mcp-Protocol-Version' => self::PROTOCOL_VERSION];

        if ($sessionId !== '') {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        return $headers;
    }

    /**
     * Decode a JSON or SSE response body into its JSON-RPC message.
     *
     * @return array<string, mixed>
     */
    public static function json(ResponseInterface $response): array
    {
        $body = $response->getBody();
        ob_start();
        $contents = (string) $body;
        $contents .= (string) ob_get_clean();

        if (str_contains($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            preg_match_all('/^data: (.*)$/m', $contents, $matches);
            $contents = (string) end($matches[1]);
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . '-' . bin2hex(random_bytes(6));
        mkdir($dir, 0775, true);

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }
}
