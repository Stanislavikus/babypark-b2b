<?php

namespace App\Support\RemoteCatalog\Import;

use App\Models\RemoteCatalogSnapshotItem;

final class AdobeRemoteCatalogImportLineFactory
{
    public function fromSnapshotItem(RemoteCatalogSnapshotItem $item): RemoteCatalogImportLine
    {
        $brand = trim((string) $item->provider_brand_label);

        return new RemoteCatalogImportLine(
            sku: trim((string) $item->sku),
            name: trim((string) $item->name),
            remoteType: strtolower(trim((string) $item->remote_type)),
            providerBrandLabel: $brand !== '' ? $brand : null,
            externalKey: trim((string) $item->remote_identifier),
        );
    }
}
