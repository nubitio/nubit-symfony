<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Webhook;

use Nubit\SubscriptionBundle\Subscription\SubscriptionState;

/**
 * One authentic event from the billing provider, already read by its {@see \Nubit\SubscriptionBundle\Provider\BillingProvider}.
 * An event that carries a subscription's state is applied by {@see SubscriptionEventHandler}; anything else (a pack
 * paid, prices changed) is the product's to handle from `type` and `payload`.
 */
final readonly class ProviderEvent
{
    /** @param array<array-key, mixed> $payload the event as the provider sent it */
    public function __construct(
        /** The provider's event id; a hash of the body when it sends none. */
        public string $id,
        /** The provider's event type, e.g. `subscription.updated` or `customer.subscription.updated`. */
        public string $type,
        /** When the provider emitted it; null when it did not say (then the time it arrived is used). */
        public ?\DateTimeImmutable $occurredAt,
        /** The subscriber the event is about ({@see \Nubit\SubscriptionBundle\Subscription\Subscriber::billingReference()}), or "". */
        public string $subscriberReference = '',
        /** The full subscription state, when this event carries one. */
        public ?SubscriptionState $state = null,
        public array $payload = [],
        /** True for a subscription event whose state the provider could not read: it is logged, and the reconciliation heals it. */
        public bool $aboutSubscription = false,
    ) {}

    /** Whether this event is about a subscription (whether or not its state could be read). */
    public function isSubscriptionEvent(): bool
    {
        return null !== $this->state || $this->aboutSubscription;
    }
}
