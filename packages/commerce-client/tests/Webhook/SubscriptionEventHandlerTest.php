<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Webhook;

use Nubit\CommerceClient\Subscription\SubscriptionApplier;
use Nubit\CommerceClient\Tests\Support\ErpStub;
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

    public function testWithRefetchTheStateIsReadFromTheErpNotFromTheEvent(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');
        $store = new InMemorySubscriberStore($subscriber);
        $erp = new ErpStub(ErpStub::json(['status' => 'suspended', 'items' => []]));
        $handler = new SubscriptionEventHandler(
            $store,
            new SubscriptionApplier($store),
            client: $erp->client(),
            refetch: true,
        );
        $receivedAt = new \DateTimeImmutable('2026-12-12T10:05:00+00:00');

        // The event says active, but it is late: the ERP has suspended the subscription since.
        $outcome = $handler->handle(self::event('subscription.updated', [
            'external_tenant_id' => '7',
            'status' => 'active',
            'items' => [],
        ]), $receivedAt);

        self::assertSame(HandleOutcome::Applied, $outcome);
        self::assertSame('suspended', $subscriber->status);
        self::assertSame('https://erp.test/api/v1/subscriptions/7', $erp->seen[0]['url']);
        self::assertEquals($receivedAt, $subscriber->eventAt, 'a state read now is dated when it was read');
    }

    public function testWithRefetchAnUnreachableErpChangesNothing(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');
        $store = new InMemorySubscriberStore($subscriber);
        $erp = new ErpStub(ErpStub::json(['error' => ['code' => 'unavailable', 'message' => 'down']], 503));
        $handler = new SubscriptionEventHandler(
            $store,
            new SubscriptionApplier($store),
            client: $erp->client(),
            refetch: true,
        );

        $outcome = $handler->handle(self::event('subscription.updated', [
            'external_tenant_id' => '7',
            'status' => 'suspended',
            'items' => [],
        ]));

        self::assertSame(HandleOutcome::Unreadable, $outcome);
        self::assertSame('active', $subscriber->status);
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
