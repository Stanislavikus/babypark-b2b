<?php

namespace App\Services\Ai\Attributes;

use App\Models\Product;
use App\Models\SourceRecord;
use App\Support\Fields\Gs1Gtin;

/** What is known about the product before the search. A code is given only when the supplier or the manufacturer gave it. */
final readonly class AttributeSubject
{
    public function __construct(
        public string $name,
        public ?string $brand = null,
        public ?string $barcode = null,
        public ?string $code = null,
        public ?string $kind = null,
        public ?int $productId = null,
        public ?string $brandId = null,
        public ?int $categoryId = null,
    ) {}

    public static function ofProduct(Product $product): self
    {
        return new self($product->name, $product->brand?->name, $product->barcode_ean, self::codesOf((string) $product->workspace_id, [$product->id])[$product->id] ?? null, $product->category?->name, (int) $product->id, $product->brand?->id, $product->category_id);
    }

    /**
     * The article of the supplier is known to other shops, the number of our own card is not.
     *
     * @param  list<int>  $productIds
     * @return array<int, string> product => article
     */
    public static function codesOf(string $workspaceId, array $productIds): array
    {
        $codes = SourceRecord::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('product_id', $productIds)->whereNull('parent_external_id')
            ->orderBy('first_seen_at')->orderBy('id')->get(['id', 'product_id', 'source_snapshot'])->unique('product_id')
            ->mapWithKeys(static fn (SourceRecord $record): array => [(int) $record->product_id => ((array) $record->source_snapshot)['origin_supplier_code'] ?? null]);

        return $codes->filter(static fn (mixed $code): bool => is_string($code) && filled($code))->all();
    }

    /**
     * Which goods these are. Evidence belongs to the goods and not to the number of the card: another barcode, article or word of
     * the model is another product, also when it stands after a comma, where the search does not look («…, Gen 2»). Words of the shop
     * in its own letters, their order and the brand say nothing about it.
     *
     * @return string the codes, then the words of the model
     */
    public function identity(): string
    {
        $words = array_unique(array_diff(self::wordsOf($this->searchName().' '.self::latin($this->name)), explode(' ', ValueMatcher::words((string) $this->brand))));
        sort($words);
        $codes = array_values(array_filter([$this->publicBarcode(), mb_strtolower(trim((string) $this->code))], filled(...)));

        return substr(sha1(json_encode($codes === [] ? $words : $codes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 20)
            .substr(sha1(json_encode($words, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 20);
    }

    /** Other words alone do not question what already stands in the card: the platform writes names itself. Other codes do. */
    public static function areOtherGoods(string $one, string $other): bool
    {
        return substr($one, 0, 20) !== substr($other, 0, 20);
    }

    /**
     * The name as sources of other countries write it: the words in Latin letters and the numbers of the first part of the
     * name. The whole name when nothing of it is written so.
     */
    public function searchName(): string
    {
        $latin = self::latin(explode(',', $this->name)[0]);

        return preg_match('/\p{Latin}{2}/u', $latin) === 1 ? $latin : $this->name;
    }

    private static function latin(string $text): string
    {
        preg_match_all('/[A-Za-zÀ-ž][\p{Latin}\d.\-]*|(?<![\p{L}\d])\d[\w.\-]*/u', $text, $found);

        return implode(' ', $found[0]);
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
        return self::wordsOf($this->searchName());
    }

    /** @return list<string> */
    private static function wordsOf(string $text): array
    {
        preg_match_all('/[\p{L}\d]+/u', mb_strtolower($text), $found);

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
