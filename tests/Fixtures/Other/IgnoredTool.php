<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Fixtures\Other;

use Mcp\Server\Capability\Attribute\McpTool;

final class IgnoredTool
{
    /**
     * Must not be discovered when only the Tools directory is scanned.
     */
    #[McpTool(name: 'ignored')]
    public function handle(): string
    {
        return 'ignored';
    }
}
