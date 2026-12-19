<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\Exception\McpExceptionInterface;
use Webrium\Mcp\McpServer;

#[CoversClass(McpServer::class)]
final class McpServerTest extends TestCase
{
    public function testIdentity(): void
    {
        $server = McpServer::create('App', '3.0.0');

        $this->assertSame('App', $server->getName());
        $this->assertSame('3.0.0', $server->getVersion());
        $this->assertFalse($server->hasSessions());
        $this->assertFalse($server->requiresAuthorization());
        $this->assertNull($server->getResourceMetadata());
        $this->assertSame(McpServer::DEFAULT_HOSTS, $server->getAllowedHosts());
    }

    public function testEmptyNameIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create(' ');
    }

    public function testEmptyVersionIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('App', '');
    }

    public function testMissingDiscoveryDirectoryIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('App')->discover('/path/that/does/not/exist');
    }

    public function testEmptySessionDirectoryIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('App')->withSessions('');
    }

    public function testInvalidSessionTtlIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('App')->withSessions(sys_get_temp_dir(), 0);
    }

    public function testInvalidBodySizeIsRefused(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('App')->maxBodySize(0);
    }

    public function testConfigurationIsLockedOnceBuilt(): void
    {
        $server = McpServer::create('App');
        $this->assertSame($server->server(), $server->server());

        try {
            $server->tool(fn (): string => 'late', 'late');
            $this->fail('Configuring a built server must throw.');
        } catch (ConfigurationException $e) {
            $this->assertInstanceOf(McpExceptionInterface::class, $e);
        }
    }

    public function testHostsAndOriginsAreDeduplicated(): void
    {
        $server = McpServer::create('App')
            ->allowHosts('Example.com', 'example.com', ' ', 'localhost')
            ->allowOrigins('https://a.test/', 'https://a.test', '');

        $this->assertSame([...McpServer::DEFAULT_HOSTS, 'example.com'], $server->getAllowedHosts());
        $this->assertSame(['https://a.test'], $server->getAllowedOrigins());
    }

    public function testMiddlewareStackGrowsWithAuthorization(): void
    {
        $this->assertCount(2, McpServer::create('App')->middleware());
    }

    public function testLoggerReceivesServerActivity(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };

        (new \Webrium\Mcp\Inspector(McpServer::create('App')->withLogger($logger)))->initialize();

        $this->assertNotSame([], $logger->messages);
    }
}
