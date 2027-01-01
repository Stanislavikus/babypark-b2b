<?php

namespace App\Services\Ai\Attributes;

use App\Models\Product;
use App\Models\ProductCharacteristic;
use App\Models\SourceRecord;
use App\Support\Fields\Gs1Gtin;

/** What is known about the product before the search. A code is given only when the supplier or the manufacturer gave it. */
final readonly class AttributeSubject
{
    /** Pages of earlier searches that are read again. */
    public const int KNOWN_PAGES = 12;

    /** @param list<string> $knownPages addresses that proved something about this product in an earlier search */
    public function __construct(
        public string $name,
        public ?string $brand = null,
        public ?string $barcode = null,
        public ?string $code = null,
        public ?string $kind = null,
        public ?int $productId = null,
        public ?string $brandId = null,
        public ?int $categoryId = null,
        public array $knownPages = [],
    ) {}

    public static function ofProduct(Product $product): self
    {
        // The article of the supplier is known to other shops, the number of our own card is not.
        $snapshot = SourceRecord::withoutWorkspaceScope()->where('workspace_id', $product->workspace_id)->where('product_id', $product->id)->whereNull('parent_external_id')
            ->orderBy('first_seen_at')->orderBy('id')->first(['id', 'source_snapshot'])?->source_snapshot;
        $code = ((array) $snapshot)['origin_supplier_code'] ?? null;

        return new self($product->name, $product->brand?->name, $product->barcode_ean, is_string($code) && filled($code) ? $code : null, $product->category?->name, (int) $product->id, $product->brand?->id, $product->category_id, self::pagesOf($product));
    }

    /**
     * Every search finds other pages, so a new one begins with what the last one has proven: it adds to it and does not replace it.
     *
     * @return list<string> those that proved most characteristics first
     */
    private static function pagesOf(Product $product): array
    {
        $times = [];
        foreach (ProductCharacteristic::withoutWorkspaceScope()->where('workspace_id', $product->workspace_id)->where('product_id', $product->id)->orderBy('id')->pluck('candidates') as $candidates) {
            foreach (array_merge(...array_column((array) $candidates, 'sources')) as $source) {
                if (($source['verified'] ?? false) && isset($source['url'])) {
                    $times[$source['url']] = ($times[$source['url']] ?? 0) + 1;
                }
            }
        }
        arsort($times);

        return array_slice(array_keys($times), 0, self::KNOWN_PAGES);
    }

    /**
     * The name as sources of other countries write it: the words in Latin letters and the numbers of the first part of the
     * name. The whole name when nothing of it is written so.
     */
    public function searchName(): string
    {
        preg_match_all('/[A-Za-zÀ-ž][\p{Latin}\d.\-]*|(?<![\p{L}\d])\d[\w.\-]*/u', explode(',', $this->name)[0], $found);
        $latin = implode(' ', $found[0]);

        return preg_match('/\p{Latin}{2}/u', $latin) === 1 ? $latin : $this->name;
    }

    /** The barcode when the whole world knows it: a correct one that is not from the numbers a shop gives inside its own walls. */
    public function publicBarcode(): ?string
    {
        $barcode = trim((string) $this->barcode);
        // The prefixes GS1 leaves to every company for its own use: 020-029, 040-049, 200-299 and short numbers from 0 and 2.
        $inside = strlen($barcode) === 8 ? '/^[02]/' : '/^\d(?:02|04|2)/';

        return $barcode !== '' && Gs1Gtin::isValid($barcode)
            && preg_match($inside, strlen($barcode) === 8 ? $barcode : str_pad($barcode, 14, '0', STR_PAD_LEFT)) !== 1 ? $barcode : null;
    }

    /** @return list<string> */
    public function modelWords(): array
    {
        preg_match_all('/[\p{L}\d]+/u', mb_strtolower($this->searchName()), $found);

        return $found[0];
    }

    /** @return array<string, string> */
    public function toPrompt(): array
    {
        return array_filter([
            'name' => $this->name,
            'kind' => $this->kind,
            'brand' => $this->brand,
            'barcode' => $this->barcode,
            'code' => $this->code,
        ], filled(...));
    }
}
