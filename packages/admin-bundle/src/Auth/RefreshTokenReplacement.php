<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth;

/** The refresh token that replaced another, and until when the replaced one may still be exchanged. */
final readonly class RefreshTokenReplacement
{
    public function __construct(
        public string $tokenHash,
        public int $until,
    ) {}
}
