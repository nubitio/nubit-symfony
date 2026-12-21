<?php

declare(strict_types=1);

namespace Nubit\CommerceClient\Tests;

use Nubit\CommerceClient\Access\CurrentSubscriberResolver;
use Nubit\CommerceClient\Access\ReadOnlyGuard;
use Nubit\CommerceClient\Client\CommerceClient;
use Nubit\CommerceClient\Command\ReconcileSubscriptionsCommand;
use Nubit\CommerceClient\NubitCommerceClientBundle;
use Nubit\CommerceClient\Sku\SkuMap;
use Nubit\CommerceClient\Subscription\SubscriberStore;
use Nubit\CommerceClient\Tests\Support\InMemorySubscriberStore;
use Nubit\CommerceClient\Tests\Support\NobodyResolver;
use Nubit\CommerceClient\Webhook\SubscriptionEventHandler;
use Nubit\CommerceClient\Webhook\WebhookReceiver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpClient\MockHttpClient;

final class NubitCommerceClientBundleTest extends TestCase
{
    public function testWithNothingConfiguredTheClientSendsNothing(): void
    {
        $container = self::container([]);

        $client = $container->get(CommerceClient::class);
        self::assertInstanceOf(CommerceClient::class, $client);
        self::assertFalse($client->isConfigured());
        self::assertFalse($container->has(SkuMap::class), 'no product prefix, no SKU map');
        self::assertFalse($container->has(ReadOnlyGuard::class), 'the guard is opt-in');
        self::assertTrue($container->has(ReconcileSubscriptionsCommand::class));
        self::assertTrue($container->has(SubscriptionEventHandler::class));
    }

    public function testAConfiguredProductGetsItsConnectionAndSkuMap(): void
    {
        $container = self::container([
            'erp' => ['base_url' => 'https://erp.test', 'api_key' => 'nbk_x', 'webhook_secret' => 'whsec_x'],
            'sku' => [
                'product' => 'inbox',
                'addons' => ['extra-agent' => 'agents'],
                'packs' => ['inbox.pack-5k' => 5000],
            ],
        ]);

        $client = $container->get(CommerceClient::class);
        self::assertInstanceOf(CommerceClient::class, $client);
        self::assertTrue($client->isConfigured());
        self::assertInstanceOf(WebhookReceiver::class, $container->get(WebhookReceiver::class));
        $map = $container->get(SkuMap::class);
        self::assertInstanceOf(SkuMap::class, $map);
        self::assertSame('inbox.basic', $map->plan('basic'));
        self::assertSame(5000, $map->packUnits('inbox.pack-5k'), 'SKUs keep their dashes');
        self::assertSame('inbox.extra-agent.basic', $map->addon('agents', 'basic'));
    }

    public function testWithoutASubscriberStoreOnlyTheClientAndWebhookCheckAreRegistered(): void
    {
        $container = self::container([], false, false);

        self::assertTrue($container->has(CommerceClient::class));
        self::assertTrue($container->has(WebhookReceiver::class));
        self::assertFalse(
            $container->has(ReconcileSubscriptionsCommand::class),
            'nothing to reconcile without a store',
        );
        self::assertFalse($container->has(SubscriptionEventHandler::class));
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

    /** @param array<string, mixed> $config */
    private static function container(
        array $config,
        bool $withResolver = false,
        bool $withStore = true,
    ): ContainerBuilder {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $bundle = new NubitCommerceClientBundle();
        $bundle->build($container);
        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);
        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), $config);

        // What the framework and the product provide.
        $container->register('http_client', MockHttpClient::class);
        if ($withStore) {
            $container->register(SubscriberStore::class, InMemorySubscriberStore::class);
        }
        if ($withResolver) {
            $container->register(CurrentSubscriberResolver::class, NobodyResolver::class);
        }

        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                foreach ($container->getDefinitions() as $id => $definition) {
                    if (str_starts_with($id, 'Nubit\\CommerceClient\\')) {
                        $definition->setPublic(true);
                    }
                }
                foreach ($container->getAliases() as $id => $alias) {
                    if (str_starts_with($id, 'Nubit\\CommerceClient\\')) {
                        $alias->setPublic(true);
                    }
                }
            }
        });
        $container->compile();

        return $container;
    }
}
