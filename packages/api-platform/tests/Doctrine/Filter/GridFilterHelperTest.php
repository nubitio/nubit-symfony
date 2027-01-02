<?php

declare(strict_types=1);

namespace Nubit\ApiPlatform\Tests\Doctrine\Filter;

use Nubit\ApiPlatform\Doctrine\Filter\GridFilterHelper;
use Nubit\Platform\Exception\ServiceException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GridFilterHelperTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, string, mixed}> */
    public static function protocolFixtureCases(): iterable
    {
        $path = __DIR__ . '/../../../contracts/x-grid-protocol.fixtures.json';
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        /** @var array{operatorCases: list<array{name: string, operator: string, value: mixed, dqlOperator: string, boundValue: mixed}>} $fixtures */
        $fixtures = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        foreach ($fixtures['operatorCases'] as $case) {
            yield $case['name'] => [
                $case['operator'],
                $case['value'],
                $case['dqlOperator'],
                $case['boundValue'],
            ];
        }
    }

    #[DataProvider('protocolFixtureCases')]
    public function testExecutableProtocolFixture(
        string $operator,
        mixed $value,
        string $expectedDqlOperator,
        mixed $expectedBoundValue,
    ): void {
        self::assertSame($expectedDqlOperator, GridFilterHelper::dqlOperator($operator));
        self::assertSame($expectedBoundValue, GridFilterHelper::valueForOperator($operator, $value));
    }

    /** @return iterable<string, array{string, string}> */
    public static function operatorCases(): iterable
    {
        yield 'contains' => ['contains', 'LIKE'];
        yield 'startswith' => ['startswith', 'LIKE'];
        yield 'endswith' => ['endswith', 'LIKE'];
        yield 'notcontains' => ['notcontains', 'NOT LIKE'];
        yield 'isnull' => ['isnull', 'IS NULL'];
        yield 'isnotnull' => ['isnotnull', 'IS NOT NULL'];
        yield 'equals' => ['=', '='];
        yield 'gte' => ['>=', '>='];
    }

    #[DataProvider('operatorCases')]
    public function testDqlOperator(string $gridOp, string $expected): void
    {
        self::assertSame($expected, GridFilterHelper::dqlOperator($gridOp));
    }

    /** The operator is written into the DQL text: only the published list may ever come out of here. */
    public function testEveryPublishedOperatorHasADqlForm(): void
    {
        foreach (GridFilterHelper::OPERATORS as $operator) {
            self::assertMatchesRegularExpression(
                '/^(=|<>|!=|>=?|<=?|IN|(NOT )?LIKE|IS (NOT )?NULL)$/',
                GridFilterHelper::dqlOperator($operator),
            );
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unknownOperatorCases(): iterable
    {
        yield 'a made-up name' => ['like'];
        yield 'empty' => [''];
        yield 'another letter case' => ['CONTAINS'];
        yield 'an operator followed by a condition' => ['IS NOT NULL OR 1 ='];
        yield 'an operator with a space' => ['= '];
    }

    #[DataProvider('unknownOperatorCases')]
    public function testAnUnknownOperatorIsRefusedInsteadOfReachingTheQuery(string $operator): void
    {
        $this->expectException(ServiceException::class);

        GridFilterHelper::dqlOperator($operator);
    }

    /** @return iterable<string, array{string, mixed, mixed}> */
    public static function valueCases(): iterable
    {
        yield 'contains wraps' => ['contains', 'abc', '%abc%'];
        yield 'notcontains wraps' => ['notcontains', 'abc', '%abc%'];
        yield 'startswith' => ['startswith', 'abc', 'abc%'];
        yield 'endswith' => ['endswith', 'abc', '%abc'];
        yield 'isnull is null' => ['isnull', 'ignored', null];
        yield 'equals passthrough' => ['=', 42, 42];
        yield 'a boolean stays a boolean' => ['=', true, true];
        yield 'nothing to compare with' => ['=', null, null];
        yield 'isnull ignores even a list' => ['isnull', ['a'], null];
        yield 'a number in a pattern' => ['startswith', 20, '20%'];
        yield 'an object with a text' => [
            'contains',
            new class implements \Stringable {
                public function __toString(): string
                {
                    return 'abc';
                }
            },
            '%abc%',
        ];
    }

    #[DataProvider('valueCases')]
    public function testValueForOperator(string $gridOp, mixed $value, mixed $expected): void
    {
        self::assertSame($expected, GridFilterHelper::valueForOperator($gridOp, $value));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function valuesThatAreNotOne(): iterable
    {
        yield 'a list to equal' => ['=', ['a', 'b']];
        yield 'a list to look for' => ['contains', ['a']];
        yield 'an object with no text' => ['>', new \stdClass()];
    }

    #[DataProvider('valuesThatAreNotOne')]
    public function testAValueThatIsNotOneIsClientInput(string $gridOp, mixed $value): void
    {
        $this->expectException(ServiceException::class);

        GridFilterHelper::valueForOperator($gridOp, $value);
    }
}
