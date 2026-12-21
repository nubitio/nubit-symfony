<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests\Webhook;

use Nubit\CommerceClient\ErpConnection;
use Nubit\CommerceClient\Webhook\SignatureVerifier;
use Nubit\CommerceClient\Webhook\WebhookReceiver;
use Nubit\CommerceClient\Webhook\WebhookRefused;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** The ERP's scheme: `Nb-Signature: t=<unix>,v1=<hex hmac-sha256 of "t.body">`, five minutes of tolerance. */
final class WebhookReceiverTest extends TestCase
{
    private const string SECRET = 'whsec_billing_test';
    private const int NOW = 1_765_600_000;

    private static function body(): string
    {
        return json_encode(
            [
                'id' => 'evt_1',
                'type' => 'subscription.activated',
                'created_at' => '2026-12-12T10:00:00+00:00',
                'data' => ['external_tenant_id' => '7', 'status' => 'active', 'items' => []],
            ],
            \JSON_THROW_ON_ERROR,
        );
    }

    private static function receiver(string $secret = self::SECRET): WebhookReceiver
    {
        return new WebhookReceiver(new ErpConnection('https://erp.test', 'nbk_key', $secret));
    }

    public function testASignedCallBecomesItsEvent(): void
    {
        $body = self::body();
        $request = Request::create(
            '/webhooks/nubit-erp',
            'POST',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_NB_SIGNATURE' => SignatureVerifier::sign(self::SECRET, $body, self::NOW),
            ],
            content: $body,
        );

        $event = self::receiver()->receive($request, self::NOW);

        self::assertSame('evt_1', $event->id);
        self::assertSame('subscription.activated', $event->type);
        self::assertSame('7', $event->subscriberReference());
        self::assertSame('active', $event->subscriptionState()?->status);
        self::assertSame('2026-12-12T10:00:00+00:00', $event->createdAt?->format(\DATE_ATOM));
    }

    public function testAnUnsignedCallIsRefused(): void
    {
        $this->expectException(WebhookRefused::class);

        self::receiver()->receiveRaw(self::body(), '', self::NOW);
    }

    public function testAnotherSecretIsRefused(): void
    {
        $body = self::body();

        $this->expectException(WebhookRefused::class);

        self::receiver()->receiveRaw($body, SignatureVerifier::sign('whsec_wrong', $body, self::NOW), self::NOW);
    }

    public function testATamperedBodyFailsTheSignature(): void
    {
        $body = self::body();
        $signature = SignatureVerifier::sign(self::SECRET, $body, self::NOW);

        $this->expectException(WebhookRefused::class);

        self::receiver()->receiveRaw(str_replace('active', 'canceled', $body), $signature, self::NOW);
    }

    public function testAReplayOutsideTheToleranceIsRefused(): void
    {
        $body = self::body();
        $old = self::NOW - SignatureVerifier::TOLERANCE - 1;

        self::assertNotNull(SignatureVerifier::refusal(
            self::SECRET,
            $body,
            SignatureVerifier::sign(self::SECRET, $body, $old),
            self::NOW,
        ));
        self::assertNull(
            SignatureVerifier::refusal(
                self::SECRET,
                $body,
                SignatureVerifier::sign(self::SECRET, $body, self::NOW - 60),
                self::NOW,
            ),
            'a minute of clock skew is fine',
        );
    }

    public function testWithoutASecretEveryCallIsRefused(): void
    {
        $body = self::body();

        try {
            self::receiver('')->receiveRaw($body, SignatureVerifier::sign('', $body, self::NOW), self::NOW);
            self::fail('expected a refusal');
        } catch (WebhookRefused $e) {
            self::assertStringContainsString('secret', $e->getMessage());
        }
    }

    public function testAnEventWithoutAnIdIsNamedByItsBody(): void
    {
        $body = '{"type":"product.updated","data":{}}';

        $event = self::receiver()
            ->receiveRaw($body, SignatureVerifier::sign(self::SECRET, $body, self::NOW), self::NOW);

        self::assertSame(sha1($body), $event->id);
        self::assertFalse($event->isSubscriptionEvent());
        self::assertNull($event->subscriptionState());
    }
}
