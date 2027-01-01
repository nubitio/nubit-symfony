<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Push;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nubit\AdminBundle\Push\Entity\PushDevice;

/**
 * The phones each person can be notified on.
 *
 * The bundle keeps the list; sending is the application's, through whichever
 * provider it uses. Ask {@see devicesOf()} whom to send to, and tell
 * {@see forgetToken()} when the provider answers that a token is no longer
 * registered.
 *
 * Rows are loaded and removed through the entity manager, never with a bulk
 * DELETE: that is what keeps them inside the tenant of the request.
 *
 * What it cannot know: a person who signed out with no connection. Their phone
 * stays on the list until someone registers on that installation again, the
 * provider reports the token dead, or the purge removes it for not being seen.
 */
final readonly class PushDeviceRegistry
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Registers an installation to a person.
     *
     * Whoever held that installation before loses it — the phone changed
     * hands — and so does any other installation holding the same token: a
     * provider gives a token to one installation, so the older row is a copy
     * that was restored from a backup or reinstalled.
     */
    public function register(
        string $userIdentifier,
        string $installationId,
        string $token,
        string $provider,
        string $platform,
        string $app,
        ?DateTimeImmutable $now = null,
    ): void {
        $this->entityManager->wrapInTransaction(function () use (
            $userIdentifier,
            $installationId,
            $token,
            $provider,
            $platform,
            $app,
            $now,
        ): void {
            $stale = [
                ...$this->find(['installationId' => $installationId]),
                ...$this->find(['provider' => $provider, 'tokenHash' => PushDevice::hashToken($token)]),
            ];
            foreach ($stale as $device) {
                $this->entityManager->remove($device);
            }
            $this->entityManager->flush();

            $this->entityManager->persist(
                new PushDevice(
                    $userIdentifier,
                    $installationId,
                    $token,
                    $provider,
                    $platform,
                    $app,
                    $now ?? new DateTimeImmutable(),
                ),
            );
            $this->entityManager->flush();
        });
    }

    /** The person signed out on that installation. Nobody else's registration is touched. */
    public function forget(string $userIdentifier, string $installationId): void
    {
        $this->removeAll($this->find(['userIdentifier' => $userIdentifier, 'installationId' => $installationId]));
    }

    /** The provider says the token is dead. */
    public function forgetToken(string $provider, string $token): int
    {
        return $this->removeAll($this->find(['provider' => $provider, 'tokenHash' => PushDevice::hashToken($token)]));
    }

    /**
     * @param string|null $app only the devices of that app; null is all of them
     *
     * @return list<PushDevice>
     */
    public function devicesOf(string $userIdentifier, ?string $app = null): array
    {
        $criteria = ['userIdentifier' => $userIdentifier];
        if (null !== $app) {
            $criteria['app'] = $app;
        }

        return $this->find($criteria);
    }

    /** Removes the devices that have not registered since `$before`. Returns how many. */
    public function purgeNotSeenSince(DateTimeImmutable $before): int
    {
        /** @var list<PushDevice> $devices */
        $devices = $this->entityManager
            ->createQueryBuilder()
            ->select('d')
            ->from(PushDevice::class, 'd')
            ->where('d.lastSeenAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();

        return $this->removeAll($devices);
    }

    /**
     * @param array<string, string> $criteria
     *
     * @return list<PushDevice>
     */
    private function find(array $criteria): array
    {
        return array_values($this->entityManager->getRepository(PushDevice::class)->findBy($criteria));
    }

    /** @param list<PushDevice> $devices */
    private function removeAll(array $devices): int
    {
        foreach ($devices as $device) {
            $this->entityManager->remove($device);
        }
        $this->entityManager->flush();

        return \count($devices);
    }
}
