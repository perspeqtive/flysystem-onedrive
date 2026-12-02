<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Graph;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

interface AccessTokenProviderInterface
{
    /**
     * An access token that is valid for the next request. A token about to expire is replaced
     * before it is handed out.
     *
     * @throws ExceptionInterface
     */
    public function getAccessToken(): string;
}
