<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Auth\JwtTokenValidator;
use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\Http\ResponseEmitter;
use Webrium\Mcp\McpRoute;
use Webrium\Mcp\McpServer;
use Webrium\Route;

#[CoversClass(McpRoute::class)]
#[BackupGlobals(true)]
final class McpRouteTest extends TestCase
{
    protected function setUp(): void
    {
        $this->setRoutes([]);
    }

    protected function tearDown(): void
    {
        $this->setRoutes([]);
    }

    /**
     * @param list<array<string, mixed>> $routes
     */
    private function setRoutes(array $routes): void
    {
        (new \ReflectionProperty(Route::class, 'routes'))->setValue(null, $routes);
    }

    /**
     * @return list<array{string, string}> Method and URL of every registered route
     */
    private function routes(): array
    {
        /** @var list<array{method: string, url: string}> $routes */
        $routes = (new \ReflectionProperty(Route::class, 'routes'))->getValue();

        return array_map(static fn (array $route): array => [$route['method'], $route['url']], $routes);
    }

    private function securedServer(): McpServer
    {
        return McpServer::create('Secure')->withAuthorization(
            JwtTokenValidator::fromSecret('a-very-long-test-secret-of-at-least-32-bytes'),
            'https://example.com/mcp',
        );
    }

    public function testPublicServerRegistersOnlyTheEndpoint(): void
    {
        McpRoute::register('mcp/', McpServer::create('Public'));

        $this->assertSame([['ANY', '/mcp']], $this->routes());
    }

    public function testSecuredServerAlsoRegistersTheMetadataRoute(): void
    {
        McpRoute::register('/mcp', $this->securedServer());

        $this->assertSame([
            ['ANY', '/mcp'],
            ['GET', '/.well-known/oauth-protected-resource/mcp'],
        ], $this->routes());
    }

    public function testFactoryRegistersTheMetadataRouteUnlessDisabled(): void
    {
        McpRoute::register('/mcp', fn (): McpServer => McpServer::create('Lazy'));
        McpRoute::register('/other', fn (): McpServer => McpServer::create('Lazy'), withMetadata: false);

        $this->assertSame([
            ['ANY', '/mcp'],
            ['GET', '/.well-known/oauth-protected-resource/mcp'],
            ['ANY', '/other'],
        ], $this->routes());
    }

    public function testMetadataPath(): void
    {
        $this->assertSame('/.well-known/oauth-protected-resource/mcp', McpRoute::metadataPath('mcp'));
        $this->assertSame('/.well-known/oauth-protected-resource/api/mcp', McpRoute::metadataPath('/api/mcp/'));
        $this->assertSame('/.well-known/oauth-protected-resource', McpRoute::metadataPath('/'));
    }

    public function testRouteParametersAreRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpRoute::register('/mcp/{id}', McpServer::create('Public'));
    }

    public function testFactoryMustReturnAServer(): void
    {
        $this->expectException(ConfigurationException::class);

        McpRoute::resolve(fn (): string => 'nope');
    }

    public function testHandlerServesTheCurrentRequest(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/.well-known/oauth-protected-resource/mcp',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTP_HOST' => 'example.com',
            'HTTPS' => 'on',
        ];
        $status = null;
        $emitter = new ResponseEmitter(
            static function (string $line, bool $replace, int $code) use (&$status): void {
                $status = $code;
            },
            closeOutputBuffers: false,
        );
        $built = 0;
        $handler = McpRoute::handler(function () use (&$built): McpServer {
            ++$built;

            return $this->securedServer();
        }, terminate: false, emitter: $emitter);

        ob_start();
        $handler();
        $output = (string) ob_get_clean();

        $this->assertSame(1, $built);
        $this->assertSame(200, $status);
        $this->assertSame('https://example.com/mcp', json_decode($output, true)['resource'] ?? null);
    }
}
