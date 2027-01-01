<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use Nubit\AdminBundle\Analytics\Entity\AnalyticsOutboxEntry;
use Nubit\AdminBundle\Audit\Controller\AuditTrailController;
use Nubit\AdminBundle\Audit\Entity\AuditLog;
use Nubit\AdminBundle\Entity\RefreshToken;
use Nubit\AdminBundle\Idempotency\Entity\IdempotencyKey;
use Nubit\AdminBundle\Media\Controller\MediaUploadController;
use Nubit\AdminBundle\Media\Entity\Media;
use Nubit\AdminBundle\Notification\EmailNotificationChannel;
use Nubit\AdminBundle\Notification\Entity\Notification;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\AdminBundle\Security\RouteGuard;
use Nubit\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every optional module has to survive being both on and off.
 *
 * Off is the harder case and the one that regressed before: a module that maps
 * its entities regardless of configuration puts tables into the schema of every
 * application generated from the skeleton, which then has to migrate them away.
 * A unit test on the extension class cannot see that — the mapping is decided
 * during container compilation, by prependExtension, against the real Doctrine
 * extension.
 */
final class ModuleWiringTest extends IntegrationTestCase
{
    /** Module key => the entity it must map only when enabled. */
    private const array MODULE_ENTITIES = [
        'audit' => AuditLog::class,
        'media' => Media::class,
        'notification' => Notification::class,
        'analytics' => AnalyticsOutboxEntry::class,
        'idempotency' => IdempotencyKey::class,
    ];

    /** @return iterable<string, array{string}> */
    public static function moduleProvider(): iterable
    {
        foreach (array_keys(self::MODULE_ENTITIES) as $module) {
            yield $module => [$module];
        }
    }

    #[DataProvider('moduleProvider')]
    public function testModuleMapsItsEntityOnlyWhenEnabled(string $module): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => $this->config([$module => true]),
            ],
            self::fixtureMapping(),
        );

        self::assertTrue(
            $this->isMapped(self::MODULE_ENTITIES[$module]),
            sprintf('Module "%s" is enabled but its entity is not mapped.', $module),
        );

        $this->kernel?->shutdown();

        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => $this->config([$module => false]),
            ],
            self::fixtureMapping(),
        );

        self::assertFalse(
            $this->isMapped(self::MODULE_ENTITIES[$module]),
            sprintf(
                'Module "%s" is disabled yet its entity is still mapped: every application built on the '
                . 'skeleton would inherit the table.',
                $module,
            ),
        );
    }

    /** All modules on at once — the combination applications actually grow into. */
    public function testEveryModuleEnabledTogetherCompiles(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => $this->config(array_fill_keys(array_keys(self::MODULE_ENTITIES), true)),
            ],
            self::fixtureMapping(),
        );

        foreach (self::MODULE_ENTITIES as $module => $entity) {
            self::assertTrue($this->isMapped($entity), sprintf('Module "%s" did not map %s.', $module, $entity));
        }

        // The schema has to be creatable, not merely mappable: a module whose
        // mapping compiles but whose DDL collides is still broken.
        $this->resetSchema();
    }

    /**
     * symfony/mailer is routinely present as a transitive dependency of
     * something else while `framework.mailer` is never configured. Before the
     * compiler pass, enabling notifications in that situation failed container
     * compilation with an autowiring error that never mentioned notifications.
     */
    public function testNotificationsBootWithoutAConfiguredMailer(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                // Said out loud: whether FrameworkBundle turns the mailer on by itself when the package is
                // installed depends on its version, and this test is about the application that has none.
                'framework' => ['mailer' => ['enabled' => false]],
                'nubit_admin' => $this->config(['notification' => true]),
            ],
            self::fixtureMapping(),
        );

        self::assertFalse(
            $this->container()->has(EmailNotificationChannel::class),
            'The email channel must be dropped when no mailer service exists.',
        );
    }

    /**
     * Symfony 8.2 places a service tagged `messenger.middleware` on the buses its `bus` attribute names, and
     * refuses the tag without one. Before that the tag meant nothing, so an application with observability on
     * and a message bus stopped compiling the day it moved to 8.2.
     */
    public function testObservabilityCompilesNextToAMessageBus(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'framework' => ['messenger' => ['enabled' => true]],
                'nubit_admin' => $this->config(['observability' => true]),
            ],
            self::fixtureMapping(),
        );

        self::assertTrue($this->container()->has('messenger.default_bus'));
    }

    public function testEmailChannelIsRegisteredWhenAMailerExists(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'framework' => ['mailer' => ['dsn' => 'null://null']],
                'nubit_admin' => $this->config(['notification' => true]),
            ],
            self::fixtureMapping(),
        );

        self::assertTrue($this->container()->has(EmailNotificationChannel::class));
    }

    /**
     * The bundle's own routes are plain controllers, so an application can only guard them through
     * the `security` keys: the expression has to reach the controller, and a module without one keeps
     * its old behaviour.
     */
    public function testRouteSecurityExpressionsReachTheControllers(): void
    {
        $config = $this->config(['audit' => true, 'media' => true]);
        $config['media'] = ['enabled' => true, 'upload_security' => "is_granted('catalog.edit')"];
        $config['audit'] = [
            'enabled' => true,
            'read_security' => "is_granted('catalog.edit') and subject['resource'] == 'product'",
        ];

        $this->boot([NubitAdminBundle::class], ['nubit_admin' => $config], self::fixtureMapping());

        self::assertTrue($this->container()->has(RouteGuard::class));
        self::assertSame(
            "is_granted('catalog.edit')",
            $this->routeSecurityOf($this->container()->get(MediaUploadController::class)),
        );
        self::assertSame(
            "is_granted('catalog.edit') and subject['resource'] == 'product'",
            $this->routeSecurityOf($this->container()->get(AuditTrailController::class)),
        );
    }

    public function testModulesWithoutARouteSecurityKeyKeepTheFirewallAsTheOnlyGate(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            ['nubit_admin' => $this->config(['audit' => true, 'media' => true])],
            self::fixtureMapping(),
        );

        self::assertNull($this->routeSecurityOf($this->container()->get(MediaUploadController::class)));
        self::assertNull($this->routeSecurityOf($this->container()->get(AuditTrailController::class)));
    }

    private function routeSecurityOf(mixed $controller): ?string
    {
        self::assertIsObject($controller);
        $property = new \ReflectionProperty($controller, 'routeSecurity');

        /** @var ?string $value */
        $value = $property->getValue($controller);

        return $value;
    }

    /** Auth is not optional, so its refresh token store must always be present. */
    public function testRefreshTokenIsMappedWithEveryModuleOff(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => $this->config(array_fill_keys(array_keys(self::MODULE_ENTITIES), false)),
            ],
            self::fixtureMapping(),
        );

        self::assertTrue($this->isMapped(RefreshToken::class));
    }

    /**
     * @param array<string, bool> $modules
     *
     * @return array<string, mixed>
     */
    private function config(array $modules): array
    {
        $config = [
            'app_profile' => 'internal',
            'auth' => ['secret' => '%env(APP_SECRET)%'],
        ];

        foreach ($modules as $module => $enabled) {
            $config[$module] = ['enabled' => $enabled];
        }

        // The Notification entity hangs off the nested in-app toggle, not off
        // the module root: notifications can be enabled for email delivery
        // alone, and then no table is wanted.
        if (isset($config['notification'])) {
            $config['notification']['in_app'] = ['enabled' => $config['notification']['enabled']];
        }

        return $config;
    }
}
