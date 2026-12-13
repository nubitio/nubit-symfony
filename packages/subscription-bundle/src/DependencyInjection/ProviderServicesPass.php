<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\DependencyInjection;

use Nubit\SubscriptionBundle\Command\ReconcileSubscriptionsCommand;
use Nubit\SubscriptionBundle\Provider\BillingProvider;
use Nubit\SubscriptionBundle\Subscription\Reconciler;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The reconciliation needs a {@see BillingProvider}. When the application has none yet (no provider bundle installed,
 * nothing aliased), its services are dropped instead of failing the container: the rest of the bundle (trial,
 * read-only guard, applier, webhook handler) still works for a product that manages plans by hand.
 *
 * @internal
 */
final class ProviderServicesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if ($container->has(BillingProvider::class)) {
            return;
        }
        $container->removeDefinition(Reconciler::class);
        $container->removeDefinition(ReconcileSubscriptionsCommand::class);
    }
}
