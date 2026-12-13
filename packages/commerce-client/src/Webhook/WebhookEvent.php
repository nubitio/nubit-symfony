<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Webhook;

use Nubit\CommerceClient\Internal\Payload;
use Nubit\CommerceClient\Model\SubscriptionState;

/**
 * One signed event from the ERP: `subscription.*` (the subscription's full state in `data`), `purchase.paid` (a pack
 * charge confirmed), `product.updated` (catalog prices changed) or `customer.updated`.
 */
final readonly class WebhookEvent
{
    /** @param array<array-key, mixed> $data */
    public function __construct(
        /** The ERP's event id; the body's hash when it sent none. */
        public string $id,
        public string $type,
        /** When the ERP emitted it; null when it did not say. */
        public ?\DateTimeImmutable $createdAt,
        public array $data,
    ) {}

    public static function fromJson(string $body): self
    {
        $event = Payload::decode($body);
        $id = Payload::string($event, 'id');

        return new self(
            '' === $id ? sha1($body) : $id,
            Payload::string($event, 'type'),
            Payload::date($event, 'created_at'),
            Payload::object($event, 'data') ?? [],
        );
    }

    public function isSubscriptionEvent(): bool
    {
        return str_starts_with($this->type, 'subscription.');
    }

    /** The subscriber reference the event is about (`external_tenant_id`), or "" when it carries none. */
    public function subscriberReference(): string
    {
        return Payload::string($this->data, 'external_tenant_id');
    }

    /** The subscription state a `subscription.*` event carries, or null when this event carries none. */
    public function subscriptionState(): ?SubscriptionState
    {
        if (!$this->isSubscriptionEvent() || '' === Payload::string($this->data, 'status')) {
            return null;
        }

        return SubscriptionState::fromArray($this->data);
    }
}
