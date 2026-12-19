<?php

declare(strict_types=1);

namespace Webrium\Mcp\Exception;

/**
 * Thrown when an MCP server is configured with invalid values, or changed after it was built.
 */
class ConfigurationException extends \InvalidArgumentException implements McpExceptionInterface
{
}
