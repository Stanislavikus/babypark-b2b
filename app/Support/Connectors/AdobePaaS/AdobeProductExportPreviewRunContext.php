<?php

namespace App\Support\Connectors\AdobePaaS;

final readonly class AdobeProductExportPreviewRunContext
{
    public function __construct(
        public AdobeProductExportExecutionMetadata $metadata,
        public AdobeStoreCommerceConfig $storeCommerceConfig,
    ) {}
}
