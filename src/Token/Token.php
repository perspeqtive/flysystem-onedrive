<?php

declare(strict_types=1);

namespace PERSPEQTIVE\FlysystemOneDrive\Token;

use DateTimeImmutable;

readonly class Token
{
    /**
     * @param DateTimeImmutable|null $expiresAt null when the lifetime of the token is unknown
     */
    public function __construct(
        public string $token,
        public ?DateTimeImmutable $expiresAt = null,
    ) {
    }

    /**
     * True when the token is expired at the given time or will expire within the given number of
     * seconds. A token of unknown lifetime never expires.
     */
    public function expiresWithin(DateTimeImmutable $now, int $seconds): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return $this->expiresAt <= $now->modify(sprintf('+%d seconds', $seconds));
    }
}
