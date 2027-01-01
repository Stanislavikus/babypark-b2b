<?php

namespace App\Services\Sources\Categories;

use App\Models\DataSource;

interface SourceCategoryReader
{
    /**
     * @return list<SourceCategoryNode>
     */
    public function listFor(DataSource $dataSource): array;
}
