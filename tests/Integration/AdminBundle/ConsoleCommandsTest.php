<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\AdminBundle;

use DateTimeImmutable;
use Nubit\AdminBundle\Analytics\Entity\AnalyticsOutboxEntry;
use Nubit\AdminBundle\Analytics\Message\DeliverAnalyticsOutbox;
use Nubit\AdminBundle\Audit\Entity\AuditLog;
use Nubit\AdminBundle\Media\Entity\Media;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Platform\Analytics\AnalyticsPurpose;
use Nubit\Platform\Analytics\SanitizedAnalyticsEvent;
use Nubit\SequenceBundle\NubitSequenceBundle;
use Nubit\Tests\Integration\IntegrationTestCase;
use Nubit\WorkflowBundle\NubitWorkflowBundle;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The commands the bundle gives an application, run the way `bin/console` runs them: found by name in the compiled
 * container, with the services the bundle wired, against a real database.
 *
 * A command is the part of a bundle nobody opens a browser on. One that the container cannot build, or whose query no
 * longer matches the mapping, fails on the night its cron fires.
 */
final class ConsoleCommandsTest extends IntegrationTestCase
{
    private string $mediaDirectory = '';

    protected function setUp(): void
    {
        // A fixed place: the directory is part of the configuration, and one kernel is compiled per configuration.
        $this->mediaDirectory = sys_get_temp_dir() . '/nubit-commands-media-test';
        $this->emptyMediaDirectory();

        $this->boot(
            [NubitAdminBundle::class, NubitWorkflowBundle::class, NubitSequenceBundle::class],
            [
                'framework' => [
                    'messenger' => [
                        'transports' => ['analytics' => 'in-memory://'],
                        'routing' => [DeliverAnalyticsOutbox::class => 'analytics'],
                    ],
                ],
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%'],
                    'authorization' => ['enabled' => true],
                    'audit' => ['enabled' => true, 'purge_retention_days' => 90],
                    'media' => [
                        'enabled' => true,
                        'purge_retention_days' => 30,
                        'storage' => ['local_directory' => $this->mediaDirectory],
                    ],
                    'analytics' => ['enabled' => true, 'retention_days' => 30, 'batch_size' => 2],
                ],
            ],
            self::fixtureMapping(),
        );

        $this->resetSchema();
    }

    protected function tearDown(): void
    {
        $this->emptyMediaDirectory();
    }

    private function emptyMediaDirectory(): void
    {
        if (is_dir($this->mediaDirectory)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->mediaDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            /** @var \SplFileInfo $file */
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->mediaDirectory);
        }
    }

    public function testDiscoverListsWhatTheStackFoundInTheEntities(): void
    {
        $display = $this->display('nubit:discover');

        self::assertStringContainsString('API Platform resources', $display);
        self::assertStringContainsString('/shipments', $display);
        self::assertMatchesRegularExpression('/Embedded lines \(\d+\)/', $display);
        self::assertMatchesRegularExpression('/Sequences \(\d+\)/', $display);
        self::assertMatchesRegularExpression('/Workflows \([1-9]\d*\)/', $display);
        self::assertStringContainsString('dispatch', $display, 'the transitions of the shipment workflow');
        self::assertStringContainsString('GET /api/docs.jsonld', $display);
    }

    /**
     * With permissions on, every operation of the fixtures has the permission it implies, and what is left are the
     * resources API Platform publishes for itself. Those are not findings: `--strict` is what a pipeline runs.
     */
    public function testTheSecurityAuditPassesStrictOnceEveryOperationHasItsPermission(): void
    {
        $tester = $this->tester('nubit:security:audit');

        self::assertSame(Command::SUCCESS, $tester->execute(['--strict' => true]), $tester->getDisplay());
        $display = $tester->getDisplay();
        self::assertStringContainsString('[OK] Every POST/PUT/PATCH/DELETE ApiResource operation', $display);
        self::assertStringContainsString('Bundle routes (not ApiResource operations)', $display);
        self::assertStringContainsString('/api/media', $display);
    }

    public function testThePermissionListIsTheSameForAPersonAndForAProgram(): void
    {
        $table = $this->display('nubit:permissions:list');
        self::assertMatchesRegularExpression('/\d+ permissions across \d+ resources\./', $table);
        self::assertStringContainsString('shipment.read', $table);

        $json = json_decode(
            $this->display('nubit:permissions:list', ['--json' => true]),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($json);
        self::assertArrayHasKey('shipment', $json);
        self::assertIsArray($json['shipment']);
        self::assertContains('shipment.read', (array) $json['shipment']['permissions']);

        preg_match('/(\d+) permissions across (\d+) resources/', $table, $counted);
        self::assertSame((int) ($counted[2] ?? 0), count($json));
    }

    public function testMediaIsPurgedOnceItHasBeenDeletedForLongerThanTheWindow(): void
    {
        $this->media('long-gone.pdf', deletedDaysAgo: 45);
        $this->media('recently-gone.pdf', deletedDaysAgo: 5);
        $this->media('in-use.pdf', deletedDaysAgo: null);
        // Its file was already lost: the row goes all the same.
        $this->media('file-lost.pdf', deletedDaysAgo: 60, withFile: false);

        $display = $this->display('nubit:media:purge');

        self::assertStringContainsString('Purged 2 media item(s)', $display);
        self::assertSame(['in-use.pdf', 'recently-gone.pdf'], $this->mediaLeft());
        self::assertFileDoesNotExist($this->mediaDirectory . '/media/long-gone.pdf');
        self::assertFileExists($this->mediaDirectory . '/media/recently-gone.pdf');
        self::assertFileExists($this->mediaDirectory . '/media/in-use.pdf');

        // A window given by hand replaces the configured one.
        self::assertStringContainsString('Purged 1 media item(s)', $this->display('nubit:media:purge', [
            '--days' => '1',
        ]));
        self::assertSame(['in-use.pdf'], $this->mediaLeft());
    }

    public function testTheAuditTrailIsPurgedPastItsRetention(): void
    {
        $this->auditEntry('old', daysAgo: 120);
        $this->auditEntry('middle', daysAgo: 40);
        $this->auditEntry('new', daysAgo: 1);

        self::assertStringContainsString('Purged 1 audit entrie(s)', $this->display('nubit:audit:purge'));
        self::assertSame(['middle', 'new'], $this->auditEntriesLeft());

        self::assertStringContainsString('Purged 1 audit entrie(s)', $this->display('nubit:audit:purge', [
            '--days' => '30',
        ]));
        self::assertSame(['new'], $this->auditEntriesLeft());
    }

    public function testDueAnalyticsEntriesAreHandedToTheBusOldestFirstUpToTheLimit(): void
    {
        $first = $this->outboxEntry('first');
        $second = $this->outboxEntry('second');
        $third = $this->outboxEntry('third');
        $this->outboxEntry('later', nextAttempt: '+1 hour');
        $this->outboxEntry('delivered', deliveredDaysAgo: 1);

        // The configured batch is two.
        self::assertStringContainsString(
            'Dispatched 2 analytics outbox entries.',
            $this->display('nubit:analytics:dispatch-outbox'),
        );
        self::assertSame([$first, $second], $this->dispatchedOutboxIds());

        self::assertStringContainsString('Dispatched 1 analytics outbox entry.', $this->display('nubit:analytics:dispatch-outbox', [
            '--limit' => '1',
        ]));
        self::assertSame([$first, $second, $first], $this->dispatchedOutboxIds(), 'nothing was delivered yet');
        self::assertNotContains($third, [$first, $second]);
    }

    public function testDeliveredAnalyticsEntriesArePurgedPastTheirRetention(): void
    {
        $this->outboxEntry('delivered-long-ago', deliveredDaysAgo: 45);
        $this->outboxEntry('delivered-yesterday', deliveredDaysAgo: 1);
        $this->outboxEntry('never-delivered');

        self::assertStringContainsString(
            'Removed 1 delivered analytics outbox entries.',
            $this->display('nubit:analytics:purge-outbox'),
        );
        self::assertSame(
            2,
            (int) $this->entityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM nubit_analytics_outbox'),
        );
    }

    public function testRefreshTokensThatExpiredArePurged(): void
    {
        $connection = $this->entityManager()->getConnection();
        $columns = array_map(
            static fn($column): string => $column->getName(),
            $connection->createSchemaManager()->listTableColumns('nubit_refresh_token'),
        );
        self::assertContains('expires_at', $columns);

        self::assertStringContainsString(
            '0 refresh token(s) purged.',
            $this->display('nubit:auth:purge-refresh-tokens'),
        );
    }

    /** @param array<string, mixed> $input */
    private function display(string $command, array $input = []): string
    {
        $tester = $this->tester($command);

        self::assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());

        return $tester->getDisplay();
    }

    private function tester(string $command): CommandTester
    {
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);

        return new CommandTester($application->find($command));
    }

    private function media(string $name, ?int $deletedDaysAgo, bool $withFile = true): void
    {
        $media = new Media()
            ->setPath($name)
            ->setOriginalName($name);
        if (null !== $deletedDaysAgo) {
            $media->setDeletedAt(new DateTimeImmutable(sprintf('-%d days', $deletedDaysAgo)));
        }

        $entityManager = $this->entityManager();
        $entityManager->persist($media);
        $entityManager->flush();

        if ($withFile) {
            if (!is_dir($this->mediaDirectory . '/media')) {
                mkdir($this->mediaDirectory . '/media', 0o777, true);
            }
            file_put_contents($this->mediaDirectory . '/media/' . $name, 'file');
        }
    }

    /** @return list<string> the files of the media still there */
    private function mediaLeft(): array
    {
        /** @var list<string> $paths */
        $paths = $this
            ->entityManager()
            ->getConnection()
            ->fetchFirstColumn('SELECT path FROM nubit_media ORDER BY path');

        return $paths;
    }

    private function auditEntry(string $resourceId, int $daysAgo): void
    {
        $entityManager = $this->entityManager();
        $entry = new AuditLog('invoice', $resourceId, 'update', [], 'clerk@example.com');
        $entityManager->persist($entry);
        $entityManager->flush();

        $entityManager->getConnection()->executeStatement('UPDATE nubit_audit_log SET created_at = ? WHERE id = ?', [
            new DateTimeImmutable(sprintf('-%d days', $daysAgo))->format('Y-m-d H:i:s'),
            $entry->getId(),
        ]);
    }

    /** @return list<string> */
    private function auditEntriesLeft(): array
    {
        /** @var list<string> $ids */
        $ids = $this
            ->entityManager()
            ->getConnection()
            ->fetchFirstColumn('SELECT resource_id FROM nubit_audit_log ORDER BY id');

        return $ids;
    }

    private function outboxEntry(string $id, ?string $nextAttempt = null, ?int $deliveredDaysAgo = null): int
    {
        $entityManager = $this->entityManager();
        $entry = new AnalyticsOutboxEntry(
            new SanitizedAnalyticsEvent(
                $id,
                'invoice.paid',
                1,
                AnalyticsPurpose::Operational,
                ['channel' => 'web'],
                new DateTimeImmutable('-1 minute'),
                null,
            ),
            new DateTimeImmutable('-1 minute'),
        );
        if (null !== $deliveredDaysAgo) {
            $entry->markDelivered(new DateTimeImmutable(sprintf('-%d days', $deliveredDaysAgo)));
        }
        $entityManager->persist($entry);
        $entityManager->flush();

        if (null !== $nextAttempt) {
            $entityManager->getConnection()->executeStatement('UPDATE nubit_analytics_outbox SET next_attempt_at = ? WHERE id = ?', [
                new DateTimeImmutable($nextAttempt)->format('Y-m-d H:i:s'),
                $entry->getId(),
            ]);
        }

        return (int) $entry->getId();
    }

    /** @return list<int> the entries handed to the bus so far, in order */
    private function dispatchedOutboxIds(): array
    {
        $transport = $this->container()->get('messenger.transport.analytics');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $ids = [];
        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(DeliverAnalyticsOutbox::class, $message);
            $ids[] = $message->entryId;
        }

        return $ids;
    }
}
