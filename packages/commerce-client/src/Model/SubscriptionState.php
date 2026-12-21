<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/**
 * A subscription as the ERP describes it, both in a `subscription.*` webhook and in `GET /subscriptions/{ref}`: the full
 * state, so applying it twice or late is harmless. Money is in céntimos, IGV included.
 */
final readonly class SubscriptionState
{
    public const string PENDING = 'pending';
    public const string ACTIVE = 'active';
    public const string PAST_DUE = 'past_due';
    public const string SUSPENDED = 'suspended';
    /** Held by the ERP's staff (no renewal, no service); for the product it is the same as suspended. */
    public const string PAUSED = 'paused';
    public const string CANCELED = 'canceled';

    /**
     * @param list<array{sku: string, quantity: int, unit_price_minor: int}> $items
     * @param array<string, int|bool>                                        $entitlements
     * @param array{customer_id: ?int, document_type: string, document_number: string, name: string, email: ?string, address: ?string}|null $customer
     * @param array{code: string, name: string, months_left: ?int}|null      $offer        the offer this subscription redeemed
     * @param array{brand: ?string, last4: string}|null                      $card         the card the ERP charges renewals to
     */
    public function __construct(
        public string $status,
        public bool $entitled,
        public string $billingCycle,
        public ?\DateTimeImmutable $currentPeriodStart,
        public ?\DateTimeImmutable $nextDueAt,
        public bool $cancelAtPeriodEnd,
        public int $entitlementsVersion,
        public array $entitlements,
        public array $items,
        public ?PendingChange $pendingChange = null,
        public ?string $pendingPaymentUrl = null,
        public ?array $customer = null,
        public ?array $offer = null,
        public ?array $card = null,
    ) {}

    /** Whether the subscription has started and the customer gets what it pays for (`pending` has not paid anything). */
    public function grantsAccess(): bool
    {
        return \in_array($this->status, [self::ACTIVE, self::PAST_DUE], true);
    }

    /** Suspended for non-payment, paused or canceled: the customer keeps its data but not the paid plan. */
    public function isLapsed(): bool
    {
        return \in_array($this->status, [self::SUSPENDED, self::PAUSED, self::CANCELED], true);
    }

    /** What one period costs now. */
    public function periodTotalCents(): int
    {
        $total = 0;
        foreach ($this->items as $item) {
            $total += $item['quantity'] * $item['unit_price_minor'];
        }

        return $total;
    }

    /**
     * The items as SKU and quantity, the shape {@see \Nubit\CommerceClient\Sku\SkuMap::interpret()} reads.
     *
     * @return list<array{sku: string, quantity: int}>
     */
    public function skuQuantities(): array
    {
        return array_map(static fn(array $item): array => [
            'sku' => $item['sku'],
            'quantity' => $item['quantity'],
        ], $this->items);
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $items = [];
        foreach (Payload::objects($data, 'items') as $item) {
            $items[] = [
                'sku' => Payload::string($item, 'sku'),
                'quantity' => Payload::int($item, 'quantity', 1),
                'unit_price_minor' => Payload::int($item, 'unit_price_minor'),
            ];
        }
        $pending = Payload::object($data, 'pending_change');
        $customer = Payload::object($data, 'customer');
        $offer = Payload::object($data, 'offer');
        $card = Payload::object($data, 'card');

        return new self(
            Payload::string($data, 'status'),
            Payload::bool($data, 'entitled'),
            Payload::string($data, 'billing_cycle', 'monthly'),
            Payload::date($data, 'current_period_start'),
            Payload::date($data, 'next_due_at'),
            Payload::bool($data, 'cancel_at_period_end'),
            Payload::int($data, 'entitlements_version'),
            Payload::scalars($data, 'entitlements'),
            $items,
            null === $pending ? null : PendingChange::fromArray($pending),
            Payload::nullableString($data, 'pending_payment_url'),
            null === $customer ? null : self::customerFrom($customer),
            null === $offer
                ? null
                : [
                    'code' => Payload::string($offer, 'code'),
                    'name' => Payload::string($offer, 'name'),
                    'months_left' => Payload::nullableInt($offer, 'months_left'),
                ],
            null === $card || '' === Payload::string($card, 'last4')
                ? null
                : ['brand' => Payload::nullableString($card, 'brand'), 'last4' => Payload::string($card, 'last4')],
        );
    }

    /**
     * The ERP's customer in the shape screens read. The ERP may omit the document type: 11 digits is a RUC, 8 a DNI.
     *
     * @param array<array-key, mixed> $customer
     *
     * @return array{customer_id: ?int, document_type: string, document_number: string, name: string, email: ?string, address: ?string}
     */
    public static function customerFrom(array $customer): array
    {
        $number = Payload::string($customer, 'document_number');

        return [
            'customer_id' => \is_int($customer['customer_id'] ?? null) ? $customer['customer_id'] : null,
            'document_type' => Payload::string($customer, 'document_type', 11 === \strlen($number) ? 'RUC' : 'DNI'),
            'document_number' => $number,
            'name' => Payload::string($customer, 'name'),
            'email' => Payload::nullableString($customer, 'email'),
            'address' => Payload::nullableString($customer, 'address'),
        ];
    }
}
