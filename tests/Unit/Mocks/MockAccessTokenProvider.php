<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Test\Unit\Mocks;

use PERSPEQTIVE\FlysystemOneDrive\Graph\AccessTokenProviderInterface;

final class MockAccessTokenProvider implements AccessTokenProviderInterface
{
    public string $accessToken = 'provided-token';

    public int $callCount = 0;

    public function getAccessToken(): string
    {
        ++$this->callCount;

        return $this->accessToken;
    }
}
