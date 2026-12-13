<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Sku;

use Nubit\SubscriptionBundle\BillingCycle;

/**
 * The one place that knows how the billing provider names what a product sells (its SKUs, Stripe's lookup keys…).
 * The convention:
 *
 * - a plan is `<product>.<plan>`, e.g. `illari.professional`;
 * - an add-on that raises a limit is `<product>.<addon>.<plan>`, one per plan because its price depends on the plan,
 *   e.g. `illari.extra-student.professional`;
 * - a pack is `<product>.pack-<name>`, e.g. `inbox.pack-5k`, worth a number of units the product grants;
 * - the annual twin of any of them ends in `.annual`.
 *
 * What a plan or a limit *means* (caps, features) stays in the product.
 */
final readonly class SkuMap
{
    private const string ANNUAL = '.annual';
    private const string PACK = 'pack-';

    /**
     * @param string                $product the SKU prefix without the dot, e.g. `illari`
     * @param array<string, string> $addons  add-on slug => the limit key it raises, e.g. `['extra-student' => 'students']`
     * @param array<string, int>    $packs   pack SKU => units one pack is worth, e.g. `['inbox.pack-5k' => 5000]`
     */
    public function __construct(
        private string $product,
        private array $addons = [],
        private array $packs = [],
    ) {}

    public function plan(string $plan, BillingCycle $cycle = BillingCycle::Monthly): string
    {
        return $this->product . '.' . $plan . self::suffix($cycle);
    }

    /** The add-on SKU that raises `$limit` on `$plan`, or null when no add-on raises it. */
    public function addon(string $limit, string $plan, BillingCycle $cycle = BillingCycle::Monthly): ?string
    {
        $slug = array_search($limit, $this->addons, true);

        return \is_string($slug) ? $this->product . '.' . $slug . '.' . $plan . self::suffix($cycle) : null;
    }

    public static function cycleOf(string $sku): BillingCycle
    {
        return str_ends_with($sku, self::ANNUAL) ? BillingCycle::Annual : BillingCycle::Monthly;
    }

    /** The plan code a plan SKU names; null for an add-on, a pack, or another product's SKU. */
    public function planOf(string $sku): ?string
    {
        $rest = $this->ownRest($sku);
        if (null === $rest || str_contains($rest, '.') || str_starts_with($rest, self::PACK)) {
            return null;
        }

        return '' === $rest ? null : $rest;
    }

    /** The limit an add-on SKU raises, or null when it is not one of this product's add-ons. */
    public function limitOf(string $sku): ?string
    {
        $rest = $this->ownRest($sku);
        if (null === $rest || !str_contains($rest, '.')) {
            return null;
        }

        return $this->addons[substr($rest, 0, (int) strpos($rest, '.'))] ?? null;
    }

    /** The plan an add-on SKU is sold on, or null when it is not one of this product's add-ons. */
    public function addonPlanOf(string $sku): ?string
    {
        if (null === $this->limitOf($sku)) {
            return null;
        }
        $rest = (string) $this->ownRest($sku);

        return substr($rest, (int) strpos($rest, '.') + 1);
    }

    public function isPack(string $sku): bool
    {
        return str_starts_with($sku, $this->product . '.' . self::PACK);
    }

    /** What one pack is worth in the product's units; 0 for a SKU that is not a pack the product knows. */
    public function packUnits(string $sku): int
    {
        return $this->packs[$sku] ?? 0;
    }

    /** @param list<array{sku: string, quantity: int}> $items a subscription's or a charge's items */
    public function interpret(array $items): SkuMeaning
    {
        $plan = null;
        $cycle = BillingCycle::Monthly;
        $extras = [];
        $packs = [];
        foreach ($items as $item) {
            $sku = $item['sku'];
            $limit = $this->limitOf($sku);
            $planCode = $this->planOf($sku);
            if (null !== $planCode) {
                $plan = $planCode;
                $cycle = self::cycleOf($sku);
            } elseif (null !== $limit) {
                $extras[$limit] = ($extras[$limit] ?? 0) + $item['quantity'];
            } elseif ($this->isPack($sku)) {
                $packs[$sku] = ($packs[$sku] ?? 0) + $item['quantity'];
            }
        }

        return new SkuMeaning($plan, $cycle, $extras, $packs);
    }

    /** The SKU without this product's prefix and the annual suffix; null when it is another product's. */
    private function ownRest(string $sku): ?string
    {
        $prefix = $this->product . '.';
        if (!str_starts_with($sku, $prefix)) {
            return null;
        }
        $rest = substr($sku, \strlen($prefix));

        return str_ends_with($rest, self::ANNUAL) ? substr($rest, 0, -\strlen(self::ANNUAL)) : $rest;
    }

    private static function suffix(BillingCycle $cycle): string
    {
        return BillingCycle::Annual === $cycle ? self::ANNUAL : '';
    }
}
