<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Sku;

use Nubit\SubscriptionBundle\BillingCycle;
use Nubit\SubscriptionBundle\Sku\SkuMap;
use PHPUnit\Framework\TestCase;

/** Moved from Illari's SkuMapTest; the packs are Inbox's. */
final class SkuMapTest extends TestCase
{
    private static function illari(): SkuMap
    {
        return new SkuMap('illari', ['extra-student' => 'active_students', 'extra-branch' => 'branches']);
    }

    private static function inbox(): SkuMap
    {
        return new SkuMap('inbox', [], ['inbox.pack-1k' => 1000, 'inbox.pack-5k' => 5000]);
    }

    public function testPlansRoundTrip(): void
    {
        $map = self::illari();
        foreach (['essential', 'professional', 'premium'] as $plan) {
            self::assertSame($plan, $map->planOf($map->plan($plan)));
        }
        self::assertSame('illari.professional', $map->plan('professional'));
        self::assertNull($map->planOf('inbox.basic'), 'another product');
        self::assertNull($map->planOf('illari.extra-student.premium'), 'an add-on');
    }

    public function testAddOnsAreSoldPerPlan(): void
    {
        $map = self::illari();

        self::assertSame('illari.extra-student.essential', $map->addon('active_students', 'essential'));
        self::assertSame('illari.extra-branch.premium', $map->addon('branches', 'premium'));
        self::assertNull($map->addon('teachers', 'premium'), 'no add-on raises it');
    }

    public function testEveryAddOnSkuMapsBackToItsLimitAndPlan(): void
    {
        $map = self::illari();
        foreach (['essential', 'professional', 'premium'] as $plan) {
            foreach (['active_students', 'branches'] as $limit) {
                foreach (BillingCycle::cases() as $cycle) {
                    $sku = (string) $map->addon($limit, $plan, $cycle);
                    self::assertSame($limit, $map->limitOf($sku), $sku);
                    self::assertSame($plan, $map->addonPlanOf($sku), $sku);
                    self::assertSame($cycle, SkuMap::cycleOf($sku), $sku);
                }
            }
        }
        self::assertNull($map->limitOf('illari.professional'));
        self::assertNull($map->limitOf('illari.extra-unknown.professional'));
    }

    public function testASubscriptionsItemsMeanAPlanAndAddOns(): void
    {
        $meaning = self::illari()
            ->interpret([
                ['sku' => 'illari.premium', 'quantity' => 1],
                ['sku' => 'illari.extra-student.premium', 'quantity' => 15],
                ['sku' => 'illari.extra-branch.premium', 'quantity' => 2],
                ['sku' => 'something.else', 'quantity' => 9],
            ]);

        self::assertSame('premium', $meaning->plan);
        self::assertSame(BillingCycle::Monthly, $meaning->cycle);
        self::assertSame(['active_students' => 15, 'branches' => 2], $meaning->extras);
        self::assertSame(0, $meaning->extra('teachers'));
    }

    public function testAnnualSkusAreTheMonthlyOnesWithTheAnnualSuffix(): void
    {
        $map = self::illari();

        self::assertSame('illari.premium.annual', $map->plan('premium', BillingCycle::Annual));
        self::assertSame('illari.extra-student.professional.annual', $map->addon(
            'active_students',
            'professional',
            BillingCycle::Annual,
        ));
        self::assertSame('premium', $map->planOf('illari.premium.annual'));
        self::assertNull($map->planOf('illari.extra-student.premium.annual'));

        $meaning = $map->interpret([
            ['sku' => 'illari.professional.annual', 'quantity' => 1],
            ['sku' => 'illari.extra-student.professional.annual', 'quantity' => 15],
        ]);
        self::assertSame('professional', $meaning->plan);
        self::assertSame(BillingCycle::Annual, $meaning->cycle);
        self::assertSame(['active_students' => 15], $meaning->extras);
    }

    public function testPacksAreNeitherPlansNorAddOns(): void
    {
        $map = self::inbox();

        self::assertTrue($map->isPack('inbox.pack-5k'));
        self::assertFalse($map->isPack('inbox.basic'));
        self::assertNull($map->planOf('inbox.pack-5k'));
        self::assertSame(5000, $map->packUnits('inbox.pack-5k'));
        self::assertSame(0, $map->packUnits('inbox.pack-unknown'));

        $meaning = $map->interpret([
            ['sku' => 'inbox.pack-5k', 'quantity' => 2],
            ['sku' => 'inbox.pack-1k', 'quantity' => 1],
        ]);
        self::assertNull($meaning->plan);
        self::assertSame(['inbox.pack-5k' => 2, 'inbox.pack-1k' => 1], $meaning->packs);
    }
}
