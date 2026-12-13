<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle;

use Nubit\SubscriptionBundle\Access\AccessPolicy;
use Nubit\SubscriptionBundle\Access\CurrentSubscriberResolver;
use Nubit\SubscriptionBundle\Access\DefaultReadOnlyResponder;
use Nubit\SubscriptionBundle\Access\ReadOnlyGuard;
use Nubit\SubscriptionBundle\Access\ReadOnlyResponder;
use Nubit\SubscriptionBundle\Command\ReconcileSubscriptionsCommand;
use Nubit\SubscriptionBundle\DependencyInjection\ProviderServicesPass;
use Nubit\SubscriptionBundle\Provider\BillingProvider;
use Nubit\SubscriptionBundle\Sku\SkuMap;
use Nubit\SubscriptionBundle\Subscription\EntitlementGranter;
use Nubit\SubscriptionBundle\Subscription\Reconciler;
use Nubit\SubscriptionBundle\Subscription\SubscriberStore;
use Nubit\SubscriptionBundle\Subscription\SubscriptionApplier;
use Nubit\SubscriptionBundle\Webhook\SubscriptionEventHandler;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Subscriptions for a Symfony SaaS, whoever charges them. The product provides a {@see SubscriberStore} (and, to grant
 * plans and add-ons, an {@see EntitlementGranter}; for the read-only guard, a {@see CurrentSubscriberResolver}) as
 * services, and a {@see BillingProvider}: a provider bundle such as `nubitio/erp-sdk` registers one, or the product
 * writes its own. The package README shows a whole setup.
 */
final class NubitSubscriptionBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition
            ->rootNode()
            ->children()
            ->scalarNode('provider')
            ->defaultNull()
            ->info(
                'The BillingProvider service id. Leave it empty when a provider bundle (e.g. nubitio/erp-sdk) aliases one; with none, there is no reconciliation and plans are managed by hand.',
            )
            ->end()
            ->arrayNode('sku')
            ->info(
                'How the provider names what the product sells. Without a product prefix no SkuMap service is registered.',
            )
            ->addDefaultsIfNotSet()
            ->children()
            ->scalarNode('product')
            ->defaultNull()
            ->info('The SKU prefix, e.g. illari')
            ->end()
            ->arrayNode('addons')
            ->normalizeKeys(false)
            ->info('Add-on slug => the limit key it raises, e.g. extra-student: students')
            ->useAttributeAsKey('slug')
            ->scalarPrototype()
            ->end()
            ->end()
            ->arrayNode('packs')
            ->normalizeKeys(false)
            ->info('Pack SKU => units one pack is worth, e.g. inbox.pack-5k: 5000')
            ->useAttributeAsKey('sku')
            ->integerPrototype()
            ->end()
            ->end()
            ->end()
            ->end()
            ->arrayNode('read_only_guard')
            ->info(
                'Answer 402 to writes of a subscriber whose trial ended or whose subscription lapsed. Needs a CurrentSubscriberResolver service.',
            )
            ->canBeEnabled()
            ->children()
            ->integerNode('priority')
            ->defaultValue(3)
            ->info('kernel.request priority; below the firewall (8) so the user is known')
            ->end()
            ->arrayNode('allowed_routes')
            ->info('Route names that keep working: the subscription screen, sign-in, personal-data rights')
            ->scalarPrototype()
            ->end()
            ->end()
            ->arrayNode('allowed_route_prefixes')
            ->scalarPrototype()
            ->end()
            ->end()
            ->end()
            ->end()
            ->end();
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new ProviderServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION);
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $sku = self::section($config, 'sku');
        $guard = self::section($config, 'read_only_guard');

        $services = $configurator->services();
        $services->defaults()->autowire()->autoconfigure();

        if (\is_string($config['provider'] ?? null) && '' !== $config['provider']) {
            $services->alias(BillingProvider::class, $config['provider']);
        }

        // Loggers are autowired: the framework's when there is one, NullLogger (the default) otherwise.
        $services->set(SubscriptionApplier::class)->args([
            '$granter' => service(EntitlementGranter::class)->nullOnInvalid(),
        ]);
        $services->set(SubscriptionEventHandler::class);
        // Dropped by ProviderServicesPass when there is no BillingProvider.
        $services->set(Reconciler::class);
        $services->set(ReconcileSubscriptionsCommand::class);

        $services->set(AccessPolicy::class);
        $services->set(DefaultReadOnlyResponder::class);
        $services->alias(ReadOnlyResponder::class, DefaultReadOnlyResponder::class);

        if (\is_string($sku['product'] ?? null) && '' !== $sku['product']) {
            $services->set(SkuMap::class)->args([$sku['product'], $sku['addons'], $sku['packs']]);
        }

        if (true === ($guard['enabled'] ?? false)) {
            $services->set(ReadOnlyGuard::class)->args([
                '$allowedRoutes' => $guard['allowed_routes'],
                '$allowedRoutePrefixes' => $guard['allowed_route_prefixes'],
            ])->tag('kernel.event_listener', [
                'event' => KernelEvents::REQUEST,
                'priority' => $guard['priority'],
            ]);
        }
    }

    /**
     * One processed section of the configuration; the tree above guarantees it is an array.
     *
     * @param array<array-key, mixed> $config
     *
     * @return array<array-key, mixed>
     */
    private static function section(array $config, string $key): array
    {
        $section = $config[$key] ?? [];

        return \is_array($section) ? $section : [];
    }
}
