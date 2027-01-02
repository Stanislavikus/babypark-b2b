<?php

namespace App\Services\Ai\Names;

use App\Enums\LocalizedValueOrigin;

/** What the platform knows about a product before its name is composed. */
final readonly class NameProduct
{
    /**
     * @param  string  $name  name shown in the shop now
     * @param  list<string>  $colors  labels of the colour field of its variants
     * @param  list<string>  $codes  article numbers and barcodes known for this product
     * @param  string|null  $source  name given by the supplier, never changed by the platform
     * @param  array<string, NameValue>  $values  language => stored name
     * @param  array<string, NameField>  $fields  code => value of a matrix field
     * @param  array<string, list<string>>  $axes  code => values of a declared choice of the buyer, as they are stored
     * @param  array<string, list<string>>  $differing  code => values that differ between variants without being a choice
     * @param  list<self>  $variants  the same product with the values of one variant; empty when there is nothing to choose
     * @param  list<string>  $types  what the card calls its type: exactly these words
     * @param  list<string>  $titles  titles of pages of the manufacturer about this very product
     * @param  bool  $isVariant  one variant: its own values are its difference and belong to its name
     */
    public function __construct(
        public string $key,
        public string $name,
        public ?string $brand = null,
        public ?string $model = null,
        public array $colors = [],
        public ?string $sku = null,
        public array $codes = [],
        public ?string $source = null,
        public array $values = [],
        public array $fields = [],
        public array $axes = [],
        public array $differing = [],
        public array $variants = [],
        public bool $isVariant = false,
        public array $types = [],
        public array $titles = [],
    ) {}

    /** The text a name is composed from. Null when only a name composed earlier is left: it is never taken apart again. */
    public function original(): ?string
    {
        if (filled($this->source)) {
            return $this->source;
        }
        $isComposed = array_any(
            $this->values,
            fn (NameValue $value): bool => $value->origin === LocalizedValueOrigin::AiAccepted && $value->text === $this->name,
        );

        return $isComposed ? null : $this->name;
    }
}
