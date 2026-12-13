<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Subscription;

/**
 * Where a subscription stands, in the words every billing provider is mapped to. A provider with more states folds them
 * into these five (e.g. Stripe's `trialing` is `active`, `unpaid` is `suspended`, `incomplete` is `pending`).
 */
enum SubscriptionStatus: string
{
    /** Checked out but not paid yet: nothing is granted, the trial (if any) still governs. */
    case Pending = 'pending';
    case Active = 'active';
    /** A renewal is unpaid; the provider chases it. Nothing is taken away yet. */
    case PastDue = 'past_due';
    /** Suspended for non-payment: read-only. */
    case Suspended = 'suspended';
    /** Ended: read-only. */
    case Canceled = 'canceled';

    /** Whether the subscription has started and the customer gets what it pays for. */
    public function grantsAccess(): bool
    {
        return self::Active === $this || self::PastDue === $this;
    }

    /** Suspended for non-payment or canceled: the customer keeps its data but not the paid plan. */
    public function isLapsed(): bool
    {
        return self::Suspended === $this || self::Canceled === $this;
    }
}
