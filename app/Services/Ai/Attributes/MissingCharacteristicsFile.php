<?php

namespace App\Services\Ai\Attributes;

use App\Enums\AttributeStatus;
use App\Models\FieldDefinition;
use App\Support\Fields\MeasureUnits;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * One table of what is missing for a type of goods, to be filled by a supplier. The same file goes back through the import of products,
 * which finds the products by the article or the barcode and the columns by the names of the characteristics.
 */
final class MissingCharacteristicsFile
{
    /** Says that the articles of the table are ours, so that the table finds its products when it comes back. */
    public const string OUR_ARTICLE = '[sku]';

    /** A value we have already: the supplier is not asked, and the import takes the dash for an empty cell. */
    private const string KNOWN = '—';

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
     * @return list<string> brands of the products of a type that miss something
     */
    public static function brands(array $products, string $typeId): array
    {
        $brands = array_filter(array_unique(array_column(self::asked($products, $typeId, null), 'brand')), filled(...));
        sort($brands);

        return $brands;
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @param  string|null  $brand  null means all brands
     * @return list<list<string>> the names of the columns, then the products that miss something: an empty cell is asked for
     */
    public static function rows(array $products, string $typeId, ?string $brand = null): array
    {
        $products = self::asked($products, $typeId, $brand);
        $labels = $units = [];
        foreach ($products as $product) {
            $labels += $product['missing'];
            $units += $product['units'] ?? [];
        }
        $shared = self::sharedLabels();
        $headings = [];
        foreach ($labels as $code => $label) {
            $unit = $units[$code] ?? null;
            $isNamed = $unit === null || MeasureUnits::ofHeading($label, $unit)[1] !== null;
            $headings[] = $label.($isNamed ? '' : ', '.MeasureUnits::symbol($unit, app()->getLocale())).(isset($shared[mb_strtolower($label)]) ? ' ['.$code.']' : '');
        }
        $columns = array_map(static fn (string $name): string => (string) __('characteristics_page.file.'.$name), ['sku', 'barcode', 'brand', 'name']);
        $columns[0] .= ' '.self::OUR_ARTICLE;

        return [[...$columns, ...$headings], ...array_map(static fn (array $product): array => [
            $product['sku'], $product['barcode'], (string) $product['brand'], $product['name'],
            ...array_map(static fn (string|int $code): string => isset($product['missing'][$code]) ? '' : self::KNOWN, array_keys($labels)),
        ], $products)];
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    private static function asked(array $products, string $typeId, ?string $brand): array
    {
        return array_values(array_filter($products, static fn (array $product): bool => $product['type_id'] === $typeId && $product['missing'] !== [] && ($brand === null || $product['brand'] === $brand)));
    }

    /** @return array<string, true> names in small letters that several fields have */
    private static function sharedLabels(): array
    {
        $fields = [];
        foreach (FieldDefinition::query()->where('status', AttributeStatus::Active)->get(['id', 'localized_labels']) as $definition) {
            foreach (array_unique(array_map(mb_strtolower(...), array_filter((array) $definition->localized_labels, is_string(...)))) as $label) {
                $fields[$label] = ($fields[$label] ?? 0) + 1;
            }
        }

        return array_map(static fn (): bool => true, array_filter($fields, static fn (int $count): bool => $count > 1));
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
