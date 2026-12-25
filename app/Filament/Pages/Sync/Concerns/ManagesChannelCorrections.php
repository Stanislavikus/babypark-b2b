<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Enums\ChannelCorrectionKind;
use App\Enums\ProductChannelProposalLevel;
use App\Models\ChannelCorrection;
use App\Models\ChannelCorrectionChange;
use App\Models\Product;
use App\Models\User;
use App\Services\Sync\ChangedChannelProductsCheckService;
use App\Services\Sync\ChannelCorrectionHistoryService;
use App\Services\Sync\ProductChannelProposalAcceptanceService;
use App\Support\Sync\ProductChannel\ProductChannelProblemIndex;
use App\Support\Sync\ProductChannel\ProductChannelProposal;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

/** Corrections of many products at once, their history and the way back (ADR-103). */
trait ManagesChannelCorrections
{
    private const int CORRECTIONS_SHOWN = 30;

    private const int CHANGES_PER_STEP = 50;

    /** @var array<string, int> products by level */
    public array $correctionLevels = [];

    /** @var ?array<string, mixed> the last correction, while it can be taken back */
    public ?array $lastCorrection = null;

    public ?string $openCorrectionId = null;

    public int $correctionChangesShown = self::CHANGES_PER_STEP;

    public bool $correctionOnlyWorse = false;

    /** @var list<string> */
    public array $chosenCorrectionChanges = [];

    public function openLevel(): ?ProductChannelProposalLevel
    {
        return ProductChannelProblemIndex::levelOfFilter($this->problemFilter);
    }

    /** @return array<string, array{proposal: ProductChannelProposal, count: int}> */
    public function openLevelDecisions(): array
    {
        $level = $this->openLevel();

        return $level === null || $level === ProductChannelProposalLevel::Individual ? [] : $this->channelProblemIndex()->decisionsOfLevel($level);
    }

    /** One press: an approved rule gave one answer and nothing contradicts it. */
    public function fixExactAction(): Action
    {
        return Action::make('fixExact')
            ->label(fn (): string => __('product_channels.workbench.corrections.fix_exact', ['count' => $this->correctionLevels['exact'] ?? 0]))
            ->icon('heroicon-o-check-circle')
            ->size('sm')
            ->visible(fn (): bool => $this->canManageSelection && ($this->correctionLevels['exact'] ?? 0) > 0)
            ->action(fn () => $this->acceptProposals(
                $this->channelProblemIndex()->proposalsOfLevel(ProductChannelProposalLevel::Exact),
                correctionKind: ChannelCorrectionKind::Exact,
            ));
    }

    private function rejectSelectedProposalsAction(): BulkAction
    {
        return BulkAction::make('rejectProposalsBulk')
            ->label(__('product_channels.workbench.corrections.reject_selected'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->visible(fn (): bool => $this->canManageSelection && $this->comparesValues())
            ->requiresConfirmation()
            ->modalDescription(__('product_channels.workbench.corrections.reject_description'))
            ->deselectRecordsAfterCompletion()
            ->action(function (): void {
                $user = Auth::user();
                abort_unless($user instanceof User, 403);
                $proposals = $this->proposalsFor(array_map('intval', $this->getSelectedTableRecords()->modelKeys()));

                if ($proposals === []) {
                    Notification::make()->warning()->title(__('product_channels.workbench.problems.nothing_to_accept'))->send();

                    return;
                }

                try {
                    app(ProductChannelProposalAcceptanceService::class)->reject(
                        $user,
                        $this->resolveSyncDataSetupLandingWorkspace(),
                        $this->channelConnectorAccount(),
                        $proposals,
                    );
                } catch (AuthorizationException) {
                    Notification::make()->warning()->title(__('product_channels.workbench.bulk.unauthorized'))->send();

                    return;
                }

                $this->flushCachedTableRecords();
                $this->refreshChannelState($user);
                Notification::make()
                    ->success()
                    ->title(trans_choice('product_channels.workbench.corrections.rejected', count($proposals), ['count' => count($proposals)]))
                    ->send();
            });
    }

    public function correctionHistoryAction(): Action
    {
        return Action::make('correctionHistory')
            ->label(__('product_channels.workbench.corrections.history'))
            ->link()
            ->size('sm')
            ->slideOver()
            ->modalWidth(Width::FiveExtraLarge)
            ->modalHeading(__('product_channels.workbench.corrections.history'))
            ->modalDescription(__('product_channels.workbench.corrections.history_description'))
            ->mountUsing(fn (array $arguments) => $this->openCorrection($arguments['correction'] ?? null))
            ->modalContent(fn (): View => view('filament.pages.sync.partials.product-channel-correction-history'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('product_channels.workbench.readiness.actions.close'));
    }

    #[On('open-channel-correction')]
    public function showCorrection(string $correction): void
    {
        $this->mountAction('correctionHistory', ['correction' => $correction]);
    }

    public function openCorrection(?string $id, bool $onlyWorse = false): void
    {
        $this->openCorrectionId = $id;
        $this->correctionOnlyWorse = $onlyWorse;
        $this->correctionChangesShown = self::CHANGES_PER_STEP;
        $this->chosenCorrectionChanges = [];
    }

    public function showMoreCorrectionChanges(): void
    {
        $this->correctionChangesShown += self::CHANGES_PER_STEP;
    }

    /** @return Collection<int, ChannelCorrection> */
    public function corrections(): Collection
    {
        return $this->correctionsQuery()->with('user')->limit(self::CORRECTIONS_SHOWN)->get();
    }

    public function openedCorrection(): ?ChannelCorrection
    {
        return $this->openCorrectionId === null ? null : $this->correctionsQuery()->with('user')->find($this->openCorrectionId);
    }

    /** @return array{ready: int, worse: list<int>}|null */
    public function correctionResult(ChannelCorrection $correction): ?array
    {
        return app(ChannelCorrectionHistoryService::class)->resultAfterCheck($correction);
    }

    /**
     * @param  list<int>  $worseProductIds
     * @return array{changes: Collection<int, Collection<int, ChannelCorrectionChange>>, hasMore: bool, worseSkus: array<int, list<string>>} rows by product or rule; SKUs by category
     */
    public function correctionChanges(ChannelCorrection $correction, array $worseProductIds): array
    {
        $worseSkus = $worseProductIds === [] ? [] : Product::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->whereIntegerInRaw('id', $worseProductIds)
            ->whereNotNull('category_id')
            ->orderBy('id')
            ->get(['category_id', 'sku'])
            ->groupBy('category_id')
            ->map(static fn (Collection $products): array => $products->pluck('sku')->all())
            ->all();
        $changes = $this->changesOf($correction)
            ->with(['product:id,name,sku', 'category:id,name'])
            ->when($this->correctionOnlyWorse, fn (Builder $query): Builder => $query->where(
                static fn (Builder $query): Builder => $query->whereIntegerInRaw('product_id', $worseProductIds)->orWhereIn('category_id', array_keys($worseSkus)),
            ))
            ->orderByRaw('product_id IS NOT NULL')
            ->orderBy('product_id')
            ->orderBy('category_id')
            ->orderBy('field')
            ->limit($this->correctionChangesShown + 1)
            ->get();

        return [
            'changes' => $changes->take($this->correctionChangesShown)
                ->groupBy(static fn (ChannelCorrectionChange $change): string => $change->product_id !== null ? 'p'.$change->product_id : 'c'.$change->category_id),
            'worseSkus' => $worseSkus,
            'hasMore' => $changes->count() > $this->correctionChangesShown,
        ];
    }

    /** @return Builder<ChannelCorrectionChange> */
    private function changesOf(ChannelCorrection $correction): Builder
    {
        return ChannelCorrectionChange::withoutWorkspaceScope()
            ->where('workspace_id', $correction->workspace_id)
            ->where('channel_correction_id', $correction->id);
    }

    #[On('undo-channel-correction')]
    public function undoCorrection(string $correction): void
    {
        $this->undoCorrectionChanges($correction, null);
    }

    public function undoChosenCorrectionChanges(): void
    {
        if ($this->openCorrectionId !== null && $this->chosenCorrectionChanges !== []) {
            $this->undoCorrectionChanges($this->openCorrectionId, array_values(array_map(strval(...), $this->chosenCorrectionChanges)));
        }
    }

    public function undoCorrectionChange(string $change): void
    {
        if ($this->openCorrectionId !== null) {
            $this->undoCorrectionChanges($this->openCorrectionId, [$change]);
        }
    }

    public function undoCorrectionOfProduct(int $productId): void
    {
        $correction = $this->openedCorrection();

        if ($correction !== null) {
            $this->undoCorrectionChanges(
                (string) $correction->id,
                $this->changesOf($correction)->where('product_id', $productId)->pluck('id')->all(),
            );
        }
    }

    /** @param  ?list<string>  $changeIds */
    private function undoCorrectionChanges(string $correctionId, ?array $changeIds): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $result = app(ChannelCorrectionHistoryService::class)->undo(
                $user,
                $this->resolveSyncDataSetupLandingWorkspace(),
                $this->correctionsQuery()->findOrFail($correctionId),
                $changeIds,
            );
        } catch (AuthorizationException) {
            Notification::make()->warning()->title(__('product_channels.workbench.bulk.unauthorized'))->send();

            return;
        }

        $this->chosenCorrectionChanges = [];
        $this->flushCachedTableRecords();

        if ($result['undone'] > 0) {
            $this->refreshChannelAfterChange($user);
        }

        Notification::make()
            ->status($result['kept'] > 0 ? 'warning' : 'success')
            ->title(trans_choice('product_channels.workbench.corrections.undone', $result['undone'], ['count' => $result['undone']]))
            ->body($result['kept'] > 0 ? trans_choice('product_channels.workbench.corrections.kept', $result['kept'], ['count' => $result['kept']]) : null)
            ->send();
    }

    /** @return Builder<ChannelCorrection> of this channel, the newest first */
    private function correctionsQuery(): Builder
    {
        return ChannelCorrection::withoutWorkspaceScope()
            ->where('workspace_id', $this->resolveSyncDataSetupLandingWorkspace()->id)
            ->where('connector_account_id', $this->accountId)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function refreshCorrectionSummary(ProductChannelProblemIndex $index): void
    {
        $this->correctionLevels = array_map(
            static fn (ProductChannelProposalLevel $level): int => count($index->productIdsOfLevel($level)),
            array_column(ProductChannelProposalLevel::cases(), null, 'value'),
        );

        $correction = $this->correctionsQuery()->first();

        if ($correction === null || $correction->undone_at !== null) {
            $this->lastCorrection = null;

            return;
        }

        $result = $this->correctionResult($correction);
        $this->lastCorrection = [
            'id' => (string) $correction->id,
            'text' => $this->correctionText($correction),
            'time' => $correction->created_at->timezone(config('app.timezone'))->format('d.m.Y H:i'),
            'checked' => $result !== null,
            'ready' => $result['ready'] ?? 0,
            'worse' => count($result['worse'] ?? []),
        ];
    }

    public function correctionText(ChannelCorrection $correction): string
    {
        return __('product_channels.workbench.corrections.kinds.'.$correction->kind->value, [
            'problems' => trans_choice('product_channels.workbench.corrections.problems', $correction->problems_count, ['count' => $correction->problems_count]),
            'products' => trans_choice('product_channels.workbench.corrections.products', $correction->products_count, ['count' => $correction->products_count]),
        ]);
    }

    /** Changed products are checked at once, the others keep their answer (ADR-104). */
    private function refreshChannelAfterChange(User $user): void
    {
        $this->refreshChannelState($user);

        if ($this->readinessPollActive) {
            // A check runs already, what changed meanwhile is picked up by the next one.
            $this->refreshProblemSummary();

            return;
        }

        if (! $this->readinessCanStartPreview) {
            return;
        }

        if (app(ChangedChannelProductsCheckService::class)->startFor($user, $this->resolveSyncDataSetupLandingWorkspace(), $this->accountId)) {
            $this->refreshWorkbenchPresentation($user);
        }
    }
}
