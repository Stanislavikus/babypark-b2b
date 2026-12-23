<?php

namespace App\Services\Ai\Keywords;

/** What the selection needs to know about a product. Everything except the name and the types may be missing. */
final readonly class KeywordProduct
{
    /**
     * @param  list<string>  $types  the product type and its synonyms
     * @param  list<string>  $brands  the brand and its other spellings
     * @param  list<string>  $models  the model and its other spellings
     * @param  list<string>  $otherBrands  brand dictionary of the workspace without the brand of this product
     * @param  list<string>  $otherModels  other models of the same brand
     * @param  list<string>  $otherVariantValues  what distinguishes the other variants, e.g. their colours
     * @param  list<array{phrase: string, product: string, relation: string}>  $takenPhrases  main phrases of other pages
     */
    public function __construct(
        public string $name,
        public array $types,
        public array $brands = [],
        public array $models = [],
        public array $otherBrands = [],
        public array $otherModels = [],
        public array $otherVariantValues = [],
        public array $takenPhrases = [],
    ) {}
}
