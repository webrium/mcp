<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Auth\Scopes;

#[CoversClass(Scopes::class)]
final class ScopesTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function claims(): iterable
    {
        yield 'space separated' => [['scope' => ' a  b a '], ['a', 'b']];
        yield 'list in scope' => [['scope' => ['a', '', 'b', 3]], ['a', 'b']];
        yield 'list in scopes' => [['scopes' => ['x']], ['x']];
        yield 'missing' => [[], []];
        yield 'invalid type' => [['scope' => 12], []];
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<string>         $expected
     */
    #[DataProvider('claims')]
    public function testScopesAreReadFromClaims(array $claims, array $expected): void
    {
        $this->assertSame($expected, Scopes::fromClaims($claims));
    }
}
