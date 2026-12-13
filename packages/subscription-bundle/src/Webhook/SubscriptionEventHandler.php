<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Webhook;

use Nubit\SubscriptionBundle\Subscription\SubscriberStore;
use Nubit\SubscriptionBundle\Subscription\SubscriptionApplier;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Applies a subscription event to the subscriber it names, once: the state is the full state and an older one is
 * ignored, so a retried or duplicated delivery changes nothing. Providers retry anything but a 2xx, and a payload that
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
        ProviderEvent $event,
        \DateTimeImmutable $receivedAt = new \DateTimeImmutable(),
    ): HandleOutcome {
        if (!$event->isSubscriptionEvent()) {
            return HandleOutcome::NotASubscriptionEvent;
        }
        $reference = $event->subscriberReference;
        $subscriber = '' === $reference ? null : $this->store->find($reference);
        if (null === $subscriber) {
            $this->logger->notice('Billing webhook for an unknown subscriber', [
                'type' => $event->type,
                'subscriber' => $reference,
            ]);

            return HandleOutcome::UnknownSubscriber;
        }
        $state = $event->state;
        if (null === $state) {
            $this->logger->error('Billing webhook without a subscription state', [
                'type' => $event->type,
                'subscriber' => $reference,
                'event' => $event->id,
            ]);

            return HandleOutcome::Unreadable;
        }
        try {
            $applied = $this->applier->apply($subscriber, $state, $event->occurredAt ?? $receivedAt);
        } catch (\Throwable $e) {
            $this->logger->error('Billing event could not be applied', [
                'type' => $event->type,
                'subscriber' => $reference,
                'event' => $event->id,
                'exception' => $e,
            ]);

            return HandleOutcome::Unreadable;
        }
        $this->logger->info('Billing event applied', [
            'type' => $event->type,
            'subscriber' => $reference,
            'status' => $state->status->value,
            'applied' => $applied,
            'event' => $event->id,
        ]);

        return $applied ? HandleOutcome::Applied : HandleOutcome::Stale;
    }
}
