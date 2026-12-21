<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/**
 * Packs bought on top of a subscription, charged at once to its card: `paid`, or `pending` while the payment gateway
 * confirms it (a `purchase.paid` webhook follows). The product delivers what it sold from {@see ChargeRow::$items}.
 */
final readonly class PurchaseOutcome
{
    /** @param list<array{sku: string, quantity: int}> $items */
    public function __construct(
        public string $chargeId,
        public string $status,
        public int $totalCents,
        public array $items,
    ) {}

    public function isPaid(): bool
    {
        return 'paid' === $this->status;
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $items = [];
        foreach (Payload::objects($data, 'items') as $item) {
            $items[] = ['sku' => Payload::string($item, 'sku'), 'quantity' => Payload::int($item, 'quantity', 1)];
        }

        return new self(
            Payload::string($data, 'charge_id', Payload::string($data, 'id')),
            Payload::string($data, 'status'),
            Payload::int($data, 'total_minor'),
            $items,
        );
    }
}
