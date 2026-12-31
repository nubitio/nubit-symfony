<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Import;

use Nubit\AdminBundle\Import\ColumnMapper;
use Nubit\AdminBundle\Import\Exception\ImportException;
use Nubit\ApiPlatform\Attribute\Importable;
use PHPUnit\Framework\TestCase;

final class ColumnMapperTest extends TestCase
{
    public function testHeadersAreMatchedToFieldsAndTheRestIsReported(): void
    {
        $proposal = new ColumnMapper()->propose(['SKU', 'Launched at', 'Notes', 'sku'], $this->importable());

        static::assertSame(['sku' => 0, 'launchedAt' => 1], $proposal['mapping']);
        static::assertSame(['name', 'price'], $proposal['unmapped']);
        // The second "sku" is not given to anything: one column feeds one field.
        static::assertSame(['Notes', 'sku'], $proposal['unused']);
    }

    public function testACorrectedMappingKeepsColumnPositionsGivenAsNumbersOrDigits(): void
    {
        $clean = new ColumnMapper()->sanitize(
            ['sku' => 2, 'name' => '0', 'price' => '1'],
            ['Name', 'Price', 'Code'],
            $this->importable(),
        );

        static::assertSame(['sku' => 2, 'name' => 0, 'price' => 1], $clean);
    }

    /**
     * A header name used to be cast to a number, which made it column 0: the field was read from the first
     * column of the file and nobody was told.
     */
    public function testAMappingToSomethingThatIsNotAPositionIsRefused(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Field "name" is mapped to "Name", which is not a column position.');

        new ColumnMapper()->sanitize(['sku' => 2, 'name' => 'Name'], ['Name', 'Price', 'Code'], $this->importable());
    }

    public function testANegativePositionIsRefusedToo(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('which is not a column position');

        new ColumnMapper()->sanitize(['sku' => '-1', 'name' => 0], ['Name', 'Code'], $this->importable());
    }

    public function testAFieldTheResourceDoesNotImportIsRefused(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Field "password" is not importable on this resource.');

        new ColumnMapper()->sanitize(['password' => 0], ['Name'], $this->importable());
    }

    public function testAColumnTheFileDoesNotHaveIsRefused(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Column 7 does not exist in the uploaded file.');

        new ColumnMapper()->sanitize(['sku' => 7], ['Name'], $this->importable());
    }

    public function testARequiredFieldWithoutAColumnIsRefused(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Required field "name" has no column.');

        new ColumnMapper()->sanitize(['sku' => 0], ['Code'], $this->importable());
    }

    public function testTheNaturalKeyHasToBeMapped(): void
    {
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Field "sku" is part of the natural key and must be mapped');

        new ColumnMapper()->sanitize(['name' => 0], ['Name'], $this->importable());
    }

    private function importable(): Importable
    {
        return new Importable(fields: ['sku', 'name', 'price', 'launchedAt'], naturalKey: ['sku'], required: ['name']);
    }
}
