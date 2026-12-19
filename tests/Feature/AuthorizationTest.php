<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Feature;

use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Jwt;
use Webrium\Mcp\Auth\JwtTokenValidator;
use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\McpServer;
use Webrium\Mcp\Tests\Support\Mcp;

#[CoversClass(McpServer::class)]
final class AuthorizationTest extends TestCase
{
    private const SECRET = 'a-very-long-test-secret-of-at-least-32-bytes';
    private const URL = 'https://example.com/mcp';

    private function server(?ScopePolicy $policy = null): McpServer
    {
        return McpServer::create('Secure')
            ->discover(dirname(__DIR__) . '/Fixtures', ['Tools'])
            ->withAuthorization(
                JwtTokenValidator::fromSecret(self::SECRET),
                self::URL,
                scopes: ['bots:read', 'bots:write'],
                scopePolicy: $policy,
            );
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, string>
     */
    private function bearer(array $claims = ['sub' => 'user-7', 'scope' => 'bots:read']): array
    {
        return ['Authorization' => 'Bearer ' . (new Jwt(self::SECRET))->generateToken($claims, 600)];
    }

    public function testRequestWithoutTokenIsChallenged(): void
    {
        $response = $this->server()->handle(Mcp::post(Mcp::initializeMessage(), url: self::URL));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString(
            'resource_metadata="https://example.com/.well-known/oauth-protected-resource/mcp"',
            $response->getHeaderLine('WWW-Authenticate'),
        );
    }

    public function testInvalidTokenIsRejected(): void
    {
        $response = $this->server()->handle(Mcp::post(
            Mcp::initializeMessage(),
            ['Authorization' => 'Bearer not.a.token'],
            self::URL,
        ));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('error="invalid_token"', $response->getHeaderLine('WWW-Authenticate'));
    }

    public function testValidTokenReachesHandlersWithItsClaims(): void
    {
        $server = $this->server();
        $headers = $this->bearer();
        Mcp::initialize($server, $headers, self::URL);

        $call = Mcp::json($server->handle(Mcp::post(
            Mcp::request('tools/call', ['name' => 'whoami', 'arguments' => new \stdClass()]),
            $headers + Mcp::sessionHeaders(''),
            self::URL,
        )));

        $this->assertSame('user-7 [bots:read]', $call['result']['content'][0]['text']);
    }

    public function testMetadataDocumentIsServedWithoutToken(): void
    {
        $request = new ServerRequest(
            'GET',
            'https://example.com/.well-known/oauth-protected-resource/mcp',
            ['Host' => 'example.com'],
        );
        $response = $this->server()->handle($request);
        $metadata = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::URL, $metadata['resource']);
        $this->assertSame(['https://example.com'], $metadata['authorization_servers']);
        $this->assertSame(['bots:read', 'bots:write'], $metadata['scopes_supported']);
    }

    public function testScopePolicyRejectsTokenWithoutRequiredScope(): void
    {
        $server = $this->server(new ScopePolicy(tools: ['greet' => ['bots:write']]));
        $headers = $this->bearer();
        Mcp::initialize($server, $headers, self::URL);

        $response = $server->handle(Mcp::post(
            Mcp::request('tools/call', ['name' => 'greet', 'arguments' => ['name' => 'x']]),
            $headers + Mcp::sessionHeaders(''),
            self::URL,
        ));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('insufficient_scope', $response->getHeaderLine('WWW-Authenticate'));
    }

    public function testResourceHostIsAllowedAndReported(): void
    {
        $server = $this->server();

        $this->assertTrue($server->requiresAuthorization());
        $this->assertContains('example.com', $server->getAllowedHosts());
        $this->assertSame('/.well-known/oauth-protected-resource/mcp', $server->getResourceMetadata()?->getMetadataPath());
    }

    public function testRelativeResourceUrlIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('Secure')->withAuthorization(JwtTokenValidator::fromSecret(self::SECRET), '/mcp');
    }

    public function testInsecureResourceUrlIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('Secure')->withAuthorization(JwtTokenValidator::fromSecret(self::SECRET), 'http://example.com/mcp');
    }
}
