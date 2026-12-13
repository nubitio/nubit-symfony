<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Sku;

use Nubit\SubscriptionBundle\BillingCycle;

/** What a subscription's items mean for the product: its plan, the billing cycle, and how many extra units of each limit. */
final readonly class SkuMeaning
{
    /**
     * @param array<string, int> $extras by limit key (as given to {@see SkuMap}), summed over the items
     * @param array<string, int> $packs  units of each pack SKU
     */
    public function __construct(
        /** The plan code, or null when the items carry no plan of this product. */
        public ?string $plan,
        public BillingCycle $cycle,
        public array $extras,
        public array $packs = [],
    ) {}

    public function extra(string $limit): int
    {
        return $this->extras[$limit] ?? 0;
    }
}
