<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Fixtures\Tools;

use Mcp\Server\Capability\Attribute\McpTool;

final class GreetingTool
{
    /**
     * Greet someone by name.
     *
     * @param string $name The name to greet
     */
    #[McpTool(name: 'greet')]
    public function handle(string $name): string
    {
        return sprintf('Hello, %s!', $name);
    }
}
