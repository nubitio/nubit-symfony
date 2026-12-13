<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Subscription;

/**
 * What a paid subscription means inside the product: its plan, its extras, the end of the trial. Called by
 * {@see SubscriptionApplier} only for a state that grants access (`active`, `past_due`) and is not older than the one
 * already applied, so it can simply make the subscriber match `$state`. Read the items with
 * {@see \Nubit\SubscriptionBundle\Sku\SkuMap::interpret()} (`$state->items`).
 */
interface EntitlementGranter
{
    public function grant(Subscriber $subscriber, SubscriptionState $state): void;
}
