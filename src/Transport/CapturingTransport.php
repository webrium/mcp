<?php

declare(strict_types=1);

namespace Webrium\Mcp\Transport;

use Mcp\Server\Transport\InMemoryTransport;

/**
 * An in-memory transport that records every message the server sends.
 *
 * @internal used by {@see \Webrium\Mcp\Inspector} to query a server in-process
 */
final class CapturingTransport extends InMemoryTransport
{
    /** @var list<string> */
    private array $sent = [];

    public function send(string $data, array $context): void
    {
        $this->sent[] = $data;
        parent::send($data, $context);
    }

    /**
     * @return list<string>
     */
    public function getSentMessages(): array
    {
        return $this->sent;
    }
}
