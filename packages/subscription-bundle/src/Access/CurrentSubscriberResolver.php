<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Access;

use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Symfony\Component\HttpFoundation\Request;

/** Which subscriber a request acts on, for {@see ReadOnlyGuard}. The product implements it over its tenant context. */
interface CurrentSubscriberResolver
{
    /**
     * The subscriber whose access the request is subject to, or null to let it through unchecked (no tenant resolved,
     * or the product's own staff, who are never locked out).
     */
    public function resolve(Request $request): ?Subscriber;
}
