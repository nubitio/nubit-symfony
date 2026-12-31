<?php

declare(strict_types=1);

namespace Nubit\Platform\Tests\Exception;

use Nubit\Platform\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;

final class NotFoundExceptionTest extends TestCase
{
    public function testItNamesTheResourceAndWhatWasLookedFor(): void
    {
        $exception = NotFoundException::forResource('Invoice', 42);

        self::assertSame('Invoice with identifier "42" not found', $exception->getMessage());
        self::assertSame(404, $exception->getCode());
    }

    /** A composite key arrives as a list: the message used to print "Array" and raise a PHP warning. */
    public function testAnIdentifierWithNoTextIsNamedByItsType(): void
    {
        $exception = NotFoundException::forResource('Invoice', ['series' => 'F001', 'number' => 7]);

        self::assertSame('Invoice with identifier "array" not found', $exception->getMessage());
    }
}
