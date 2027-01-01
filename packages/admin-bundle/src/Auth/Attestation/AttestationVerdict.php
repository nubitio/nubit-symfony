<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth\Attestation;

/** What a verifier concluded about a phone's statement. */
final readonly class AttestationVerdict
{
    /** @param list<string> $findings why it is not trusted; empty when it is */
    public function __construct(
        public bool $trusted,
        public array $findings = [],
    ) {}

    public static function trusted(): self
    {
        return new self(true);
    }

    public static function refused(string ...$findings): self
    {
        return new self(false, array_values($findings));
    }
}
