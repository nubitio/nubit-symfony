<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Support;

use Nubit\SubscriptionBundle\Subscription\SubscriptionState;
use Nubit\SubscriptionBundle\Subscription\EntitlementGranter;
use Nubit\SubscriptionBundle\Subscription\Subscriber;

final class RecordingGranter implements EntitlementGranter
{
    /** @var list<array{string, string}> subscriber reference, status */
    public array $granted = [];

    public function grant(Subscriber $subscriber, SubscriptionState $state): void
    {
        $this->granted[] = [$subscriber->billingReference(), $state->status->value];
    }
}
