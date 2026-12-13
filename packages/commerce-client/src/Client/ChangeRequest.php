<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Client;

/**
 * A change to ask the ERP for: one add-on's quantity, or a new plan. The ERP does not know which add-on belongs to which
 * plan (that is the product's catalog), so a plan change names what each current add-on becomes: its SKU on the new
 * plan, or "" when the new plan does not sell it.
 */
final readonly class ChangeRequest
{
    /** @param array<string, string> $addons current add-on SKU => its SKU on the new plan ("" drops it) */
    private function __construct(
        public string $kind,
        public string $sku,
        public ?int $quantity,
        public array $addons = [],
    ) {}

    /** The TOTAL quantity wanted of an add-on, not the difference. */
    public static function quantity(string $sku, int $quantity): self
    {
        return new self('quantity', $sku, $quantity);
    }

    /** @param array<string, string> $addons */
    public static function plan(string $sku, array $addons = []): self
    {
        return new self('plan', $sku, null, $addons);
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $payload = ['kind' => $this->kind, 'sku' => $this->sku];
        if (null !== $this->quantity) {
            $payload['quantity'] = $this->quantity;
        }
        if ([] !== $this->addons) {
            $payload['addons'] = $this->addons;
        }

        return $payload;
    }
}
