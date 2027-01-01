<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\DependencyInjection;

use LogicException;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetrySinkInterface;
use Nubit\AdminBundle\ClientTelemetry\ClientTelemetryStamper;
use Nubit\AdminBundle\ClientTelemetry\Controller\ClientTelemetryController;
use Nubit\AdminBundle\ClientTelemetry\OtlpHttpClientTelemetrySink;
use Nubit\AdminBundle\Identity\AttemptLimiter;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class ClientTelemetryModule
{
    private function __construct() {}

    /**
     * @param array{
     *     enabled: bool,
     *     endpoint: ?string,
     *     headers: array<string, string>,
     *     timeout_seconds: float|int,
     *     max_body_bytes: int,
     *     max_records: int,
     *     max_requests_per_minute: int,
     *     identify_users: bool,
     * } $config
     */
    public static function load(array $config, DefaultsConfigurator $services): void
    {
        // Without an endpoint the application brings its own sink, by aliasing the interface.
        if (null !== $config['endpoint'] && '' !== $config['endpoint']) {
            if (!interface_exists(HttpClientInterface::class)) {
                throw new LogicException('nubit_admin.client_telemetry.endpoint requires symfony/http-client.');
            }

            $services->set(OtlpHttpClientTelemetrySink::class)->arg('$endpoint', $config['endpoint'])->arg(
                '$headers',
                $config['headers'],
            )->arg('$timeoutSeconds', (float) $config['timeout_seconds']);
            $services->alias(ClientTelemetrySinkInterface::class, OtlpHttpClientTelemetrySink::class);
        }

        $services->set(ClientTelemetryStamper::class)->arg('$maxRecords', $config['max_records']);

        $services->set('nubit.client_telemetry.limiter', AttemptLimiter::class)->arg(
            '$cache',
            service('cache.app'),
        )->arg('$limit', $config['max_requests_per_minute'])->arg('$windowSeconds', 60);

        $services
            ->set(ClientTelemetryController::class)
            ->arg('$limiter', service('nubit.client_telemetry.limiter'))
            ->arg('$maxBodyBytes', $config['max_body_bytes'])
            ->arg('$identifyUsers', $config['identify_users'])
            ->tag('controller.service_arguments');
    }
}
