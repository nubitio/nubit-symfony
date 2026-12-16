<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Auth;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nubit\AdminBundle\Entity\RefreshToken;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class DoctrineRefreshTokenStore implements RefreshTokenStoreInterface, AccessSessionStoreInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?RequestStack $requestStack = null,
    ) {}

    public function save(string $jti, string $tokenHash, string $userIdentifier, DateTimeImmutable $expiresAt): void
    {
        $token = new RefreshToken($jti, $tokenHash, $userIdentifier, $expiresAt);

        // The session list (SessionRegistry) shows which browser and address
        // each session came from, so a user can tell a stranger's session from
        // their own phone. Sign-in and every refresh run inside a request;
        // a token minted from the console has no client to record.
        $request = $this->requestStack?->getCurrentRequest();
        if (null !== $request) {
            $token->describeClient($request->headers->get('User-Agent'), $request->getClientIp());
        }

        $this->entityManager->persist($token);
        $this->entityManager->flush();
    }

    public function isActiveByHash(string $tokenHash): bool
    {
        return null !== $this->findActiveByHash($tokenHash);
    }

    public function isSessionActive(string $sessionId): bool
    {
        // Served by the unique index on jti. Only the identifier is selected:
        // this runs on every authenticated request and has no use for the row.
        return null !== $this->entityManager
            ->createQueryBuilder()
            ->select('rt.id')
            ->from(RefreshToken::class, 'rt')
            ->where('rt.jti = :jti')
            ->andWhere('rt.revokedAt IS NULL')
            ->andWhere('rt.expiresAt > :now')
            ->setParameter('jti', $sessionId)
            ->setParameter('now', new DateTimeImmutable())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function consumeByHash(string $tokenHash): bool
    {
        $affected = (int) $this->entityManager
            ->createQueryBuilder()
            ->update(RefreshToken::class, 'rt')
            ->set('rt.revokedAt', ':revokedAt')
            ->where('rt.tokenHash = :hash')
            ->andWhere('rt.revokedAt IS NULL')
            ->andWhere('rt.expiresAt > :now')
            ->setParameter('revokedAt', new DateTimeImmutable())
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', new DateTimeImmutable())
            ->getQuery()
            ->execute();

        return $affected > 0;
    }

    public function revokeByHash(string $tokenHash): void
    {
        $token = $this->findActiveByHash($tokenHash);
        if (null !== $token) {
            $token->revoke(new DateTimeImmutable());
            $this->entityManager->flush();
        }
    }

    public function revokeAllForUser(string $userIdentifier): int
    {
        return (int) $this->entityManager
            ->createQueryBuilder()
            ->update(RefreshToken::class, 'rt')
            ->set('rt.revokedAt', ':revokedAt')
            ->where('rt.userIdentifier = :userIdentifier')
            ->andWhere('rt.revokedAt IS NULL')
            ->setParameter('revokedAt', new DateTimeImmutable())
            ->setParameter('userIdentifier', $userIdentifier)
            ->getQuery()
            ->execute();
    }

    public function purgeExpired(): int
    {
        return (int) $this->entityManager
            ->createQueryBuilder()
            ->delete(RefreshToken::class, 'rt')
            ->where('rt.expiresAt < :now')
            ->orWhere('rt.revokedAt IS NOT NULL AND rt.revokedAt < :cleanupDate')
            ->setParameter('now', new DateTimeImmutable())
            ->setParameter('cleanupDate', new DateTimeImmutable('-30 days'))
            ->getQuery()
            ->execute();
    }

    private function findActiveByHash(string $tokenHash): ?RefreshToken
    {
        /** @var RefreshToken|null $token */
        $token = $this->entityManager
            ->createQueryBuilder()
            ->select('rt')
            ->from(RefreshToken::class, 'rt')
            ->where('rt.tokenHash = :hash')
            ->andWhere('rt.revokedAt IS NULL')
            ->andWhere('rt.expiresAt > :now')
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', new DateTimeImmutable())
            ->getQuery()
            ->getOneOrNullResult();

        return $token;
    }
}
