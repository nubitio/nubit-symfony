<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Idempotency;

use DateTimeImmutable;

/**
 * Keeps the keys in the process. For tests: it is lost with the process and
 * shared with nobody, which is the opposite of what a deployment needs.
 */
final class InMemoryIdempotencyStore implements IdempotencyStoreInterface
{
    /** @var array<string, array{record: IdempotencyRecord, lockedUntil: DateTimeImmutable, expiresAt: DateTimeImmutable}> */
    private array $entries = [];

    #[\Override]
    public function begin(
        string $scope,
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        DateTimeImmutable $lockedUntil,
        DateTimeImmutable $expiresAt,
    ): ?IdempotencyRecord {
        $entry = $this->entries[$scope . "\n" . $key] ?? null;

        if (null !== $entry && $entry['expiresAt'] >= $now) {
            $abandoned = !$entry['record']->isCompleted() && $entry['lockedUntil'] < $now;
            if (!$abandoned) {
                return $entry['record'];
            }
        }

        $this->entries[$scope . "\n" . $key] = [
            'record' => new IdempotencyRecord($fingerprint),
            'lockedUntil' => $lockedUntil,
            'expiresAt' => $expiresAt,
        ];

        return null;
    }

    #[\Override]
    public function complete(string $scope, string $key, int $status, array $headers, string $body): void
    {
        $entry = $this->entries[$scope . "\n" . $key] ?? null;
        if (null === $entry) {
            return;
        }

        $entry['record'] = new IdempotencyRecord($entry['record']->fingerprint, $status, $headers, $body);
        $this->entries[$scope . "\n" . $key] = $entry;
    }

    #[\Override]
    public function release(string $scope, string $key): void
    {
        $entry = $this->entries[$scope . "\n" . $key] ?? null;
        if (null !== $entry && !$entry['record']->isCompleted()) {
            unset($this->entries[$scope . "\n" . $key]);
        }
    }

    #[\Override]
    public function purgeExpired(DateTimeImmutable $now): int
    {
        $before = \count($this->entries);
        $this->entries = array_filter($this->entries, static fn(array $entry): bool => $entry['expiresAt'] >= $now);

        return $before - \count($this->entries);
    }

    public function count(): int
    {
        return \count($this->entries);
    }
}
