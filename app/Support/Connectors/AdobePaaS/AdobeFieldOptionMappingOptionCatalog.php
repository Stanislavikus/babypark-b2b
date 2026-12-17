<?php

namespace App\Support\Connectors\AdobePaaS;

use App\Support\Sync\FieldOptionMappingReadModel\ExternalOptionChoice;

final readonly class AdobeFieldOptionMappingOptionCatalog
{
    /**
     * @param  list<ExternalOptionChoice>  $choices
     * @param  array<string, string>  $labelsByValue
     */
    public function __construct(
        public array $choices,
        public array $labelsByValue,
        public bool $fieldPresent,
    ) {}
}
