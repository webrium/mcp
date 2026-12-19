<?php

declare(strict_types=1);

namespace Webrium\Mcp\Console;

use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\McpServer;
use Webrium\Mcp\McpRoute;

/**
 * Loads an MCP server definition file.
 *
 * The file returns a {@see McpServer}, or a closure returning one:
 *
 * ```php
 * // app/Mcp/server.php
 * return McpServer::create('My App', '1.0.0')->discover(__DIR__);
 * ```
 */
final class ServerLoader
{
    /**
     * Default location of the server definition, relative to the project root.
     */
    public const DEFAULT_PATH = 'app/Mcp/server.php';

    public static function load(string $path): McpServer
    {
        if (!is_file($path)) {
            throw new ConfigurationException(sprintf(
                'The MCP server file "%s" was not found. Create it with "php webrium mcp:install" or pass --server.',
                $path,
            ));
        }

        $server = (static fn (string $__path): mixed => require $__path)($path);

        if ($server instanceof \Closure) {
            return McpRoute::resolve($server);
        }

        if (!$server instanceof McpServer) {
            throw new ConfigurationException(sprintf(
                'The MCP server file "%s" must return an instance of %s or a closure returning one, %s returned.',
                $path,
                McpServer::class,
                get_debug_type($server),
            ));
        }

        return $server;
    }

    /**
     * Resolve a path against the current working directory unless it is absolute.
     */
    public static function absolute(string $path): string
    {
        if ($path === '' || $path[0] === '/' || $path[0] === '\\' || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return getcwd() . DIRECTORY_SEPARATOR . $path;
    }
}
