<?php

declare(strict_types=1);

namespace Nubit\Tests\Benchmark;

use Nubit\AdminBundle\Export\Entity\ExportJob;
use Nubit\AdminBundle\Export\ExportRequestService;
use Nubit\AdminBundle\Export\Message\RunExport;
use Nubit\AdminBundle\Export\Message\RunExportHandler;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Tests\Integration\Fixture\Entity\LedgerEntry;
use Nubit\Tests\Integration\Fixture\Entity\TestUser;
use Nubit\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a grid and an export cost once the table is large.
 *
 * The integration suite proves these paths are correct on a few hundred rows.
 * It cannot say what they cost on the tables they were built for, and seeding
 * millions of rows does not belong in a suite that runs on every push. This one
 * runs on a schedule (.github/workflows/benchmarks.yml) and by hand
 * (`composer benchmark`), against the budgets published in
 * docs/platform/scale-benchmarks.md.
 *
 * A budget is a ceiling for a regression, not a performance claim: each is set
 * well above the figure measured when it was written, so a run fails
 * when a path changes shape — a count that became exact, a writer that started
 * buffering — and not when a shared runner has a slow morning.
 *
 * The constants are the single source for the numbers; the document quotes them.
 */
#[CoversNothing]
final class ScaleBenchmarkTest extends IntegrationTestCase
{
    public const int GRID_ROWS = 2_000_000;
    public const int EXPORT_ROWS = 500_000;

    /** A page of a cursor-paginated grid, wherever in the table it is. */
    public const int CURSOR_PAGE_BUDGET_MS = 250;

    /** A page whose filter or search matches nothing: the whole table is scanned to find that out. */
    public const int UNINDEXED_SCAN_BUDGET_MS = 2_000;

    /** A page of an offset-paginated grid, which also counts the table and sums a column. */
    public const int COUNTED_PAGE_BUDGET_MS = 2_000;

    /** Page 1,000 of an offset-paginated grid: PostgreSQL reads and discards every row before it. */
    public const int DEEP_OFFSET_PAGE_BUDGET_MS = 3_000;

    public const int EXPORT_BUDGET_SECONDS = 180;
    public const int EXPORT_PEAK_MEMORY_BUDGET_MB = 32;

    private const int PAGE_SIZE = 50;

    /** Each request is timed this many times after a warm-up; the median is what is compared. */
    private const int SAMPLES = 5;

    /** @var list<array{string, string, string}> name, measured, budget */
    private static array $results = [];

    private string $workspace = '';

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/nubit-benchmark-' . bin2hex(random_bytes(4));

        $this->boot(
            [NubitAdminBundle::class],
            [
                'framework' => [
                    'messenger' => [
                        'transports' => ['exports' => 'in-memory://'],
                        'routing' => [RunExport::class => 'exports'],
                    ],
                ],
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%'],
                    'export' => [
                        'enabled' => true,
                        'queued' => true,
                        'directory' => $this->workspace,
                        'queued_format' => 'xlsx',
                    ],
                ],
            ],
            self::fixtureMapping(),
            [
                'providers' => [
                    'app_users' => ['entity' => ['class' => TestUser::class, 'property' => 'email']],
                ],
                'firewalls' => ['main' => ['security' => false]],
            ],
        );

        $this->resetSchema();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ('' !== $this->workspace && is_dir($this->workspace)) {
            (new Filesystem())->remove($this->workspace);
        }
    }

    public static function tearDownAfterClass(): void
    {
        parent::tearDownAfterClass();

        self::publishResults();
    }

    /**
     * The grid built for large tables: cursor pagination, no exact count.
     *
     * The first page and a page from the middle of the table share one budget
     * because that is the property a cursor buys — a page costs the same
     * wherever it is. The two scans are the opposite case, stated rather than
     * hidden: a filter or a search on a column without an index reads the whole
     * table when nothing matches.
     */
    public function testACursorPaginatedGridOnTwoMillionRows(): void
    {
        $this->seedLedger(self::GRID_ROWS);

        $firstPage = '/api/ledger_entries?itemsPerPage=' . self::PAGE_SIZE;
        $response = $this->get($firstPage);
        self::assertCount(self::PAGE_SIZE, $this->members($response));
        // The footer's figure comes from the planner's statistics, never from a count.
        self::assertGreaterThan(self::GRID_ROWS * 0.9, (int) $response->headers->get('X-Estimated-Count'));

        $this->assertWithinBudget('Cursor grid, first page', $firstPage, self::CURSOR_PAGE_BUDGET_MS);

        $middle = $firstPage . '&' . http_build_query(['id' => ['lt' => intdiv(self::GRID_ROWS, 2)]]);
        self::assertCount(self::PAGE_SIZE, $this->members($this->get($middle)));
        $this->assertWithinBudget(
            'Cursor grid, page from the middle of the table',
            $middle,
            self::CURSOR_PAGE_BUDGET_MS,
        );

        $commonFilter = $firstPage . '&' . http_build_query(['filter' => '["account","=","ACC-3"]']);
        self::assertCount(self::PAGE_SIZE, $this->members($this->get($commonFilter)));
        $this->assertWithinBudget(
            'Cursor grid, filter that matches a fifth of the rows',
            $commonFilter,
            self::CURSOR_PAGE_BUDGET_MS,
        );

        $noMatchFilter = $firstPage . '&' . http_build_query(['filter' => '["account","=","nothing"]']);
        self::assertCount(0, $this->members($this->get($noMatchFilter)));
        $this->assertWithinBudget(
            'Cursor grid, filter on an unindexed column that matches nothing',
            $noMatchFilter,
            self::UNINDEXED_SCAN_BUDGET_MS,
        );

        $noMatchSearch =
            $firstPage . '&' . http_build_query(['searchValue' => 'nothing', 'searchExpr' => ['reference', 'account']]);
        self::assertCount(0, $this->members($this->get($noMatchSearch)));
        $this->assertWithinBudget(
            'Cursor grid, global search that matches nothing',
            $noMatchSearch,
            self::UNINDEXED_SCAN_BUDGET_MS,
        );
    }

    /**
     * The grid nobody decided anything about: offset pagination, an exact total
     * and a summed column, all computed on every page.
     *
     * It works at this size, and these budgets are what "works" means — which is
     * the argument for `#[GridScale]` on a table expected to grow.
     */
    public function testAnOffsetPaginatedGridOnTwoMillionRows(): void
    {
        $this->seedInvoices(self::GRID_ROWS);

        $firstPage = '/api/invoices?itemsPerPage=' . self::PAGE_SIZE;
        $response = $this->get($firstPage);
        self::assertCount(self::PAGE_SIZE, $this->members($response));
        self::assertSame(self::GRID_ROWS, $this->total($response));

        $this->assertWithinBudget(
            'Offset grid with exact count and summary, first page',
            $firstPage,
            self::COUNTED_PAGE_BUDGET_MS,
        );

        $deepPage = $firstPage . '&page=1000';
        self::assertCount(self::PAGE_SIZE, $this->members($this->get($deepPage)));
        $this->assertWithinBudget(
            'Offset grid with exact count and summary, page 1,000',
            $deepPage,
            self::DEEP_OFFSET_PAGE_BUDGET_MS,
        );
    }

    /**
     * The export somebody actually needed: more rows than a request can carry,
     * written by the queued path.
     *
     * Time is bounded loosely, since a worker has minutes. Memory is the claim:
     * the writer appends each row as it arrives, so half a million rows must
     * cost what fifty thousand do.
     */
    public function testAQueuedExportOfHalfAMillionRows(): void
    {
        $this->seedUser();
        $this->seedLedger(self::EXPORT_ROWS);

        $service = $this->container()->get(ExportRequestService::class);
        self::assertInstanceOf(ExportRequestService::class, $service);
        $handler = $this->container()->get(RunExportHandler::class);
        self::assertInstanceOf(RunExportHandler::class, $handler);

        $job = $service->queue(LedgerEntry::class, [], 'ledger', 'admin@example.com');
        $id = (string) $job->getId();

        $peakBefore = memory_get_peak_usage(true);
        $startedAt = hrtime(true);

        $handler(new RunExport($id));

        $seconds = (hrtime(true) - $startedAt) / 1_000_000_000;
        $peakGrowthMb = (memory_get_peak_usage(true) - $peakBefore) / (1024 * 1024);

        $this->entityManager()->clear();
        $finished = $this->entityManager()->find(ExportJob::class, $id);
        self::assertInstanceOf(ExportJob::class, $finished);
        self::assertSame(ExportJob::STATUS_READY, $finished->getStatus(), (string) $finished->getFailureReason());
        self::assertSame(self::EXPORT_ROWS, $finished->getRowCount());

        $fileMb = (int) filesize((string) $finished->getStoragePath()) / (1024 * 1024);

        self::record(
            'Queued XLSX export, time',
            sprintf('%.1f s', $seconds),
            sprintf('%d s', self::EXPORT_BUDGET_SECONDS),
        );
        self::record(
            'Queued XLSX export, peak memory growth',
            sprintf('%.1f MB', $peakGrowthMb),
            sprintf('%d MB', self::EXPORT_PEAK_MEMORY_BUDGET_MB),
        );
        self::record('Queued XLSX export, file size', sprintf('%.1f MB', $fileMb), 'not budgeted');

        self::assertLessThan(self::EXPORT_BUDGET_SECONDS, $seconds, 'The export took longer than its budget.');
        self::assertLessThan(
            self::EXPORT_PEAK_MEMORY_BUDGET_MB,
            $peakGrowthMb,
            'Peak memory grew past the budget: the writer is holding rows.',
        );
    }

    // ── Measuring ─────────────────────────────────────────────────────────

    private function assertWithinBudget(string $name, string $path, int $budgetMs): void
    {
        // Once unmeasured: the first request of its kind pays for metadata and
        // query parsing that no later one does.
        $this->get($path);

        $samples = [];
        for ($sample = 0; $sample < self::SAMPLES; ++$sample) {
            $startedAt = hrtime(true);
            $response = $this->get($path);
            $samples[] = (hrtime(true) - $startedAt) / 1_000_000;

            self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        }

        sort($samples);
        $median = $samples[intdiv(self::SAMPLES, 2)];

        self::record($name, sprintf('%.0f ms', $median), sprintf('%d ms', $budgetMs));

        self::assertLessThan(
            $budgetMs,
            $median,
            sprintf(
                '%s: median of %d requests was %.0f ms, over the %d ms budget.',
                $name,
                self::SAMPLES,
                $median,
                $budgetMs,
            ),
        );
    }

    private static function record(string $name, string $measured, string $budget): void
    {
        self::$results[] = [$name, $measured, $budget];
    }

    /**
     * Printed for a person running it, and appended to the job summary in CI,
     * where the figures of every scheduled run stay readable without the logs.
     */
    private static function publishResults(): void
    {
        if ([] === self::$results) {
            return;
        }

        $lines = [
            sprintf(
                '### Scale benchmarks (PHP %s, %s grid rows, %s export rows)',
                PHP_VERSION,
                number_format(self::GRID_ROWS),
                number_format(self::EXPORT_ROWS),
            ),
            '',
            '| Measurement | Measured | Budget |',
            '| --- | ---: | ---: |',
        ];
        foreach (self::$results as [$name, $measured, $budget]) {
            $lines[] = sprintf('| %s | %s | %s |', $name, $measured, $budget);
        }

        $table = implode("\n", $lines) . "\n";

        fwrite(STDERR, "\n" . $table);

        $summary = getenv('GITHUB_STEP_SUMMARY');
        if (is_string($summary) && '' !== $summary) {
            file_put_contents($summary, $table, FILE_APPEND);
        }
    }

    // ── Requests ──────────────────────────────────────────────────────────

    private function get(string $path): Response
    {
        return $this->requestResponse($path, [], ['Accept' => 'application/ld+json']);
    }

    /** @return list<mixed> */
    private function members(Response $response): array
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $payload = $this->decode($response);
        $members = $payload['hydra:member'] ?? $payload['member'] ?? null;
        self::assertIsArray($members);

        return array_values($members);
    }

    private function total(Response $response): int
    {
        $payload = $this->decode($response);
        $total = $payload['hydra:totalItems'] ?? $payload['totalItems'] ?? null;
        self::assertIsInt($total);

        return $total;
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }

    // ── Seeding ───────────────────────────────────────────────────────────

    /**
     * Seeded in SQL: millions of entities through the unit of work would take
     * longer than everything being measured. ANALYZE afterwards, because the
     * estimated count reads the planner's statistics and autovacuum will not
     * have visited a table that is seconds old.
     */
    private function seedLedger(int $rows): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement(<<<'SQL'
            INSERT INTO fixture_ledger_entry (id, reference, account)
            SELECT i, 'L-' || lpad(i::text, 8, '0'), 'ACC-' || (i % 5)
            FROM generate_series(1, CAST(? AS integer)) AS i
            SQL, [$rows]);
        $connection->executeStatement('ANALYZE fixture_ledger_entry');
    }

    private function seedInvoices(int $rows): void
    {
        $connection = $this->entityManager()->getConnection();
        $connection->executeStatement(<<<'SQL'
            INSERT INTO fixture_invoice (id, number, customer, total, issued_at, paid, status)
            SELECT i, 'N-' || lpad(i::text, 8, '0'), 'Customer ' || (i % 5000), (i % 1000) + 0.50,
                   DATE '2026-01-01' + (i % 300), i % 2 = 0, 'issued'
            FROM generate_series(1, CAST(? AS integer)) AS i
            SQL, [$rows]);
        $connection->executeStatement('ANALYZE fixture_invoice');
    }

    private function seedUser(): void
    {
        $entityManager = $this->entityManager();

        $user = new TestUser();
        $user->setEmail('admin@example.com')->setRoles(['ROLE_ADMIN'])->setPassword('unused');
        $entityManager->persist($user);
        $entityManager->flush();
        $entityManager->clear();
    }
}
