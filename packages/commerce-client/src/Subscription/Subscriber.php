<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Subscription;

/**
 * Whatever the product sells a subscription to (a center, a business, a hosting customer), usually its tenant entity.
 * The ERP knows it only by {@see self::billingReference()} (the subscription's `externalTenantId`): nothing else is
 * shared. The billing fields are only ever written by {@see SubscriptionApplier}, never from a form.
 */
interface Subscriber
{
    /** The id the ERP knows this subscriber by. Stable for its whole life: it is how webhooks find it again. */
    public function billingReference(): string;

    /** How the ERP labels the subscription on its screens and invoices (the subscriber's name). */
    public function billingLabel(): string;

    /** The ERP's subscription status last applied, or null when the ERP does not manage this subscriber. */
    public function billingStatus(): ?string;

    /** When the ERP emitted the state last applied: an older one arriving late is ignored. */
    public function billingEventAt(): ?\DateTimeImmutable;

    /** Records what the ERP said. Called by {@see SubscriptionApplier} only. */
    public function recordBilling(
        string $status,
        \DateTimeImmutable $eventAt,
        ?\DateTimeImmutable $nextDueAt,
        bool $cancelAtPeriodEnd,
    ): void;

    /** When the free trial ends (or ended); null when the subscriber has no trial. */
    public function trialEndsAt(): ?\DateTimeImmutable;
}
