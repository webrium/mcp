<?php

declare(strict_types=1);

namespace Webrium\Mcp;

use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\Http\ResponseEmitter;
use Webrium\Route;

/**
 * Registers an MCP endpoint on Webrium's router.
 *
 * ```php
 * // app/Routes/Web.php
 * McpRoute::register('/mcp', fn () => require app_path('Mcp/server.php'));
 * ```
 *
 * The endpoint answers every method the Streamable HTTP transport uses (POST,
 * GET, DELETE and the OPTIONS preflight). When the server requires
 * authorization, the protected resource metadata route
 * (/.well-known/oauth-protected-resource/{path}) is registered too.
 *
 * Pass a closure to build the server only when the endpoint is requested,
 * so other pages do not pay for tool discovery.
 */
final class McpRoute
{
    /**
     * The well-known path prefix of OAuth protected resource metadata (RFC 9728).
     */
    public const METADATA_PREFIX = '/.well-known/oauth-protected-resource';

    /**
     * Register the MCP endpoint and, when needed, its metadata route.
     *
     * @param string                          $path   Endpoint path, e.g. "/mcp"
     * @param McpServer|\Closure(): McpServer $server The server, or a factory building it on demand
     * @param bool $withMetadata Also register the protected resource metadata route.
     *                           Defaults to true for a factory (its server is not known yet)
     *                           and to whether an instance requires authorization.
     */
    public static function register(string $path, McpServer|\Closure $server, ?bool $withMetadata = null): void
    {
        $path = self::normalizePath($path);
        $handler = self::handler($server);

        Route::any($path, $handler);

        $withMetadata ??= !$server instanceof McpServer || $server->requiresAuthorization();

        if ($withMetadata) {
            Route::get(self::metadataPath($path), $handler);
        }
    }

    /**
     * The route handler serving one request: it builds the server if needed,
     * sends the response and, by default, ends the script so the router adds
     * nothing to the output.
     *
     * @param McpServer|\Closure(): McpServer $server
     * @return \Closure(): void
     */
    public static function handler(
        McpServer|\Closure $server,
        bool $terminate = true,
        ?ResponseEmitter $emitter = null,
    ): \Closure {
        return static function () use ($server, $terminate, $emitter): void {
            self::resolve($server)->respond($emitter);

            if ($terminate) {
                exit(0);
            }
        };
    }

    /**
     * The metadata path for an endpoint path, e.g. "/mcp" =>
     * "/.well-known/oauth-protected-resource/mcp".
     */
    public static function metadataPath(string $path): string
    {
        $path = self::normalizePath($path);

        return self::METADATA_PREFIX . ($path === '/' ? '' : $path);
    }

    /**
     * @param McpServer|\Closure(): McpServer $server
     */
    public static function resolve(McpServer|\Closure $server): McpServer
    {
        if ($server instanceof McpServer) {
            return $server;
        }

        $resolved = $server();

        if (!$resolved instanceof McpServer) {
            throw new ConfigurationException(sprintf(
                'The MCP server factory must return an instance of %s, %s returned.',
                McpServer::class,
                get_debug_type($resolved),
            ));
        }

        return $resolved;
    }

    private static function normalizePath(string $path): string
    {
        $path = '/' . trim($path, '/');

        if (str_contains($path, '{')) {
            throw new ConfigurationException('The MCP endpoint path must not contain route parameters.');
        }

        return $path;
    }
}
