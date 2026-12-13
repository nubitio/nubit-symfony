<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle;

/** How often a subscription is charged. Annual is twelve months, sold as a twin SKU with the `.annual` suffix. */
enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Annual = 'annual';

    /** Months one period covers. */
    public function months(): int
    {
        return self::Annual === $this ? 12 : 1;
    }
}
