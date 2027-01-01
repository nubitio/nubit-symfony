<?php

declare(strict_types=1);

namespace Nubit\AdminBundle\Tests\Import\Reader;

use Nubit\AdminBundle\Import\Reader\XlsxRowReader;
use Nubit\Platform\Exception\ServiceException;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reads real .xlsx files written for each case: what matters is what comes out of a file a person saved from
 * Excel, and a stubbed worksheet would not say.
 */
final class XlsxRowReaderTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function files(): iterable
    {
        yield 'xlsx by name' => ['products.xlsx', 'application/octet-stream', true];
        yield 'name in capitals' => ['PRODUCTS.XLSX', '', true];
        yield 'old xls by name' => ['products.xls', '', true];
        yield 'xlsx by media type' => [
            'upload',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            true,
        ];
        yield 'xls by media type' => ['upload', 'application/vnd.ms-excel', true];
        yield 'csv' => ['products.csv', 'text/csv', false];
        yield 'no hint at all' => ['upload', 'application/octet-stream', false];
    }

    #[DataProvider('files')]
    public function testTakesSpreadsheetsByNameOrMediaType(string $filename, string $mediaType, bool $expected): void
    {
        static::assertSame($expected, new XlsxRowReader()->supports($filename, $mediaType));
    }

    public function testReadsTheHeaderRow(): void
    {
        $path = $this->spreadsheet([
            ['SKU', ' Name ', 'Price'],
            ['A-1', 'Hammer', 12.5],
        ]);

        static::assertSame(['SKU', 'Name', 'Price'], new XlsxRowReader()->headers($path));
    }

    public function testReadsTheRowsAfterTheHeaderUnderTheirRowNumber(): void
    {
        $path = $this->spreadsheet([
            ['SKU', 'Name',     'Price'],
            ['A-1', ' Hammer ', 12.5],
            ['A-2', 'Nails',    3],
        ]);

        static::assertSame(
            [2 => ['A-1', 'Hammer', '12.5'], 3 => ['A-2', 'Nails', '3']],
            iterator_to_array(new XlsxRowReader()->rows($path)),
        );
    }

    public function testSkipsBlankRowsAndKeepsTheNumberOfTheOnesAfter(): void
    {
        $path = $this->spreadsheet([
            ['SKU', 'Name'],
            ['A-1', 'Hammer'],
            [null, null],
            ['A-2', 'Nails'],
        ]);

        static::assertSame(
            [2 => ['A-1', 'Hammer'], 4 => ['A-2', 'Nails']],
            iterator_to_array(new XlsxRowReader()->rows($path)),
        );
    }

    public function testAnEmptyCellKeepsItsPlaceInTheRow(): void
    {
        $path = $this->spreadsheet([
            ['SKU', 'Name', 'Price'],
            ['A-1', null,   12.5],
        ]);

        static::assertSame([2 => ['A-1', '', '12.5']], iterator_to_array(new XlsxRowReader()->rows($path)));
    }

    public function testADateCellComesAsADateAndNotAsItsSerialNumber(): void
    {
        $path = $this->spreadsheet([
            ['SKU', 'Expires'],
            ['A-1', ExcelDate::stringToExcel('2027-03-15')],
        ], formats: ['B2' => NumberFormat::FORMAT_DATE_YYYYMMDD]);

        static::assertSame([2 => ['A-1', '2027-03-15']], iterator_to_array(new XlsxRowReader()->rows($path)));
    }

    public function testANumberWithAFormatStaysANumber(): void
    {
        $path = $this->spreadsheet([['SKU', 'Price'], ['A-1', 1234.5]], formats: ['B2' => '#,##0.00']);

        static::assertSame([2 => ['A-1', '1234.5']], iterator_to_array(new XlsxRowReader()->rows($path)));
    }

    public function testAFormulaGivesItsResultAndNotTheFormula(): void
    {
        $path = $this->spreadsheet([['Cost', 'Price'], [100, '=A2*1.18']]);

        static::assertSame([2 => ['100', '118']], iterator_to_array(new XlsxRowReader()->rows($path)));
    }

    public function testATrueOrFalseCellComesAsOneOrZero(): void
    {
        $path = $this->spreadsheet([['SKU', 'Active'], ['A-1', true], ['A-2', false]]);

        static::assertSame([2 => ['A-1', '1'], 3 => ['A-2', '0']], iterator_to_array(new XlsxRowReader()->rows($path)));
    }

    public function testAFileThatIsNotASpreadsheetIsRefusedWithAReason(): void
    {
        $path = $this->temporaryFile();
        file_put_contents($path, "\x00\x01 not a spreadsheet");

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('The file is not a spreadsheet this importer can read.');

        new XlsxRowReader()->headers($path);
    }

    /**
     * @param list<list<string|float|int|bool|null>> $rows
     * @param array<string, string> $formats number format by cell
     */
    private function spreadsheet(array $rows, array $formats = []): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($rows, null, 'A1', true);
        foreach ($formats as $cell => $format) {
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
        }

        $path = $this->temporaryFile() . '.xlsx';
        $this->files[] = $path;
        new Xlsx($spreadsheet)->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function temporaryFile(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'nubit-xlsx-');
        $this->files[] = $path;

        return $path;
    }
}
