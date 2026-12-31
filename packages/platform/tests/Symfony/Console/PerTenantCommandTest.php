<?php

declare(strict_types=1);

namespace Nubit\Platform\Tests\Symfony\Console;

use Nubit\Platform\Exception\ServiceException;
use Nubit\Platform\Symfony\Console\PerTenantCommand;
use Nubit\Platform\Tenant\Context\TenantContext;
use Nubit\Platform\Tenant\Contract\TenantConnectionSwitcherInterface;
use Nubit\Platform\Tenant\Contract\TenantRegistryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;

final class PerTenantCommandTest extends TestCase
{
    public function testExecuteForSingleTenantActivatesRuntimeAndClearsContext(): void
    {
        $context = new TenantContext();
        $switcher = new RecordingTenantConnectionSwitcher();
        $command = new RecordingPerTenantCommand($context);
        $command->setName('app:test-tenants');
        $command->initDependencies(
            new StaticTenantRegistry([
                ['id' => 7, 'name' => 'acme', 'primary_domain' => 'acme.example.test'],
            ]),
            $switcher,
            $context,
            new NullLogger(),
        );

        $tester = new CommandTester($command);
        $exitCode = $tester->execute(['--tenant' => 'acme']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame(['acme'], $switcher->tenants);
        self::assertSame(
            [
                'tenantId' => 7,
                'tenantName' => 'acme',
                'tenantDomain' => 'acme.example.test',
                'actorIdentifier' => 'cli:app:test-tenants',
                'channel' => 'cli',
                'commandName' => 'app:test-tenants',
                'currentTenantName' => 'acme',
            ],
            $command->capturedContext,
        );
        self::assertNull($context->getTenantId());
        self::assertNull($context->getTenantName());
        self::assertNull($context->getActorIdentifier());
    }

    public function testWithNoTenantNamedItRunsOnEveryOneInOrder(): void
    {
        $command = self::scripted(['acme', 'globex', 'initech']);

        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(['acme', 'globex', 'initech'], $command->ran);
        self::assertStringContainsString('Tenant: globex', $tester->getDisplay());
        self::assertStringContainsString('Done!', $tester->getDisplay());
    }

    /**
     * One tenant failing must not leave the ones after it without their run: the nightly job of a platform is this
     * command, and the tenant that breaks it is rarely the last.
     */
    public function testATenantThatFailsDoesNotStopTheOthersAndIsNamedAtTheEnd(): void
    {
        $command = self::scripted(['acme', 'globex', 'initech', 'umbrella'], [
            'globex' => Command::FAILURE,
            'initech' => new ServiceException('No stock'),
        ]);

        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(['acme', 'globex', 'initech', 'umbrella'], $command->ran);
        self::assertStringContainsString('Failed tenants: globex, initech', $tester->getDisplay());
        self::assertStringNotContainsString('Done!', $tester->getDisplay());
    }

    public function testWithNoTenantsThereIsNothingToDo(): void
    {
        $command = self::scripted([]);

        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame([], $command->ran);
        self::assertStringContainsString('nothing to do', $tester->getDisplay());
    }

    public function testATenantThatDoesNotExistIsAnError(): void
    {
        $command = self::scripted(['acme']);

        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['--tenant' => 'nobody']));
        self::assertSame([], $command->ran);
        self::assertStringContainsString('Tenant "nobody" not found', $tester->getDisplay());
    }

    /** `--tenant=0` used to count as no tenant named, and ran on every one. */
    public function testATenantNamedZeroIsThatTenant(): void
    {
        $command = self::scripted(['0', 'acme']);

        self::assertSame(Command::SUCCESS, new CommandTester($command)->execute(['--tenant' => '0']));
        self::assertSame(['0'], $command->ran);
    }

    public function testTheResultOfTheOneTenantIsTheResultOfTheCommand(): void
    {
        $command = self::scripted(['acme'], ['acme' => Command::FAILURE]);

        $tester = new CommandTester($command);

        self::assertSame(Command::FAILURE, $tester->execute(['--tenant' => 'acme']));
        self::assertStringNotContainsString('Done!', $tester->getDisplay());
    }

    /**
     * In parallel every tenant gets a process of its own: the same command, for that tenant, with the arguments and
     * options this one was given. The console of the application is stood in for by a script that writes down how it
     * was called and fails for one tenant.
     */
    public function testInParallelEveryTenantGetsItsOwnProcessWithTheSameArguments(): void
    {
        $directory = sys_get_temp_dir() . '/nubit-per-tenant-' . bin2hex(random_bytes(6));
        mkdir($directory . '/bin', 0o777, true);
        file_put_contents($directory . '/bin/console', <<<'PHP'
            <?php
            $arguments = array_slice($argv, 1);
            file_put_contents(__DIR__ . '/../calls.log', json_encode($arguments) . "\n", FILE_APPEND | LOCK_EX);
            exit(in_array('--tenant=globex', $arguments, true) ? 1 : 0);
            PHP);

        $command = self::scripted(['acme', 'globex', 'initech']);
        $command->addArgument('period', InputArgument::REQUIRED);
        $command->addArgument('branches', InputArgument::IS_ARRAY);
        $command->addOption('dry-run', null, InputOption::VALUE_NONE);
        $command->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY);
        $command->addOption('limit', null, InputOption::VALUE_REQUIRED);
        $command->addOption('unused', null, InputOption::VALUE_REQUIRED);

        $workingDirectory = getcwd();
        self::assertIsString($workingDirectory);
        chdir($directory);
        try {
            $tester = new CommandTester($command);
            $exitCode = $tester->execute([
                'period' => '2026-12',
                'branches' => ['centro', 'norte'],
                '--parallel' => '2',
                '--dry-run' => true,
                '--only' => ['sales', 'stock'],
                '--limit' => '50',
            ]);
            $log = file_get_contents($directory . '/calls.log');
        } finally {
            chdir($workingDirectory);
            array_map(unlink(...), [$directory . '/bin/console', $directory . '/calls.log']);
            rmdir($directory . '/bin');
            rmdir($directory);
        }

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertSame([], $command->ran, 'the tenants run in their own processes, not in this one');
        self::assertStringContainsString('Succeeded: 2, Failed: 1', $tester->getDisplay());
        self::assertStringContainsString('Failed tenants: globex', $tester->getDisplay());

        self::assertIsString($log);
        $calls = array_map(
            static fn(string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            explode("\n", trim($log)),
        );
        sort($calls);
        $rest = ['2026-12', 'centro', 'norte', '--dry-run', '--only=sales', '--only=stock', '--limit=50'];
        self::assertSame(
            [
                ['app:scripted', '--tenant=acme', ...$rest],
                ['app:scripted', '--tenant=globex', ...$rest],
                ['app:scripted', '--tenant=initech', ...$rest],
            ],
            $calls,
        );
    }

    public function testInParallelWithNoFailuresItSucceeds(): void
    {
        $directory = sys_get_temp_dir() . '/nubit-per-tenant-' . bin2hex(random_bytes(6));
        mkdir($directory . '/bin', 0o777, true);
        file_put_contents($directory . '/bin/console', '<?php exit(0);');

        $workingDirectory = getcwd();
        self::assertIsString($workingDirectory);
        chdir($directory);
        try {
            $tester = new CommandTester(self::scripted(['acme', 'globex']));
            // The option with no value is "as many at a time as the default"; less than one is corrected.
            $exitCode = $tester->execute(['--parallel' => '-3']);
        } finally {
            chdir($workingDirectory);
            unlink($directory . '/bin/console');
            rmdir($directory . '/bin');
            rmdir($directory);
        }

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Invalid parallel value; using 1.', $tester->getDisplay());
        self::assertStringContainsString('All tenants processed', $tester->getDisplay());
    }

    /**
     * @param list<string>                         $tenants
     * @param array<string, int|ServiceException> $outcomes what the command does for a tenant; success when not named
     */
    private static function scripted(array $tenants, array $outcomes = []): ScriptedPerTenantCommand
    {
        $context = new TenantContext();
        $command = new ScriptedPerTenantCommand($context, $outcomes);
        $command->setName('app:scripted');
        $command->initDependencies(
            new StaticTenantRegistry(array_map(
                static fn(string $name, int $index): array => ['id' => $index + 1, 'name' => $name],
                $tenants,
                array_keys($tenants),
            )),
            new RecordingTenantConnectionSwitcher(),
            $context,
            new NullLogger(),
        );

        return $command;
    }
}

/** @internal */
final class ScriptedPerTenantCommand extends PerTenantCommand
{
    /** @var list<string> the tenants it ran for, in order */
    public array $ran = [];

    /** @param array<string, int|ServiceException> $outcomes */
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly array $outcomes,
    ) {
        parent::__construct();
    }

    protected function executeTenantCommand(
        \Symfony\Component\Console\Input\InputInterface $input,
        \Symfony\Component\Console\Output\OutputInterface $output,
    ): int {
        unset($input, $output);

        $tenant = (string) $this->tenantContext->getTenantName();
        $this->ran[] = $tenant;

        $outcome = $this->outcomes[$tenant] ?? Command::SUCCESS;
        if ($outcome instanceof ServiceException) {
            throw $outcome;
        }

        return $outcome;
    }
}

/** @internal */
final class RecordingPerTenantCommand extends PerTenantCommand
{
    /** @var array<string, mixed> */
    public array $capturedContext = [];

    public function __construct(
        private readonly TenantContext $tenantContext,
    ) {
        parent::__construct();
    }

    protected function executeTenantCommand(
        \Symfony\Component\Console\Input\InputInterface $input,
        \Symfony\Component\Console\Output\OutputInterface $output,
    ): int {
        unset($input, $output);

        $this->capturedContext = [
            'tenantId' => $this->tenantContext->getTenantId(),
            'tenantName' => $this->tenantContext->getTenantName(),
            'tenantDomain' => $this->tenantContext->getTenantDomain(),
            'actorIdentifier' => $this->tenantContext->getActorIdentifier(),
            'channel' => $this->tenantContext->getChannel(),
            'commandName' => $this->tenantContext->getCommandName(),
            'currentTenantName' => $this->currentTenantName,
        ];

        return Command::SUCCESS;
    }
}

/** @internal */
final readonly class StaticTenantRegistry implements TenantRegistryInterface
{
    /**
     * @param array<int, array<string, mixed>> $tenants
     */
    public function __construct(
        private array $tenants,
    ) {}

    public function getTenants(): array
    {
        return $this->tenants;
    }

    public function getTenantByName(string $name): ?array
    {
        foreach ($this->tenants as $tenant) {
            if (($tenant['name'] ?? null) === $name) {
                return $tenant;
            }
        }

        return null;
    }

    public function getTenantByDomain(string $domain): ?array
    {
        foreach ($this->tenants as $tenant) {
            if (($tenant['primary_domain'] ?? null) === $domain) {
                return $tenant;
            }
        }

        return null;
    }
}

/** @internal */
final class RecordingTenantConnectionSwitcher implements TenantConnectionSwitcherInterface
{
    /** @var list<string> */
    public array $tenants = [];

    public function switchConnection(string $tenant): void
    {
        $this->tenants[] = $tenant;
    }
}
