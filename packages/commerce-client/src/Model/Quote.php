<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/** What a change would do, before the customer confirms it. */
final readonly class Quote
{
    public const string IMMEDIATE = 'immediate';
    public const string PERIOD_END = 'period_end';
    public const string NONE = 'none';

    public function __construct(
        /** One of the constants. */
        public string $effective,
        public ?\DateTimeImmutable $effectiveAt,
        /** What the customer pays now (0 when scheduled, free, or small enough to ride on the next charge). */
        public int $chargeNowCents,
        public int $carryCents,
        public int $currentPeriodTotalCents,
        public int $newPeriodTotalCents,
    ) {}

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $effective = Payload::string($data, 'effective', self::NONE);

        return new self(
            'now' === $effective ? self::IMMEDIATE : $effective, // the ERP says `now`
            Payload::date($data, 'effective_at'),
            Payload::int($data, 'charge_now_minor'),
            Payload::int($data, 'carry_minor'),
            Payload::int($data, 'current_period_total_minor'),
            Payload::int($data, 'new_period_total_minor'),
        );
    }
}
