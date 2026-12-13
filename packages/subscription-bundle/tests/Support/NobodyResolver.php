<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Support;

use Nubit\SubscriptionBundle\Access\CurrentSubscriberResolver;
use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Symfony\Component\HttpFoundation\Request;

final class NobodyResolver implements CurrentSubscriberResolver
{
    public function resolve(Request $request): ?Subscriber
    {
        return null;
    }
}
