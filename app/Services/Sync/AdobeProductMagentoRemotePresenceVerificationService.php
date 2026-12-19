<?php

namespace App\Services\Sync;

use App\Models\ExternalRecordLink;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteDeleteLinkPresencePersister;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteGetClassification;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteStateClient;

final class AdobeProductMagentoRemotePresenceVerificationService
{
    public function __construct(
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
        private readonly AdobeProductRemoteDeleteLinkPresencePersister $presencePersister,
    ) {}

    public function verifyLink(
        string $workspaceId,
        string $connectorAccountId,
        ExternalRecordLink $link,
    ): AdobeProductMagentoRemotePresenceVerificationResult {
        if (! $link->hasTrustedIdentity()) {
            return new AdobeProductMagentoRemotePresenceVerificationResult('', false, false, true, 'trusted_link_required');
        }

        $sku = trim((string) $link->external_identifier);

        if ($sku === '') {
            return new AdobeProductMagentoRemotePresenceVerificationResult('', false, false, true, 'trusted_link_sku_missing');
        }

        $get = $this->remoteStateClient->getProduct($workspaceId, $connectorAccountId, $sku);

        if ($get->classification === AdobeProductRemoteGetClassification::TrustedKnownMissing) {
            $updated = $this->presencePersister->markDeletedInRemote($link);

            return new AdobeProductMagentoRemotePresenceVerificationResult($sku, $updated, false, ! $updated, 'remote_get_trusted_known_missing');
        }

        if ($get->classification === AdobeProductRemoteGetClassification::Found) {
            if ($link->isMarkedDeletedInRemote()) {
                $cleared = $this->presencePersister->clearDeletedInRemote($link);

                return new AdobeProductMagentoRemotePresenceVerificationResult($sku, false, $cleared, ! $cleared, 'remote_get_found');
            }

            return new AdobeProductMagentoRemotePresenceVerificationResult($sku, false, false, true, 'remote_get_found');
        }

        return new AdobeProductMagentoRemotePresenceVerificationResult($sku, false, false, true, 'remote_get_untrusted');
    }
}
