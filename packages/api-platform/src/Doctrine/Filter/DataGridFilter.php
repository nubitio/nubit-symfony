<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Doctrine\Filter;

use ApiPlatform\Doctrine\Orm\Filter\AbstractFilter;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Mapping\ClassMetadata;
use Nubit\ApiPlatform\Doctrine\GridScaleRegistry;
use Nubit\ApiPlatform\Exception\GridQueryTooComplexException;
use Nubit\ApiPlatform\Exception\SortNotSupportedException;
use Nubit\Platform\Exception\ServiceException;
use Nubit\Platform\Internal\Text;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Serializer\NameConverter\NameConverterInterface;
use Throwable;

/**
 * API Platform filter implementing the Nubit grid contract: `sort`, `filter`,
 * and `searchValue` query parameters as serialized by @nubitio/core.
 *
 * Fields without a direct ORM mapping (computed columns, joins, subqueries)
 * are delegated to GridVirtualFieldInterface implementations tagged with
 * `nubit.api_platform.grid_virtual_field`.
 */
class DataGridFilter extends AbstractFilter
{
    /**
     * What one grid request may ask of the database.
     *
     * `sort` and `filter` arrive from the query string, so their size is chosen
     * by whoever sends the request. Each criterion becomes a predicate and a
     * bound parameter, and each `LIKE` among them a scan PostgreSQL cannot
     * always serve from an index: without a ceiling, one request can carry
     * thousands of them. The ceilings sit far above what a grid produces — a
     * screen with every column filtered and a long multi-select is still an
     * order of magnitude below them.
     */
    public const int MAX_SORT_FIELDS = 8;

    /** Criteria in one `filter`, counted across every nested group. */
    public const int MAX_FILTER_CRITERIA = 100;

    /** How deep groups of criteria may nest. */
    public const int MAX_FILTER_DEPTH = 8;

    /** Values in one criterion, which is what bounds an `in` list. */
    public const int MAX_FILTER_VALUES = 500;

    /** Characters in one filter value. */
    public const int MAX_FILTER_VALUE_LENGTH = 1_000;

    /**
     * @param array<string, mixed>|null            $properties
     * @param iterable<GridVirtualFieldInterface>  $virtualFields
     */
    public function __construct(
        ManagerRegistry $managerRegistry,
        ?LoggerInterface $logger = null,
        ?array $properties = null,
        ?NameConverterInterface $nameConverter = null,
        #[AutowireIterator('nubit.api_platform.grid_virtual_field')]
        private readonly iterable $virtualFields = [],
        private readonly ?GridScaleRegistry $gridScales = null,
    ) {
        parent::__construct($managerRegistry, $logger, $properties, $nameConverter);
    }

    /**
     * @inheritdoc
     */
    #[Override]
    public function getDescription(string $resourceClass): array
    {
        return [
            'sort' => [
                'property' => 'sort',
                'type' => 'string',
                'required' => false,
                'description' => 'Sorting parameter.',
            ],
            'filter' => [
                'property' => 'filter',
                'type' => 'array',
                'required' => false,
                'description' => 'Filtering parameter.',
            ],
            'searchValue' => [
                'property' => 'searchValue',
                'type' => 'string',
                'required' => false,
                'description' => 'Search parameter.',
            ],
        ];
    }

    /**
     * @inheritdoc
     */
    #[Override]
    protected function filterProperty(
        string $property,
        mixed $value,
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if ('sort' === $property) {
            $this->applySort($queryBuilder, $resourceClass, self::decodeGridParam($value));
        }

        if ('filter' === $property) {
            $criteria = 0;
            $this->applyFilter($queryBuilder, $resourceClass, self::decodeGridParam($value), $criteria);
        }

        if ('searchValue' === $property && isset($context['filters']['searchExpr'])) {
            $searchExpr = $context['filters']['searchExpr'];

            // searchExpr names the columns to scan and arrives from the client
            // like every other grid parameter, so unknown entries are dropped
            // rather than handed to DQL.
            $fields = array_values(array_filter(
                array_map(strval(...), is_array($searchExpr) ? $searchExpr : [$searchExpr]),
                fn(string $field): bool => $this->isQueryableField($resourceClass, $field),
            ));

            if ([] === $fields) {
                return;
            }

            $value = self::boundSearchValue($value);

            $orX = $queryBuilder->expr()->orX();
            foreach ($fields as $field) {
                $orX->add($this->searchComparison($queryBuilder, $resourceClass, $field, $value));
            }

            $queryBuilder->andWhere($orX);
        }
    }

    /**
     * Builds one `LIKE` comparison for the global search, and binds its value.
     *
     * Global search runs the same text pattern across every field the resource
     * declares searchable, which routinely includes amounts, dates and enums.
     * PostgreSQL has no `LIKE` for those — `numeric ~~ unknown` aborts the whole
     * request with a 500 — so anything not known to be a string column is
     * concatenated with an empty string first, which every supported platform
     * renders as a text cast. Known string columns are compared directly, so
     * the common case stays index-friendly.
     */
    private function searchComparison(
        QueryBuilder $queryBuilder,
        string $resourceClass,
        string $field,
        string $value,
    ): string {
        $dqlExpr = $this->textComparableExpression(
            $this->resolveFieldExpression($queryBuilder, $resourceClass, $field),
            $resourceClass,
            $field,
        );

        $param = GridFilterHelper::uniqueParameterName($queryBuilder, $field);
        $queryBuilder->setParameter($param, sprintf('%%%s%%', $value));

        return sprintf('%s LIKE :%s', $dqlExpr, $param);
    }

    /**
     * Reshapes an expression so `LIKE` can be applied to it.
     *
     * Two shapes break outright. Doctrine rejects `LIKE` on an association
     * ("Invalid PathExpression. Must be a StateFieldPathExpression"), and
     * PostgreSQL rejects it on a numeric or date column ("operator does not
     * exist: numeric ~~ unknown"); either aborts the request with a 500. An
     * association falls back to its identifier — the same value `=` and `in`
     * already match on — and anything not known to be a string column is
     * concatenated with an empty string, which every supported platform renders
     * as a text cast. Known string columns are returned untouched so the common
     * case stays index-friendly.
     */
    private function textComparableExpression(string $expression, string $resourceClass, string $field): string
    {
        $metadata = $this->fieldMetadata($resourceClass);

        if (null !== $metadata && $metadata->hasAssociation($field)) {
            // IDENTITY() is defined for to-one associations only; a to-many has
            // no single value to compare and is left for Doctrine to reject.
            return $metadata->isSingleValuedAssociation($field)
                ? sprintf("CONCAT(IDENTITY(%s), '')", $expression)
                : $expression;
        }

        $isString =
            null !== $metadata
            && null === $this->findVirtualField($resourceClass, $field)
            && $metadata->hasField($field)
            && in_array($metadata->getTypeOfField($field), self::STRING_FIELD_TYPES, true);

        return $isString ? $expression : sprintf("CONCAT(%s, '')", $expression);
    }

    /** Doctrine field types that PostgreSQL already compares with `LIKE`. */
    private const array STRING_FIELD_TYPES = ['string', 'text', 'ascii_string', 'guid'];

    /**
     * Caps how much text one global-search `LIKE` pattern scans.
     *
     * `searchValue` runs against every field named in `searchExpr` at once —
     * that is the point of a global search — so an unbounded value (megabytes
     * of text pasted into a search box) turns one request into a sequential
     * scan comparing an oversized pattern against every field, every row. Real
     * search terms are a handful of words; anything past this length is
     * truncated rather than rejected, so a client that worked before keeps
     * working with a merely less specific match instead of a slow request or
     * a 500 from an implementation-defined parameter size limit.
     */
    private const int MAX_SEARCH_VALUE_LENGTH = 200;

    private static function boundSearchValue(mixed $value): string
    {
        $text = Text::ofOrNull($value);
        if (null === $text) {
            throw new ServiceException('The search of a grid takes one text, not a list.');
        }

        return mb_strlen($text) <= self::MAX_SEARCH_VALUE_LENGTH
            ? $text
            : mb_substr($text, 0, self::MAX_SEARCH_VALUE_LENGTH);
    }

    /** @return ClassMetadata<object>|null */
    private function fieldMetadata(string $resourceClass): ?ClassMetadata
    {
        try {
            return $this->getClassMetadata($resourceClass);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Refuses a sort that a cursor cannot honour.
     *
     * Cursor pagination walks one ordered field: each page asks for rows beyond
     * the last cursor value. Order by anything else and that comparison no
     * longer describes the sequence, so pages silently repeat rows and skip
     * others — the failure nobody notices until a reconciliation comes up short.
     *
     * Refusing is the only honest option. Ignoring the sort shows the user an
     * order they did not ask for; obeying it shows them a page that is wrong.
     */
    private function assertSortableUnderCursor(string $resourceClass, string $field): void
    {
        $scale = $this->gridScales?->find($resourceClass);

        if (null === $scale || !$scale->usesCursor() || $field === $scale->cursorField) {
            return;
        }

        throw new SortNotSupportedException(sprintf(
            'This resource is paginated by cursor on "%s", so it can only be sorted by that field. '
            . 'Sorting by "%s" would return pages that repeat and skip rows.',
            (string) $scale->cursorField,
            $field,
        ));
    }

    /**
     * True when the resource can actually be queried on this field.
     *
     * Field names arrive from the query string, so they are attacker-controlled.
     * Passing an unknown one through to DQL raises a Doctrine semantical error
     * and the request ends as a 500 — the same outcome the malformed-parameter
     * handling above already refuses to produce. Unknown fields are dropped
     * instead, consistent with how API Platform's own filters treat properties
     * a resource does not expose.
     *
     * When metadata cannot be read at all (a resource that is not an ORM
     * entity), the field is allowed through so non-Doctrine resources keep
     * working as before.
     */
    private function isQueryableField(string $resourceClass, string $field): bool
    {
        if (null !== $this->findVirtualField($resourceClass, $field)) {
            return true;
        }

        $metadata = $this->fieldMetadata($resourceClass);
        if (null === $metadata) {
            return true;
        }

        return $metadata->hasField($field) || $metadata->hasAssociation($field);
    }

    private function findVirtualField(string $resourceClass, string $field): ?GridVirtualFieldInterface
    {
        foreach ($this->virtualFields as $virtualField) {
            if ($virtualField->supports($resourceClass, $field)) {
                return $virtualField;
            }
        }

        return null;
    }

    /**
     * Resolves a (possibly virtual) field name to its DQL expression.
     * Virtual fields may add their own joins to the QueryBuilder.
     */
    private function resolveFieldExpression(QueryBuilder $queryBuilder, string $resourceClass, string $field): string
    {
        $expression = $this->findVirtualField($resourceClass, $field)?->expression(
            $queryBuilder,
            $resourceClass,
            $field,
        );

        return $expression ?? sprintf('o.%s', $field);
    }

    /**
     * Normalizes a grid query parameter into the array shape the appliers expect.
     *
     * The grid protocol publishes `sort` and `filter` as JSON-encoded strings
     * (contracts/x-grid-protocol.json), while PHP's bracket syntax
     * (`filter[0][0]=name`) arrives already decoded. Both formats reach this
     * filter from real clients, so both are accepted. Anything else yields no
     * criteria — a malformed parameter must not become a 500.
     *
     * @return array<int, mixed>
     */
    private static function decodeGridParam(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? array_values($decoded) : [];
        }

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @param array<int, mixed> $sort
     */
    private function applySort(QueryBuilder $queryBuilder, string $resourceClass, array $sort): void
    {
        if (count($sort) > self::MAX_SORT_FIELDS) {
            throw new GridQueryTooComplexException(sprintf(
                'A grid can be sorted by at most %d fields; this request names %d.',
                self::MAX_SORT_FIELDS,
                count($sort),
            ));
        }

        foreach ($sort as $sortParam) {
            if (is_string($sortParam)) {
                $sortParam = json_decode($sortParam, true);
            }

            if (!is_array($sortParam)) {
                continue;
            }

            $field = $sortParam['selector'] ?? null;
            if (!is_string($field) || '' === $field) {
                continue;
            }

            if (!$this->isQueryableField($resourceClass, $field)) {
                $this->getLogger()->notice('Ignoring grid sort on an unknown field.', [
                    'resource' => $resourceClass,
                    'field' => $field,
                ]);

                continue;
            }

            $this->assertSortableUnderCursor($resourceClass, $field);

            $desc = $sortParam['desc'] ?? false;
            $isDesc = is_bool($desc) ? $desc : in_array($desc, ['true', '1', 1], true);

            $queryBuilder->addOrderBy(
                $this->resolveFieldExpression($queryBuilder, $resourceClass, $field),
                $isDesc ? 'DESC' : 'ASC',
            );
        }
    }

    /**
     * A query string carries no booleans: `filter[0][2]=true` arrives as the
     * text "true". Bound as text, MySQL casts it to 0 and `isActive = 'true'`
     * returns the inactive rows, the opposite of what the user asked for. On a
     * boolean column the usual spellings become a real boolean.
     */
    private function booleanFromQueryString(string $resourceClass, string $field, mixed $value): mixed
    {
        if (!is_string($value) || 'boolean' !== $this->fieldMetadata($resourceClass)?->getTypeOfField($field)) {
            return $value;
        }

        return match (strtolower($value)) {
            'true', '1' => true,
            'false', '0' => false,
            default => $value,
        };
    }

    private function normalizeRelationIdentifier(mixed $value): mixed
    {
        if (!is_string($value) || '' === $value) {
            return $value;
        }

        if (!str_starts_with($value, '/')) {
            return $value;
        }

        return basename($value);
    }

    /**
     * True when `$candidate` is a single filter leaf — `[field, operator]` for a
     * unary operator, `[field, operator, value]` otherwise — rather than a list
     * of leaves. The operator position is what distinguishes the two, so a list
     * of JSON-encoded leaves is never mistaken for a leaf.
     *
     * @param array<array-key, mixed> $candidate
     */
    private static function isFilterLeaf(array $candidate): bool
    {
        if (!isset($candidate[0], $candidate[1]) || !is_string($candidate[0])) {
            return false;
        }

        if (!GridFilterHelper::isOperator($candidate[1])) {
            return false;
        }

        return GridFilterHelper::isUnaryOperator($candidate[1]) ? 2 === count($candidate) : 3 === count($candidate);
    }

    /**
     * Refuses a criterion whose value is larger than a grid ever sends.
     *
     * Checked before the criterion reaches a virtual field too, so a field that
     * builds its own predicate inherits the same ceiling.
     */
    private static function assertBoundedValue(string $field, mixed $value): void
    {
        if (is_array($value) && count($value) > self::MAX_FILTER_VALUES) {
            throw new GridQueryTooComplexException(sprintf(
                'The filter on "%s" lists %d values; at most %d are accepted in one criterion.',
                $field,
                count($value),
                self::MAX_FILTER_VALUES,
            ));
        }

        /** @var mixed $item */
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (is_string($item) && mb_strlen($item) > self::MAX_FILTER_VALUE_LENGTH) {
                throw new GridQueryTooComplexException(sprintf(
                    'The filter on "%s" carries a value of %d characters; at most %d are accepted.',
                    $field,
                    mb_strlen($item),
                    self::MAX_FILTER_VALUE_LENGTH,
                ));
            }
        }
    }

    /**
     * @param array<array-key, mixed> $filter
     * @param int                     $criteria criteria applied so far in this request, across every nested group
     */
    private function applyFilter(
        QueryBuilder $queryBuilder,
        string $resourceClass,
        array $filter,
        int &$criteria,
        int $depth = 1,
    ): void {
        if ($depth > self::MAX_FILTER_DEPTH) {
            throw new GridQueryTooComplexException(sprintf(
                'Filter groups can nest at most %d levels deep.',
                self::MAX_FILTER_DEPTH,
            ));
        }

        // A single leaf may arrive unwrapped (`filter[0]=name&filter[1]==&filter[2]=x`).
        // Wrap it so the loop below always walks a list of criteria.
        if (self::isFilterLeaf($filter)) {
            $filter = [$filter];
        }

        foreach ($filter as $filterParam) {
            if (is_string($filterParam)) {
                // Either a JSON-encoded leaf (the published protocol form) or a
                // boolean connector such as "and"/"or", which carries no criteria.
                $decoded = json_decode($filterParam, true);
                if (!is_array($decoded)) {
                    continue;
                }

                $filterParam = array_values($decoded);
            }

            if (!is_array($filterParam) || !array_key_exists(0, $filterParam)) {
                continue;
            }

            if (is_array($filterParam[0])) {
                $this->applyFilter($queryBuilder, $resourceClass, $filterParam, $criteria, $depth + 1);
                continue;
            }

            if (!array_key_exists(1, $filterParam)) {
                continue;
            }

            if (!array_key_exists(2, $filterParam) && !GridFilterHelper::isUnaryOperator($filterParam[1])) {
                continue;
            }

            $field = (string) $filterParam[0];
            // Checked before anything reads it: the operator ends up in the DQL text, and virtual fields receive it too.
            $op = $filterParam[1];
            if (!is_string($op) || !GridFilterHelper::isOperator($op)) {
                throw new ServiceException(sprintf(
                    'The grid filter on "%s" uses an operator that does not exist.',
                    $field,
                ));
            }

            if (++$criteria > self::MAX_FILTER_CRITERIA) {
                throw new GridQueryTooComplexException(sprintf(
                    'A grid filter can combine at most %d criteria.',
                    self::MAX_FILTER_CRITERIA,
                ));
            }

            self::assertBoundedValue($field, $filterParam[2] ?? null);

            $virtualField = $this->findVirtualField($resourceClass, $field);
            if (null !== $virtualField) {
                $virtualField->applyFilter($queryBuilder, $resourceClass, $field, $op, $filterParam[2] ?? null);
                continue;
            }

            if (!$this->isQueryableField($resourceClass, $field)) {
                $this->getLogger()->notice('Ignoring grid filter on an unknown field.', [
                    'resource' => $resourceClass,
                    'field' => $field,
                ]);

                continue;
            }

            if ('isnull' === $op || 'isnotnull' === $op) {
                $operator = GridFilterHelper::dqlOperator($op);
                $queryBuilder->andWhere(sprintf('o.%s %s', $field, $operator));
            } elseif ('in' === $op) {
                $uniqueParameterName = GridFilterHelper::uniqueParameterName($queryBuilder, $field);
                $queryBuilder->andWhere(sprintf(
                    'o.%s IN (:%s)',
                    $field,
                    $uniqueParameterName,
                ))->setParameter($uniqueParameterName, array_map(
                    $this->normalizeRelationIdentifier(...),
                    (array) $filterParam[2],
                ));
            } else {
                $operator = GridFilterHelper::dqlOperator($op);
                $rawValue = $this->booleanFromQueryString($resourceClass, $field, $filterParam[2] ?? null);
                $value = GridFilterHelper::valueForOperator($op, $this->normalizeRelationIdentifier($rawValue));
                $uniqueParameterName = GridFilterHelper::uniqueParameterName($queryBuilder, $field);
                // Only the LIKE-family needs reshaping; `=`, `<`, `>` and friends
                // compare an association or a number perfectly well as they are.
                $expression =
                    'LIKE' === $operator || 'NOT LIKE' === $operator
                        ? $this->textComparableExpression(sprintf('o.%s', $field), $resourceClass, $field)
                        : sprintf('o.%s', $field);
                $queryBuilder->andWhere(sprintf(
                    '%s %s :%s',
                    $expression,
                    $operator,
                    $uniqueParameterName,
                ))->setParameter($uniqueParameterName, $value);
            }
        }
    }
}
