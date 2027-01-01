<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Idempotency\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * One `Idempotency-Key` a client has used, and the answer it got.
 *
 * Mapped so the table reaches the application's migrations like any other;
 * the rows are read and written by {@see \Nubit\AdminBundle\Idempotency\DoctrineIdempotencyStore}
 * in plain SQL, because claiming a key has to be one atomic statement.
 *
 * `scope` already folds in who asked, on which host, and for which method and
 * path, so the table never shows whose key a row is.
 */
#[ORM\Entity]
#[ORM\Table(name: 'nubit_idempotency_key')]
#[ORM\Index(name: 'IDX_NUBIT_IDEMPOTENCY_KEY_EXPIRES', columns: ['expires_at'])]
class IdempotencyKey
{
    #[ORM\Id]
    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $scope;

    #[ORM\Id]
    #[ORM\Column(name: 'idempotency_key', length: 255)]
    private string $key;

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $fingerprint;

    /** Null while the first request is still being handled. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $status = null;

    /** @var array<string, string>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $headers = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $body = null;

    /** Until when the request that claimed the key is trusted to still be running. */
    #[ORM\Column(name: 'locked_until', type: 'datetime_immutable')]
    private DateTimeImmutable $lockedUntil;

    #[ORM\Column(name: 'expires_at', type: 'datetime_immutable')]
    private DateTimeImmutable $expiresAt;

    public function __construct(
        string $scope,
        string $key,
        string $fingerprint,
        DateTimeImmutable $lockedUntil,
        DateTimeImmutable $expiresAt,
    ) {
        $this->scope = $scope;
        $this->key = $key;
        $this->fingerprint = $fingerprint;
        $this->lockedUntil = $lockedUntil;
        $this->expiresAt = $expiresAt;
    }

    public function getScope(): string
    {
        return $this->scope;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    /** @return array<string, string>|null */
    public function getHeaders(): ?array
    {
        return $this->headers;
    }

    public function getBody(): ?string
    {
        return $this->body;
    }

    public function getLockedUntil(): DateTimeImmutable
    {
        return $this->lockedUntil;
    }

    public function getExpiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }
}
