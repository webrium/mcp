<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Feature;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\McpServer;
use Webrium\Mcp\Tests\Support\Mcp;

#[CoversClass(McpServer::class)]
final class HttpServerTest extends TestCase
{
    private string $sessionDir;

    protected function setUp(): void
    {
        $this->sessionDir = Mcp::tempDir('webrium-mcp-sessions');
    }

    protected function tearDown(): void
    {
        Mcp::removeDir($this->sessionDir);
    }

    private function server(): McpServer
    {
        return McpServer::create('Test Server', '1.2.3')
            ->title('Test Server Title')
            ->description('A server used in tests.')
            ->instructions('Use the add tool to add numbers.')
            ->tool(fn (int $a, int $b): int => $a + $b, 'add', 'Add two integers');
    }

    public function testInitializeReportsServerIdentity(): void
    {
        $response = $this->server()->handle(Mcp::post(Mcp::initializeMessage()));
        $message = Mcp::json($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Test Server', $message['result']['serverInfo']['name']);
        $this->assertSame('1.2.3', $message['result']['serverInfo']['version']);
        $this->assertSame('Test Server Title', $message['result']['serverInfo']['title']);
        $this->assertSame('A server used in tests.', $message['result']['serverInfo']['description']);
        $this->assertSame('Use the add tool to add numbers.', $message['result']['instructions']);
        $this->assertArrayHasKey('tools', $message['result']['capabilities']);
    }

    public function testWithoutSessionsNoSessionIdIsIssued(): void
    {
        $response = $this->server()->handle(Mcp::post(Mcp::initializeMessage()));

        $this->assertFalse($response->hasHeader('Mcp-Session-Id'));
    }

    public function testToolsCanBeListedAndCalledWithoutSessions(): void
    {
        $server = $this->server();
        Mcp::initialize($server);

        $list = Mcp::json($server->handle(Mcp::post(Mcp::request('tools/list'), Mcp::sessionHeaders(''))));
        $this->assertSame(['add'], array_column($list['result']['tools'], 'name'));
        $this->assertSame('Add two integers', $list['result']['tools'][0]['description']);

        $call = Mcp::json($server->handle(Mcp::post(
            Mcp::request('tools/call', ['name' => 'add', 'arguments' => ['a' => 2, 'b' => 40]], 3),
            Mcp::sessionHeaders(''),
        )));

        $this->assertFalse($call['result']['isError']);
        $this->assertSame('42', $call['result']['content'][0]['text']);
    }

    public function testSessionsIssueAnIdThatLaterRequestsUse(): void
    {
        $server = $this->server()->withSessions($this->sessionDir);
        $sessionId = Mcp::initialize($server);

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $sessionId);
        $this->assertTrue($server->hasSessions());

        $call = Mcp::json($server->handle(Mcp::post(
            Mcp::request('tools/call', ['name' => 'add', 'arguments' => ['a' => 1, 'b' => 1]]),
            Mcp::sessionHeaders($sessionId),
        )));

        $this->assertSame('2', $call['result']['content'][0]['text']);
    }

    public function testDeleteEndsTheSession(): void
    {
        $server = $this->server()->withSessions($this->sessionDir);
        $sessionId = Mcp::initialize($server);

        $delete = $server->handle(
            Mcp::post([], Mcp::sessionHeaders($sessionId))->withMethod('DELETE'),
        );
        $this->assertLessThan(300, $delete->getStatusCode());

        $after = $server->handle(Mcp::post(Mcp::request('tools/list'), Mcp::sessionHeaders($sessionId)));
        $this->assertSame(404, $after->getStatusCode());
    }

    public function testDiscoveryRegistersAttributeTools(): void
    {
        $server = McpServer::create('Discovery')->discover(dirname(__DIR__) . '/Fixtures', ['Tools']);
        Mcp::initialize($server);

        $list = Mcp::json($server->handle(Mcp::post(Mcp::request('tools/list'), Mcp::sessionHeaders(''))));
        $names = array_column($list['result']['tools'], 'name');
        sort($names);

        $this->assertSame(['greet', 'whoami'], $names);

        $call = Mcp::json($server->handle(Mcp::post(
            Mcp::request('tools/call', ['name' => 'greet', 'arguments' => ['name' => 'Webrium']]),
            Mcp::sessionHeaders(''),
        )));
        $this->assertSame('Hello, Webrium!', $call['result']['content'][0]['text']);
    }

    public function testUnknownHostIsRejected(): void
    {
        $response = $this->server()->handle(Mcp::post(Mcp::initializeMessage(), url: 'https://example.com/mcp'));

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testAllowedHostIsAccepted(): void
    {
        $server = $this->server()->allowHosts('Example.com');
        $response = $server->handle(Mcp::post(Mcp::initializeMessage(), url: 'https://example.com/mcp'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertContains('example.com', $server->getAllowedHosts());
        $this->assertContains('localhost', $server->getAllowedHosts());
    }

    public function testForeignOriginIsRejectedAndAllowedOriginGetsCorsHeaders(): void
    {
        $rejected = $this->server()->handle(Mcp::post(Mcp::initializeMessage(), ['Origin' => 'https://evil.test']));
        $this->assertSame(403, $rejected->getStatusCode());

        $server = $this->server()->allowOrigins('https://app.test/');
        $allowed = $server->handle(Mcp::post(Mcp::initializeMessage(), ['Origin' => 'https://app.test']));

        $this->assertSame(200, $allowed->getStatusCode());
        $this->assertSame('https://app.test', $allowed->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame(['https://app.test'], $server->getAllowedOrigins());
    }

    public function testOversizedBodyIsRejected(): void
    {
        $server = $this->server()->maxBodySize(64);
        $message = Mcp::request('tools/call', ['name' => 'add', 'arguments' => ['a' => 1, 'b' => 2, 'pad' => str_repeat('x', 200)]]);

        $this->assertSame(413, $server->handle(Mcp::post($message))->getStatusCode());
    }

    public function testResourcesAndPromptsAreServed(): void
    {
        $server = McpServer::create('Resources')
            ->resource(fn (): string => 'pong', 'app://ping', 'ping', 'Answers pong', 'text/plain')
            ->prompt(fn (string $topic): array => [['role' => 'user', 'content' => 'Explain ' . $topic]], 'explain', 'Explain a topic');
        Mcp::initialize($server);

        $read = Mcp::json($server->handle(Mcp::post(Mcp::request('resources/read', ['uri' => 'app://ping']), Mcp::sessionHeaders(''))));
        $this->assertSame('pong', $read['result']['contents'][0]['text']);

        $prompt = Mcp::json($server->handle(Mcp::post(
            Mcp::request('prompts/get', ['name' => 'explain', 'arguments' => ['topic' => 'MCP']]),
            Mcp::sessionHeaders(''),
        )));
        $this->assertSame('Explain MCP', $prompt['result']['messages'][0]['content']['text']);
    }

    public function testConfigureExposesTheSdkBuilder(): void
    {
        $server = $this->server()->configure(static function (\Mcp\Server\Builder $builder): void {
            $builder->addTool(fn (): string => 'raw', 'raw', description: 'Registered on the builder');
        });
        Mcp::initialize($server);

        $list = Mcp::json($server->handle(Mcp::post(Mcp::request('tools/list'), Mcp::sessionHeaders(''))));
        $this->assertContains('raw', array_column($list['result']['tools'], 'name'));
    }
}
