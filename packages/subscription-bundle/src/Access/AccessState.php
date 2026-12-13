<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Access;

/** Where a subscriber stands, as far as what it may do depends on paying. */
enum AccessState: string
{
    /** Neither a billing provider nor a trial governs it (a customer set up by hand): nothing is restricted. */
    case Unmanaged = 'unmanaged';
    case Trialing = 'trialing';
    /** The trial ended without a paid subscription: read-only. */
    case TrialExpired = 'trial_expired';
    case Active = 'active';
    /** A renewal is unpaid; the provider chases it and suspends on its own schedule. Nothing is restricted yet. */
    case PastDue = 'past_due';
    /** Suspended for non-payment or canceled: read-only. */
    case Lapsed = 'lapsed';

    public function isReadOnly(): bool
    {
        return self::TrialExpired === $this || self::Lapsed === $this;
    }
}
