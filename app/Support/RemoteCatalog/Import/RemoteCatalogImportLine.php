<?php

namespace App\Support\RemoteCatalog\Import;

final readonly class RemoteCatalogImportLine
{
    public function __construct(
        public string $sku,
        public string $name,
        public string $remoteType,
        public ?string $providerBrandLabel,
        public string $externalKey,
    ) {}
}
