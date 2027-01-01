<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Command;

use DateTimeImmutable;
use Nubit\AdminBundle\Push\PushDeviceRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes the phones that have not registered for `nubit_admin.push_devices.retention_days`.
 *
 * An app registers again every time someone signs in, so a phone that went
 * that long without doing it was sold, wiped, or lost its session while
 * offline. Schedule it daily; multi-tenant apps, once per tenant.
 */
#[AsCommand(name: 'nubit:push-devices:purge', description: 'Removes push devices that stopped registering.')]
final class PurgePushDevicesCommand extends Command
{
    public function __construct(
        private readonly PushDeviceRegistry $registry,
        private readonly int $retentionDays,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->registry->purgeNotSeenSince(new DateTimeImmutable(sprintf('-%d days', $this->retentionDays)));

        new SymfonyStyle($input, $output)->success(sprintf('%d push device(s) purged.', $count));

        return Command::SUCCESS;
    }
}
