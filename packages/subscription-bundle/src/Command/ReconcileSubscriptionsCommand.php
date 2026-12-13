<?php

declare(strict_types=1);

namespace Nubit\SubscriptionBundle\Command;

use Nubit\SubscriptionBundle\Provider\BillingProvider;
use Nubit\SubscriptionBundle\Subscription\Reconciler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Hourly safety net under the provider's webhooks (cron, or the scheduler). Exits 0 when the provider is not set up, so the
 * schedule can be in place before the keys are, and 1 when a subscriber could not be checked.
 */
#[AsCommand(
    name: 'nubit:subscription:reconcile',
    description: 'Ask the billing provider for every managed subscription and apply what the webhooks missed',
)]
final class ReconcileSubscriptionsCommand extends Command
{
    public function __construct(
        private readonly Reconciler $reconciler,
        private readonly BillingProvider $provider,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->provider->isConfigured()) {
            $output->writeln('The billing provider is not set up: nothing to reconcile.');

            return Command::SUCCESS;
        }
        $result = $this->reconciler->run(new \DateTimeImmutable());
        $output->writeln(\sprintf(
            'Checked %d subscribers: %d corrected, %d could not be checked.',
            $result['checked'],
            $result['changed'],
            $result['failed'],
        ));

        return 0 === $result['failed'] ? Command::SUCCESS : Command::FAILURE;
    }
}
