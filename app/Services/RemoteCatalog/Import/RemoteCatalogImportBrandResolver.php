<?php

namespace App\Services\RemoteCatalog\Import;

use App\Models\Workspace;
use App\Services\ProductImport\ProductImportApplyContext;

final class RemoteCatalogImportBrandResolver
{
    private readonly ProductImportApplyContext $context;

    public function __construct(Workspace $workspace)
    {
        $this->context = new ProductImportApplyContext($workspace, []);
    }

    /**
     * @return array{0: ?string, 1: bool}
     */
    public function resolveBrandId(?string $raw): array
    {
        return $this->context->resolveBrandId($raw);
    }

    public function skuExists(string $sku): bool
    {
        return $this->context->skuExists($sku);
    }
}
