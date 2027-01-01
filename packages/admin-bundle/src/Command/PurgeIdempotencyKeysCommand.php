<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Command;

use DateTimeImmutable;
use Nubit\ApiPlatform\Idempotency\IdempotencyStoreInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes the `Idempotency-Key` records that have expired. An expired key is
 * already ignored; this only gives the space back. Schedule it daily.
 *
 * Multi-tenant apps should run it once per tenant connection.
 */
#[AsCommand(name: 'nubit:idempotency:purge', description: 'Deletes expired Idempotency-Key records.')]
final class PurgeIdempotencyKeysCommand extends Command
{
    public function __construct(
        private readonly IdempotencyStoreInterface $store,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $count = $this->store->purgeExpired(new DateTimeImmutable());

        new SymfonyStyle($input, $output)->success(sprintf('%d idempotency key(s) purged.', $count));

        return Command::SUCCESS;
    }
}
