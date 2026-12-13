<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Subscription;

use Nubit\CommerceClient\Model\SubscriptionState;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Makes a subscriber look like the subscription the ERP describes. The ERP always sends the full state, so applying it
 * is idempotent, and a state older than the one already applied is ignored: a retried webhook arriving after a newer
 * one cannot move a subscriber backwards. The only code that writes the billing fields of a subscriber the ERP manages.
 *
 * `pending` (checkout not paid yet), `suspended` and `canceled` are recorded but grant nothing: what they take away is
 * read by {@see \Nubit\CommerceClient\Access\AccessPolicy}. `active` and `past_due` are handed to the product's
 * {@see EntitlementGranter}.
 */
final readonly class SubscriptionApplier
{
    public function __construct(
        private SubscriberStore $store,
        private ?EntitlementGranter $granter = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /** @return bool whether the state was applied (false: it was older than what the subscriber already has, or unreadable) */
    public function apply(Subscriber $subscriber, SubscriptionState $state, \DateTimeImmutable $eventAt): bool
    {
        $last = $subscriber->billingEventAt();
        if (null !== $last && $eventAt < $last) {
            $this->logger->info('ERP state ignored: older than the one applied', [
                'subscriber' => $subscriber->billingReference(),
                'event_at' => $eventAt->format(\DATE_ATOM),
                'applied_at' => $last->format(\DATE_ATOM),
            ]);

            return false;
        }
        if ('' === $state->status) {
            $this->logger->error('ERP state without a status', ['subscriber' => $subscriber->billingReference()]);

            return false;
        }

        $subscriber->recordBilling(
            $state->status,
            self::local($eventAt) ?? $eventAt,
            self::local($state->nextDueAt),
            $state->cancelAtPeriodEnd,
        );
        if ($state->grantsAccess()) {
            $this->granter?->grant($subscriber, $state);
        }
        $this->store->save($subscriber);

        return true;
    }

    /**
     * Products store local time (America/Lima as PHP's default time zone): a date from the ERP, with its UTC offset, is
     * converted before it is written, so comparisons against `new \DateTimeImmutable()` hold after a round trip.
     */
    public static function local(?\DateTimeImmutable $date): ?\DateTimeImmutable
    {
        return $date?->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
