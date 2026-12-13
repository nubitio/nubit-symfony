<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Support;

use Nubit\SubscriptionBundle\Subscription\Subscriber;
use Nubit\SubscriptionBundle\Subscription\SubscriberStore;

final class InMemorySubscriberStore implements SubscriberStore
{
    /** @var array<string, Subscriber> */
    private array $subscribers = [];

    /** @var list<string> references saved, in order */
    public array $saved = [];

    public function __construct(Subscriber ...$subscribers)
    {
        foreach ($subscribers as $subscriber) {
            $this->subscribers[$subscriber->billingReference()] = $subscriber;
        }
    }

    public function find(string $reference): ?Subscriber
    {
        return $this->subscribers[$reference] ?? null;
    }

    public function managed(): iterable
    {
        return array_values($this->subscribers);
    }

    public function save(Subscriber $subscriber): void
    {
        $this->saved[] = $subscriber->billingReference();
    }
}
