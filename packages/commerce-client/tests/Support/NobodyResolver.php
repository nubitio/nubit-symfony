<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Support;

use Nubit\CommerceClient\Access\CurrentSubscriberResolver;
use Nubit\CommerceClient\Subscription\Subscriber;
use Symfony\Component\HttpFoundation\Request;

final class NobodyResolver implements CurrentSubscriberResolver
{
    public function resolve(Request $request): ?Subscriber
    {
        return null;
    }
}
