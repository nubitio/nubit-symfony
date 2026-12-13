<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Model;

use Nubit\CommerceClient\Internal\Payload;

/** One thing the ERP sells for the product (a plan, an add-on or a pack) with its price in force, IGV included. */
final readonly class CatalogEntry
{
    /** @param array<string, int|bool> $grants what one unit grants, as the ERP's catalog says */
    public function __construct(
        public string $sku,
        public string $name,
        /** plan, addon or pack */
        public string $kind,
        /** In céntimos. */
        public int $priceCents,
        public ?string $requiresPlan,
        public array $grants,
    ) {}

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            Payload::string($data, 'sku'),
            Payload::string($data, 'name'),
            Payload::string($data, 'kind'),
            Payload::int($data, 'price_minor'),
            Payload::nullableString($data, 'requires_plan'),
            Payload::scalars($data, 'grants'),
        );
    }
}
