<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Subscription;

use Nubit\CommerceClient\Client\CommerceClient;
use Nubit\CommerceClient\ErpConnection;
use Nubit\CommerceClient\Subscription\Reconciler;
use Nubit\CommerceClient\Subscription\SubscriptionApplier;
use Nubit\CommerceClient\Tests\Support\ErpStub;
use Nubit\CommerceClient\Tests\Support\FakeSubscriber;
use Nubit\CommerceClient\Tests\Support\InMemorySubscriberStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The safety net under the webhooks: a lost webhook is healed on the next run. */
final class ReconcilerTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function state(string $status): array
    {
        return ['status' => $status, 'entitled' => 'active' === $status, 'items' => []];
    }

    /** @return array{checked: int, changed: int, failed: int} */
    private static function reconcile(CommerceClient $client, InMemorySubscriberStore $store): array
    {
        $reconciler = new Reconciler($client, $store, new SubscriptionApplier($store));

        return $reconciler->run(new \DateTimeImmutable());
    }

    public function testALostSuspensionIsHealed(): void
    {
        $paid = new FakeSubscriber('1', status: 'active');
        $lost = new FakeSubscriber('2', status: 'active');
        $store = new InMemorySubscriberStore($paid, $lost);
        $erp = new ErpStub(ErpStub::json(self::state('active')), ErpStub::json(self::state('suspended')));

        $result = self::reconcile($erp->client(), $store);

        self::assertSame(['checked' => 2, 'changed' => 1, 'failed' => 0], $result);
        self::assertSame('suspended', $lost->status);
        self::assertSame('active', $paid->status);
        self::assertSame('https://erp.test/api/v1/subscriptions/2', $erp->seen[1]['url']);
    }

    public function testAnOutageStopsTheRunForTheNextOne(): void
    {
        $store = new InMemorySubscriberStore(new FakeSubscriber('1'), new FakeSubscriber('2'), new FakeSubscriber('3'));
        $erp = new ErpStub(new MockResponse('', ['error' => 'connection refused']));

        $result = self::reconcile($erp->client(), $store);

        self::assertSame(['checked' => 1, 'changed' => 0, 'failed' => 1], $result);
        self::assertCount(1, $erp->seen, 'no point asking for every other subscriber while the ERP is down');
    }

    public function testARefusalForOneSubscriberDoesNotStopTheOthers(): void
    {
        $store = new InMemorySubscriberStore(new FakeSubscriber('1'), new FakeSubscriber('2', status: 'pending'));
        $erp = new ErpStub(ErpStub::json(['error' => [
            'code' => 'forbidden',
            'message' => 'not this product',
        ]], 403), ErpStub::json(self::state('active')));

        $result = self::reconcile($erp->client(), $store);

        self::assertSame(['checked' => 2, 'changed' => 1, 'failed' => 1], $result);
    }

    public function testASubscriberTheErpDoesNotKnowIsLeftAlone(): void
    {
        $subscriber = new FakeSubscriber(status: 'active');
        $store = new InMemorySubscriberStore($subscriber);
        $erp = new ErpStub(ErpStub::json(['error' => ['code' => 'not_found', 'message' => 'none']], 404));

        $result = self::reconcile($erp->client(), $store);

        self::assertSame(['checked' => 1, 'changed' => 0, 'failed' => 0], $result);
        self::assertSame('active', $subscriber->status);
        self::assertSame([], $store->saved);
    }

    public function testNothingRunsWhileTheErpIsNotConnected(): void
    {
        $store = new InMemorySubscriberStore(new FakeSubscriber());
        $erp = new ErpStub();

        $result = self::reconcile($erp->client(new ErpConnection('', '', '')), $store);

        self::assertSame(['checked' => 0, 'changed' => 0, 'failed' => 0], $result);
        self::assertSame([], $erp->seen);
    }
}
