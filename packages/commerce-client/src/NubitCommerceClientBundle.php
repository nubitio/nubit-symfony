<?php

declare(strict_types=1);

namespace Nubit\CommerceClient;

use Nubit\CommerceClient\Access\AccessPolicy;
use Nubit\CommerceClient\Access\CurrentSubscriberResolver;
use Nubit\CommerceClient\Access\DefaultReadOnlyResponder;
use Nubit\CommerceClient\Access\ReadOnlyGuard;
use Nubit\CommerceClient\Access\ReadOnlyResponder;
use Nubit\CommerceClient\Client\CommerceClient;
use Nubit\CommerceClient\Client\HttpCommerceClient;
use Nubit\CommerceClient\Command\ReconcileSubscriptionsCommand;
use Nubit\CommerceClient\Sku\SkuMap;
use Nubit\CommerceClient\Subscription\EntitlementGranter;
use Nubit\CommerceClient\Subscription\Reconciler;
use Nubit\CommerceClient\Subscription\SubscriberStore;
use Nubit\CommerceClient\Subscription\SubscriptionApplier;
use Nubit\CommerceClient\Webhook\SubscriptionEventHandler;
use Nubit\CommerceClient\Webhook\WebhookReceiver;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Wires the ERP client for a product. The product provides a {@see SubscriberStore} (and, to grant plans and add-ons,
 * an {@see EntitlementGranter}; for the read-only guard, a {@see CurrentSubscriberResolver}) as services; the package
 * README shows a whole setup.
 */
final class NubitCommerceClientBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition
            ->rootNode()
            ->children()
                ->arrayNode('erp')
                    ->info('How the product reaches the ERP. Leave any of them empty and nothing is sent: the product keeps managing plans by hand.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('base_url')->defaultValue('')->info('e.g. %env(BILLING_URL)%')->end()
                        ->scalarNode('api_key')->defaultValue('')->info('e.g. %env(BILLING_API_KEY)%')->end()
                        ->scalarNode('webhook_secret')->defaultValue('')->info('e.g. %env(BILLING_WEBHOOK_SECRET)%')->end()
                    ->end()
                ->end()
                ->arrayNode('sku')
                    ->info('How the ERP names what the product sells. Without a product prefix no SkuMap service is registered.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('product')->defaultNull()->info('The SKU prefix, e.g. illari')->end()
                        ->arrayNode('addons')
                            ->info('Add-on slug => the limit key it raises, e.g. extra-student: students')
                            ->useAttributeAsKey('slug')
                            ->scalarPrototype()->end()
                        ->end()
                        ->arrayNode('packs')
                            ->info('Pack SKU => units one pack is worth, e.g. inbox.pack-5k: 5000')
                            ->useAttributeAsKey('sku')
                            ->integerPrototype()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('read_only_guard')
                    ->info('Answer 402 to writes of a subscriber whose trial ended or whose subscription lapsed. Needs a CurrentSubscriberResolver service.')
                    ->canBeEnabled()
                    ->children()
                        ->integerNode('priority')->defaultValue(3)->info('kernel.request priority; below the firewall (8) so the user is known')->end()
                        ->arrayNode('allowed_routes')
                            ->info('Route names that keep working: the subscription screen, sign-in, personal-data rights')
                            ->scalarPrototype()->end()
                        ->end()
                        ->arrayNode('allowed_route_prefixes')
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @param array{
     *     erp: array{base_url: string, api_key: string, webhook_secret: string},
     *     sku: array{product: ?string, addons: array<string, string>, packs: array<string, int>},
     *     read_only_guard: array{enabled: bool, priority: int, allowed_routes: list<string>, allowed_route_prefixes: list<string>},
     * } $config
     */
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $services = $configurator->services();
        $services->defaults()->autowire()->autoconfigure();

        $services->set(ErpConnection::class)->args([
            $config['erp']['base_url'],
            $config['erp']['api_key'],
            $config['erp']['webhook_secret'],
        ]);
        $services->set(HttpCommerceClient::class)->args([
            '$http' => service('http_client'),
            '$logger' => service('logger')->ignoreOnInvalid(),
        ]);
        $services->alias(CommerceClient::class, HttpCommerceClient::class);

        $services->set(SubscriptionApplier::class)->args([
            '$granter' => service(EntitlementGranter::class)->nullOnInvalid(),
            '$logger' => service('logger')->ignoreOnInvalid(),
        ]);
        $services->set(Reconciler::class)->args(['$logger' => service('logger')->ignoreOnInvalid()]);
        $services->set(WebhookReceiver::class);
        $services->set(SubscriptionEventHandler::class)->args(['$logger' => service('logger')->ignoreOnInvalid()]);
        $services->set(ReconcileSubscriptionsCommand::class);

        $services->set(AccessPolicy::class);
        $services->set(DefaultReadOnlyResponder::class);
        $services->alias(ReadOnlyResponder::class, DefaultReadOnlyResponder::class);

        if (null !== $config['sku']['product'] && '' !== $config['sku']['product']) {
            $services->set(SkuMap::class)->args([
                $config['sku']['product'],
                $config['sku']['addons'],
                $config['sku']['packs'],
            ]);
        }

        if ($config['read_only_guard']['enabled']) {
            $services
                ->set(ReadOnlyGuard::class)
                ->args([
                    '$allowedRoutes' => $config['read_only_guard']['allowed_routes'],
                    '$allowedRoutePrefixes' => $config['read_only_guard']['allowed_route_prefixes'],
                    '$logger' => service('logger')->ignoreOnInvalid(),
                ])
                ->tag('kernel.event_listener', [
                    'event' => KernelEvents::REQUEST,
                    'priority' => $config['read_only_guard']['priority'],
                ]);
        }
    }
}
