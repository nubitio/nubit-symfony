<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\DependencyInjection;

use Nubit\AdminBundle\Command\PurgeIdempotencyKeysCommand;
use Nubit\AdminBundle\Idempotency\DoctrineIdempotencyStore;
use Nubit\ApiPlatform\Idempotency\IdempotencyListener;
use Nubit\ApiPlatform\Idempotency\IdempotencyStoreInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\HttpKernel\KernelEvents;

final class IdempotencyModule
{
    /**
     * After the firewall (8) and after the tenant is selected (7): a key
     * belongs to a signed-in person, and is stored in their tenant's database.
     */
    public const int REQUEST_PRIORITY = 4;

    /** Before the tenant's connection is let go (0): the answer is stored where the key was claimed. */
    public const int RESPONSE_PRIORITY = 16;

    private function __construct() {}

    /** @param array{enabled: bool, ttl_seconds: int, lock_seconds: int, max_body_bytes: int} $config */
    public static function load(array $config, DefaultsConfigurator $services): void
    {
        $services->set(DoctrineIdempotencyStore::class);
        $services->alias(IdempotencyStoreInterface::class, DoctrineIdempotencyStore::class);

        $services
            ->set(IdempotencyListener::class)
            ->arg('$ttlSeconds', $config['ttl_seconds'])
            ->arg('$lockSeconds', $config['lock_seconds'])
            ->arg('$maxBodyBytes', $config['max_body_bytes'])
            ->tag('kernel.event_listener', [
                'event' => KernelEvents::REQUEST,
                'method' => 'onRequest',
                'priority' => self::REQUEST_PRIORITY,
            ])
            ->tag('kernel.event_listener', [
                'event' => KernelEvents::RESPONSE,
                'method' => 'onResponse',
                'priority' => self::RESPONSE_PRIORITY,
            ]);

        $services->set(PurgeIdempotencyKeysCommand::class);
    }

    /** Mapping only: the table is the bundle's, and exists only for applications that turned this on. */
    public static function prepend(ContainerBuilder $container): void
    {
        if (!BundleConfig::isFeatureEnabled($container, 'idempotency')) {
            return;
        }

        BundleConfig::mapEntities(
            $container,
            'NubitAdminIdempotencyBundle',
            __DIR__ . '/../Idempotency/Entity',
            'Nubit\\AdminBundle\\Idempotency\\Entity',
        );
    }
}
