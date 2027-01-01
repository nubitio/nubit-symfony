<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth\Attestation;

use Psr\Cache\CacheItemPoolInterface;

/**
 * The single-use values phones sign to prove a statement is fresh.
 *
 * Kept in the cache: they live two minutes, and losing them costs one retry.
 * The cache has to be shared by every server that answers the login.
 */
final readonly class AttestationNonceStore
{
    public function __construct(
        private CacheItemPoolInterface $cache,
        private int $ttlSeconds = 120,
    ) {}

    /** @return string 32 random bytes, in hexadecimal */
    public function issue(): string
    {
        $nonce = bin2hex(random_bytes(32));

        $item = $this->cache->getItem(self::key($nonce));
        $item->set(true);
        $item->expiresAfter($this->ttlSeconds);
        $this->cache->save($item);

        return $nonce;
    }

    /** True once, for a value this store issued and that has not expired. */
    public function consume(string $nonce): bool
    {
        if (1 !== preg_match('/^[0-9a-f]{64}$/', $nonce)) {
            return false;
        }

        $key = self::key($nonce);
        if (!$this->cache->getItem($key)->isHit()) {
            return false;
        }

        return $this->cache->deleteItem($key);
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    private static function key(string $nonce): string
    {
        return 'nubit_attestation_nonce_' . hash('sha256', $nonce);
    }
}
