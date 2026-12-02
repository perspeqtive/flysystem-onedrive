<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Mocks;

use Microsoft\Graph\Graph;
use PERSPEQTIVE\FlysystemOneDrive\Graph\AccessTokenProviderInterface;
use PERSPEQTIVE\FlysystemOneDrive\Graph\GraphFactoryInterface;

final class MockGraphFactory implements GraphFactoryInterface
{
    public Graph $graphToReturn;

    /**
     * Builds the returned Graph with the access token provider handed over, like the real factory.
     *
     * @var (callable(?AccessTokenProviderInterface): Graph)|null
     */
    public $graphBuilder = null;

    public int $createCount = 0;

    public ?AccessTokenProviderInterface $lastAccessTokenProvider = null;

    public function create(?AccessTokenProviderInterface $accessTokenProvider = null): Graph
    {
        ++$this->createCount;
        $this->lastAccessTokenProvider = $accessTokenProvider;

        if ($this->graphBuilder !== null) {
            return $this->graphToReturn = ($this->graphBuilder)($accessTokenProvider);
        }

        return $this->graphToReturn;
    }
}
