<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Subscription;

/** Where the product keeps its subscribers. Usually a few lines over its Doctrine repository. */
interface SubscriberStore
{
    /** The subscriber the ERP calls `$reference`, or null when there is none (a deleted tenant, another product's id). */
    public function find(string $reference): ?Subscriber;

    /**
     * Every subscriber the ERP manages (a non-null {@see Subscriber::billingStatus()}), for the reconciliation.
     *
     * @return iterable<Subscriber>
     */
    public function managed(): iterable;

    /** Persists what {@see SubscriptionApplier} changed (e.g. `$entityManager->flush()`). */
    public function save(Subscriber $subscriber): void;
}
