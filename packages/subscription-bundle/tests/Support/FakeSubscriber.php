<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Support;

use Nubit\SubscriptionBundle\Subscription\Subscriber;

/** A product's tenant, as little as the package needs of it. */
final class FakeSubscriber implements Subscriber
{
    public ?\DateTimeImmutable $nextDueAt = null;
    public bool $cancelAtPeriodEnd = false;
    public int $recorded = 0;

    public function __construct(
        public string $reference = '7',
        public string $label = 'Centro',
        public ?string $status = null,
        public ?\DateTimeImmutable $eventAt = null,
        public ?\DateTimeImmutable $trialEnd = null,
    ) {}

    public function billingReference(): string
    {
        return $this->reference;
    }

    public function billingLabel(): string
    {
        return $this->label;
    }

    public function billingStatus(): ?string
    {
        return $this->status;
    }

    public function billingEventAt(): ?\DateTimeImmutable
    {
        return $this->eventAt;
    }

    public function recordBilling(
        string $status,
        \DateTimeImmutable $eventAt,
        ?\DateTimeImmutable $nextDueAt,
        bool $cancelAtPeriodEnd,
    ): void {
        $this->status = $status;
        $this->eventAt = $eventAt;
        $this->nextDueAt = $nextDueAt;
        $this->cancelAtPeriodEnd = $cancelAtPeriodEnd;
        ++$this->recorded;
    }

    public function trialEndsAt(): ?\DateTimeImmutable
    {
        return $this->trialEnd;
    }
}
