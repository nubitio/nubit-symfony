<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/** The one change waiting on a subscription: an increase awaiting its payment, or a decrease scheduled for the period end. */
final readonly class PendingChange
{
    public function __construct(
        public string $id,
        public string $status,
        public string $summary,
        public int $chargeNowCents,
        public ?\DateTimeImmutable $effectiveAt,
        public ?string $paymentPath,
        public ?\DateTimeImmutable $expiresAt,
    ) {}

    public function awaitingPayment(): bool
    {
        return 'awaiting_payment' === $this->status;
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            Payload::string($data, 'id'),
            Payload::string($data, 'status'),
            Payload::string($data, 'summary'),
            Payload::int($data, 'charge_now_minor'),
            Payload::date($data, 'effective_at'),
            Payload::nullableString($data, 'payment_path'),
            Payload::date($data, 'expires_at'),
        );
    }
}
