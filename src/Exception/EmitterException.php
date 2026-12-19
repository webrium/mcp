<?php

declare(strict_types=1);

namespace Webrium\Mcp\Exception;

/**
 * Thrown when a response cannot be sent, e.g. because output was already sent.
 */
class EmitterException extends \RuntimeException implements McpExceptionInterface
{
}
