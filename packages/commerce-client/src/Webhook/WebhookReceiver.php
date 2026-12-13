<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Webhook;

use Nubit\CommerceClient\ErpConnection;
use Symfony\Component\HttpFoundation\Request;

/**
 * Turns a call to the product's webhook endpoint into a {@see WebhookEvent}, or refuses it. The endpoint itself (its
 * route and what it does with events beyond subscriptions) stays in the product; see the package README.
 */
final readonly class WebhookReceiver
{
    public function __construct(
        private ErpConnection $connection,
    ) {}

    /** @throws WebhookRefused */
    public function receive(Request $request, ?int $now = null): WebhookEvent
    {
        return $this->receiveRaw(
            $request->getContent(),
            (string) $request->headers->get(SignatureVerifier::HEADER, ''),
            $now,
        );
    }

    /** @throws WebhookRefused */
    public function receiveRaw(string $body, string $signature, ?int $now = null): WebhookEvent
    {
        $refusal = SignatureVerifier::refusal($this->connection->webhookSecret, $body, $signature, $now ?? time());
        if (null !== $refusal) {
            throw new WebhookRefused($refusal);
        }

        return WebhookEvent::fromJson($body);
    }
}
