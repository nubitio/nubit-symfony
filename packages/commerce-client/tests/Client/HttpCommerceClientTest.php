<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Client;

use Nubit\CommerceClient\Client\ChangeRequest;
use Nubit\CommerceClient\Client\HttpCommerceClient;
use Nubit\CommerceClient\ErpConnection;
use Nubit\CommerceClient\Exception\CommerceException;
use Nubit\CommerceClient\Model\ChangeOutcome;
use Nubit\CommerceClient\Model\Quote;
use Nubit\CommerceClient\Tests\Support\ErpStub;
use Nubit\CommerceClient\Tests\Support\FakeSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Moved from Illari's HttpBillingGatewayTest, plus Inbox's purchases. */
final class HttpCommerceClientTest extends TestCase
{
    public function testItAuthenticatesWithTheProductsErpKeyAsBearer(): void
    {
        $erp = new ErpStub(ErpStub::json(['status' => 'active', 'entitled' => true, 'items' => []]));
        $erp->client()->subscription(new FakeSubscriber());

        self::assertSame('GET', $erp->seen[0]['method']);
        self::assertSame('https://erp.test/api/v1/subscriptions/7', $erp->seen[0]['url']);
        self::assertStringContainsString('Authorization: Bearer nbk_product_key', $erp->headers(0));
    }

    public function testACheckoutIsOneSubscriptionInTheErpsCheckoutGroup(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'group_id' => 'g-1',
            'status' => 'open',
            'total_minor' => 25_900,
            'checkout_url' => 'https://erp.test/suscripcion/pago/abc',
            'subscriptions' => [[
                'external_tenant_id' => '7',
                'subscription_id' => 'sub-uuid',
                'total_minor' => 25_900,
            ]],
        ], 201));

        $session = $erp->client()->checkout(
            new FakeSubscriber(),
            ['document_number' => '20111111113', 'name' => 'Centro SAC', 'email' => 'a@b.pe', 'address' => null],
            [['sku' => 'illari.professional', 'quantity' => 1]],
            'https://product.test/ok',
            'https://product.test/no',
            'FUNDADOR',
        );

        self::assertSame('https://erp.test/api/v1/checkout-groups', $erp->seen[0]['url']);
        self::assertSame(
            [
                'customer' => ['documentNumber' => '20111111113', 'name' => 'Centro SAC', 'email' => 'a@b.pe'],
                'subscriptions' => [[
                    'externalTenantId' => '7',
                    'label' => 'Centro',
                    'items' => [['sku' => 'illari.professional', 'quantity' => 1]],
                ]],
                'successUrl' => 'https://product.test/ok',
                'cancelUrl' => 'https://product.test/no',
                'offerCode' => 'FUNDADOR',
            ],
            $erp->body(0),
        );
        self::assertSame('sub-uuid', $session->subscriptionId);
        self::assertSame('https://erp.test/suscripcion/pago/abc', $session->checkoutUrl);
    }

    public function testACheckoutWithoutAnOfferSendsNoOfferCode(): void
    {
        $erp = new ErpStub(ErpStub::json(['total_minor' => 0, 'checkout_url' => 'x', 'subscriptions' => []], 201));

        $erp->client()->checkout(
            new FakeSubscriber(),
            ['document_number' => '12345678', 'name' => 'Ana'],
            [],
            'https://product.test/ok',
            'https://product.test/no',
            '',
        );

        self::assertArrayNotHasKey('offerCode', $erp->body(0));
    }

    public function testAPlanChangeSaysWhatEachAddOnBecomes(): void
    {
        $quote = [
            'effective' => 'now',
            'effective_at' => '2026-12-11T10:00:00+00:00',
            'charge_now_minor' => 9000,
            'carry_minor' => 0,
            'current_period_total_minor' => 25_900,
            'new_period_total_minor' => 40_900,
            'items' => [],
        ];
        $erp = new ErpStub(ErpStub::json(['quote' => $quote]));

        $result = $erp->client()->quote(new FakeSubscriber(), ChangeRequest::plan('illari.premium', [
            'illari.extra-student.professional' => 'illari.extra-student.premium',
            'illari.extra-branch.professional' => '',
        ]));

        self::assertSame(
            '{"kind":"plan","sku":"illari.premium","addons":{"illari.extra-student.professional":"illari.extra-student.premium","illari.extra-branch.professional":""}}',
            $erp->rawBody(0),
        );
        self::assertSame(Quote::IMMEDIATE, $result->effective, 'the ERP says `now`');
    }

    public function testTheCustomerIsChangedInTheErp(): void
    {
        $erp = new ErpStub(
            ErpStub::json([
                'status' => 'active',
                'entitled' => true,
                'items' => [],
                'customer' => [
                    'customer_id' => 42,
                    'document_number' => '20111111113',
                    'name' => 'Centro SAC',
                    'email' => 'a@b.pe',
                ],
            ]),
            ErpStub::json([
                'customer_id' => 42,
                'document_number' => '20111111113',
                'name' => 'Centro Nuevo SAC',
                'email' => 'b@b.pe',
                'phone' => null,
                'address' => null,
                'active' => true,
            ]),
        );

        $customer = $erp->client()->updateCustomer(new FakeSubscriber(), [
            'document_number' => '20111111113',
            'name' => 'Centro Nuevo SAC',
            'email' => 'b@b.pe',
            'address' => '',
        ]);

        self::assertSame(['PATCH', 'https://erp.test/api/v1/customers/42'], [
            $erp->seen[1]['method'],
            $erp->seen[1]['url'],
        ]);
        self::assertSame(
            ['document_number' => '20111111113', 'name' => 'Centro Nuevo SAC', 'email' => 'b@b.pe', 'address' => null],
            $erp->body(1),
            'an emptied address is cleared',
        );
        self::assertSame('RUC', $customer['document_type']);
        self::assertSame('Centro Nuevo SAC', $customer['name']);
    }

    public function testNoSubscriptionIsNullNotAnError(): void
    {
        $erp = new ErpStub(ErpStub::json(['error' => ['code' => 'not_found', 'message' => 'none']], 404));

        self::assertNull($erp->client()->subscription(new FakeSubscriber()));
    }

    public function testASubscriptionStateIsParsedFully(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'status' => 'active',
            'entitled' => true,
            'billing_cycle' => 'monthly',
            'current_period_start' => '2026-11-01T10:00:00+00:00',
            'next_due_at' => '2026-12-01T10:00:00+00:00',
            'cancel_at_period_end' => true,
            'entitlements_version' => 3,
            'entitlements' => ['active_students' => 75, 'sunat' => true],
            'items' => [
                ['sku' => 'illari.professional', 'quantity' => 1, 'unit_price_minor' => 19_900],
                ['sku' => 'illari.extra-student.professional', 'quantity' => 15, 'unit_price_minor' => 400],
            ],
            'pending_change' => [
                'id' => 'c-9',
                'status' => 'awaiting_payment',
                'summary' => 'Alumno adicional: 15 → 25',
                'charge_now_minor' => 2667,
                'payment_path' => '/pay/abc',
                'effective_at' => null,
                'expires_at' => '2026-11-14T10:00:00+00:00',
            ],
            'pending_payment_url' => 'https://billing.test/pay/abc',
            'customer' => [
                'document_type' => 'RUC',
                'document_number' => '20111111113',
                'name' => 'Centro SAC',
                'email' => 'a@b.pe',
                'address' => null,
            ],
        ]));

        $s = $erp->client()->subscription(new FakeSubscriber());
        self::assertNotNull($s);

        self::assertSame('active', $s->status);
        self::assertTrue($s->entitled);
        self::assertTrue($s->cancelAtPeriodEnd);
        self::assertSame(25_900, $s->periodTotalCents());
        self::assertSame(75, $s->entitlements['active_students']);
        self::assertNotNull($s->pendingChange);
        self::assertTrue($s->pendingChange->awaitingPayment());
        self::assertSame(2667, $s->pendingChange->chargeNowCents);
        self::assertSame('Centro SAC', $s->customer['name'] ?? null);
    }

    public function testTheCardAndAPausedStatusAreRead(): void
    {
        $erp = new ErpStub(
            ErpStub::json(['status' => 'paused', 'items' => [], 'card' => ['brand' => 'visa', 'last4' => '4242']]),
            ErpStub::json(['status' => 'active', 'items' => [], 'card' => null]),
        );
        $client = $erp->client();

        $paused = $client->subscription(new FakeSubscriber());
        self::assertNotNull($paused);
        self::assertTrue($paused->isLapsed());
        self::assertFalse($paused->grantsAccess());
        self::assertSame(['brand' => 'visa', 'last4' => '4242'], $paused->card);

        self::assertNull($client->subscription(new FakeSubscriber())?->card);
    }

    public function testACardLinkIsAskedForTheSubscription(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'url' => 'https://nubitlabs.erp.test/suscripcion/9/tarjeta?s=x',
            'expires_at' => '2027-01-04T10:00:00+00:00',
        ]));

        $link = $erp->client()->cardLink(new FakeSubscriber(reference: 'a b'));

        self::assertSame('POST', $erp->seen[0]['method']);
        self::assertSame('https://erp.test/api/v1/subscriptions/a%20b/card-link', $erp->seen[0]['url']);
        self::assertSame('https://nubitlabs.erp.test/suscripcion/9/tarjeta?s=x', $link->url);
        self::assertSame('2027-01-04', $link->expiresAt?->format('Y-m-d'));
    }

    public function testTheCatalogIsForgottenBetweenRequests(): void
    {
        $erp = new ErpStub(
            ErpStub::json(['data' => [['sku' => 'illari.essential', 'name' => 'Esencial', 'price_minor' => 7900]]]),
            ErpStub::json(['data' => [['sku' => 'illari.essential', 'name' => 'Esencial', 'price_minor' => 8900]]]),
        );
        $client = $erp->client();

        $client->catalog();
        $client->catalog();
        self::assertCount(1, $erp->seen, 'one lookup per request');

        $client->reset();
        $client->catalog();
        self::assertCount(2, $erp->seen, 'a long-running worker asks again on the next request');
    }

    public function testRefusalsKeepTheErpsCodeAndAreNotRetryable(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'error' => ['code' => 'change_pending', 'message' => 'There is a change scheduled.'],
        ], 409));

        try {
            $erp->client()->quote(
                new FakeSubscriber(),
                ChangeRequest::quantity('illari.extra-student.professional', 25),
            );
            self::fail('expected a refusal');
        } catch (CommerceException $e) {
            self::assertSame('change_pending', $e->errorCode);
            self::assertSame(409, $e->httpStatus);
            self::assertTrue($e->isRefusal());
            self::assertFalse($e->retryable);
            self::assertSame('There is a change scheduled.', $e->getMessage());
        }
    }

    public function testAnOutageIsRetryable(): void
    {
        $erp = new ErpStub(new MockResponse('', ['error' => 'connection refused']));

        try {
            $erp->client()->charges(new FakeSubscriber());
            self::fail('expected an outage');
        } catch (CommerceException $e) {
            self::assertTrue($e->retryable);
            self::assertFalse($e->isRefusal());
            self::assertNull($e->errorCode);
        }
    }

    public function testAServerErrorIsRetryableToo(): void
    {
        $erp = new ErpStub(ErpStub::json(['error' => ['code' => 'internal', 'message' => 'boom']], 503));

        try {
            $erp->client()->catalog();
            self::fail('expected an error');
        } catch (CommerceException $e) {
            self::assertTrue($e->retryable);
            self::assertSame(503, $e->httpStatus);
        }
    }

    public function testChangesCarryTheIdempotencyKeyAndTheBody(): void
    {
        $quote = [
            'effective' => 'now',
            'charge_now_minor' => 2667,
            'carry_minor' => 0,
            'current_period_total_minor' => 25_900,
            'new_period_total_minor' => 29_900,
        ];
        $state = ['status' => 'active', 'entitled' => true, 'items' => []];
        $erp = new ErpStub(ErpStub::json([
            'change_id' => 'c-1',
            'status' => 'applied',
            'quote' => $quote,
            'payment_url' => null,
            'subscription' => $state,
        ], 201));

        $outcome = $erp->client()->change(
            new FakeSubscriber(),
            ChangeRequest::quantity('illari.extra-student.professional', 25),
            'key-123',
        );

        self::assertSame('https://erp.test/api/v1/subscriptions/7/changes', $erp->seen[0]['url']);
        self::assertStringContainsString('Idempotency-Key: key-123', $erp->headers(0));
        self::assertSame(
            '{"kind":"quantity","sku":"illari.extra-student.professional","quantity":25}',
            $erp->rawBody(0),
        );
        self::assertSame(ChangeOutcome::APPLIED, $outcome->status, 'the ERP charged the card at once');
        self::assertSame(2667, $outcome->quote->chargeNowCents);
        self::assertNull($outcome->paymentUrl);
    }

    public function testAPurchaseOfPacksCarriesItsItemsAndTheIdempotencyKey(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'charge_id' => 'sale-9',
            'status' => 'paid',
            'total_minor' => 4900,
            'items' => [['sku' => 'inbox.pack-5k', 'quantity' => 1]],
        ], 201));

        $outcome = $erp->client()->purchase(
            new FakeSubscriber(),
            [['sku' => 'inbox.pack-5k', 'quantity' => 1]],
            'buy-1',
        );

        self::assertSame('https://erp.test/api/v1/subscriptions/7/purchases', $erp->seen[0]['url']);
        self::assertStringContainsString('Idempotency-Key: buy-1', $erp->headers(0));
        self::assertSame(['items' => [['sku' => 'inbox.pack-5k', 'quantity' => 1]]], $erp->body(0));
        self::assertTrue($outcome->isPaid());
        self::assertSame('sale-9', $outcome->chargeId);
        self::assertSame(4900, $outcome->totalCents);
    }

    public function testTheCatalogIsFetchedOncePerInstance(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'data' => [[
                'sku' => 'illari.essential',
                'name' => 'Illari Esencial',
                'kind' => 'plan',
                'price_minor' => 7900,
                'grants' => ['active_students' => 20],
            ]],
        ]));
        $client = $erp->client();

        $first = $client->catalog();
        $client->catalog();

        self::assertCount(1, $erp->seen);
        self::assertSame(7900, $first[0]->priceCents);
    }

    public function testNothingIsSentWhileItIsNotConfigured(): void
    {
        $client = new HttpCommerceClient(new MockHttpClient(), new ErpConnection('https://erp.test', '', 'whsec_x'));

        self::assertFalse($client->isConfigured());
        try {
            $client->charges(new FakeSubscriber());
            self::fail('expected not configured');
        } catch (CommerceException $e) {
            self::assertSame('not_configured', $e->errorCode);
            self::assertStringContainsString('api_key', $e->getMessage());
        }
    }

    public function testThePdfIsTheVouchersPublicPdfFetchedWithoutTheKey(): void
    {
        $charge = [
            'id' => 'sale-1',
            'source' => 'renewal',
            'status' => 'paid',
            'total_minor' => 25_900,
            'created_at' => '2026-12-01T10:00:00+00:00',
            'document' => [
                'number' => 'B001-00000012',
                'pdf_available' => true,
                'pdf_url' => 'https://erp.test/r/abc.pdf',
            ],
        ];
        $erp = new ErpStub(ErpStub::json(['data' => [$charge]]), new MockResponse('%PDF-1.4 bytes', [
            'http_code' => 200,
        ]));

        self::assertSame('%PDF-1.4 bytes', $erp->client()->chargePdf(new FakeSubscriber(), 'sale-1'));
        self::assertSame('https://erp.test/api/v1/subscriptions/7/charges', $erp->seen[0]['url']);
        self::assertSame('https://erp.test/r/abc.pdf', $erp->seen[1]['url']);
        self::assertStringNotContainsString('Bearer', $erp->headers(1));
    }

    public function testAChargeWithoutAVoucherHasNoPdf(): void
    {
        $erp = new ErpStub(ErpStub::json([
            'data' => [[
                'id' => 'sale-2',
                'source' => 'renewal',
                'status' => 'open',
                'total_minor' => 25_900,
                'created_at' => '2026-12-01T10:00:00+00:00',
                'document' => null,
            ]],
        ]));

        try {
            $erp->client()->chargePdf(new FakeSubscriber(), 'sale-2');
            self::fail('expected not found');
        } catch (CommerceException $e) {
            self::assertSame(404, $e->httpStatus);
        }
    }

    public function testTheReferenceIsEncodedInThePath(): void
    {
        $erp = new ErpStub(ErpStub::json(['status' => 'active', 'items' => []]));

        $erp->client()->subscription(new FakeSubscriber('acme/2'));

        self::assertSame('https://erp.test/api/v1/subscriptions/acme%2F2', $erp->seen[0]['url']);
    }
}
