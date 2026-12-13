<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Subscription;

/**
 * Whatever the product sells a subscription to (a center, a business, a hosting customer), usually its tenant entity.
 * The billing provider knows it only by {@see self::billingReference()}: nothing else is shared. The billing fields are
 * only ever written by {@see SubscriptionApplier}, never from a form.
 */
interface Subscriber
{
    /** The id the provider knows this subscriber by. Stable for its whole life: it is how webhooks find it again. */
    public function billingReference(): string;

    /** How the provider labels the subscription on its screens and invoices (the subscriber's name). */
    public function billingLabel(): string;

    /**
     * The {@see SubscriptionStatus} value last applied, or null when no provider manages this subscriber. Stored as a
     * string so a plain column holds it.
     */
    public function billingStatus(): ?string;

    /** When the provider emitted the state last applied: an older one arriving late is ignored. */
    public function billingEventAt(): ?\DateTimeImmutable;

    /** Records what the provider said; `$status` is a {@see SubscriptionStatus} value. Called by {@see SubscriptionApplier} only. */
    public function recordBilling(
        string $status,
        \DateTimeImmutable $eventAt,
        ?\DateTimeImmutable $nextDueAt,
        bool $cancelAtPeriodEnd,
    ): void;

    /** When the free trial ends (or ended); null when the subscriber has no trial. */
    public function trialEndsAt(): ?\DateTimeImmutable;
}
