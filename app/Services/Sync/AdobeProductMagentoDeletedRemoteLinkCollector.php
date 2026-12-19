<?php

namespace App\Services\Sync;

use App\Models\ConnectorAccount;
use App\Models\ExternalRecordLink;
use App\Models\RemoteCatalogSnapshot;
use App\Models\RemoteCatalogSnapshotItem;
use Illuminate\Support\Collection;

final class AdobeProductMagentoDeletedRemoteLinkCollector
{
    public function collectCandidateLinks(
        ConnectorAccount $account,
        RemoteCatalogSnapshot $snapshot,
    ): Collection {
        $identifiers = RemoteCatalogSnapshotItem::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('snapshot_id', $snapshot->id)
            ->pluck('remote_identifier')
            ->filter(static fn ($value): bool => is_string($value) && $value !== '')
            ->flip();

        return ExternalRecordLink::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->get()
            ->filter(static function (ExternalRecordLink $link) use ($identifiers): bool {
                if (! $link->hasActiveTrustedIdentity()) {
                    return false;
                }

                $discriminator = (string) $link->external_record_discriminator;

                return $discriminator !== '' && ! $identifiers->has($discriminator);
            })
            ->sortBy('id')
            ->values();
    }
}
