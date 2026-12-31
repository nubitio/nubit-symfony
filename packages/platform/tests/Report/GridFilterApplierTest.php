<?php

declare(strict_types=1);

namespace Nubit\Platform\Tests\Report;

use Nubit\Platform\Report\GridFilterApplier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The filter of a grid, as a report written in SQL takes it: only the fields the report maps, only the operators it
 * knows, and every value bound, never written into the query.
 */
final class GridFilterApplierTest extends TestCase
{
    private const array FIELDS = ['customer' => 'c.name', 'total' => 's.total', 'branch' => 's.branch_id'];

    public function testNoFilterAddsNothing(): void
    {
        $params = [];

        self::assertSame('', new GridFilterApplier()->buildSql('  ', self::FIELDS, $params));
        self::assertSame([], $params);
    }

    public function testOneRuleBecomesOneBoundCondition(): void
    {
        $params = [];

        $sql = new GridFilterApplier()->buildSql('["customer","contains","acme"]', self::FIELDS, $params);

        self::assertSame('AND c.name LIKE :grid_filter_0', $sql);
        self::assertSame(['grid_filter_0' => '%acme%'], $params);
    }

    public function testNestedRulesAreJoinedAndNumberedAfterTheParametersAlreadyThere(): void
    {
        $params = ['from' => '2026-01-01'];

        $sql = new GridFilterApplier()->buildSql(
            '[["customer","startswith","ac"],"and",[["total",">=",100],"and",["customer","endswith","sac"]]]',
            self::FIELDS,
            $params,
        );

        self::assertSame(
            'AND c.name LIKE :grid_filter_1 AND s.total >= :grid_filter_2 AND c.name LIKE :grid_filter_3',
            $sql,
        );
        self::assertSame(
            ['from' => '2026-01-01', 'grid_filter_1' => 'ac%', 'grid_filter_2' => 100, 'grid_filter_3' => '%sac'],
            $params,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function rulesTheReportDoesNotTake(): iterable
    {
        yield 'a field the report does not map' => ['["password","=","x"]'];
        yield 'an operator it does not know' => ['["customer","sounds like","acme"]'];
        yield 'a rule cut short' => ['[["customer","="]]'];
        yield 'a field that is not a name' => ['[[1,"=",2]]'];
        yield 'a filter that is not a list' => ['"customer"'];
    }

    #[DataProvider('rulesTheReportDoesNotTake')]
    public function testARuleTheReportDoesNotTakeAddsNothing(string $filter): void
    {
        $params = [];

        self::assertSame('', new GridFilterApplier()->buildSql($filter, self::FIELDS, $params));
        self::assertSame([], $params);
    }

    public function testAFilterThatIsNotJsonIsABadRequest(): void
    {
        $params = [];

        $this->expectException(BadRequestHttpException::class);

        new GridFilterApplier()->buildSql('[customer', self::FIELDS, $params);
    }

    public function testARelationIsComparedByItsIdentifier(): void
    {
        $params = [];

        new GridFilterApplier()->buildSql('["branch","=",{"id":3,"name":"Centro"}]', self::FIELDS, $params);

        self::assertSame(['grid_filter_0' => 3], $params);
    }

    /** @return iterable<string, array{string, mixed, string|int|float|bool|null}> */
    public static function values(): iterable
    {
        yield 'contains' => ['contains', 'acme', '%acme%'];
        yield 'notcontains' => ['notcontains', 'acme', '%acme%'];
        yield 'startswith' => ['startswith', 'acme', 'acme%'];
        yield 'endswith' => ['endswith', 'acme', '%acme'];
        yield 'a number stays a number' => ['>=', 100, 100];
        yield 'a boolean stays a boolean' => ['=', true, true];
        yield 'nothing stays nothing' => ['=', null, null];
        yield 'a number in a pattern' => ['startswith', 20, '20%'];
    }

    #[DataProvider('values')]
    public function testTheValueIsShapedForItsOperator(
        string $operator,
        mixed $value,
        string|int|float|bool|null $expected,
    ): void {
        self::assertSame($expected, new GridFilterApplier()->normalizeValue($operator, $value));
    }

    /**
     * A rule compares with one value. A list there was bound as the text "Array", with a PHP warning: a filter that
     * matched nothing and said nothing. It is refused like any other filter the report cannot read.
     */
    public function testAListWhereOneValueGoesIsABadRequest(): void
    {
        $params = [];

        $this->expectException(BadRequestHttpException::class);

        new GridFilterApplier()->buildSql('["customer","=",["acme","globex"]]', self::FIELDS, $params);
    }
}
