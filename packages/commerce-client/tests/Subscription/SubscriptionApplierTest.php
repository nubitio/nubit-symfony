<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Subscription;

use Nubit\CommerceClient\Model\SubscriptionState;
use Nubit\CommerceClient\Subscription\SubscriptionApplier;
use Nubit\CommerceClient\Tests\Support\FakeSubscriber;
use Nubit\CommerceClient\Tests\Support\InMemorySubscriberStore;
use Nubit\CommerceClient\Tests\Support\RecordingGranter;
use PHPUnit\Framework\TestCase;

/** The ERP tells the product what a subscription is; the product applies it, in order, and nothing else changes it. */
final class SubscriptionApplierTest extends TestCase
{
    private static function state(string $status, bool $cancel = false): SubscriptionState
    {
        return SubscriptionState::fromArray([
            'status' => $status,
            'entitled' => \in_array($status, ['active', 'past_due'], true),
            'next_due_at' => '2026-12-01T10:00:00+00:00',
            'cancel_at_period_end' => $cancel,
            'items' => [['sku' => 'illari.professional', 'quantity' => 1, 'unit_price_minor' => 19_900]],
        ]);
    }

    private static function applier(InMemorySubscriberStore $store, ?RecordingGranter $granter = null): SubscriptionApplier
    {
        return new SubscriptionApplier($store, $granter);
    }

    public function testAnActivationIsRecordedGrantedAndSaved(): void
    {
        $subscriber = new FakeSubscriber();
        $store = new InMemorySubscriberStore($subscriber);
        $granter = new RecordingGranter();
        $at = new \DateTimeImmutable('2026-11-01T10:00:00+00:00');

        $applied = self::applier($store, $granter)->apply($subscriber, self::state('active', true), $at);

        self::assertTrue($applied);
        self::assertSame('active', $subscriber->status);
        self::assertTrue($subscriber->cancelAtPeriodEnd);
        self::assertSame('2026-12-01T10:00:00+00:00', $subscriber->nextDueAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM));
        self::assertEquals($at, $subscriber->eventAt);
        self::assertSame([['7', 'active']], $granter->granted);
        self::assertSame(['7'], $store->saved);
    }

    public function testDatesAreStoredInTheLocalTimeZone(): void
    {
        $subscriber = new FakeSubscriber();

        self::applier(new InMemorySubscriberStore($subscriber))->apply(
            $subscriber,
            self::state('active'),
            new \DateTimeImmutable('2026-11-01T10:00:00+00:00'),
        );

        self::assertSame(date_default_timezone_get(), $subscriber->nextDueAt?->getTimezone()->getName());
        self::assertSame(date_default_timezone_get(), $subscriber->eventAt?->getTimezone()->getName());
    }

    public function testAnOlderEventNeverMovesASubscriberBackwards(): void
    {
        $now = new \DateTimeImmutable('2026-12-12T10:00:00+00:00');
        $subscriber = new FakeSubscriber(status: 'suspended', eventAt: $now);
        $granter = new RecordingGranter();
        $store = new InMemorySubscriberStore($subscriber);

        // The activation that came first is retried by the ERP after the suspension was applied.
        $applied = self::applier($store, $granter)->apply($subscriber, self::state('active'), $now->modify('-1 hour'));

        self::assertFalse($applied);
        self::assertSame('suspended', $subscriber->status);
        self::assertSame([], $granter->granted);
        self::assertSame([], $store->saved);
    }

    public function testTheSameEventTwiceIsHarmless(): void
    {
        $subscriber = new FakeSubscriber();
        $applier = new SubscriptionApplier(new InMemorySubscriberStore($subscriber));
        $at = new \DateTimeImmutable('2026-11-01T10:00:00+00:00');

        self::assertTrue($applier->apply($subscriber, self::state('active'), $at));
        self::assertTrue($applier->apply($subscriber, self::state('active'), $at), 'same moment: applied again, same result');
        self::assertSame('active', $subscriber->status);
    }

    public function testALapsedOrPendingStateIsRecordedButGrantsNothing(): void
    {
        foreach (['pending', 'suspended', 'canceled'] as $status) {
            $subscriber = new FakeSubscriber();
            $granter = new RecordingGranter();

            self::applier(new InMemorySubscriberStore($subscriber), $granter)->apply(
                $subscriber,
                self::state($status),
                new \DateTimeImmutable(),
            );

            self::assertSame($status, $subscriber->status);
            self::assertSame([], $granter->granted, $status);
        }
    }

    public function testPastDueKeepsWhatWasPaidFor(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');
        $granter = new RecordingGranter();

        self::applier(new InMemorySubscriberStore($subscriber), $granter)->apply(
            $subscriber,
            self::state('past_due'),
            new \DateTimeImmutable(),
        );

        self::assertSame([['7', 'past_due']], $granter->granted);
    }

    public function testAStateWithoutStatusIsIgnored(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');

        $applied = self::applier(new InMemorySubscriberStore($subscriber))->apply(
            $subscriber,
            SubscriptionState::fromArray([]),
            new \DateTimeImmutable(),
        );

        self::assertFalse($applied);
        self::assertSame('active', $subscriber->status);
    }
}
