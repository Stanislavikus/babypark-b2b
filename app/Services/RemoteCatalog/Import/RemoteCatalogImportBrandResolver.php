<?php

namespace App\Services\RemoteCatalog\Import;

use App\Models\Workspace;
use App\Services\ProductImport\ProductImportApplyContext;

final class RemoteCatalogImportBrandResolver
{
    private readonly ProductImportApplyContext $context;

    private static int $constructionCount = 0;

    public function __construct(Workspace $workspace)
    {
        self::$constructionCount++;
        $this->context = new ProductImportApplyContext($workspace, []);
    }

    public static function resetConstructionCountForTesting(): void
    {
        self::$constructionCount = 0;
    }

    public static function constructionCount(): int
    {
        return self::$constructionCount;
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
