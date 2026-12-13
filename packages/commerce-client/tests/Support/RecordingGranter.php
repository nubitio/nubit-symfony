<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Support;

use Nubit\CommerceClient\Model\SubscriptionState;
use Nubit\CommerceClient\Subscription\EntitlementGranter;
use Nubit\CommerceClient\Subscription\Subscriber;

final class RecordingGranter implements EntitlementGranter
{
    /** @var list<array{string, string}> subscriber reference, status */
    public array $granted = [];

    public function grant(Subscriber $subscriber, SubscriptionState $state): void
    {
        $this->granted[] = [$subscriber->billingReference(), $state->status];
    }
}
