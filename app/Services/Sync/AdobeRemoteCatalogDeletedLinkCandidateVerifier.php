<?php

namespace App\Services\Sync;

use App\Models\ConnectorAccount;
use App\Models\RemoteCatalogSnapshot;

final class AdobeRemoteCatalogDeletedLinkCandidateVerifier
{
    public const int MAX_CANDIDATES_AFTER_PUBLISH = 50;

    public function __construct(
        private readonly AdobeProductMagentoDeletedRemoteLinkCollector $collector,
        private readonly AdobeProductMagentoRemotePresenceVerificationService $verificationService,
    ) {}

    public function verifyAfterSuccessfulPublish(
        ConnectorAccount $account,
        RemoteCatalogSnapshot $snapshot,
    ): void {
        $candidates = $this->collector
            ->collectCandidateLinks($account, $snapshot)
            ->take(self::MAX_CANDIDATES_AFTER_PUBLISH);

        foreach ($candidates as $link) {
            $this->verificationService->verifyLink(
                (string) $account->workspace_id,
                (string) $account->id,
                $link,
            );
        }
    }
}
