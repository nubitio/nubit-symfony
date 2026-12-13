<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Tests;

use Nubit\SubscriptionBundle\Access\CurrentSubscriberResolver;
use Nubit\SubscriptionBundle\Access\ReadOnlyGuard;
use Nubit\SubscriptionBundle\Command\ReconcileSubscriptionsCommand;
use Nubit\SubscriptionBundle\NubitSubscriptionBundle;
use Nubit\SubscriptionBundle\Provider\BillingProvider;
use Nubit\SubscriptionBundle\Sku\SkuMap;
use Nubit\SubscriptionBundle\Subscription\Reconciler;
use Nubit\SubscriptionBundle\Subscription\SubscriberStore;
use Nubit\SubscriptionBundle\Tests\Support\FakeProvider;
use Nubit\SubscriptionBundle\Tests\Support\InMemorySubscriberStore;
use Nubit\SubscriptionBundle\Tests\Support\NobodyResolver;
use Nubit\SubscriptionBundle\Webhook\SubscriptionEventHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class NubitSubscriptionBundleTest extends TestCase
{
    public function testWithoutAProviderThereIsNoReconciliation(): void
    {
        $container = self::container([]);

        self::assertFalse($container->has(Reconciler::class));
        self::assertFalse($container->has(ReconcileSubscriptionsCommand::class));
        self::assertTrue($container->has(SubscriptionEventHandler::class), 'webhooks can still be applied');
        self::assertFalse($container->has(SkuMap::class), 'no product prefix, no SKU map');
        self::assertFalse($container->has(ReadOnlyGuard::class), 'the guard is opt-in');
    }

    public function testAProviderAliasedByAnotherBundleIsPickedUp(): void
    {
        $container = self::container([], provider: 'alias');

        self::assertInstanceOf(Reconciler::class, $container->get(Reconciler::class));
        self::assertInstanceOf(
            ReconcileSubscriptionsCommand::class,
            $container->get(ReconcileSubscriptionsCommand::class),
        );
    }

    public function testAProviderCanBeNamedInTheConfiguration(): void
    {
        $container = self::container(['provider' => 'app.billing'], provider: 'app.billing');

        self::assertInstanceOf(FakeProvider::class, $container->get(BillingProvider::class));
        self::assertInstanceOf(Reconciler::class, $container->get(Reconciler::class));
    }

    public function testAConfiguredProductGetsItsSkuMap(): void
    {
        $container = self::container([
            'sku' => [
                'product' => 'inbox',
                'addons' => ['extra-agent' => 'agents'],
                'packs' => ['inbox.pack-5k' => 5000],
            ],
        ]);

        $map = $container->get(SkuMap::class);
        self::assertInstanceOf(SkuMap::class, $map);
        self::assertSame('inbox.basic', $map->plan('basic'));
        self::assertSame(5000, $map->packUnits('inbox.pack-5k'), 'SKUs keep their dashes');
        self::assertSame('inbox.extra-agent.basic', $map->addon('agents', 'basic'));
    }

    public function testTheGuardListensToRequestsWhenEnabled(): void
    {
        $container = self::container([
            'read_only_guard' => ['enabled' => true, 'allowed_routes' => ['app_checkout']],
        ], true);

        $definition = $container->getDefinition(ReadOnlyGuard::class);
        self::assertSame(
            [['event' => 'kernel.request', 'priority' => 3]],
            $definition->getTag('kernel.event_listener'),
        );
        self::assertInstanceOf(ReadOnlyGuard::class, $container->get(ReadOnlyGuard::class));
    }

    // ── harness ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $config
     * @param string|null          $provider "alias" to alias BillingProvider as a provider bundle does, a service id to
     *                                       register the fake under, or null for no provider
     */
    private static function container(
        array $config,
        bool $withResolver = false,
        ?string $provider = null,
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $bundle = new NubitSubscriptionBundle();
        $bundle->build($container);
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), $config);

        // What the product (or a provider bundle) provides.
        $container->register(SubscriberStore::class, InMemorySubscriberStore::class);
        if ('alias' === $provider) {
            $container->register('provider_bundle.provider', FakeProvider::class);
            $container->setAlias(BillingProvider::class, 'provider_bundle.provider');
        } elseif (null !== $provider) {
            $container->register($provider, FakeProvider::class);
        }
        if ($withResolver) {
            $container->register(CurrentSubscriberResolver::class, NobodyResolver::class);
        }

        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ($container->getDefinitions() as $id => $definition) {
                    if (str_starts_with($id, 'Nubit\\SubscriptionBundle\\')) {
                        $definition->setPublic(true);
                    }
                }
                foreach ($container->getAliases() as $id => $alias) {
                    if (str_starts_with($id, 'Nubit\\SubscriptionBundle\\')) {
                        $alias->setPublic(true);
                    }
                }
            }
        });
        $container->compile();

        return $container;
    }
}
