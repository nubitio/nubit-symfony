<?php

declare(strict_types=1);

namespace Nubit\Tests\Integration\Scale;

use Doctrine\ORM\QueryBuilder;
use Nubit\AdminBundle\Export\InlineExportExtension;
use Nubit\AdminBundle\NubitAdminBundle;
use Nubit\Platform\Export\XlsExportTooLargeException;
use Nubit\Tests\Integration\Fixture\Entity\Invoice;
use Nubit\Tests\Integration\IntegrationTestCase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\HttpFoundation\Response;

/**
 * The spreadsheet a grid's export button downloads.
 *
 * It is the same collection request the grid makes, in another format — which
 * is how it came to hold the first page only: thirty rows of a table of
 * thousands, in a file that looks finished. An export is every row the query
 * matches, or a refusal that says why.
 */
#[CoversNothing]
final class InlineExportTest extends IntegrationTestCase
{
    private const string XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const int INLINE_LIMIT = 40;

    protected function setUp(): void
    {
        $this->boot(
            [NubitAdminBundle::class],
            [
                'nubit_admin' => [
                    'app_profile' => 'internal',
                    'auth' => ['secret' => '%env(APP_SECRET)%'],
                    'export' => ['enabled' => true, 'inline_limit' => self::INLINE_LIMIT],
                ],
            ],
            self::fixtureMapping(),
        );

        $this->resetSchema();
    }

    /** More rows than a page holds, fewer than the limit: all of them. */
    public function testTheExportHoldsEveryRowAndNotJustTheFirstPage(): void
    {
        $this->seed(35);

        $numbers = $this->exportedNumbers($this->export());

        self::assertCount(35, $numbers);
        self::assertSame(35, count(array_unique($numbers)));
    }

    public function testTheExportAtTheLimitIsStillServed(): void
    {
        $this->seed(self::INLINE_LIMIT);

        self::assertCount(self::INLINE_LIMIT, $this->exportedNumbers($this->export()));
    }

    /**
     * One row past the limit is refused, not cut short: a file missing its last
     * row is indistinguishable from a complete one.
     */
    public function testAnExportPastTheLimitIsRefusedRatherThanTruncated(): void
    {
        $this->seed(self::INLINE_LIMIT + 1);

        $response = $this->export();

        self::assertSame(
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
            $response->getStatusCode(),
            substr((string) $response->getContent(), 0, 500),
        );
        self::assertStringContainsString('40-row limit', (string) $response->getContent());
    }

    /** The limit is on what the query matches, so a narrower grid still exports. */
    public function testTheLimitCountsTheFilteredRows(): void
    {
        $this->seed(200);

        $numbers = $this->exportedNumbers($this->export([
            'filter' => json_encode(['customer', '=', 'Customer 7'], JSON_THROW_ON_ERROR),
        ]));

        // 200 rows over 50 customers.
        self::assertCount(4, $numbers);
    }

    /** A page the client asked for does not shrink the export either. */
    public function testPaginationParametersDoNotCutTheExport(): void
    {
        $this->seed(35);

        self::assertCount(35, $this->exportedNumbers($this->export(['itemsPerPage' => '5', 'page' => '2'])));
    }

    public function testTheExportKeepsTheOrderTheGridAskedFor(): void
    {
        $this->seed(35);

        $numbers = $this->exportedNumbers($this->export([
            'sort' => json_encode([['selector' => 'number', 'desc' => true]], JSON_THROW_ON_ERROR),
        ]));

        self::assertSame('N-0000035', $numbers[0]);
        self::assertSame('N-0000001', $numbers[34]);
    }

    /** The grid itself is untouched: it still reads a page at a time. */
    public function testTheGridIsStillPaginated(): void
    {
        $this->seed(35);

        $payload = $this->request('/api/invoices', [], ['Accept' => 'application/ld+json']);

        self::assertCount(30, self::rowList($payload, isset($payload['hydra:member']) ? 'hydra:member' : 'member'));
    }

    /**
     * A joined query returns one SQL row per joined record, so a plain `LIMIT`
     * would count those and not resources. The joined path is read through
     * Doctrine's paginator; this runs it on PostgreSQL at and past the limit.
     */
    public function testAJoinedQueryIsCountedByResource(): void
    {
        $this->seed(self::INLINE_LIMIT);
        $extension = $this->container()->get(InlineExportExtension::class);
        self::assertInstanceOf(InlineExportExtension::class, $extension);

        self::assertCount(self::INLINE_LIMIT, [...$extension->getResult($this->joinedQuery(), Invoice::class)]);

        $this->seed(1, startingAt: self::INLINE_LIMIT + 1);

        $this->expectException(XlsExportTooLargeException::class);
        $extension->getResult($this->joinedQuery(), Invoice::class);
    }

    private function joinedQuery(): QueryBuilder
    {
        return $this
            ->entityManager()
            ->createQueryBuilder()
            ->select('o', 'currency')
            ->from(Invoice::class, 'o')
            ->leftJoin('o.currency', 'currency');
    }

    /** @param array<string, string> $query */
    private function export(array $query = []): Response
    {
        return $this->requestResponse('/api/invoices', $query, ['Accept' => self::XLSX]);
    }

    /**
     * The `number` column of the downloaded workbook, in sheet order.
     *
     * @return list<string>
     */
    private function exportedNumbers(Response $response): array
    {
        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
            substr((string) $response->getContent(), 0, 500),
        );

        $file = (string) tempnam(sys_get_temp_dir(), 'nubit-inline-export');
        file_put_contents($file, (string) $response->getContent());

        try {
            /** @var list<list<mixed>> $rows */
            $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        } finally {
            unlink($file);
        }

        $numbers = [];
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if (is_string($cell) && str_starts_with($cell, 'N-')) {
                    $numbers[] = $cell;
                }
            }
        }

        return $numbers;
    }

    private function seed(int $rows, int $startingAt = 1): void
    {
        $this
            ->entityManager()
            ->getConnection()
            ->executeStatement(
                <<<'SQL'
                    INSERT INTO fixture_invoice (id, number, customer, total, issued_at, paid, status)
                    SELECT n, 'N-' || lpad(n::text, 7, '0'), 'Customer ' || (n % 50), (n % 1000) + 0.50,
                           DATE '2026-01-01' + (n % 300), n % 2 = 0, 'issued'
                    FROM generate_series(CAST(:first AS integer), CAST(:last AS integer)) AS n
                    SQL,
                ['first' => $startingAt, 'last' => $startingAt + $rows - 1],
            );
    }
}
