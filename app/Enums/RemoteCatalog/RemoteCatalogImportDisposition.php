<?php

namespace App\Enums\RemoteCatalog;

enum RemoteCatalogImportDisposition: string
{
    case Linked = 'linked';
    case Unsupported = 'unsupported';
    case ExistsInPlatform = 'exists_in_platform';
    case Ambiguous = 'ambiguous';
    case DraftInPlatform = 'draft_in_platform';
    case ArchivedInPlatform = 'archived_in_platform';
    case Creatable = 'creatable';
    case EmptySku = 'empty_sku';

    public function isImportable(): bool
    {
        return $this === self::Creatable;
    }
}
