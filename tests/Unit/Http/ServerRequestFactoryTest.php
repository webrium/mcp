<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Http\ServerRequestFactory;

#[CoversClass(ServerRequestFactory::class)]
final class ServerRequestFactoryTest extends TestCase
{
    /**
     * @param array<string, string> $extra
     * @return array<string, mixed>
     */
    private function server(array $extra = []): array
    {
        return $extra + [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/mcp?debug=1',
            'QUERY_STRING' => 'debug=1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTP_HOST' => 'example.com',
            'HTTPS' => 'on',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_SESSION_ID' => 'abc',
        ];
    }

    public function testRequestIsBuiltFromServerVariables(): void
    {
        $request = ServerRequestFactory::fromGlobals($this->server(), '{"jsonrpc":"2.0"}');

        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://example.com/mcp?debug=1', (string) $request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertSame('abc', $request->getHeaderLine('Mcp-Session-Id'));
        $this->assertSame('{"jsonrpc":"2.0"}', (string) $request->getBody());
    }

    public function testHostHeaderIsNotDuplicated(): void
    {
        $request = ServerRequestFactory::fromGlobals($this->server(), '');

        $this->assertSame(['example.com'], $request->getHeader('Host'));
    }

    public function testAuthorizationIsRestoredFromRedirectVariable(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            $this->server(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer token-1']),
            '',
        );

        $this->assertSame('Bearer token-1', $request->getHeaderLine('Authorization'));
    }

    public function testAuthorizationHeaderIsKeptWhenPresent(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            $this->server(['HTTP_AUTHORIZATION' => 'Bearer direct', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer other']),
            '',
        );

        $this->assertSame('Bearer direct', $request->getHeaderLine('Authorization'));
    }

    public function testHeadersAreNormalized(): void
    {
        $headers = ServerRequestFactory::headersFrom([
            'HTTP_X_CUSTOM_VALUE' => 'a',
            'CONTENT_LENGTH' => '10',
            'SERVER_NAME' => 'ignored',
            'HTTP_ARRAY' => ['ignored'],
        ]);

        $this->assertSame(['X-Custom-Value' => 'a', 'Content-Length' => '10'], $headers);
    }
}
