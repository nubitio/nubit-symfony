<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\DependencyInjection;

use LogicException;
use Nubit\AdminBundle\Auth\Attestation\AttestationNonceController;
use Nubit\AdminBundle\Auth\Attestation\AttestationNonceStore;
use Nubit\AdminBundle\Auth\Attestation\DeviceAttestationListener;
use Nubit\AdminBundle\Auth\Attestation\DeviceAttestationVerifierInterface;
use Nubit\AdminBundle\Auth\Attestation\TakyaAttestationVerifier;
use Nubit\AdminBundle\Identity\AttemptLimiter;
use Symfony\Component\DependencyInjection\Loader\Configurator\DefaultsConfigurator;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class DeviceAttestationModule
{
    /** Before the password is checked (0): a refused phone learns nothing about the password. */
    public const int PRIORITY = 512;

    private function __construct() {}

    /**
     * @param array{
     *     enabled: bool,
     *     mode: string,
     *     platforms: list<string>,
     *     nonce_ttl_seconds: int,
     *     nonce_requests_per_minute: int,
     *     android: array{
     *         packages: list<string>,
     *         cert_sha256: list<string>,
     *         min_security_level: string,
     *         takya_binary: string,
     *         revocation_list: ?string,
     *         allow_unlocked: bool,
     *         timeout_seconds: float|int,
     *     },
     * } $config
     */
    public static function load(array $config, DefaultsConfigurator $services): void
    {
        $android = $config['android'];

        // Without the app's identity there is nothing to verify against: the application brings its own verifier.
        if ([] !== $android['packages'] || [] !== $android['cert_sha256']) {
            if ([] === $android['packages'] || [] === $android['cert_sha256']) {
                throw new LogicException(
                    'nubit_admin.device_attestation.android needs both "packages" and "cert_sha256": a chain that is '
                    . 'not tied to your app and its signing certificate proves a phone, not your app.',
                );
            }

            $services
                ->set(TakyaAttestationVerifier::class)
                ->arg('$packages', $android['packages'])
                ->arg('$certificateSha256', $android['cert_sha256'])
                ->arg('$binary', $android['takya_binary'])
                ->arg('$minSecurityLevel', $android['min_security_level'])
                ->arg('$revocationList', $android['revocation_list'])
                ->arg('$allowUnlocked', $android['allow_unlocked'])
                ->arg('$timeoutSeconds', (float) $android['timeout_seconds']);
            $services->alias(DeviceAttestationVerifierInterface::class, TakyaAttestationVerifier::class);
        }

        $services->set(AttestationNonceStore::class)->arg('$cache', service('cache.app'))->arg(
            '$ttlSeconds',
            $config['nonce_ttl_seconds'],
        );

        $services->set('nubit.device_attestation.nonce_limiter', AttemptLimiter::class)->arg(
            '$cache',
            service('cache.app'),
        )->arg('$limit', $config['nonce_requests_per_minute'])->arg('$windowSeconds', 60);

        $services->set(AttestationNonceController::class)->arg(
            '$limiter',
            service('nubit.device_attestation.nonce_limiter'),
        )->tag('controller.service_arguments');

        $services->set(DeviceAttestationListener::class)->arg('$mode', $config['mode'])->arg(
            '$platforms',
            $config['platforms'],
        )->tag('kernel.event_listener', ['event' => CheckPassportEvent::class, 'priority' => self::PRIORITY]);
    }
}
