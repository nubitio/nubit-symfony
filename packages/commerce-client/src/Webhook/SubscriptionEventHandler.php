<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Webhook;

use Nubit\CommerceClient\Subscription\SubscriberStore;
use Nubit\CommerceClient\Subscription\SubscriptionApplier;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Applies a `subscription.*` event to the subscriber it names. The ERP retries anything but a 2xx, and a payload that
 * cannot be read will not read better next time, so every outcome here is answered 200 by the endpoint: an unknown
 * subscriber or an unreadable state is logged and dropped, and the hourly reconciliation heals what was missed.
 */
final readonly class SubscriptionEventHandler
{
    public function __construct(
        private SubscriberStore $store,
        private SubscriptionApplier $applier,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function handle(
        WebhookEvent $event,
        \DateTimeImmutable $receivedAt = new \DateTimeImmutable(),
    ): HandleOutcome {
        if (!$event->isSubscriptionEvent()) {
            return HandleOutcome::NotASubscriptionEvent;
        }
        $reference = $event->subscriberReference();
        $subscriber = '' === $reference ? null : $this->store->find($reference);
        if (null === $subscriber) {
            $this->logger->notice('ERP webhook for an unknown subscriber', [
                'type' => $event->type,
                'subscriber' => $reference,
            ]);

            return HandleOutcome::UnknownSubscriber;
        }
        $state = $event->subscriptionState();
        if (null === $state) {
            $this->logger->error('ERP webhook without a subscription state', [
                'type' => $event->type,
                'subscriber' => $reference,
                'event' => $event->id,
            ]);

            return HandleOutcome::Unreadable;
        }
        try {
            $applied = $this->applier->apply($subscriber, $state, $event->createdAt ?? $receivedAt);
        } catch (\Throwable $e) {
            $this->logger->error('ERP event could not be applied', [
                'type' => $event->type,
                'subscriber' => $reference,
                'event' => $event->id,
                'exception' => $e,
            ]);

            return HandleOutcome::Unreadable;
        }
        $this->logger->info('ERP event applied', [
            'type' => $event->type,
            'subscriber' => $reference,
            'status' => $state->status,
            'applied' => $applied,
            'event' => $event->id,
        ]);

        return $applied ? HandleOutcome::Applied : HandleOutcome::Stale;
    }
}
