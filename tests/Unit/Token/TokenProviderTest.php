<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Token;

use PERSPEQTIVE\FlysystemOneDrive\Token\TokenProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TokenProviderTest extends TestCase
{
    private MockResponse $tokenResponse;

    private TokenProvider $tokenProvider;

    protected function setUp(): void
    {
        $this->tokenResponse = new MockResponse('{"access_token": "access-token", "expires_in": 3599}');
        $this->tokenProvider = new TokenProvider(
            new MockHttpClient($this->tokenResponse),
            new MockClock('2026-12-02 10:00:00+00:00'),
        );
    }

    public function testGetTokenRequestsClientCredentialsToken(): void
    {
        $token = $this->tokenProvider->getToken('tenant-id', 'client-id', 'client-secret');

        self::assertSame('access-token', $token->token);
        self::assertSame('POST', $this->tokenResponse->getRequestMethod());
        self::assertSame(
            'https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token',
            $this->tokenResponse->getRequestUrl(),
        );
        self::assertStringContainsString('grant_type=client_credentials', $this->tokenResponse->getRequestOptions()['body']);
    }

    public function testTheTokenExpiresAfterTheReportedLifetime(): void
    {
        $token = $this->tokenProvider->getToken('tenant-id', 'client-id', 'client-secret');

        self::assertSame('2026-12-02 10:59:59', $token->expiresAt?->format('Y-m-d H:i:s'));
    }

    public function testATokenWithoutReportedLifetimeHasNoExpiry(): void
    {
        $tokenProvider = new TokenProvider(new MockHttpClient(new MockResponse('{"access_token": "access-token"}')));

        self::assertNull($tokenProvider->getToken('tenant-id', 'client-id', 'client-secret')->expiresAt);
    }
}
