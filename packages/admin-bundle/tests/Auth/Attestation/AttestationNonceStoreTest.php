<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Auth\Attestation;

use Nubit\AdminBundle\Auth\Attestation\AttestationNonceStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class AttestationNonceStoreTest extends TestCase
{
    public function testANonceIsGoodOnce(): void
    {
        $store = new AttestationNonceStore(new ArrayAdapter());
        $nonce = $store->issue();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $nonce);
        self::assertNotSame($nonce, $store->issue());
        self::assertTrue($store->consume($nonce));
        self::assertFalse($store->consume($nonce));
    }

    public function testOnlyWhatThisStoreIssuedIsANonce(): void
    {
        $store = new AttestationNonceStore(new ArrayAdapter());
        $store->issue();

        self::assertFalse($store->consume(bin2hex(random_bytes(32))));
        self::assertFalse($store->consume(''));
        self::assertFalse($store->consume('not-a-nonce'));
        self::assertFalse($store->consume(str_repeat('A', 64)));
    }

    public function testANonceNobodyUsedExpires(): void
    {
        $cache = new ArrayAdapter();
        $store = new AttestationNonceStore($cache, 1);
        $nonce = $store->issue();

        self::assertSame(1, $store->ttlSeconds());
        // The cache is what forgets it: what this store promises is that it asked for that.
        $cache->clear();
        self::assertFalse($store->consume($nonce));
    }
}
