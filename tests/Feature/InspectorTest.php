<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Feature;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Console\ServerLoader;
use Webrium\Mcp\Inspector;
use Webrium\Mcp\McpServer;

#[CoversClass(Inspector::class)]
final class InspectorTest extends TestCase
{
    private function inspector(): Inspector
    {
        return new Inspector(ServerLoader::load(dirname(__DIR__) . '/Fixtures/server.php'));
    }

    public function testInitializeReportsIdentity(): void
    {
        $result = $this->inspector()->initialize();

        $this->assertSame('Fixture Server', $result['serverInfo']['name']);
        $this->assertSame('2.0.0', $result['serverInfo']['version']);
    }

    public function testListsEveryKindOfCapability(): void
    {
        $inspector = $this->inspector();
        $tools = array_column($inspector->tools(), 'name');
        sort($tools);

        $this->assertSame(['greet', 'whoami'], $tools);
        $this->assertSame(['app://ping'], array_column($inspector->resources(), 'uri'));
        $this->assertSame(['bots://{id}'], array_column($inspector->resourceTemplates(), 'uriTemplate'));
        $this->assertSame(['explain'], array_column($inspector->prompts(), 'name'));
    }

    public function testListFollowsPagination(): void
    {
        $server = McpServer::create('Paged')->configure(static fn ($builder) => $builder->setPaginationLimit(2));

        for ($i = 1; $i <= 5; ++$i) {
            $server->tool(fn (): string => 'ok', 'tool_' . $i, 'Tool ' . $i);
        }

        $this->assertCount(5, (new Inspector($server))->tools());
    }

    public function testCallTool(): void
    {
        $result = $this->inspector()->callTool('greet', ['name' => 'Ada']);

        $this->assertSame('Hello, Ada!', $result['content'][0]['text']);
    }

    public function testCallingAnUnknownToolFails(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->inspector()->callTool('missing');
    }
}
