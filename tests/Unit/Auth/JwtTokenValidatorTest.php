<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit\Auth;

use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Jwt;
use Webrium\Mcp\Auth\JwtTokenValidator;

#[CoversClass(JwtTokenValidator::class)]
final class JwtTokenValidatorTest extends TestCase
{
    private const SECRET = 'a-very-long-test-secret-of-at-least-32-bytes';

    /**
     * @param array<string, mixed> $claims
     */
    private function token(array $claims, ?int $ttl = 600, string $secret = self::SECRET): string
    {
        return (new Jwt($secret))->generateToken($claims, $ttl);
    }

    public function testValidTokenIsAllowedWithScopesAndClaims(): void
    {
        $result = JwtTokenValidator::fromSecret(self::SECRET)
            ->validate($this->token(['sub' => '42', 'scope' => 'bots:read bots:write']));

        $this->assertTrue($result->isAllowed());
        $this->assertSame(['bots:read', 'bots:write'], $result->getAccessToken()?->getScopes());
        $this->assertSame('42', $result->getAccessToken()?->getSubject());
    }

    public function testTokenSignedWithAnotherSecretIsRejected(): void
    {
        $token = $this->token(['sub' => '42'], secret: 'another-secret-that-is-also-32-bytes-long');
        $result = JwtTokenValidator::fromSecret(self::SECRET)->validate($token);

        $this->assertFalse($result->isAllowed());
        $this->assertSame(401, $result->getStatusCode());
        $this->assertSame('invalid_token', $result->getError());
    }

    public function testExpiredTokenIsRejected(): void
    {
        $token = $this->token(['sub' => '42', 'exp' => time() - 10], null);

        $this->assertFalse(JwtTokenValidator::fromSecret(self::SECRET)->validate($token)->isAllowed());
    }

    public function testTokenWithoutExpirationCanBeRequired(): void
    {
        $token = $this->token(['sub' => '42'], null);

        $this->assertTrue(JwtTokenValidator::fromSecret(self::SECRET)->validate($token)->isAllowed());
        $this->assertFalse(JwtTokenValidator::fromSecret(self::SECRET, requireExpiration: true)->validate($token)->isAllowed());
    }

    public function testIssuerMustMatch(): void
    {
        $validator = JwtTokenValidator::fromSecret(self::SECRET, issuer: 'https://example.com');

        $this->assertTrue($validator->validate($this->token(['iss' => 'https://example.com']))->isAllowed());
        $this->assertFalse($validator->validate($this->token(['iss' => 'https://other.test']))->isAllowed());
        $this->assertFalse($validator->validate($this->token([]))->isAllowed());
    }

    public function testAudienceMustMatchAStringOrListClaim(): void
    {
        $validator = JwtTokenValidator::fromSecret(self::SECRET, audience: ['https://example.com/mcp']);

        $this->assertTrue($validator->validate($this->token(['aud' => 'https://example.com/mcp']))->isAllowed());
        $this->assertTrue($validator->validate($this->token(['aud' => ['x', 'https://example.com/mcp']]))->isAllowed());
        $this->assertFalse($validator->validate($this->token(['aud' => 'https://other.test']))->isAllowed());
        $this->assertFalse($validator->validate($this->token([]))->isAllowed());
    }

    public function testVerifyCallbackCanRejectAToken(): void
    {
        $revoked = ['jti-1'];
        $validator = JwtTokenValidator::fromSecret(
            self::SECRET,
            verify: static fn (array $claims): bool => !in_array($claims['jti'] ?? null, $revoked, true),
        );

        $this->assertFalse($validator->validate($this->token(['jti' => 'jti-1']))->isAllowed());
        $this->assertTrue($validator->validate($this->token(['jti' => 'jti-2']))->isAllowed());
    }

    public function testVerifyCallbackCanReturnACustomResult(): void
    {
        $validator = JwtTokenValidator::fromSecret(
            self::SECRET,
            verify: static fn (array $claims): AuthorizationResult => AuthorizationResult::forbidden(),
        );
        $result = $validator->validate($this->token(['sub' => '1']));

        $this->assertSame(403, $result->getStatusCode());
    }

    public function testShortSecretIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        JwtTokenValidator::fromSecret('too-short');
    }
}
