<?php

declare(strict_types=1);

use Webrium\Mcp\McpServer;

return McpServer::create('Fixture Server', '2.0.0')
    ->discover(__DIR__, ['Tools'])
    ->resource(fn (): string => 'pong', 'app://ping', 'ping', 'Answers pong', 'text/plain')
    ->resourceTemplate(fn (string $id): string => 'bot ' . $id, 'bots://{id}', 'bot', 'A bot by id')
    ->prompt(fn (string $topic): array => [['role' => 'user', 'content' => 'Explain ' . $topic]], 'explain', 'Explain a topic');
