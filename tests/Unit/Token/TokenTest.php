<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Token;

use DateTimeImmutable;
use PERSPEQTIVE\FlysystemOneDrive\Token\Token;
use PHPUnit\Framework\TestCase;

final class TokenTest extends TestCase
{
    private const NOW = '2026-12-02 10:00:00';

    public function testATokenOfUnknownLifetimeNeverExpires(): void
    {
        self::assertFalse((new Token('token'))->expiresWithin(new DateTimeImmutable(self::NOW), 300));
    }

    public function testATokenExpiringLaterThanTheMarginIsStillValid(): void
    {
        $token = new Token('token', new DateTimeImmutable('2026-12-02 10:05:01'));

        self::assertFalse($token->expiresWithin(new DateTimeImmutable(self::NOW), 300));
    }

    public function testATokenExpiringWithinTheMarginIsReported(): void
    {
        $token = new Token('token', new DateTimeImmutable('2026-12-02 10:05:00'));

        self::assertTrue($token->expiresWithin(new DateTimeImmutable(self::NOW), 300));
    }

    public function testAnExpiredTokenIsReported(): void
    {
        $token = new Token('token', new DateTimeImmutable('2026-12-02 09:00:00'));

        self::assertTrue($token->expiresWithin(new DateTimeImmutable(self::NOW), 0));
    }
}
