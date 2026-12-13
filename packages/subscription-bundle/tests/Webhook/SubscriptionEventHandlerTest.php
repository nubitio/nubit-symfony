<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Webhook;

use Nubit\SubscriptionBundle\Subscription\SubscriptionApplier;
use Nubit\SubscriptionBundle\Subscription\SubscriptionState;
use Nubit\SubscriptionBundle\Subscription\SubscriptionStatus;
use Nubit\SubscriptionBundle\Tests\Support\FakeSubscriber;
use Nubit\SubscriptionBundle\Tests\Support\InMemorySubscriberStore;
use Nubit\SubscriptionBundle\Webhook\HandleOutcome;
use Nubit\SubscriptionBundle\Webhook\ProviderEvent;
use Nubit\SubscriptionBundle\Webhook\SubscriptionEventHandler;
use PHPUnit\Framework\TestCase;

final class SubscriptionEventHandlerTest extends TestCase
{
    private static function event(
        string $reference,
        ?SubscriptionStatus $status,
        string $at = '2026-12-12T10:00:00+00:00',
        bool $aboutSubscription = true,
    ): ProviderEvent {
        return new ProviderEvent(
            'evt_1',
            'subscription.updated',
            new \DateTimeImmutable($at),
            $reference,
            null === $status ? null : new SubscriptionState($status),
            aboutSubscription: $aboutSubscription,
        );
    }

    private static function handler(FakeSubscriber ...$subscribers): SubscriptionEventHandler
    {
        $store = new InMemorySubscriberStore(...$subscribers);

        return new SubscriptionEventHandler($store, new SubscriptionApplier($store));
    }

    public function testASubscriptionEventIsAppliedToItsSubscriber(): void
    {
        $subscriber = new FakeSubscriber();

        $outcome = self::handler($subscriber)->handle(self::event('7', SubscriptionStatus::Active));

        self::assertSame(HandleOutcome::Applied, $outcome);
        self::assertSame('active', $subscriber->status);
        self::assertSame(
            '2026-12-12T10:00:00+00:00',
            $subscriber->eventAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            'the event is dated by the provider, not by when it arrived',
        );
    }

    public function testTheSameDeliveryTwiceChangesNothingMore(): void
    {
        $subscriber = new FakeSubscriber();
        $handler = self::handler($subscriber);
        $event = self::event('7', SubscriptionStatus::Active);

        $handler->handle($event);
        $handler->handle($event);

        self::assertSame('active', $subscriber->status);
        self::assertSame(2, $subscriber->recorded, 'recorded again, to the same values');
    }

    public function testAnOlderEventIsStale(): void
    {
        $subscriber = new FakeSubscriber(
            status: 'suspended',
            eventAt: new \DateTimeImmutable('2026-12-12T11:00:00+00:00'),
        );

        $outcome = self::handler($subscriber)->handle(self::event('7', SubscriptionStatus::Active));

        self::assertSame(HandleOutcome::Stale, $outcome);
        self::assertSame('suspended', $subscriber->status);
    }

    public function testAnUnknownSubscriberIsDropped(): void
    {
        $outcome = self::handler(new FakeSubscriber())->handle(self::event('999', SubscriptionStatus::Active));

        self::assertSame(HandleOutcome::UnknownSubscriber, $outcome);
    }

    public function testOtherEventsAreLeftToTheProduct(): void
    {
        $outcome = self::handler(new FakeSubscriber())
            ->handle(new ProviderEvent('evt_2', 'purchase.paid', null, '7'));

        self::assertSame(HandleOutcome::NotASubscriptionEvent, $outcome);
    }

    public function testASubscriptionEventWithoutAStateIsUnreadable(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');

        $outcome = self::handler($subscriber)->handle(self::event('7', null));

        self::assertSame(HandleOutcome::Unreadable, $outcome);
        self::assertSame('active', $subscriber->status);
    }
}
