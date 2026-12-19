<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Fixtures\Tools;

use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\RequestContext;

final class WhoAmITool
{
    /**
     * Return the subject and scopes of the access token.
     */
    #[McpTool(name: 'whoami')]
    public function handle(RequestContext $context): string
    {
        $token = $context->getAccessToken();

        if ($token === null) {
            return 'anonymous';
        }

        return sprintf('%s [%s]', (string) $token->getSubject(), implode(' ', $token->getScopes()));
    }
}
