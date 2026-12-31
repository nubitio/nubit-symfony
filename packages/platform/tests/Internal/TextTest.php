<?php

declare(strict_types=1);

namespace Nubit\Platform\Tests\Internal;

use Nubit\Platform\Internal\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\UnicodeString;

final class TextTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?string}> */
    public static function values(): iterable
    {
        yield 'a text' => ['acme', 'acme'];
        yield 'a number' => [42, '42'];
        yield 'a decimal' => [1.5, '1.5'];
        yield 'true, as PHP prints it' => [true, '1'];
        yield 'false, as PHP prints it' => [false, ''];
        yield 'nothing' => [null, ''];
        yield 'an object with a text' => [new UnicodeString('acme'), 'acme'];
        yield 'a list has no text' => [['acme'], null];
        yield 'an object with no text' => [new \stdClass(), null];
    }

    #[DataProvider('values')]
    public function testTheTextOfAValueWhenItHasOne(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, Text::ofOrNull($value));
    }

    public function testAValueWithNoTextIsDescribedByItsType(): void
    {
        self::assertSame('INV-7', Text::describe('INV-7'));
        self::assertSame('array', Text::describe(['INV-7']));
        self::assertSame('stdClass', Text::describe(new \stdClass()));
    }
}
