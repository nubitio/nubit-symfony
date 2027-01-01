<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Push\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Nubit\Platform\Tenant\Contract\TenantOwnedInterface;
use Nubit\Platform\Tenant\Entity\TenantOwnedTrait;

/**
 * Where to notify one person on one installation of an app.
 *
 * `userIdentifier` is a plain string (whatever `UserInterface::getUserIdentifier()`
 * returns in the app), for the same reason as `Notification::$recipient`: this
 * bundle does not know the application's User class.
 *
 * An installation is registered to one person at a time, and a token to one
 * installation: {@see \Nubit\AdminBundle\Push\PushDeviceRegistry} keeps both
 * true when it registers. The token itself is never exposed by a route.
 */
#[ORM\Entity]
#[ORM\Table(name: 'nubit_push_device')]
#[ORM\Index(name: 'IDX_NUBIT_PUSH_DEVICE_USER', columns: ['user_identifier'])]
#[ORM\Index(name: 'IDX_NUBIT_PUSH_DEVICE_INSTALLATION', columns: ['installation_id'])]
#[ORM\Index(name: 'IDX_NUBIT_PUSH_DEVICE_TOKEN', columns: ['provider', 'token_hash'])]
#[ORM\Index(name: 'IDX_NUBIT_PUSH_DEVICE_SEEN', columns: ['last_seen_at'])]
class PushDevice implements TenantOwnedInterface
{
    use TenantOwnedTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null; // @phpstan-ignore property.unusedType (assigned by Doctrine)

    #[ORM\Column(name: 'user_identifier', length: 180)]
    private string $userIdentifier;

    #[ORM\Column(name: 'installation_id', length: 64)]
    private string $installationId;

    #[ORM\Column(type: Types::TEXT)]
    private string $token;

    /** What the token is found by: providers' tokens are too long to index. */
    #[ORM\Column(name: 'token_hash', length: 64, options: ['fixed' => true])]
    private string $tokenHash;

    #[ORM\Column(length: 32)]
    private string $provider;

    #[ORM\Column(length: 16)]
    private string $platform;

    #[ORM\Column(length: 191)]
    private string $app;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $lastSeenAt;

    public function __construct(
        string $userIdentifier,
        string $installationId,
        string $token,
        string $provider,
        string $platform,
        string $app,
        DateTimeImmutable $now,
    ) {
        $this->userIdentifier = $userIdentifier;
        $this->installationId = $installationId;
        $this->token = $token;
        $this->tokenHash = self::hashToken($token);
        $this->provider = $provider;
        $this->platform = $platform;
        $this->app = $app;
        $this->createdAt = $now;
        $this->lastSeenAt = $now;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        return $this->userIdentifier;
    }

    public function getInstallationId(): string
    {
        return $this->installationId;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getPlatform(): string
    {
        return $this->platform;
    }

    public function getApp(): string
    {
        return $this->app;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): DateTimeImmutable
    {
        return $this->lastSeenAt;
    }
}
