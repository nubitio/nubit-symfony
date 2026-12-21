<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/** A signed page of the ERP where the customer registers or replaces the card its renewals are charged to. */
final readonly class CardLink
{
    public function __construct(
        public string $url,
        public ?\DateTimeImmutable $expiresAt,
    ) {}

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(Payload::string($data, 'url'), Payload::date($data, 'expires_at'));
    }
}
