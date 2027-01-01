<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use DateTimeImmutable;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\AdminBundle\Push\Entity\PushDevice;
use Nubit\AdminBundle\Push\PushDeviceRegistry;
use Nubit\Tests\Integration\Fixture\Telemetry\RecordingTelemetrySink;
use Nubit\Tests\Integration\SignedInTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The routes only a phone calls: where to notify the person signed in, and the telemetry of the app.
 *
 * Through the real firewall and a real database. Both routes are about "who is asking", and neither has a screen
 * where somebody would notice it answering for the wrong person.
 */
final class MobileEndpointsTest extends SignedInTestCase
{
    private const string PHONE = '3f2c1d0e-aaaa-4bbb-8ccc-000000000001';
    private const string OTHER_PHONE = '3f2c1d0e-aaaa-4bbb-8ccc-000000000002';

    protected function setUp(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%', 'cookie_secure' => false],
                    'client_telemetry' => ['enabled' => true, 'max_requests_per_minute' => 0],
                    'push_devices' => ['enabled' => true, 'retention_days' => 30],
                ],
            ],
            self::fixtureMapping(),
            $this->signInSecurity(),
        );

        $this->resetSchema();
    }

    // ── Push devices ──────────────────────────────────────────────────────

    public function testAPhoneIsRegisteredToWhoeverIsSignedInOnIt(): void
    {
        $ana = $this->signIn('ana@example.com');
        $luis = $this->signIn('luis@example.com');

        self::assertSame(204, $this->register($ana, self::PHONE, 'token-of-the-phone')->getStatusCode());
        // Said twice, and with a renewed token: still one phone.
        self::assertSame(204, $this->register($ana, self::PHONE, 'token-of-the-phone')->getStatusCode());
        self::assertSame(204, $this->register($ana, self::PHONE, 'a-renewed-token')->getStatusCode());

        $devices = $this->registry()->devicesOf('ana@example.com');
        self::assertCount(1, $devices);
        self::assertSame('a-renewed-token', $devices[0]->getToken());
        self::assertSame(['fcm', 'android', 'io.nubit.skeleton'], [
            $devices[0]->getProvider(),
            $devices[0]->getPlatform(),
            $devices[0]->getApp(),
        ]);

        // Luis signs in on the same phone: it is his now, and Ana stops being notified there.
        $this->register($luis, self::PHONE, 'a-renewed-token');
        self::assertSame([], $this->registry()->devicesOf('ana@example.com'));
        self::assertCount(1, $this->registry()->devicesOf('luis@example.com'));
    }

    public function testATokenPointsAtOneInstallation(): void
    {
        $ana = $this->signIn('ana@example.com');

        $this->register($ana, self::PHONE, 'the-same-token');
        // The app was reinstalled: a new installation, the same token from the provider.
        $this->register($ana, self::OTHER_PHONE, 'the-same-token');

        $devices = $this->registry()->devicesOf('ana@example.com');
        self::assertCount(1, $devices);
        self::assertSame(self::OTHER_PHONE, $devices[0]->getInstallationId());
        self::assertSame([], $this->registry()->devicesOf('ana@example.com', 'another.app'));
    }

    public function testSigningOutForgetsOnlyYourOwnPhone(): void
    {
        $ana = $this->signIn('ana@example.com');
        $luis = $this->signIn('luis@example.com');
        $this->register($ana, self::PHONE, 'token-of-ana');
        $this->register($luis, self::OTHER_PHONE, 'token-of-luis');

        // Luis knows, or guesses, the id of Ana's installation.
        self::assertSame(204, $this->send('DELETE', '/api/push-devices/' . self::PHONE, $luis)->getStatusCode());
        self::assertCount(1, $this->registry()->devicesOf('ana@example.com'));

        self::assertSame(204, $this->send('DELETE', '/api/push-devices/' . self::PHONE, $ana)->getStatusCode());
        self::assertSame(204, $this->send('DELETE', '/api/push-devices/' . self::PHONE, $ana)->getStatusCode());
        self::assertSame([], $this->registry()->devicesOf('ana@example.com'));
        self::assertCount(1, $this->registry()->devicesOf('luis@example.com'));
    }

    public function testWhatIsNotARegistrationIsRefusedAndNobodyIsRegisteredWithoutASession(): void
    {
        $ana = $this->signIn('ana@example.com');
        $valid = [
            'installationId' => self::PHONE,
            'token' => 'token-of-the-phone',
            'provider' => 'fcm',
            'platform' => 'android',
            'app' => 'io.nubit.skeleton',
        ];

        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->send('POST', '/api/push-devices', null, $valid)->getStatusCode(),
        );
        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->send('DELETE', '/api/push-devices/' . self::PHONE)->getStatusCode(),
        );

        $broken = [
            ['installationId' => 'short'],
            ['installationId' => 'has spaces in it'],
            ['token' => ''],
            ['token' => 'two words'],
            ['token' => ['a']],
            ['provider' => 'carrier-pigeon'],
            ['platform' => ''],
            ['app' => str_repeat('a', 192)],
        ];
        foreach ($broken as $change) {
            $answer = $this->send('POST', '/api/push-devices', $ana, $change + $valid);
            self::assertSame(
                Response::HTTP_BAD_REQUEST,
                $answer->getStatusCode(),
                json_encode($change, \JSON_THROW_ON_ERROR),
            );
        }

        self::assertSame([], $this->registry()->devicesOf('ana@example.com'));
    }

    public function testDeadTokensAndPhonesThatStoppedRegisteringAreRemoved(): void
    {
        $registry = $this->registry();
        $registry->register(
            'ana@example.com',
            self::PHONE,
            'old-token',
            'fcm',
            'android',
            'app',
            new DateTimeImmutable('-31 days'),
        );
        $registry->register(
            'ana@example.com',
            self::OTHER_PHONE,
            'live-token',
            'apns',
            'ios',
            'app',
            new DateTimeImmutable('-29 days'),
        );

        self::assertNotNull($this->kernel);
        $tester = new CommandTester(new Application($this->kernel)->find('nubit:push-devices:purge'));
        $tester->execute([]);

        self::assertStringContainsString('1 push device(s) purged.', $tester->getDisplay());
        self::assertSame(
            ['live-token'],
            array_map(
                static fn(PushDevice $device): string => $device->getToken(),
                $registry->devicesOf('ana@example.com'),
            ),
        );

        // The provider answered that the token is no longer registered.
        self::assertSame(0, $registry->forgetToken('fcm', 'live-token'));
        self::assertSame(1, $registry->forgetToken('apns', 'live-token'));
        self::assertSame([], $registry->devicesOf('ana@example.com'));
    }

    // ── Telemetry ─────────────────────────────────────────────────────────

    public function testTelemetryIsTakenFromASignedInAppAndHandedToTheCollector(): void
    {
        $ana = $this->signIn('ana@example.com');
        $spans = ['resourceSpans' => [['scopeSpans' => [['spans' => [['name' => 'HTTP GET /api/products 200']]]]]]];
        $logs = ['resourceLogs' => [['scopeLogs' => [['logRecords' => [['body' => ['stringValue' => 'hello']]]]]]]];

        self::assertSame(
            Response::HTTP_UNAUTHORIZED,
            $this->send('POST', '/api/telemetry/v1/traces', null, $spans)->getStatusCode(),
        );

        $taken = $this->send('POST', '/api/telemetry/v1/traces', $ana, $spans);
        self::assertSame(Response::HTTP_OK, $taken->getStatusCode(), (string) $taken->getContent());
        self::assertSame('{}', $taken->getContent());
        self::assertSame(
            Response::HTTP_OK,
            $this->send('POST', '/api/telemetry/v1/logs', $ana, $logs)->getStatusCode(),
        );

        $sink = $this->sink();
        self::assertSame(['traces', 'logs'], array_column($sink->exports, 0));
        self::assertSame(
            [
                'resourceSpans' => [
                    [
                        'scopeSpans' => [['spans' => [['name' => 'HTTP GET /api/products 200']]]],
                        'resource' => [
                            'attributes' => [
                                ['key' => 'nubit.telemetry.source', 'value' => ['stringValue' => 'client']],
                            ],
                        ],
                    ],
                ],
            ],
            $sink->exports[0][1],
        );

        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->send('POST', '/api/telemetry/v1/logs', $ana, $spans)->getStatusCode(),
        );

        $sink->down = true;
        $later = $this->send('POST', '/api/telemetry/v1/logs', $ana, $logs);
        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $later->getStatusCode());
        self::assertSame('60', $later->headers->get('Retry-After'));
    }

    public function testWithTheModulesOffTheRoutesDoNotExistForTheApp(): void
    {
        $this->kernel?->shutdown();
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%', 'cookie_secure' => false],
                ],
            ],
            self::fixtureMapping(),
            $this->signInSecurity(),
        );
        $this->resetSchema();
        $ana = $this->signIn('ana@example.com');

        self::assertFalse($this->isMapped(PushDevice::class));
        foreach ([
            ['POST', '/api/push-devices'],
            ['DELETE', '/api/push-devices/' . self::PHONE],
            ['POST', '/api/telemetry/v1/traces'],
            ['POST', '/api/telemetry/v1/logs'],
            // Not a phone's route, but the same stand-in: a named action of a module that is off used to answer 500.
            ['POST', '/api/auth/totp'],
        ] as [$method, $path]) {
            self::assertSame(Response::HTTP_NOT_FOUND, $this->send($method, $path, $ana, [
                'any' => 'thing',
            ])->getStatusCode(), $method . ' ' . $path);
        }
    }

    private function register(string $token, string $installationId, string $pushToken): Response
    {
        return $this->send('POST', '/api/push-devices', $token, [
            'installationId' => $installationId,
            'token' => $pushToken,
            'provider' => 'fcm',
            'platform' => 'android',
            'app' => 'io.nubit.skeleton',
        ]);
    }

    private function registry(): PushDeviceRegistry
    {
        $this->entityManager()->clear();
        $registry = $this->container()->get(PushDeviceRegistry::class);
        self::assertInstanceOf(PushDeviceRegistry::class, $registry);

        return $registry;
    }

    private function sink(): RecordingTelemetrySink
    {
        $sink = $this->container()->get(RecordingTelemetrySink::class);
        self::assertInstanceOf(RecordingTelemetrySink::class, $sink);

        return $sink;
    }
}
