<?php

namespace App\Services\RemoteCatalog\Import;

use App\Enums\ProductLifecycleStatus;
use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportLine;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportSkuMatch;

final class RemoteCatalogImportClassifier
{
    public function classify(
        RemoteCatalogImportLine $line,
        bool $isLinked,
        RemoteCatalogImportSkuIndex $skuIndex,
    ): RemoteCatalogImportDisposition {
        if ($isLinked) {
            return RemoteCatalogImportDisposition::Linked;
        }

        if ($line->remoteType !== 'simple') {
            return RemoteCatalogImportDisposition::Unsupported;
        }

        $sku = trim($line->sku);
        if ($sku === '') {
            return RemoteCatalogImportDisposition::EmptySku;
        }

        $matches = $skuIndex->exactMatches($sku);
        $activeMatches = array_values(array_filter(
            $matches,
            static fn (RemoteCatalogImportSkuMatch $match): bool => $match->isActivePlatformMatch(),
        ));

        if (count($activeMatches) > 1) {
            return RemoteCatalogImportDisposition::Ambiguous;
        }

        if (count($activeMatches) === 1) {
            return RemoteCatalogImportDisposition::ExistsInPlatform;
        }

        if ($matches !== []) {
            foreach ($matches as $match) {
                if ($match->lifecycleStatus === ProductLifecycleStatus::Archived) {
                    return RemoteCatalogImportDisposition::ArchivedInPlatform;
                }
            }

            return RemoteCatalogImportDisposition::DraftInPlatform;
        }

        return RemoteCatalogImportDisposition::Creatable;
    }
}
