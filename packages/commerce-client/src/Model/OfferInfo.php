<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/** An offer code the ERP recognised: what it is called, how long it lasts and the prices it sets next to the list ones. */
final readonly class OfferInfo
{
    /** @param array<string, array{offer: int, list: int}> $prices by SKU, in céntimos */
    public function __construct(
        public string $code,
        public string $name,
        public ?string $description,
        public ?int $durationMonths,
        public array $prices,
    ) {}

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        $prices = [];
        foreach (Payload::objects($data, 'prices') as $price) {
            $prices[Payload::string($price, 'sku')] = [
                'offer' => Payload::int($price, 'price_minor'),
                'list' => Payload::int($price, 'list_price_minor'),
            ];
        }

        return new self(
            Payload::string($data, 'code'),
            Payload::string($data, 'name'),
            Payload::nullableString($data, 'description'),
            Payload::nullableInt($data, 'duration_months'),
            $prices,
        );
    }
}
