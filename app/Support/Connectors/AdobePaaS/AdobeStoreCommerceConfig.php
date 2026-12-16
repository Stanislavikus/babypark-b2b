<?php

namespace App\Support\Connectors\AdobePaaS;

final readonly class AdobeStoreCommerceConfig
{
    public function __construct(
        public string $baseCurrency,
        public string $weightUnit,
    ) {}
}
