<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Export;

use ApiPlatform\Doctrine\Orm\Extension\QueryResultCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Nubit\ApiPlatform\Doctrine\GridScaleRegistry;
use Nubit\Platform\Export\XlsExporter;
use Nubit\Platform\Export\XlsExportTooLargeException;
use Override;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the rows of an inline export: every row the query matches, or none.
 *
 * An export asked for in the "xlsx" format is a collection request like any
 * other, so left alone it is paginated like any other — the spreadsheet holds
 * the first page and nothing says the rest is missing. Lifting pagination is
 * not enough either: the rows would all be hydrated and normalized before the
 * encoder could count them, which is the out-of-memory failure the row limit
 * exists to prevent.
 *
 * So this reads one row past the limit, in place of the paginator. Within the
 * limit the export is complete; past it the request is refused with a 413
 * before a single row is normalized, and the message points at the queued
 * export, which streams.
 *
 * Registered just ahead of API Platform's pagination extension, so everything
 * that shapes the query — filters, row scope, ordering, eager loading — has
 * already run.
 *
 * @implements QueryResultCollectionExtensionInterface<object>
 */
final readonly class InlineExportExtension implements QueryResultCollectionExtensionInterface
{
    /** One step ahead of `api_platform.doctrine.orm.query_extension.pagination` (-64). */
    public const int PRIORITY = -63;

    public function __construct(
        private GridScaleRegistry $gridScales,
        private int $defaultInlineLimit = 5_000,
        private string $exportFormat = XlsxEncoder::FORMAT,
    ) {}

    #[Override]
    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        // The query is complete by the time it reaches this extension; the only
        // thing left to decide is how its result is read.
    }

    #[Override]
    public function supportsResult(string $resourceClass, ?Operation $operation = null, array $context = []): bool
    {
        $request = $context['request'] ?? null;

        return $request instanceof Request && $request->getRequestFormat(null) === $this->exportFormat;
    }

    /**
     * @return list<object>
     *
     * @throws XlsExportTooLargeException when the query matches more rows than the resource exports inline
     */
    #[Override]
    public function getResult(
        QueryBuilder $queryBuilder,
        ?string $resourceClass = null,
        ?Operation $operation = null,
        array $context = [],
    ): iterable {
        $limit = $this->limitFor($resourceClass);

        $queryBuilder->setFirstResult(null)->setMaxResults($limit + 1);

        $rows = $this->fetch($queryBuilder);

        if (count($rows) > $limit) {
            throw new XlsExportTooLargeException($limit);
        }

        return $rows;
    }

    /**
     * The resource's own inline limit, never above what the inline writer
     * accepts: a higher number would only move the refusal to the encoder,
     * after the rows had been loaded.
     */
    private function limitFor(?string $resourceClass): int
    {
        $declared = null === $resourceClass ? null : $this->gridScales->find($resourceClass)?->inlineExportLimit;

        return min($declared ?? $this->defaultInlineLimit, XlsExporter::DEFAULT_MAX_INLINE_ROWS);
    }

    /**
     * A joined query returns one SQL row per joined record, so `LIMIT` would
     * count those instead of resources and the row past the limit would never
     * show up. Doctrine's paginator limits by resource; it costs an extra
     * query, which a plain query does not need.
     *
     * @return list<object>
     */
    private function fetch(QueryBuilder $queryBuilder): array
    {
        if ([] === $queryBuilder->getDQLPart('join')) {
            /** @var list<object> $rows */
            $rows = $queryBuilder->getQuery()->getResult();

            return $rows;
        }

        /** @var list<object> $rows */
        $rows = iterator_to_array(new Paginator($queryBuilder->getQuery(), fetchJoinCollection: true), false);

        return $rows;
    }
}
