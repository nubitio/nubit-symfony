<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/** One line of the payment history: a charge and, once SUNAT accepted it, its comprobante. */
final readonly class ChargeRow
{
    /** @param list<array{sku: string, quantity: int}> $items what the charge sold */
    public function __construct(
        /** The ERP's sale id. */
        public string $id,
        /** checkout, renewal, change or purchase */
        public string $source,
        /** open, paid, failed… */
        public string $status,
        public int $totalCents,
        public \DateTimeImmutable $createdAt,
        public ?string $description,
        public ?string $paymentUrl,
        public ?string $documentNumber,
        public bool $pdfAvailable,
        /** The voucher's public PDF; fetched without the API key. */
        public ?string $pdfUrl = null,
        public array $items = [],
    ) {}

    public function isPaidPurchase(): bool
    {
        return 'purchase' === $this->source && 'paid' === $this->status;
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $document = Payload::object($data, 'document');
        $items = [];
        foreach (Payload::objects($data, 'items') as $item) {
            $items[] = ['sku' => Payload::string($item, 'sku'), 'quantity' => Payload::int($item, 'quantity', 1)];
        }

        return new self(
            Payload::string($data, 'id'),
            Payload::string($data, 'source'),
            Payload::string($data, 'status'),
            Payload::int($data, 'total_minor'),
            Payload::date($data, 'created_at') ?? new \DateTimeImmutable('@0'),
            Payload::nullableString($data, 'description'),
            Payload::nullableString($data, 'payment_url'),
            null === $document ? null : Payload::nullableString($document, 'number'),
            null !== $document && Payload::bool($document, 'pdf_available'),
            null === $document ? null : Payload::nullableString($document, 'pdf_url'),
            $items,
        );
    }
}
