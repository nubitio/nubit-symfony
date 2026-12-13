<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Subscription;

use Nubit\SubscriptionBundle\Provider\BillingProvider;
use Nubit\SubscriptionBundle\Provider\BillingProviderException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The safety net under the webhooks: asks the billing provider for the state of every subscriber it manages and applies
 * it. A webhook that was lost (the product was down longer than the provider retries, a secret was rotated) is healed
 * on the next run, so nobody is left suspended after paying, or active after being suspended. Run it hourly
 * (`nubit:subscription:reconcile`).
 */
final readonly class Reconciler
{
    public function __construct(
        private BillingProvider $provider,
        private SubscriberStore $store,
        private SubscriptionApplier $applier,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * `changed` counts subscribers whose status the run corrected.
     *
     * @return array{checked: int, changed: int, failed: int}
     */
    public function run(\DateTimeImmutable $now): array
    {
        $result = ['checked' => 0, 'changed' => 0, 'failed' => 0];
        if (!$this->provider->isConfigured()) {
            return $result;
        }

        foreach ($this->store->managed() as $subscriber) {
            ++$result['checked'];
            try {
                $state = $this->provider->fetch($subscriber);
            } catch (BillingProviderException $e) {
                ++$result['failed'];
                $this->logger->warning('Reconciliation failed for a subscriber', [
                    'subscriber' => $subscriber->billingReference(),
                    'retryable' => $e->retryable,
                    'code' => $e->errorCode,
                    'exception' => $e,
                ]);
                if ($e->retryable) {
                    break; // the provider is down: the next run tries again, no point asking for every other subscriber now
                }

                continue;
            }
            if (null === $state) {
                $this->logger->notice('The billing provider has no subscription for a managed subscriber', [
                    'subscriber' => $subscriber->billingReference(),
                    'status' => $subscriber->billingStatus(),
                ]);

                continue;
            }
            $before = $subscriber->billingStatus();
            // "Now" is the reading time: a webhook emitted before this moment is older than what was just read.
            if ($this->applier->apply($subscriber, $state, $now) && $before !== $state->status->value) {
                ++$result['changed'];
                $this->logger->warning('Reconciliation corrected a subscriber the webhooks had not', [
                    'subscriber' => $subscriber->billingReference(),
                    'from' => $before,
                    'to' => $state->status->value,
                ]);
            }
        }

        return $result;
    }
}
