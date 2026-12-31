<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Tests\Integration\IntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `nubit:tenant:backup` from the compiled container: the command, the runner the backup module wires and the storage
 * it writes to.
 *
 * `pg_dump` itself is replaced by a stand-in that writes a dump and notes how it was called. Whether PostgreSQL can
 * dump a database is not what is being tested, and the real binary has to match the server's version, which a test
 * image does not promise.
 */
final class TenantBackupCommandTest extends IntegrationTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        // A fixed place: both paths are part of the configuration, and one kernel is compiled per configuration.
        $this->directory = sys_get_temp_dir() . '/nubit-backup-command-test';
        $this->removeDirectory();
        mkdir($this->directory . '/bin', 0o777, true);

        file_put_contents($this->directory . '/bin/pg_dump', <<<'SH'
            #!/bin/sh
            here=$(dirname "$0")
            printf '%s\n' "$@" > "$here/argv"
            printf '%s' "$PGPASSWORD" > "$here/password"
            if [ -f "$here/fail" ]; then
                echo "pg_dump: error: connection to server failed" >&2
                exit 1
            fi
            for argument in "$@"; do
                case "$argument" in
                    --file=*) printf 'DUMP' > "${argument#--file=}" ;;
                esac
            done
            SH);
        chmod($this->directory . '/bin/pg_dump', 0o755);

        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%'],
                    'backup' => [
                        'enabled' => true,
                        'storage' => ['local_directory' => $this->directory . '/storage'],
                        'pg_dump_binary' => $this->directory . '/bin/pg_dump',
                    ],
                ],
            ],
            self::fixtureMapping(),
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory();
    }

    public function testADumpIsStoredUnderTheTenantAndThePasswordNeverReachesTheCommandLine(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'Acme Corp']), $tester->getDisplay());

        $stored = $this->stored();
        self::assertCount(1, $stored);
        self::assertMatchesRegularExpression('#/backups/Acme Corp/acme-corp-full-\d{8}-\d{6}\.dump$#', $stored[0]);
        self::assertSame('DUMP', file_get_contents($stored[0]));

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Backed up tenant "Acme Corp"', $display);
        self::assertStringContainsString('4 bytes', $display);
        self::assertStringContainsString('flysystem', $display);

        $parameters = $this->entityManager()->getConnection()->getParams();
        $argv = file($this->directory . '/bin/argv', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($argv);
        self::assertContains('--format=custom', $argv);
        self::assertContains('--no-password', $argv);
        self::assertContains('--host=' . ($parameters['host'] ?? ''), $argv);
        self::assertContains('--username=' . ($parameters['user'] ?? ''), $argv);
        self::assertSame(
            $parameters['dbname'] ?? null,
            $argv[array_key_last($argv)],
            'the database is the last argument',
        );

        $password = (string) ($parameters['password'] ?? '');
        self::assertNotSame('', $password);
        self::assertSame($password, file_get_contents($this->directory . '/bin/password'));
        foreach ($argv as $argument) {
            self::assertStringNotContainsString('password=', strtolower($argument));
        }
    }

    public function testADryRunDumpsAndKeepsNothing(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'acme', '--dry-run' => true]));

        self::assertSame([], $this->stored());
        self::assertFileExists($this->directory . '/bin/argv', 'the dump still ran');
        self::assertStringContainsString('discarded', $tester->getDisplay());
    }

    public function testTheTypeOfTheBackupIsPartOfItsName(): void
    {
        $tester = $this->tester();

        self::assertSame(Command::SUCCESS, $tester->execute(['tenant' => 'acme', '--type' => 'incremental']));

        $stored = $this->stored();
        self::assertCount(1, $stored);
        self::assertStringContainsString('/backups/acme/acme-incremental-', $stored[0]);
    }

    public function testADumpThatFailsIsReportedAndLeavesNothingBehind(): void
    {
        touch($this->directory . '/bin/fail');
        $tester = $this->tester();

        self::assertSame(Command::FAILURE, $tester->execute(['tenant' => 'acme']));

        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Backup failed for tenant "acme"', $display);
        self::assertSame([], $this->stored());
        self::assertSame([], glob(sys_get_temp_dir() . '/nubit-tenant-backup-*'), 'the temporary dump is removed');
    }

    private function tester(): CommandTester
    {
        self::assertNotNull($this->kernel);

        return new CommandTester(new Application($this->kernel)->find('nubit:tenant:backup'));
    }

    /** @return list<string> the dumps in the backup storage */
    private function stored(): array
    {
        if (!is_dir($this->directory . '/storage')) {
            return [];
        }

        $found = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory . '/storage', \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $found[] = $file->getPathname();
        }
        sort($found);

        return $found;
    }

    private function removeDirectory(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $entry */
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }
}
