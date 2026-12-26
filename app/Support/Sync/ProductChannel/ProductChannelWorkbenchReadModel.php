<?php

namespace App\Support\Sync\ProductChannel;

use App\Enums\ProductChannelTransferDisabledReason;
use App\Enums\ProductChannelWorkbenchPanelState;
use App\Enums\SyncPreviewMerchantPageState;

final readonly class ProductChannelWorkbenchReadModel
{
    public function __construct(
        public ProductChannelWorkbenchPanelState $panelState,
        public SyncPreviewMerchantPageState $previewPageState,
        public bool $pollActive,
        public ?string $displayedRunId,
        public ?string $configurationId,
        public bool $configurationChangedSinceRun,
        public bool $hasChannelProductsWithoutRunItem,
        public int $totalInChannel,
        public int $readyCount,
        public int $warningCount,
        public int $blockedCount,
        public int $notCheckedCount,
        public ?string $completedAtLabel,
        public bool $canStartPreview,
        public bool $canStartLive,
        public bool $canTransfer,
        public ?ProductChannelTransferDisabledReason $transferDisabledReason,
        public ?string $liveCompletedAtLabel,
        public ?int $liveSynchronizedCount,
        public ?int $liveNotAppliedCount,
        public ?int $liveNeedsAttentionCount,
        public bool $previewEligible,
        public bool $liveEligible,
        public int $readyAwaitingTrustCount,
        public int $transferableCount,
        public int $transferInactiveCount,
    ) {}
}
