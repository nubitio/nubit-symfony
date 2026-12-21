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
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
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
            ->info(
                'How the product reaches the ERP. Leave any of them empty and nothing is sent: the product keeps managing plans by hand.',
            )
            ->addDefaultsIfNotSet()
            ->children()
            ->scalarNode('base_url')
            ->defaultValue('')
            ->info('e.g. %env(BILLING_URL)%')
            ->end()
            ->scalarNode('api_key')
            ->defaultValue('')
            ->info('e.g. %env(BILLING_API_KEY)%')
            ->end()
            ->scalarNode('webhook_secret')
            ->defaultValue('')
            ->info('e.g. %env(BILLING_WEBHOOK_SECRET)%')
            ->end()
            ->end()
            ->end()
            ->arrayNode('sku')
            ->info(
                'How the ERP names what the product sells. Without a product prefix no SkuMap service is registered.',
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
            ->arrayNode('webhook')
            ->addDefaultsIfNotSet()
            ->children()
            ->booleanNode('refetch')
            ->defaultFalse()
            ->info('Read the subscription again from the ERP on each webhook instead of applying the state it carries')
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
            ->scalarNode('manage_url')
            ->defaultNull()
            ->info('Where the 402 body sends the customer to pay, e.g. /suscripcion')
            ->end()
            ->end()
            ->end()
            ->end();
    }

    /**
     * Applying, reconciling and handling webhook events need the product's {@see SubscriberStore}. A product that only
     * uses the client and the webhook signature check (the ERP's own control plane) has none: those services are then
     * dropped, so the container still compiles.
     */
    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->has(SubscriberStore::class)) {
                    return;
                }
                foreach ([
                    ReconcileSubscriptionsCommand::class,
                    Reconciler::class,
                    SubscriptionEventHandler::class,
                    SubscriptionApplier::class,
                ] as $id) {
                    $container->removeDefinition($id);
                }
            }
        });
    }

    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $erp = self::section($config, 'erp');
        $sku = self::section($config, 'sku');
        $guard = self::section($config, 'read_only_guard');
        $webhook = self::section($config, 'webhook');

        $services = $configurator->services();
        $services->defaults()->autowire()->autoconfigure();

        $services->set(ErpConnection::class)->args([$erp['base_url'], $erp['api_key'], $erp['webhook_secret']]);
        // Loggers are autowired: the framework's when there is one, NullLogger (the default) otherwise.
        $services->set(HttpCommerceClient::class)->args(['$http' => service('http_client')]);
        $services->alias(CommerceClient::class, HttpCommerceClient::class);

        $services->set(SubscriptionApplier::class)->args([
            '$granter' => service(EntitlementGranter::class)->nullOnInvalid(),
        ]);
        $services->set(Reconciler::class);
        $services->set(WebhookReceiver::class);
        $services->set(SubscriptionEventHandler::class)->args([
            '$client' => service(CommerceClient::class),
            '$refetch' => (bool) ($webhook['refetch'] ?? false),
        ]);
        $services->set(ReconcileSubscriptionsCommand::class);

        $services->set(AccessPolicy::class);
        $services->set(DefaultReadOnlyResponder::class)->args([
            '$manageUrl' => $guard['manage_url'] ?? null,
        ]);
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
