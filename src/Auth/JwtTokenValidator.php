<?php

declare(strict_types=1);

namespace Webrium\Mcp\Auth;

use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Webrium\Jwt;

/**
 * Validates bearer tokens signed with a shared secret by Webrium's {@see Jwt} (HS256/384/512).
 *
 * Use it when your application issues its own tokens (for example API keys
 * created by a dashboard). For tokens issued by an external OAuth
 * authorization server with JWKS, use the SDK's own
 * {@see \Mcp\Server\Transport\Http\OAuth\JwtTokenValidator} instead.
 *
 * The signature and the time claims ("exp", "nbf", "iat") are checked by
 * {@see Jwt::verifyToken()}; this class then checks the optional issuer and
 * audience, reads the granted scopes and runs an optional callback, e.g. to
 * reject revoked tokens by their "jti".
 */
final class JwtTokenValidator implements AuthorizationTokenValidatorInterface
{
    /** @var list<string> */
    private readonly array $audiences;

    /** @var (\Closure(array<string, mixed>): (bool|AuthorizationResult))|null */
    private readonly ?\Closure $verify;

    /**
     * @param Jwt                    $jwt        Verifier configured with the shared secret and algorithm
     * @param string|null            $issuer     Required "iss" claim, or null to skip the check
     * @param string|list<string>|null $audience Accepted "aud" values, or null to skip the check
     * @param (callable(array<string, mixed>): (bool|AuthorizationResult))|null $verify
     *        Extra check on the verified claims: return true to allow, false to reject
     *        as an invalid token, or an AuthorizationResult for a custom outcome
     * @param bool $requireExpiration Reject tokens without an "exp" claim
     */
    public function __construct(
        private readonly Jwt $jwt,
        private readonly ?string $issuer = null,
        string|array|null $audience = null,
        ?callable $verify = null,
        private readonly bool $requireExpiration = false,
    ) {
        $this->audiences = array_values(array_filter(
            is_array($audience) ? $audience : ($audience === null ? [] : [$audience]),
            static fn (mixed $value): bool => is_string($value) && $value !== '',
        ));
        $this->verify = $verify === null ? null : \Closure::fromCallable($verify);
    }

    /**
     * Create a validator from a shared secret (at least 32 bytes).
     *
     * @param string|list<string>|null $audience
     * @param (callable(array<string, mixed>): (bool|AuthorizationResult))|null $verify
     */
    public static function fromSecret(
        string $secret,
        string $algorithm = 'HS256',
        ?string $issuer = null,
        string|array|null $audience = null,
        ?callable $verify = null,
        int $leeway = 0,
        bool $requireExpiration = false,
    ): self {
        return new self(new Jwt($secret, $algorithm, $leeway), $issuer, $audience, $verify, $requireExpiration);
    }

    public function validate(string $accessToken): AuthorizationResult
    {
        $claims = $this->jwt->verifyToken($accessToken);

        if ($claims === null) {
            return AuthorizationResult::unauthorized('invalid_token', 'The access token is invalid or expired.');
        }

        if ($this->requireExpiration && !isset($claims['exp'])) {
            return AuthorizationResult::unauthorized('invalid_token', 'The access token has no expiration.');
        }

        if ($this->issuer !== null && ($claims['iss'] ?? null) !== $this->issuer) {
            return AuthorizationResult::unauthorized('invalid_token', 'The access token was issued by an unexpected issuer.');
        }

        if ($this->audiences !== [] && !$this->matchesAudience($claims['aud'] ?? null)) {
            return AuthorizationResult::unauthorized('invalid_token', 'The access token is not intended for this server.');
        }

        if ($this->verify !== null) {
            $outcome = ($this->verify)($claims);

            if ($outcome instanceof AuthorizationResult) {
                return $outcome;
            }

            if ($outcome !== true) {
                return AuthorizationResult::unauthorized('invalid_token', 'The access token was rejected.');
            }
        }

        return AuthorizationResult::allow(new AccessToken(Scopes::fromClaims($claims), $claims));
    }

    private function matchesAudience(mixed $audience): bool
    {
        $values = is_array($audience) ? $audience : [$audience];

        foreach ($values as $value) {
            if (is_string($value) && in_array($value, $this->audiences, true)) {
                return true;
            }
        }

        return false;
    }
}
