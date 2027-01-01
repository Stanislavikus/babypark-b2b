<?php

namespace App\Services\Sync;

final readonly class AdobeBrandOptionCreationResult
{
    /**
     * @param  list<string>  $created  Brand names added in Magento
     * @param  list<string>  $found  Brand names Magento already had
     * @param  array<string, string>  $refused  Brand name => reason code
     * @param  int  $mapped  option mappings saved for all attribute sets that use the field
     */
    public function __construct(
        public array $created,
        public array $found,
        public array $refused,
        public int $mapped,
    ) {}
}
