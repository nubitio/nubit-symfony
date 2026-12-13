<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Webhook;

use Nubit\CommerceClient\Subscription\SubscriptionApplier;
use Nubit\CommerceClient\Tests\Support\FakeSubscriber;
use Nubit\CommerceClient\Tests\Support\InMemorySubscriberStore;
use Nubit\CommerceClient\Webhook\HandleOutcome;
use Nubit\CommerceClient\Webhook\SubscriptionEventHandler;
use Nubit\CommerceClient\Webhook\WebhookEvent;
use PHPUnit\Framework\TestCase;

final class SubscriptionEventHandlerTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private static function event(string $type, array $data, string $at = '2026-12-12T10:00:00+00:00'): WebhookEvent
    {
        return WebhookEvent::fromJson(json_encode(
            [
                'id' => 'evt_' . $type,
                'type' => $type,
                'created_at' => $at,
                'data' => $data,
            ],
            \JSON_THROW_ON_ERROR,
        ));
    }

    private static function handler(FakeSubscriber ...$subscribers): SubscriptionEventHandler
    {
        $store = new InMemorySubscriberStore(...$subscribers);

        return new SubscriptionEventHandler($store, new SubscriptionApplier($store));
    }

    public function testASubscriptionEventIsAppliedToItsSubscriber(): void
    {
        $subscriber = new FakeSubscriber();

        $outcome = self::handler($subscriber)
            ->handle(self::event('subscription.activated', [
                'external_tenant_id' => '7',
                'status' => 'active',
                'items' => [],
            ]));

        self::assertSame(HandleOutcome::Applied, $outcome);
        self::assertSame('active', $subscriber->status);
        self::assertSame(
            '2026-12-12T10:00:00+00:00',
            $subscriber->eventAt?->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            'the event is dated by the ERP, not by when it arrived',
        );
    }

    public function testAnOlderEventIsStale(): void
    {
        $subscriber = new FakeSubscriber(
            status: 'suspended',
            eventAt: new \DateTimeImmutable('2026-12-12T11:00:00+00:00'),
        );

        $outcome = self::handler($subscriber)
            ->handle(self::event('subscription.activated', [
                'external_tenant_id' => '7',
                'status' => 'active',
            ]));

        self::assertSame(HandleOutcome::Stale, $outcome);
        self::assertSame('suspended', $subscriber->status);
    }

    public function testAnUnknownSubscriberIsDropped(): void
    {
        $outcome = self::handler(new FakeSubscriber())
            ->handle(self::event('subscription.updated', [
                'external_tenant_id' => '999',
                'status' => 'active',
            ]));

        self::assertSame(HandleOutcome::UnknownSubscriber, $outcome);
    }

    public function testOtherEventsAreLeftToTheProduct(): void
    {
        $outcome = self::handler(new FakeSubscriber())
            ->handle(self::event('purchase.paid', [
                'external_tenant_id' => '7',
            ]));

        self::assertSame(HandleOutcome::NotASubscriptionEvent, $outcome);
    }

    public function testASubscriptionEventWithoutAStateIsUnreadable(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');

        $outcome = self::handler($subscriber)
            ->handle(self::event('subscription.updated', [
                'external_tenant_id' => '7',
            ]));

        self::assertSame(HandleOutcome::Unreadable, $outcome);
        self::assertSame('active', $subscriber->status);
    }
}
