<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Graph;

use Microsoft\Graph\Graph;
use PERSPEQTIVE\FlysystemOneDrive\Token\Token;
use PERSPEQTIVE\FlysystemOneDrive\Token\TokenProviderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Keeps one Graph instance for the whole process and the token it sends up to date: every request
 * created by the Graph asks for the token, and a token that expires within the next minutes is
 * replaced before it is used. Long running processes like workers or imports therefore never run
 * into an expired token.
 */
final class GraphProvider implements GraphProviderInterface, AccessTokenProviderInterface
{
    /**
     * Requests may take a while and clocks may differ slightly, so a token is replaced a little
     * before it actually expires.
     */
    private const int RENEWAL_MARGIN_SECONDS = 300;

    private ?Graph $graph = null;

    private ?Token $token = null;

    public function __construct(
        private readonly TokenProviderInterface $tokenProvider,
        private readonly string $tenantId,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly GraphFactoryInterface $graphFactory,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * @throws ExceptionInterface
     */
    public function getGraph(): Graph
    {
        if ($this->graph instanceof Graph === false) {
            $graph = $this->graphFactory->create($this);
            $this->graph = $graph;
            $graph->setAccessToken($this->getAccessToken());
        }

        return $this->graph;
    }

    /**
     * Replaces the token right away, e.g. after Microsoft rejected it. The cached Graph instance is
     * updated in place, so every adapter sharing it uses the new token.
     *
     * @throws ExceptionInterface
     */
    public function refreshGraphToken(): void
    {
        if ($this->graph instanceof Graph === false) {
            $this->getGraph();

            return;
        }

        $this->renewToken();
    }

    /**
     * @throws ExceptionInterface
     */
    public function getAccessToken(): string
    {
        if ($this->token === null || $this->isTokenExpiring($this->token)) {
            $this->renewToken();
        }

        return $this->token->token;
    }

    private function isTokenExpiring(Token $token): bool
    {
        return $token->expiresWithin($this->clock->now(), self::RENEWAL_MARGIN_SECONDS);
    }

    /**
     * @throws ExceptionInterface
     */
    private function renewToken(): void
    {
        $this->token = $this->tokenProvider->getToken($this->tenantId, $this->clientId, $this->clientSecret);
        $this->graph?->setAccessToken($this->token->token);
    }
}
