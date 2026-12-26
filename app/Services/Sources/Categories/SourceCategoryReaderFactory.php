<?php

namespace App\Services\Sources\Categories;

use App\Enums\DataSourceType;
use App\Models\DataSource;

final class SourceCategoryReaderFactory
{
    public function __construct(
        private PlatformSourceCategoryReader $platformReader,
        private StoredSourceCategoryReader $storedReader,
    ) {}

    public function for(DataSource $dataSource): SourceCategoryReader
    {
        return match ($dataSource->type) {
            DataSourceType::Platform => $this->platformReader,
            DataSourceType::Onec,
            DataSourceType::Odoo,
            DataSourceType::File => $this->storedReader,
        };
    }
}
