<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

/**
 * Remembers, for a few seconds, which refresh token replaced which.
 *
 * Refresh tokens are single use. When the answer to a refresh is lost on the
 * way, the client still holds the token it sent, the server has already
 * replaced it, and the next attempt signs the user out. Within the window the
 * replaced token can be exchanged once more, as long as the token that replaced
 * it is still active: refreshing that one in turn, a logout, a killed session or
 * a changed password all close it.
 *
 * The price is that a stolen token also works for those seconds, so it is off
 * unless `nubit_admin.auth.refresh_token_grace` says otherwise.
 *
 * Only hashes are stored. A cache that is down or not shared between servers
 * makes a retry fail as if the window were off; it never lets one through.
 */
final readonly class RefreshTokenGrace
{
    private ClockInterface $clock;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private int $seconds = 0,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new NativeClock();
    }

    /** The token that replaced this one, or null once the window has closed. */
    public function replacementOf(string $tokenHash): ?RefreshTokenReplacement
    {
        if ($this->seconds <= 0) {
            return null;
        }

        /** @var array{hash: string, until: int}|null $value Written only by remember(). */
        $value = $this->cache->getItem(self::cacheKey($tokenHash))->get();
        if (null === $value || $value['until'] <= $this->now()) {
            return null;
        }

        return new RefreshTokenReplacement($value['hash'], $value['until']);
    }

    /**
     * @param int|null $until When the window closes. A retry passes the end of the window it used, so that retrying
     *                        cannot keep a replaced token alive.
     */
    public function remember(string $tokenHash, string $replacementHash, ?int $until = null): void
    {
        if ($this->seconds <= 0) {
            return;
        }

        $now = $this->now();
        $until ??= $now + $this->seconds;
        if ($until <= $now) {
            return;
        }

        $item = $this->cache->getItem(self::cacheKey($tokenHash));
        $item->set(['hash' => $replacementHash, 'until' => $until]);
        $item->expiresAfter($until - $now);
        $this->cache->save($item);
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private static function cacheKey(string $tokenHash): string
    {
        return 'nubit_refresh_replaced_' . $tokenHash;
    }
}
