<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Token;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class TokenProvider implements TokenProviderInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The lifetime reported by Microsoft is counted from the moment the token was requested, so the
     * time the request took never makes the token look younger than it is.
     *
     * @throws ExceptionInterface
     */
    public function getToken(string $tenantId, string $clientId, string $clientSecret): Token
    {
        $requestedAt = $this->clock->now();
        $response = $this->httpClient->request('POST', "https://login.microsoftonline.com/$tenantId/oauth2/v2.0/token", [
            'body' => [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'scope' => 'https://graph.microsoft.com/.default',
                'grant_type' => 'client_credentials',
            ],
        ]);
        $payload = json_decode((string) $response->getContent(), true);
        $expiresIn = $payload['expires_in'] ?? null;

        return new Token(
            $payload['access_token'] ?? null,
            is_numeric($expiresIn) === true ? $this->addSeconds($requestedAt, (int) $expiresIn) : null,
        );
    }

    private function addSeconds(DateTimeImmutable $moment, int $seconds): DateTimeImmutable
    {
        return $moment->modify(sprintf('+%d seconds', $seconds));
    }
}
