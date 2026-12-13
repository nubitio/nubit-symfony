<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Subscription;

use Nubit\SubscriptionBundle\Provider\BillingProviderException;
use Nubit\SubscriptionBundle\Subscription\Reconciler;
use Nubit\SubscriptionBundle\Subscription\SubscriptionApplier;
use Nubit\SubscriptionBundle\Subscription\SubscriptionState;
use Nubit\SubscriptionBundle\Subscription\SubscriptionStatus;
use Nubit\SubscriptionBundle\Tests\Support\FakeProvider;
use Nubit\SubscriptionBundle\Tests\Support\FakeSubscriber;
use Nubit\SubscriptionBundle\Tests\Support\InMemorySubscriberStore;
use PHPUnit\Framework\TestCase;

/** The safety net under the webhooks: a lost webhook is healed on the next run. */
final class ReconcilerTest extends TestCase
{
    private static function state(SubscriptionStatus $status): SubscriptionState
    {
        return new SubscriptionState($status);
    }

    /** @return array{checked: int, changed: int, failed: int} */
    private static function reconcile(FakeProvider $provider, InMemorySubscriberStore $store): array
    {
        $reconciler = new Reconciler($provider, $store, new SubscriptionApplier($store));

        return $reconciler->run(new \DateTimeImmutable());
    }

    public function testALostSuspensionIsHealed(): void
    {
        $paid = new FakeSubscriber('1', status: 'active');
        $lost = new FakeSubscriber('2', status: 'active');
        $store = new InMemorySubscriberStore($paid, $lost);
        $provider = new FakeProvider([
            '1' => self::state(SubscriptionStatus::Active),
            '2' => self::state(SubscriptionStatus::Suspended),
        ]);

        $result = self::reconcile($provider, $store);

        self::assertSame(['checked' => 2, 'changed' => 1, 'failed' => 0], $result);
        self::assertSame('suspended', $lost->status);
        self::assertSame('active', $paid->status);
        self::assertSame(['1', '2'], $provider->asked);
    }

    public function testAnOutageStopsTheRunForTheNextOne(): void
    {
        $store = new InMemorySubscriberStore(new FakeSubscriber('1'), new FakeSubscriber('2'), new FakeSubscriber('3'));
        $provider = new FakeProvider(['1' => new BillingProviderException('connection refused', retryable: true)]);

        $result = self::reconcile($provider, $store);

        self::assertSame(['checked' => 1, 'changed' => 0, 'failed' => 1], $result);
        self::assertSame(
            ['1'],
            $provider->asked,
            'no point asking for every other subscriber while the provider is down',
        );
    }

    public function testARefusalForOneSubscriberDoesNotStopTheOthers(): void
    {
        $store = new InMemorySubscriberStore(new FakeSubscriber('1'), new FakeSubscriber('2', status: 'pending'));
        $provider = new FakeProvider([
            '1' => new BillingProviderException('not this product', 'forbidden', 403),
            '2' => self::state(SubscriptionStatus::Active),
        ]);

        $result = self::reconcile($provider, $store);

        self::assertSame(['checked' => 2, 'changed' => 1, 'failed' => 1], $result);
    }

    public function testASubscriberTheProviderDoesNotKnowIsLeftAlone(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');
        $store = new InMemorySubscriberStore($subscriber);

        $result = self::reconcile(new FakeProvider(), $store);

        self::assertSame(['checked' => 1, 'changed' => 0, 'failed' => 0], $result);
        self::assertSame('active', $subscriber->status);
        self::assertSame([], $store->saved);
    }

    public function testNothingRunsWhileTheProviderIsNotSetUp(): void
    {
        $store = new InMemorySubscriberStore(new FakeSubscriber());
        $provider = new FakeProvider(configured: false);

        $result = self::reconcile($provider, $store);

        self::assertSame(['checked' => 0, 'changed' => 0, 'failed' => 0], $result);
        self::assertSame([], $provider->asked);
    }
}
