<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Idempotency;

/**
 * What is known about a key a client has already used.
 *
 * `status` is null while the first request is still being handled.
 */
final readonly class IdempotencyRecord
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $fingerprint,
        public ?int $status = null,
        public array $headers = [],
        public string $body = '',
    ) {}

    public function isCompleted(): bool
    {
        return null !== $this->status;
    }
}
