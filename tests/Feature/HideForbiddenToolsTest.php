<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Feature;

use Mcp\Server\Builder;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Auth\CallbackTokenValidator;
use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\Handler\AllowedToolsHandler;
use Webrium\Mcp\Inspector;
use Webrium\Mcp\McpServer;
use Webrium\Mcp\Tests\Support\Mcp;

#[CoversClass(AllowedToolsHandler::class)]
#[CoversClass(McpServer::class)]
final class HideForbiddenToolsTest extends TestCase
{
    private const URL = 'https://example.com/mcp';

    private const SCOPES = [
        'reader' => 'pages.read',
        'writer' => 'pages.read pages.write',
        'admin' => 'pages.admin',
        'nobody' => '',
    ];

    private static function policy(): ScopePolicy
    {
        return new ScopePolicy(
            tools: ['page_list' => ['pages.read'], 'page_update' => ['pages.read', 'pages.write']],
            implies: ['pages.admin' => ['pages.read', 'pages.write']],
        );
    }

    private static function server(?ScopePolicy $policy = null): McpServer
    {
        return McpServer::create('Tools')
            ->tool(static fn (): string => 'list', 'page_list', 'List pages')
            ->tool(static fn (): string => 'updated', 'page_update', 'Update a page')
            ->tool(static fn (): string => 'pong', 'open_tool', 'Needs no scope')
            ->withAuthorization(
                new CallbackTokenValidator(static fn (string $token): ?array => isset(self::SCOPES[$token])
                    ? ['sub' => $token, 'scope' => self::SCOPES[$token]]
                    : null),
                self::URL,
                scopePolicy: $policy ?? self::policy(),
            );
    }

    /**
     * @param array<string, mixed>|null $params
     * @return array<string, mixed>
     */
    private static function send(McpServer $server, string $token, string $method, ?array $params = null, string $session = ''): array
    {
        $response = $server->handle(Mcp::post(
            Mcp::request($method, $params),
            ['Authorization' => "Bearer $token"] + Mcp::sessionHeaders($session),
            self::URL,
        ));

        return ['status' => $response->getStatusCode()] + Mcp::json($response);
    }

    /**
     * @return list<string>
     */
    private static function names(McpServer $server, string $token, string $session = ''): array
    {
        return array_column(self::send($server, $token, 'tools/list', session: $session)['result']['tools'], 'name');
    }

    public function testEveryToolIsListedByDefault(): void
    {
        $this->assertSame(['page_list', 'page_update', 'open_tool'], self::names(self::server(), 'reader'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function tokens(): array
    {
        return [
            'read only' => ['reader', ['page_list', 'open_tool']],
            'read and write' => ['writer', ['page_list', 'page_update', 'open_tool']],
            'implied scopes' => ['admin', ['page_list', 'page_update', 'open_tool']],
            'no scopes' => ['nobody', ['open_tool']],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('tokens')]
    public function testATokenSeesExactlyTheToolsItMayCall(string $token, array $expected): void
    {
        $this->assertSame($expected, self::names(self::server()->hideForbiddenTools(), $token));

        foreach (['page_list', 'page_update', 'open_tool'] as $tool) {
            $call = self::send(self::server()->hideForbiddenTools(), $token, 'tools/call', ['name' => $tool, 'arguments' => new \stdClass()]);
            $this->assertSame(in_array($tool, $expected, true) ? 200 : 403, $call['status'], $tool);
        }
    }

    public function testOneServerInstanceDoesNotMixTokens(): void
    {
        $server = self::server()->hideForbiddenTools();

        $this->assertCount(3, self::names($server, 'writer'));
        $this->assertCount(2, self::names($server, 'reader'));
        $this->assertCount(3, self::names($server, 'writer'));
    }

    public function testScopeRequiredForEveryCallHidesAllTools(): void
    {
        $policy = new ScopePolicy(methods: ['tools/call' => ['pages.write']]);

        $this->assertSame([], self::names(self::server($policy)->hideForbiddenTools(), 'reader'));
        $this->assertCount(3, self::names(self::server($policy)->hideForbiddenTools(), 'writer'));
    }

    public function testDiscoveredToolsAreFilteredToo(): void
    {
        $server = self::server(new ScopePolicy(tools: ['greet' => ['pages.write']]))
            ->discover(dirname(__DIR__) . '/Fixtures', ['Tools'])
            ->hideForbiddenTools();

        $names = self::names($server, 'reader');
        $this->assertContains('whoami', $names);
        $this->assertNotContains('greet', $names);
        $this->assertContains('greet', self::names($server, 'writer'));
    }

    public function testItWorksWithSessions(): void
    {
        $dir = Mcp::tempDir('mcp-hide');

        try {
            $server = self::server()->withSessions($dir)->hideForbiddenTools();
            $session = Mcp::initialize($server, ['Authorization' => 'Bearer reader'], self::URL);

            $this->assertNotSame('', $session);
            $this->assertSame(['page_list', 'open_tool'], self::names($server, 'reader', $session));
        } finally {
            Mcp::removeDir($dir);
        }
    }

    public function testItWorksWithAStatelessRequest(): void
    {
        $version = '2026-07-28';
        $message = Mcp::request('tools/list', ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => $version,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit', 'version' => '1.0.0'],
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ]]);
        $response = self::server()->hideForbiddenTools()->handle(Mcp::post($message, [
            'Authorization' => 'Bearer reader',
            'Mcp-Protocol-Version' => $version,
            'Mcp-Method' => 'tools/list',
        ], self::URL));
        $result = Mcp::json($response)['result'] ?? [];

        $this->assertSame(['page_list', 'open_tool'], array_column($result['tools'] ?? [], 'name'), (string) $response->getBody());
        $this->assertSame('private', $result['cacheScope'] ?? null);
    }

    public function testPagesAreFilledAfterFiltering(): void
    {
        $server = self::server()->hideForbiddenTools(pageSize: 1);

        $first = self::send($server, 'reader', 'tools/list')['result'];
        $second = self::send($server, 'reader', 'tools/list', ['cursor' => $first['nextCursor']])['result'];

        $this->assertSame(['page_list'], array_column($first['tools'], 'name'));
        $this->assertSame(['open_tool'], array_column($second['tools'], 'name'));
        $this->assertArrayNotHasKey('nextCursor', $second);
    }

    public function testInvalidCursorIsRefused(): void
    {
        foreach (['%%%', base64_encode('-1'), base64_encode('1.5'), base64_encode('99')] as $cursor) {
            $answer = self::send(self::server()->hideForbiddenTools(), 'reader', 'tools/list', ['cursor' => $cursor]);
            $this->assertSame(-32602, $answer['error']['code'] ?? null, $cursor);
        }
    }

    public function testACustomRegistryIsRespected(): void
    {
        $server = self::server()
            ->hideForbiddenTools()
            ->configure(static fn (Builder $builder): Builder => $builder->setRegistry(new Registry()));

        $this->assertSame(['page_list', 'open_tool'], self::names($server, 'reader'));
    }

    public function testTheInspectorStillSeesEveryTool(): void
    {
        $this->assertCount(3, (new Inspector(self::server()->hideForbiddenTools()))->tools());
    }

    public function testItNeedsAScopePolicy(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('scope policy');

        McpServer::create('Tools')->hideForbiddenTools()->server();
    }

    public function testThePageSizeMustBePositive(): void
    {
        $this->expectException(ConfigurationException::class);

        McpServer::create('Tools')->hideForbiddenTools(0);
    }
}
