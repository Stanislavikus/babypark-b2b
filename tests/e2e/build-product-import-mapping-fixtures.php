<?php

declare(strict_types=1);

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$directory = $argv[1] ?? null;
if (! is_string($directory) || $directory === '') {
    fwrite(STDERR, "A fixture output directory is required.\n");
    exit(2);
}
if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
    fwrite(STDERR, "Could not create fixture output directory.\n");
    exit(2);
}

/**
 * @param  array<string, list<list<string>>>  $sheets
 */
function writeWorkbook(string $path, array $sheets): void
{
    $writer = new XlsxWriter;
    $writer->openToFile($path);
    $first = true;

    foreach ($sheets as $name => $rows) {
        if (! $first) {
            $writer->addNewSheetAndMakeItCurrent();
        }
        $sheet = $writer->getCurrentSheet();
        $sheet->setName($name);
        foreach ($rows as $values) {
            $writer->addRow(Row::fromValues($values));
        }
        $first = false;
    }

    $writer->close();
}

$columnsA = ['Артикул', 'Назва', 'Ціна'];
$columnsB = ['Ціна', 'Назва', 'Артикул'];
$rowA = ['123456', 'Mapping safety item', '2500.00'];
$rowB = ['2500.00', 'Mapping safety item', '123456'];

writeWorkbook($directory.'/mapping-a.xlsx', [
    'Supplier' => [$columnsA, $rowA],
]);
writeWorkbook($directory.'/mapping-b.xlsx', [
    'Supplier' => [$columnsB, $rowB],
]);
writeWorkbook($directory.'/mapping-multi-sheet.xlsx', [
    'Supplier A' => [$columnsA, $rowA],
    'Supplier B' => [$columnsB, $rowB],
]);
writeWorkbook($directory.'/mapping-header-row.xlsx', [
    'Supplier' => [
        $columnsA,
        ['111111', 'Earlier header row data', '1100.00'],
        $columnsB,
        $rowB,
    ],
]);
