<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Access;

use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The 402 a read-only subscriber's write gets. Replace the default service ({@see DefaultReadOnlyResponder}) to render a
 * page or word it differently for some users (e.g. families of a center, who did not sign up for anything).
 */
interface ReadOnlyResponder
{
    public function respond(Request $request, Subscriber $subscriber, AccessState $state): Response;
}
