<?php

declare(strict_types=1);

namespace Webrium\Mcp\Auth;

/**
 * Reads OAuth scopes from token claims.
 */
final class Scopes
{
    /**
     * Collect the scopes granted by a token's claims.
     *
     * Reads the standard "scope" claim (a space-separated string, RFC 8693)
     * and also accepts "scope" or "scopes" given as a list of strings.
     *
     * @param array<string, mixed> $claims
     * @return list<string>
     */
    public static function fromClaims(array $claims): array
    {
        $raw = $claims['scope'] ?? $claims['scopes'] ?? [];

        return self::normalize($raw);
    }

    /**
     * Normalize a scope string or list into unique, non-empty scope names.
     *
     * @return list<string>
     */
    public static function normalize(mixed $scopes): array
    {
        if (is_string($scopes)) {
            $scopes = preg_split('/\s+/', trim($scopes)) ?: [];
        }

        if (!is_array($scopes)) {
            return [];
        }

        $normalized = [];

        foreach ($scopes as $scope) {
            if (is_string($scope)) {
                $scope = trim($scope);

                if ($scope !== '' && !in_array($scope, $normalized, true)) {
                    $normalized[] = $scope;
                }
            }
        }

        return $normalized;
    }
}
