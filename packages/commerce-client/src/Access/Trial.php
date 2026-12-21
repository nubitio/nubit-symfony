<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Access;

/**
 * The free trial every Nubit product starts a new customer on: 14 days of the product, then read-only
 * ({@see ReadOnlyGuard}) until it subscribes. Nothing is deleted when it ends.
 */
final class Trial
{
    public const int DAYS = 14;

    public static function endsFrom(\DateTimeImmutable $start, int $days = self::DAYS): \DateTimeImmutable
    {
        return $start->modify('+' . $days . ' days');
    }

    /** Whole days left, counting today's remainder as a day (13 days and 2 hours left is 14); 0 once it ended. */
    public static function daysLeft(?\DateTimeImmutable $endsAt, \DateTimeImmutable $now): int
    {
        if (null === $endsAt || $endsAt <= $now) {
            return 0;
        }

        return (int) ceil(($endsAt->getTimestamp() - $now->getTimestamp()) / 86_400);
    }

    /** An extension: `$days` more from the end, or from now if it already ended. */
    public static function extended(?\DateTimeImmutable $endsAt, \DateTimeImmutable $now, int $days): \DateTimeImmutable
    {
        $from = null !== $endsAt && $endsAt > $now ? $endsAt : $now;

        return $from->modify('+' . $days . ' days');
    }
}
