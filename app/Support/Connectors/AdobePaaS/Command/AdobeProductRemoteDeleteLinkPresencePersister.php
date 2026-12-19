<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Enums\ExternalRecordLinkRemoteCatalogPresence;
use App\Models\ExternalRecordLink;

final class AdobeProductRemoteDeleteLinkPresencePersister
{
    public function markDeletedInRemote(ExternalRecordLink $link): bool
    {
        if ($link->remote_catalog_presence === ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote) {
            return false;
        }

        $link->forceFill([
            'remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote,
        ])->save();

        return true;
    }

    public function clearDeletedInRemote(ExternalRecordLink $link): bool
    {
        if ($link->remote_catalog_presence === null) {
            return false;
        }

        $link->forceFill([
            'remote_catalog_presence' => null,
        ])->save();

        return true;
    }
}
