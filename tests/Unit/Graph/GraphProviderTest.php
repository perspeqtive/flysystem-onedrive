<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Graph;

use DateTimeImmutable;
use PERSPEQTIVE\FlysystemOneDrive\Graph\AccessTokenProviderInterface;
use PERSPEQTIVE\FlysystemOneDrive\Graph\GraphProvider;
use PERSPEQTIVE\FlysystemOneDrive\Graph\TimeoutAwareGraph;
use PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Mocks\MockGraphFactory;
use PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Mocks\MockGuzzleClientFactory;
use PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Mocks\MockTokenProvider;
use PERSPEQTIVE\FlysystemOneDrive\Token\Token;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class GraphProviderTest extends TestCase
{
    private MockTokenProvider $tokenProvider;

    private MockGraphFactory $graphFactory;

    private GraphProvider $graphProvider;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->tokenProvider = new MockTokenProvider();
        $this->tokenProvider->tokensToReturn = ['first-token', 'second-token'];
        $this->graphFactory = new MockGraphFactory();
        $this->graphFactory->graphBuilder = static fn (?AccessTokenProviderInterface $tokens): TimeoutAwareGraph
            => new TimeoutAwareGraph(new MockGuzzleClientFactory(), 100.0, $tokens);
        $this->clock = new MockClock('2026-12-02 10:00:00+00:00');
        $this->graphProvider = new GraphProvider(
            $this->tokenProvider,
            'tenant-id',
            'client-id',
            'client-secret',
            $this->graphFactory,
            $this->clock,
        );
    }

    public function testGetGraphCreatesGraphOnceWithToken(): void
    {
        $graph = $this->graphProvider->getGraph();

        self::assertSame($this->graphFactory->graphToReturn, $graph);
        self::assertSame($graph, $this->graphProvider->getGraph());
        self::assertSame(1, $this->graphFactory->createCount);
        self::assertSame(1, $this->tokenProvider->callCount);
        self::assertSame(
            ['tenantId' => 'tenant-id', 'clientId' => 'client-id', 'clientSecret' => 'client-secret'],
            $this->tokenProvider->lastCredentials,
        );
        self::assertSame('Bearer first-token', $graph->createRequest('GET', '/me')->getHeaders()['Authorization']);
    }

    public function testRefreshGraphTokenUpdatesTheCachedGraphInstance(): void
    {
        $graph = $this->graphProvider->getGraph();

        $this->graphProvider->refreshGraphToken();

        self::assertSame($graph, $this->graphProvider->getGraph());
        self::assertSame(1, $this->graphFactory->createCount);
        self::assertSame(2, $this->tokenProvider->callCount);
        self::assertSame('Bearer second-token', $graph->createRequest('GET', '/me')->getHeaders()['Authorization']);
    }

    public function testRefreshGraphTokenCreatesGraphWhenNoneExistsYet(): void
    {
        $this->graphProvider->refreshGraphToken();

        self::assertSame(1, $this->graphFactory->createCount);
        self::assertSame(1, $this->tokenProvider->callCount);
        self::assertSame(
            'Bearer first-token',
            $this->graphProvider->getGraph()->createRequest('GET', '/me')->getHeaders()['Authorization'],
        );
    }

    public function testTheGraphAsksTheProviderForTheTokenOfEveryRequest(): void
    {
        $this->graphProvider->getGraph();

        self::assertSame($this->graphProvider, $this->graphFactory->lastAccessTokenProvider);
    }

    public function testAValidTokenIsReusedForFurtherRequests(): void
    {
        $this->tokenProvider->tokensToReturn = [
            new Token('first-token', new DateTimeImmutable('2026-12-02 11:00:00+00:00')),
            new Token('second-token', new DateTimeImmutable('2026-12-02 12:00:00+00:00')),
        ];
        $graph = $this->graphProvider->getGraph();

        $this->clock->modify('+50 minutes');

        self::assertSame('Bearer first-token', $graph->createRequest('GET', '/me')->getHeaders()['Authorization']);
        self::assertSame(1, $this->tokenProvider->callCount);
    }

    public function testATokenAboutToExpireIsReplacedBeforeTheNextRequest(): void
    {
        $this->tokenProvider->tokensToReturn = [
            new Token('first-token', new DateTimeImmutable('2026-12-02 11:00:00+00:00')),
            new Token('second-token', new DateTimeImmutable('2026-12-02 12:00:00+00:00')),
        ];
        $graph = $this->graphProvider->getGraph();

        $this->clock->modify('+56 minutes');

        self::assertSame('Bearer second-token', $graph->createRequest('GET', '/me')->getHeaders()['Authorization']);
        self::assertSame(
            'Bearer second-token',
            $graph->createCollectionRequest('GET', '/me/drive/root/children')->getHeaders()['Authorization'],
        );
        self::assertSame($graph, $this->graphProvider->getGraph());
        self::assertSame(2, $this->tokenProvider->callCount);
    }

    public function testATokenOfUnknownLifetimeIsKeptUntilItIsRefreshedExplicitly(): void
    {
        $graph = $this->graphProvider->getGraph();

        $this->clock->modify('+1 day');

        self::assertSame('Bearer first-token', $graph->createRequest('GET', '/me')->getHeaders()['Authorization']);
        self::assertSame(1, $this->tokenProvider->callCount);
    }
}
