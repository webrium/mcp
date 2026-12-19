<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit\Auth;

use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Auth\CallbackTokenValidator;

#[CoversClass(CallbackTokenValidator::class)]
final class CallbackTokenValidatorTest extends TestCase
{
    public function testArrayOfClaimsIsAllowed(): void
    {
        $validator = new CallbackTokenValidator(
            static fn (string $token): ?array => $token === 'key-1' ? ['sub' => '7', 'scopes' => ['bots:read']] : null,
        );
        $result = $validator->validate('key-1');

        $this->assertTrue($result->isAllowed());
        $this->assertSame('7', $result->getAccessToken()?->getSubject());
        $this->assertSame(['bots:read'], $result->getAccessToken()?->getScopes());
    }

    public function testNullAndFalseAreRejected(): void
    {
        $this->assertSame(401, (new CallbackTokenValidator(static fn (): ?array => null))->validate('x')->getStatusCode());
        $this->assertSame(401, (new CallbackTokenValidator(static fn (): bool => false))->validate('x')->getStatusCode());
    }

    public function testAccessTokenAndResultArePassedThrough(): void
    {
        $token = new AccessToken(['a'], ['sub' => '1']);

        $this->assertSame($token, (new CallbackTokenValidator(static fn (): AccessToken => $token))->validate('x')->getAccessToken());
        $this->assertSame(503, (new CallbackTokenValidator(
            static fn (): AuthorizationResult => AuthorizationResult::unavailable(30),
        ))->validate('x')->getStatusCode());
    }
}
