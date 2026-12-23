<?php

namespace App\Services\Ai\Keywords;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use OutOfBoundsException;

/** Demonstration products with ready phrases and demand answers, so the process works without any paid request. */
final class DemoKeywords
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $products = null;

    /** @return array<string, string> key => name */
    public function names(): array
    {
        return array_map(static fn (array $product): string => $product['name'], $this->products());
    }

    public function product(string $key): KeywordProduct
    {
        $data = $this->data($key);

        return new KeywordProduct(
            name: $data['name'],
            types: $data['types'],
            brands: $data['brands'],
            models: $data['models'],
            otherBrands: $data['other_brands'],
            otherModels: $data['other_models'],
            otherVariantValues: $data['other_variant_values'],
            takenPhrases: $data['taken_phrases'],
        );
    }

    /** @return list<array{phrase: string, language: string, source: string}> */
    public function candidates(string $key): array
    {
        return $this->data($key)['candidates'];
    }

    /** The answers are read by the same code that will read the paid ones. */
    public function demand(string $key): DemandBook
    {
        $book = new DemandBook;
        SearchVolumeResponse::read($this->data($key)['demand'], $book);

        return $book;
    }

    public function select(string $key, KeywordSettings $settings): KeywordResult
    {
        return (new KeywordSelector)->select($this->product($key), $this->candidates($key), $this->demand($key), $settings);
    }

    /** @return array<string, mixed> */
    private function data(string $key): array
    {
        return $this->products()[$key] ?? throw new OutOfBoundsException('Unknown demonstration product.');
    }

    /** @return array<string, array<string, mixed>> */
    private function products(): array
    {
        return $this->products ??= Arr::keyBy(File::json(resource_path('ai/demo/keywords.json'))['products'], 'key');
    }
}
