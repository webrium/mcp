<?php

declare(strict_types=1);

namespace Webrium\Mcp\Auth;

use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;

/**
 * Validates bearer tokens with an application callback, e.g. by looking up
 * an opaque API key in the database.
 *
 * The callback receives the raw token and returns:
 *  - an {@see AccessToken} or an {@see AuthorizationResult}, used as is;
 *  - an array of claims, turned into an access token (scopes are read from
 *    its "scope"/"scopes" entry, see {@see Scopes::fromClaims()});
 *  - null or false, to reject the token as invalid.
 *
 * ```php
 * new CallbackTokenValidator(function (string $token): ?array {
 *     $key = ApiKey::where('hash', hash('sha256', $token))->first();
 *     return $key ? ['sub' => (string) $key->user_id, 'scope' => $key->scopes] : null;
 * });
 * ```
 *
 * Give each principal a "sub" (or "client_id") claim: MCP sessions are bound
 * to it, so one token cannot reuse another token's session.
 */
final class CallbackTokenValidator implements AuthorizationTokenValidatorInterface
{
    /** @var \Closure(string): (AccessToken|AuthorizationResult|array<string, mixed>|false|null) */
    private readonly \Closure $callback;

    /**
     * @param callable(string): (AccessToken|AuthorizationResult|array<string, mixed>|false|null) $callback
     */
    public function __construct(callable $callback)
    {
        $this->callback = \Closure::fromCallable($callback);
    }

    public function validate(string $accessToken): AuthorizationResult
    {
        $outcome = ($this->callback)($accessToken);

        if ($outcome instanceof AuthorizationResult) {
            return $outcome;
        }

        if ($outcome instanceof AccessToken) {
            return AuthorizationResult::allow($outcome);
        }

        if (is_array($outcome)) {
            return AuthorizationResult::allow(new AccessToken(Scopes::fromClaims($outcome), $outcome));
        }

        return AuthorizationResult::unauthorized('invalid_token', 'The access token is invalid.');
    }
}
