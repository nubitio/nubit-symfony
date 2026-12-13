<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Subscription;

use Nubit\SubscriptionBundle\BillingCycle;

/**
 * A subscription as its billing provider describes it right now: the full state, never a delta, so applying it twice
 * or late is harmless. A {@see \Nubit\SubscriptionBundle\Provider\BillingProvider} builds it from a webhook or from
 * asking the provider; whatever else the provider knows (prices, offers, the customer) stays in the provider's own SDK.
 */
final readonly class SubscriptionState
{
    /**
     * Read `$items` with {@see \Nubit\SubscriptionBundle\Sku\SkuMap::interpret()}.
     *
     * @param list<array{sku: string, quantity: int}> $items        what is subscribed, by the provider's item names
     * @param array<string, int|bool>                 $entitlements limits the provider computed itself, if it does
     */
    public function __construct(
        public SubscriptionStatus $status,
        public BillingCycle $billingCycle = BillingCycle::Monthly,
        public ?\DateTimeImmutable $currentPeriodStart = null,
        public ?\DateTimeImmutable $nextDueAt = null,
        public bool $cancelAtPeriodEnd = false,
        public array $items = [],
        public array $entitlements = [],
    ) {}

    public function grantsAccess(): bool
    {
        return $this->status->grantsAccess();
    }

    public function isLapsed(): bool
    {
        return $this->status->isLapsed();
    }
}
