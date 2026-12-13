<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Access;

use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Nubit\SubscriptionBundle\Subscription\SubscriptionStatus;

/**
 * Reads a subscriber's {@see AccessState}. The provider's status wins over the trial: a subscriber that pays is not read-only
 * because an old trial date is still set, and one whose subscription lapsed is read-only even within its trial dates.
 * A `pending` subscription (checkout not paid yet) changes nothing: the trial, if any, still governs.
 */
final class AccessPolicy
{
    public function state(Subscriber $subscriber, \DateTimeImmutable $now): AccessState
    {
        $state = match (SubscriptionStatus::tryFrom($subscriber->billingStatus() ?? '')) {
            SubscriptionStatus::Active => AccessState::Active,
            SubscriptionStatus::PastDue => AccessState::PastDue,
            SubscriptionStatus::Suspended, SubscriptionStatus::Canceled => AccessState::Lapsed,
            SubscriptionStatus::Pending, null => null,
        };
        if (null !== $state) {
            return $state;
        }
        $trialEndsAt = $subscriber->trialEndsAt();
        if (null === $trialEndsAt) {
            return AccessState::Unmanaged;
        }

        return $trialEndsAt > $now ? AccessState::Trialing : AccessState::TrialExpired;
    }

    public function isReadOnly(Subscriber $subscriber, \DateTimeImmutable $now): bool
    {
        return $this->state($subscriber, $now)->isReadOnly();
    }
}
