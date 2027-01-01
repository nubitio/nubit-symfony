<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Idempotency;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Nubit\AdminBundle\Idempotency\Entity\IdempotencyKey;
use Nubit\ApiPlatform\Idempotency\IdempotencyRecord;
use Nubit\ApiPlatform\Idempotency\IdempotencyStoreInterface;

/**
 * Keeps the keys in the application's database, next to the data they protect.
 *
 * Plain SQL on the entity manager's connection, never the unit of work: a
 * claim is decided by the database (the primary key, or a conditional UPDATE),
 * which is the only referee two servers share. It also keeps these rows out of
 * whatever the request later flushes or rolls back.
 *
 * With a database or a schema per tenant the table lives with each tenant, as
 * the connection is already theirs when a request gets here.
 */
final readonly class DoctrineIdempotencyStore implements IdempotencyStoreInterface
{
    private const string DATETIME = 'datetime_immutable';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    #[\Override]
    public function begin(
        string $scope,
        string $key,
        string $fingerprint,
        DateTimeImmutable $now,
        DateTimeImmutable $lockedUntil,
        DateTimeImmutable $expiresAt,
    ): ?IdempotencyRecord {
        $connection = $this->connection();
        $table = $this->table();

        if (null === $this->find($connection, $table, $scope, $key)) {
            try {
                $connection->insert(
                    $table,
                    [
                        'scope' => $scope,
                        'idempotency_key' => $key,
                        'fingerprint' => $fingerprint,
                        'locked_until' => $lockedUntil,
                        'expires_at' => $expiresAt,
                    ],
                    ['locked_until' => self::DATETIME, 'expires_at' => self::DATETIME],
                );

                return null;
            } catch (UniqueConstraintViolationException) {
                // Another request claimed it between the look and the insert: it is theirs.
            }
        }

        // The key exists. It is ours only if it expired, or if whoever claimed it stopped answering.
        $taken = $connection->executeStatement(
            sprintf(
                'UPDATE %s SET fingerprint = :fingerprint, status = NULL, headers = NULL, body = NULL,'
                . ' locked_until = :lockedUntil, expires_at = :expiresAt'
                . ' WHERE scope = :scope AND idempotency_key = :key'
                . ' AND (expires_at < :now OR (status IS NULL AND locked_until < :now))',
                $table,
            ),
            [
                'fingerprint' => $fingerprint,
                'lockedUntil' => $lockedUntil,
                'expiresAt' => $expiresAt,
                'scope' => $scope,
                'key' => $key,
                'now' => $now,
            ],
            ['lockedUntil' => self::DATETIME, 'expiresAt' => self::DATETIME, 'now' => self::DATETIME],
        );

        if (1 === (int) $taken) {
            return null;
        }

        // Gone between the two statements (purged, or released by a failed request): say "in progress" and let the
        // client come back, rather than running the request without a claim.
        return $this->find($connection, $table, $scope, $key) ?? new IdempotencyRecord($fingerprint);
    }

    #[\Override]
    public function complete(string $scope, string $key, int $status, array $headers, string $body): void
    {
        $this->connection()->update(
            $this->table(),
            ['status' => $status, 'headers' => json_encode($headers, \JSON_THROW_ON_ERROR), 'body' => $body],
            ['scope' => $scope, 'idempotency_key' => $key],
        );
    }

    #[\Override]
    public function release(string $scope, string $key): void
    {
        $this->connection()->executeStatement(
            sprintf(
                'DELETE FROM %s WHERE scope = :scope AND idempotency_key = :key AND status IS NULL',
                $this->table(),
            ),
            ['scope' => $scope, 'key' => $key],
        );
    }

    #[\Override]
    public function purgeExpired(DateTimeImmutable $now): int
    {
        return (int) $this->connection()->executeStatement(
            sprintf('DELETE FROM %s WHERE expires_at < :now', $this->table()),
            ['now' => $now],
            ['now' => self::DATETIME],
        );
    }

    private function find(Connection $connection, string $table, string $scope, string $key): ?IdempotencyRecord
    {
        $row = $connection->fetchAssociative(
            sprintf(
                'SELECT fingerprint, status, headers, body FROM %s WHERE scope = :scope AND idempotency_key = :key',
                $table,
            ),
            ['scope' => $scope, 'key' => $key],
        );

        if (false === $row) {
            return null;
        }

        /** @var array<string, string> $headers */
        $headers = \is_string($row['headers'])
            ? (array) json_decode($row['headers'], true, 8, \JSON_THROW_ON_ERROR)
            : [];

        return new IdempotencyRecord(
            rtrim((string) $row['fingerprint']),
            null === $row['status'] ? null : (int) $row['status'],
            $headers,
            (string) ($row['body'] ?? ''),
        );
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    private function table(): string
    {
        return $this->entityManager->getClassMetadata(IdempotencyKey::class)->getTableName();
    }
}
