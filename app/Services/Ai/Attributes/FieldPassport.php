<?php

namespace App\Services\Ai\Attributes;

/** What a characteristic means and with which words it is searched. Prepared once for a product type. */
final readonly class FieldPassport
{
    /**
     * @param  string  $words  as shops of this language call it
     * @param  string  $english  the same in English
     * @param  string  $where  words that find the page of the other thing or of the laboratory, empty when there is none
     */
    public function __construct(
        public AttributeEvidence $evidence = AttributeEvidence::Product,
        public string $meaning = '',
        public string $words = '',
        public string $english = '',
        public string $where = '',
    ) {}
}
