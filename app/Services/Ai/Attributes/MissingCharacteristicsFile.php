<?php

namespace App\Services\Ai\Attributes;

use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * One table of what is missing for a type of goods, to be filled by a supplier. The same file goes back through the import of products,
 * which finds the products by the article or the barcode and the columns by the names of the characteristics.
 */
final class MissingCharacteristicsFile
{
    /**
     * @param  list<array<string, mixed>>  $products  see CharacteristicRegister::read()
     * @return array<string, array{label: string, products: int}> type of goods => how many products miss something
     */
    public static function types(array $products): array
    {
        $types = [];
        foreach ($products as $product) {
            if ($product['type_id'] !== null && $product['missing'] !== []) {
                $types[$product['type_id']] ??= ['label' => $product['type'], 'products' => 0];
                $types[$product['type_id']]['products']++;
            }
        }

        return $types;
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @return list<list<string>> the names of the columns, then the products; a value that is known is shown, an empty cell is asked for
     */
    public static function rows(array $products, string $typeId): array
    {
        $products = array_values(array_filter($products, static fn (array $product): bool => $product['type_id'] === $typeId && $product['missing'] !== []));
        $labels = array_values(array_unique(array_merge(...array_column($products, 'missing'))));
        $columns = array_map(static fn (string $name): string => (string) __('characteristics_page.file.'.$name), ['sku', 'barcode', 'brand', 'name']);

        return [[...$columns, ...$labels], ...array_map(static fn (array $product): array => [
            $product['sku'], $product['barcode'], (string) $product['brand'], $product['name'],
            ...array_map(static fn (string $label): string => (string) ($product['values'][$label] ?? ''), $labels),
        ], $products)];
    }

    /** @param list<list<string>> $rows */
    public static function write(array $rows, string $path): void
    {
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            // Always text: a barcode keeps its zeros, and nothing becomes a formula.
            $writer->addRow(new Row(array_map(static fn (string $value): StringCell => new StringCell($value, null), $row)));
        }
        $writer->close();
    }
}
