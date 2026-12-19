<?php

declare(strict_types=1);

namespace Webrium\Mcp\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ServerRequestInterface;
use Webrium\Header;

/**
 * Creates PSR-7 server requests from PHP's superglobals.
 */
final class ServerRequestFactory
{
    /**
     * Build a request from the current PHP request.
     *
     * Some Apache and CGI setups strip the Authorization header from the
     * request headers; it is restored from the server variables Webrium
     * checks ({@see Header::getAuthorization()}), so bearer tokens arrive.
     *
     * @param array<string, mixed>|null $server Server variables; defaults to $_SERVER
     * @param resource|string|null      $body   Request body; defaults to php://input
     */
    public static function fromGlobals(?array $server = null, $body = null): ServerRequestInterface
    {
        $factory = new Psr17Factory();
        $creator = new ServerRequestCreator($factory, $factory, $factory, $factory);
        $server ??= $_SERVER;

        if ($body === null) {
            $input = fopen('php://input', 'rb');
            $body = $input === false ? null : $input;
        }

        $request = $creator->fromArrays($server, [], $_COOKIE, $_GET, null, [], $body);

        // Replace rather than add: the request already carries a Host header
        // derived from the URI, and adding would duplicate it.
        foreach (self::headersFrom($server) as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if (!$request->hasHeader('Authorization')) {
            $authorization = self::authorizationFrom($server);

            if ($authorization !== null) {
                $request = $request->withHeader('Authorization', $authorization);
            }
        }

        return $request;
    }

    /**
     * Collect request headers from server variables (HTTP_*, CONTENT_TYPE, CONTENT_LENGTH).
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    public static function headersFrom(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $name = substr($key, 5);
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = $key;
            } else {
                continue;
            }

            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $name))));
            $headers[$name] = (string) $value;
        }

        return $headers;
    }

    /**
     * Find the Authorization header among server variables.
     *
     * Reads the given variables when they are not the live $_SERVER, and
     * otherwise delegates to Webrium's header lookup, which also consults
     * apache_request_headers().
     *
     * @param array<string, mixed> $server
     */
    private static function authorizationFrom(array $server): ?string
    {
        if ($server !== $_SERVER) {
            foreach (['Authorization', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
                if (isset($server[$key]) && is_string($server[$key]) && trim($server[$key]) !== '') {
                    return trim($server[$key]);
                }
            }

            return null;
        }

        $authorization = Header::getAuthorization();

        return $authorization === null || $authorization === '' ? null : $authorization;
    }
}
