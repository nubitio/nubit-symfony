<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests\Access;

use Nubit\SubscriptionBundle\Access\Trial;
use PHPUnit\Framework\TestCase;

final class TrialTest extends TestCase
{
    public function testATrialLastsFourteenDays(): void
    {
        $start = new \DateTimeImmutable('2026-12-01 09:00:00');

        self::assertSame('2026-12-15 09:00:00', Trial::endsFrom($start)->format('Y-m-d H:i:s'));
    }

    public function testThePartOfADayLeftCountsAsADay(): void
    {
        $now = new \DateTimeImmutable('2026-12-01 09:00:00');

        self::assertSame(14, Trial::daysLeft($now->modify('+13 days 2 hours'), $now));
        self::assertSame(1, Trial::daysLeft($now->modify('+1 minute'), $now));
        self::assertSame(0, Trial::daysLeft($now, $now));
        self::assertSame(0, Trial::daysLeft($now->modify('-1 day'), $now));
        self::assertSame(0, Trial::daysLeft(null, $now));
    }

    public function testAnExtensionCountsFromTheEndOrFromNowIfItEnded(): void
    {
        $now = new \DateTimeImmutable('2026-12-10 09:00:00');

        self::assertSame(
            '2026-12-19 09:00:00',
            Trial::extended(new \DateTimeImmutable('2026-12-12 09:00:00'), $now, 7)->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            '2026-12-17 09:00:00',
            Trial::extended(new \DateTimeImmutable('2026-12-01 09:00:00'), $now, 7)->format('Y-m-d H:i:s'),
        );
    }
}
