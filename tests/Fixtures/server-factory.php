<?php

declare(strict_types=1);

use Webrium\Mcp\McpServer;

return static fn (): McpServer => McpServer::create('Factory Server')->tool(fn (): string => 'ok', 'ok', 'Returns ok');
