<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\DependencyInjection;

use Nubit\AdminBundle\Command\PurgePushDevicesCommand;
use Nubit\AdminBundle\Push\Controller\PushDeviceController;
use Nubit\AdminBundle\Push\PushDeviceRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;

final class PushDevicesModule
{
    private function __construct() {}

    /** @param array{enabled: bool, providers: list<string>, retention_days: int} $config */
    public static function load(array $config, DefaultsConfigurator $services): void
    {
        $services->set(PushDeviceRegistry::class);
        $services->set(PushDeviceController::class)->arg('$providers', $config['providers'])->tag(
            'controller.service_arguments',
        );
        $services->set(PurgePushDevicesCommand::class)->arg('$retentionDays', $config['retention_days']);
    }

    /** Mapping only: PushDevice is not an ApiResource, so a token never reaches a generic route. */
    public static function prepend(ContainerBuilder $container): void
    {
        if (!BundleConfig::isFeatureEnabled($container, 'push_devices')) {
            return;
        }

        BundleConfig::mapEntities(
            $container,
            'NubitAdminPushBundle',
            __DIR__ . '/../Push/Entity',
            'Nubit\\AdminBundle\\Push\\Entity',
        );
    }
}
