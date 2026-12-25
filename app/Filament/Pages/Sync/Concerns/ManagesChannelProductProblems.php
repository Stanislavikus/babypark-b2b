<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Enums\ChannelCorrectionKind;
use App\Enums\ProductChannelProblemKind;
use App\Enums\ProductChannelProposalLevel;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncConfigurationProductSelection;
use App\Models\User;
use App\Services\Sync\ProductChannelProblemReadService;
use App\Services\Sync\ProductChannelProposalAcceptanceService;
use App\Support\Catalog\ProductListDataStateSummary;
use App\Support\Sync\ProductChannel\ProductChannelProblemDetail;
use App\Support\Sync\ProductChannel\ProductChannelProblemIndex;
use App\Support\Sync\ProductChannel\ProductChannelProposal;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;

/**
 * Problems of the products in one table (ADR-093). Without a chosen problem it is a list of products with all
 * their problems; a problem chosen above it leaves its products and shows the value now and the proposed one.
 */
trait ManagesChannelProductProblems
{
    /** Key of a problem, or "level:" with a level of the corrections. */
    #[Url(as: 'problem')]
    public ?string $problemFilter = null;

    /** One empty field or one value inside the open problem, one decision inside the open level. */
    #[Url(as: 'field')]
    public ?string $problemDetail = null;

    /** @var list<array<string, mixed>> */
    public array $problemGroups = [];

    /** null = not counted yet */
    public ?int $productsWithProposals = null;

    public int $awaitingCheckCount = 0;

    private ?ProductChannelProblemIndex $channelProblemIndex = null;

    private ?ProductChannelProblemIndex $pageProblemIndex = null;

    private bool $pageProblemIndexLoading = false;

    /** The table is the same, a second click shows all products again. */
    public function setProblemFilter(?string $filter): void
    {
        $this->problemFilter = $this->problemFilter === $filter ? null : $filter;
        $this->problemDetail = null;
        $this->readinessFilter = null;
        $this->afterProblemFilterChanged();
    }

    public function updatedProblemDetail(): void
    {
        $this->afterProblemFilterChanged();
    }

    public function showsProblemDetails(): bool
    {
        return (bool) ($this->openProblem()['has_details'] ?? false);
    }

    /** @return list<ProductChannelProblemDetail> of the open problem */
    public function openProblemDetails(): array
    {
        return $this->showsProblemDetails() ? $this->channelProblemIndex()->groups[$this->problemFilter]->details : [];
    }

    public function isProblemView(): bool
    {
        return $this->openProblem() !== null;
    }

    /** @return ?array<string, mixed> */
    public function openProblem(): ?array
    {
        return collect($this->problemGroups)->firstWhere('key', $this->problemFilter);
    }

    /** The table shows the value now next to the proposed one. */
    public function comparesValues(): bool
    {
        return $this->isProblemView()
            ? ! $this->showsProblemDetails()
            : in_array($this->openLevel(), [ProductChannelProposalLevel::Exact, ProductChannelProposalLevel::Confirm], true);
    }

    private function openProblemKind(): ?ProductChannelProblemKind
    {
        return ProductChannelProblemKind::tryFrom((string) ($this->openProblem()['kind'] ?? ''));
    }

    private function afterProblemFilterChanged(): void
    {
        $this->resetPageWorklistPresentation();
        $this->deselectAllTableRecords();
        $this->flushCachedTableRecords();
        $this->resetPage();
    }

    private function refreshProblemSummary(): void
    {
        $this->resetProblemIndexes();
        $index = $this->channelProblemIndex();

        $this->problemGroups = array_values(array_map(static fn ($group): array => $group->toSummary(), $index->groups));
        $this->productsWithProposals = count($index->proposals);
        $this->awaitingCheckCount = count($index->awaitingCheckProductIds);
        $this->refreshCorrectionSummary($index);

        // The last product with this problem is done.
        if ($this->problemFilter !== null && $index->productIdsForFilter($this->problemFilter) === []) {
            $this->problemFilter = null;
        }

        if ($this->problemFilter === null || $index->productIdsForFilter($this->problemFilter, $this->problemDetail) === []) {
            $this->problemDetail = null;
        }
    }

    private function resetProblemIndexes(): void
    {
        $this->channelProblemIndex = null;
        $this->pageProblemIndex = null;
        $this->pageProblemIndexLoading = false;
    }

    private function channelProblemIndex(): ProductChannelProblemIndex
    {
        return $this->channelProblemIndex ??= $this->readProblemIndex(null);
    }

    /** Problems of the rows on the screen. The whole channel is read only when a figure or a filter needs it. */
    private function pageProblemIndex(): ProductChannelProblemIndex
    {
        if ($this->channelProblemIndex !== null) {
            return $this->channelProblemIndex;
        }

        if ($this->pageProblemIndex !== null || $this->pageProblemIndexLoading) {
            return $this->pageProblemIndex ?? new ProductChannelProblemIndex;
        }

        $this->pageProblemIndexLoading = true;
        $ids = $this->getTableRecords()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $this->pageProblemIndexLoading = false;

        return $this->pageProblemIndex = $this->readProblemIndex($ids);
    }

    /** @param  ?list<int>  $productIds */
    private function readProblemIndex(?array $productIds): ProductChannelProblemIndex
    {
        $user = Auth::user();

        if (! $user instanceof User || $this->configurationId === null || $productIds === []) {
            return new ProductChannelProblemIndex;
        }

        return app(ProductChannelProblemReadService::class)->index(
            $user,
            $this->resolveSyncDataSetupLandingWorkspace(),
            $this->channelConnectorAccount(),
            $this->configurationId,
            $this->readinessDisplayedRunId,
            $productIds,
        );
    }

    private function channelConnectorAccount(): ConnectorAccount
    {
        return ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $this->resolveSyncDataSetupLandingWorkspace()->id)
            ->where('id', $this->accountId)
            ->with('connectorDefinition')
            ->firstOrFail();
    }

    private function filterByProblem(Builder $query): Builder
    {
        return $this->problemFilter === null || $this->problemFilter === ''
            ? $query
            : $query->whereIntegerInRaw('products.id', $this->channelProblemIndex()->productIdsForFilter($this->problemFilter, $this->problemDetail));
    }

    /** Worst first: what stops the transfer weighs more than any number of advices. */
    private function sortByProblems(Builder $query, string $direction): Builder
    {
        $order = $this->channelProblemIndex()->productIdsFromWorst();

        if ($order === []) {
            return $query;
        }

        $cases = implode(' ', array_map(
            static fn (int $place, array $ids): string => 'WHEN products.id IN ('.implode(',', array_map('intval', $ids)).') THEN '.$place,
            array_keys($order),
            $order,
        ));

        return $query->orderByRaw('CASE '.$cases.' ELSE '.count($order).' END '.($direction === 'desc' ? 'desc' : 'asc'));
    }

    private function dataStateForProduct(Product $product): ?ProductListDataStateSummary
    {
        return $this->pageProblemIndex()->dataStates[(int) $product->id] ?? null;
    }

    private function seoTooltip(Product $product): ?string
    {
        $missing = $this->dataStateForProduct($product)?->seoMissing;

        return match ($missing) {
            null => null,
            [] => __('product_channels.workbench.problems.completeness.seo_done'),
            default => __('product_channels.workbench.problems.completeness.seo_missing', ['fields' => implode(', ', array_map(
                static fn (string $check): string => __('product_channels.workbench.problems.completeness.seo_checks.'.$check, [
                    'words' => config('product_completeness.seo_description_words'),
                ]),
                $missing,
            ))]),
        };
    }

    /** @return array<string, mixed> */
    private function problemCellData(Product $product): array
    {
        $index = $this->pageProblemIndex();
        $productId = (int) $product->id;

        return [
            'productId' => $productId,
            'namesDetails' => $this->showsProblemDetails(), // a column of their own already names them
            'groups' => $index->groupsForProduct($productId),
            'hasProposal' => array_filter($index->proposals[$productId] ?? [], static fn (ProductChannelProposal $proposal): bool => $proposal->canBeConfirmedInBulk()) !== [],
            'awaitingCheck' => in_array($productId, $index->awaitingCheckProductIds, true),
        ];
    }

    /** @return list<string> what is wrong with this product inside the open problem */
    private function openProblemDetailLabels(Product $product): array
    {
        $group = $this->pageProblemIndex()->groups[$this->problemFilter] ?? null;

        return array_column($group?->detailsForProduct((int) $product->id) ?? [], 'label');
    }

    /** @return list<ProductChannelProposal> what the comparison shows for this product */
    private function comparedProposals(Product $product): array
    {
        $kind = $this->openProblemKind();
        $level = $this->openLevel();

        return array_values(array_filter(
            $this->pageProblemIndex()->proposals[(int) $product->id] ?? [],
            fn (ProductChannelProposal $proposal): bool => $kind !== null ? $proposal->kind === $kind : $proposal->level === $level && $this->isOpenDecision($proposal),
        ));
    }

    /** @return list<string> one line per value; a level can hold the category and the set of one product */
    private function comparedLines(Product $product, string $property): array
    {
        return array_map(function (ProductChannelProposal $proposal) use ($property): string {
            $text = $proposal->{$property} ?? __('product_channels.workbench.problems.empty_value');

            return $this->openLevel() === null ? $text : __('product_channels.workbench.corrections.fields.'.$proposal->kind->value).': '.$text;
        }, $this->comparedProposals($product));
    }

    private function isOpenDecision(ProductChannelProposal $proposal): bool
    {
        return $this->problemDetail === null || $this->problemDetail === '' || $proposal->decision() === $this->problemDetail;
    }

    /**
     * The value now, for a problem without a proposal too.
     *
     * @return list<string>
     */
    private function currentValueLabels(Product $product): array
    {
        if (($lines = $this->comparedLines($product, 'currentLabel')) !== [] && $this->openProblemKind() !== ProductChannelProblemKind::Category) {
            return $lines;
        }

        $chips = $this->openProblemKind() === ProductChannelProblemKind::Category
            ? ($this->classificationPresentationForProduct((string) $product->id)['category_chips'] ?? [])
            : [];

        return [($this->comparedProposals($product)[0] ?? null)?->currentLabel
            ?? ($chips !== [] ? implode(', ', $chips) : __('product_channels.workbench.problems.empty_value'))];
    }

    private function productProblemsAction(): Action
    {
        return Action::make('productProblems')
            ->label(__('product_channels.workbench.problems.open'))
            ->icon('heroicon-o-clipboard-document-check')
            ->iconButton()
            ->tooltip(__('product_channels.workbench.problems.open'))
            ->color('gray')
            ->visible(fn (Product $record): bool => ($this->pageProblemIndex()->keysByProductId[(int) $record->id] ?? []) !== [])
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading(fn (Product $record): string => (string) $record->name)
            ->modalDescription(fn (Product $record): ?string => $record->sku)
            ->modalContent(fn (Product $record): View => view('filament.pages.sync.partials.product-channel-problems', [
                'product' => $record,
                'groups' => $this->pageProblemIndex()->groupsForProduct((int) $record->id),
                'proposals' => $this->pageProblemIndex()->proposals[(int) $record->id] ?? [],
                'variantFindings' => array_values(array_filter(
                    $this->worklistRowForProduct((string) $record->id)['findings'] ?? [],
                    static fn (array $finding): bool => filled($finding['variant_context'] ?? null),
                )),
                'canManage' => $this->canManageSelection,
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('product_channels.workbench.readiness.actions.close'))
            ->extraModalFooterActions(fn (Product $record): array => $this->canManageSelection ? [
                Action::make('chooseCategory')
                    ->label(__('product_channels.workbench.problems.choose_category'))
                    ->color('gray')
                    ->schema([
                        Select::make('external_category_ids')
                            ->label(__('product_channels.workbench.bulk.category_field'))
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => $this->channelMagentoCategoryOptions())
                            ->required(),
                    ])
                    ->action(fn (array $data) => $this->bulkAssignMagentoCategories(collect([$record]), $data)),
                Action::make('chooseAttributeSet')
                    ->label(__('product_channels.workbench.problems.choose_set'))
                    ->color('gray')
                    ->schema([
                        Select::make('adobe_product_attribute_set_id')
                            ->label(__('product_channels.workbench.bulk.attribute_set_field'))
                            ->searchable()
                            ->options(fn (): array => $this->channelMagentoAttributeSetOptions())
                            ->required(),
                    ])
                    ->action(fn (array $data) => $this->bulkAssignMagentoAttributeSet(collect([$record]), $data)),
            ] : []);
    }

    /** One value of one product, from the side panel of the product. */
    public function acceptProductProposal(int $productId, string $kind): void
    {
        // A person looks at this one product, so a proposal with a doubt can be accepted here too.
        $proposal = $this->channelProblemIndex()->proposals[$productId][$kind] ?? null;

        $this->acceptProposals($proposal === null ? [] : [$productId => [$kind => $proposal]]);
    }

    private function acceptSelectedProposalsAction(): BulkAction
    {
        return $this->configureAcceptance(
            BulkAction::make('acceptProposalsBulk'),
            fn (): array => array_map('intval', $this->getSelectedTableRecords()->modelKeys()),
        )
            ->visible(fn (): bool => $this->canManageSelection && $this->productsWithProposals > 0 && $this->openLevel() !== ProductChannelProposalLevel::Individual)
            ->label(__('product_channels.workbench.problems.accept_selected'))
            ->deselectRecordsAfterCompletion();
    }

    /** Everything the table shows now: the open problem together with the search and the filters. */
    public function acceptShownProposalsAction(): Action
    {
        return $this->configureAcceptance(
            Action::make('acceptShownProposals'),
            fn (): array => $this->shownProductIds(),
        )
            ->visible(fn (): bool => $this->canManageSelection && $this->openLevel() !== ProductChannelProposalLevel::Individual)
            ->label(fn (): string => trans_choice(
                'product_channels.workbench.problems.accept_shown',
                $count = count($this->proposalsFor($this->shownProductIds())),
                ['count' => $count],
            ))
            ->size('sm');
    }

    /** @return list<int> */
    private function shownProductIds(): array
    {
        return $this->getFilteredTableQuery()->reorder()->pluck('products.id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * @template T of Action
     *
     * @param  T  $action
     * @param  callable(): list<int>  $productIds
     * @return T
     */
    private function configureAcceptance(Action $action, callable $productIds): Action
    {
        return $action
            ->icon('heroicon-o-check')
            ->color('primary')
            ->modalWidth(Width::FourExtraLarge)
            ->modalHeading(__('product_channels.workbench.problems.accept_heading'))
            ->modalSubmitActionLabel(__('product_channels.workbench.problems.accept_submit'))
            ->fillForm(fn (): array => [
                'shown' => $this->proposalsFingerprint($this->proposalsFor($productIds())),
                'as_rule' => false,
            ])
            ->schema([
                Hidden::make('shown'),
                Placeholder::make('comparison')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => $this->comparisonHtml($productIds())),
                Checkbox::make('as_rule')
                    ->label(__('product_channels.workbench.problems.as_rule'))
                    ->helperText(fn (): HtmlString => $this->ruleConditionsHtml($productIds()))
                    ->visible(fn (): bool => $this->ruleConditions($productIds()) !== []),
            ])
            ->action(function (array $data) use ($productIds): void {
                $proposals = $this->proposalsFor($productIds());

                if ($this->proposalsFingerprint($proposals) !== ($data['shown'] ?? null)) {
                    Notification::make()->warning()->title(__('product_channels.workbench.problems.changed_meanwhile'))->send();

                    return;
                }

                $this->acceptProposals($proposals, (bool) ($data['as_rule'] ?? false));
            });
    }

    /**
     * What the table compares for these products. A proposal with a doubt is never confirmed together with others.
     *
     * @param  list<int>  $productIds
     * @return array<int, array<string, ProductChannelProposal>>
     */
    private function proposalsFor(array $productIds): array
    {
        $kind = $this->openProblemKind();
        $level = $this->openLevel();

        return array_filter(array_map(
            fn (array $byKind): array => array_filter($byKind, fn (ProductChannelProposal $proposal): bool => $proposal->canBeConfirmedInBulk()
                && ($kind === null || $proposal->kind === $kind)
                && ($level === null || ($proposal->level === $level && $this->isOpenDecision($proposal)))),
            array_intersect_key($this->channelProblemIndex()->proposals, array_flip($productIds)),
        ));
    }

    /** @param  array<int, array<string, ProductChannelProposal>>  $proposals */
    private function proposalsFingerprint(array $proposals): string
    {
        $identities = [];

        foreach ($proposals as $byKind) {
            foreach ($byKind as $proposal) {
                $identities[] = $proposal->identity();
            }
        }

        sort($identities);

        return sha1(implode("\n", $identities));
    }

    /** @param  array<int, array<string, ProductChannelProposal>>  $proposals */
    private function acceptProposals(
        array $proposals,
        bool $asRule = false,
        ChannelCorrectionKind $correctionKind = ChannelCorrectionKind::Confirmed,
    ): void {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        if ($proposals === []) {
            Notification::make()->warning()->title(__('product_channels.workbench.problems.nothing_to_accept'))->send();

            return;
        }

        try {
            $result = app(ProductChannelProposalAcceptanceService::class)->accept(
                $user,
                $this->resolveSyncDataSetupLandingWorkspace(),
                $this->channelConnectorAccount(),
                $proposals,
                $asRule,
                $correctionKind,
            );
        } catch (AuthorizationException) {
            Notification::make()->warning()->title(__('product_channels.workbench.bulk.unauthorized'))->send();

            return;
        }

        $this->flushCachedTableRecords();
        $this->refreshChannelAfterChange($user);
        $correction = $result['correction'];

        Notification::make()
            ->status($correction !== null ? 'success' : 'warning')
            ->title($correction !== null ? $this->correctionText($correction) : __('product_channels.workbench.problems.nothing_to_accept'))
            ->actions($correction === null ? [] : [
                Action::make('viewCorrection')
                    ->label(__('product_channels.workbench.corrections.view'))
                    ->button()
                    ->dispatch('open-channel-correction', ['correction' => $correction->id])
                    ->close(),
                Action::make('undoCorrection')
                    ->label(__('product_channels.workbench.corrections.undo'))
                    ->color('gray')
                    ->dispatch('undo-channel-correction', ['correction' => $correction->id])
                    ->close(),
            ])
            ->body($result['skipped'] > 0 ? __('product_channels.workbench.bulk.skipped_products', ['count' => $result['skipped']]) : null)
            ->send();
    }

    /** @param  list<int>  $productIds */
    private function comparisonHtml(array $productIds): HtmlString
    {
        $proposals = $this->proposalsFor($productIds);
        $rows = [];

        foreach ($proposals as $byKind) {
            foreach ($byKind as $proposal) {
                $key = implode('|', [$proposal->kind->value, $proposal->currentLabel, $proposal->proposedValue, $proposal->reason]);
                $rows[$key] ??= ['proposal' => $proposal, 'count' => 0];
                $rows[$key]['count']++;
            }
        }

        usort($rows, static fn (array $left, array $right): int => $right['count'] <=> $left['count']);

        return new HtmlString(view('filament.pages.sync.partials.product-channel-comparison', [
            'rows' => $rows,
            'withoutProposal' => count($productIds) - count($proposals),
        ])->render());
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array{name: string, values: array<string, string>}> by category of the platform
     */
    private function ruleConditions(array $productIds): array
    {
        $conditions = [];

        foreach ($this->proposalsFor($productIds) as $byKind) {
            foreach ($byKind as $kind => $proposal) {
                if ($proposal->masterCategoryId !== null) {
                    $conditions[$proposal->masterCategoryId]['name'] = (string) $proposal->masterCategoryName;
                    $conditions[$proposal->masterCategoryId]['values'][$kind] = $proposal->proposedLabel;
                }
            }
        }

        return $conditions;
    }

    /** @param  list<int>  $productIds */
    private function ruleConditionsHtml(array $productIds): HtmlString
    {
        $conditions = $this->ruleConditions($productIds);
        $workspaceId = $this->resolveSyncDataSetupLandingWorkspace()->id;
        $counts = $conditions === [] ? collect() : Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->whereIn('category_id', array_keys($conditions))
            ->whereIn('id', SyncConfigurationProductSelection::withoutWorkspaceScope()
                ->select('product_id')
                ->where('workspace_id', $workspaceId)
                ->where('sync_configuration_id', $this->configurationId))
            ->selectRaw('category_id, COUNT(*) as aggregate')
            ->groupBy('category_id')
            ->pluck('aggregate', 'category_id');

        return new HtmlString(collect($conditions)
            ->map(static fn (array $condition, int $categoryId): string => e(__('product_channels.workbench.problems.rule_condition', [
                'category' => $condition['name'],
                'value' => implode(', ', $condition['values']),
                'count' => (int) ($counts[$categoryId] ?? 0),
            ])))
            ->implode('<br>'));
    }
}
