<?php

namespace App\Support\Sync\MagentoStructure;

enum MagentoStructureCategoryRowStatus: string
{
    case Mapped = 'mapped';
    case Unmapped = 'unmapped';
    case New = 'new';
    case Missing = 'missing';
    case Conflict = 'conflict';
}
