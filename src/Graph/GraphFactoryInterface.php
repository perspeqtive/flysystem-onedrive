<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Graph;

use Microsoft\Graph\Graph;

interface GraphFactoryInterface
{
    /**
     * With an access token provider the Graph asks it for the token of every request it creates,
     * so a long running process never sends an expired token.
     */
    public function create(?AccessTokenProviderInterface $accessTokenProvider = null): Graph;
}
