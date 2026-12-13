<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Webhook;

/** What {@see SubscriptionEventHandler} did with an event. Every case is answered 200 to the ERP. */
enum HandleOutcome: string
{
    case Applied = 'applied';
    /** Older than the state the subscriber already has. */
    case Stale = 'stale';
    case UnknownSubscriber = 'unknown_subscriber';
    /** Not a `subscription.*` event: the product handles it (or ignores it) itself. */
    case NotASubscriptionEvent = 'not_a_subscription_event';
    /** Logged as an error; the reconciliation heals it. */
    case Unreadable = 'unreadable';
}
