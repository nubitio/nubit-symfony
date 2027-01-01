<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Idempotency;

use DateTimeImmutable;

/**
 * Where the answers to idempotent requests are kept.
 *
 * `begin()` is the only operation that has to be atomic: two requests with the
 * same key arriving together must not both be told the key is theirs.
 */
interface IdempotencyStoreInterface
{
    /**
     * Claims the key for a request that is about to be handled.
     *
     * Returns null when the caller now owns the key: it was unused, it had
     * expired, or the request that held it stopped answering past its lock.
     * Otherwise returns what is already stored, and the caller must not run
     * the request.
     */
    public function begin(
        string $scope,
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        DateTimeImmutable $lockedUntil,
        DateTimeImmutable $expiresAt,
    ): ?IdempotencyRecord;

    /**
     * Stores the answer, so the same key gets it again until it expires.
     *
     * @param array<string, string> $headers
     */
    public function complete(string $scope, string $key, int $status, array $headers, string $body): void;

    /** Frees a key whose request did not take effect, so a retry runs again. Never frees a completed one. */
    public function release(string $scope, string $key): void;

    /** Removes what expired before `$now`. Returns how many. */
    public function purgeExpired(DateTimeImmutable $now): int;
}
