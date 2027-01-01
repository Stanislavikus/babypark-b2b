<?php

namespace App\Services\Sync;

use App\Enums\ProductChannelProblemKind;
use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewOutcome;
use App\Enums\SyncPreviewRemediationArea;
use App\Models\AdobeProductCategory;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\SyncConfiguration;
use App\Models\SyncConfigurationProductSelection;
use App\Models\SyncRun;
use App\Models\SyncRunItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\ProductListDataStateService;
use App\Support\Catalog\ProductListDataStateSummary;
use App\Support\Sync\AdobeProductEffectiveClassification;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingPresenter;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingReferenceResolver;
use App\Support\Sync\Preview\Presentation\SyncPreviewPresentationContext;
use App\Support\Sync\ProductChannel\ProductChannelProblemCollector;
use App\Support\Sync\ProductChannel\ProductChannelProblemDetail;
use App\Support\Sync\ProductChannel\ProductChannelProblemIndex;
use Illuminate\Support\Collection;

/**
 * Everything that is wrong with the products of a channel, gathered from the services that own the facts:
 * the last check (SyncRunItem), the category and set of the channel, and the data state of the product.
 * It stores nothing and checks nothing itself (ADR-040, ADR-042).
 */
final class ProductChannelProblemReadService
{
    private const int CHUNK = 500;

    /** Answered by the current category and set of the product, so the answer of the last check is not repeated. */
    private const array CLASSIFICATION_CODES = [
        SyncPreviewFindingCode::MissingCategoryMapping,
        SyncPreviewFindingCode::InvalidCategoryMapping,
        SyncPreviewFindingCode::AttributeSetUnconfigured,
        SyncPreviewFindingCode::AttributeSetInvalid,
    ];

    /** Said for information, the product goes to the channel anyway. */
    private const array ADVICE_CODES = [
        SyncPreviewFindingCode::PriceOwnedBySource,
        SyncPreviewFindingCode::MalformedImageCollection,
        SyncPreviewFindingCode::MalformedImageDeclaration,
    ];

    public function __construct(
        private readonly ProductListDataStateService $dataStateService,
        private readonly ProductChannelProposalReadService $proposalReadService,
        private readonly SyncPreviewPresentationContextLoader $contextLoader,
        private readonly SyncPreviewFindingPresenter $findingPresenter,
        private readonly SyncPreviewFindingReferenceResolver $referenceResolver,
        private readonly SyncPreviewWorklistQuery $worklistQuery,
    ) {}

    /**
     * @param  ?list<int>  $productIds  null = every product of the channel
     */
    public function index(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        string $configurationId,
        ?string $runId,
        ?array $productIds = null,
    ): ProductChannelProblemIndex {
        $channelIds = $this->channelProductIds($workspace, $configurationId, $productIds);

        if ($channelIds === []) {
            return new ProductChannelProblemIndex;
        }

        $available = $this->proposalReadService->availableCategories($account);
        $structureIsKnown = $available->isNotEmpty() || AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->exists();
        $run = $this->completedRun($workspace, $runId);
        $collector = new ProductChannelProblemCollector;
        $states = [];
        $needsCategory = [];
        $needsSet = [];
        $unclassified = collect();
        $classifications = [];
        $solvedSinceCheck = [];
        $findingsByProduct = [];

        foreach (array_chunk($channelIds, self::CHUNK) as $chunk) {
            $products = Product::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereIntegerInRaw('id', $chunk)
                ->orderBy('id')
                ->get();
            $chunkStates = $this->dataStateService->summarizeForProducts($products, app()->getLocale());
            // Resolved at call time: final service, tests substitute it through the container (ManageAdobeProductsChannelClassificationTest).
            $chunkClassifications = app(AdobeProductClassificationReadService::class)->resolveForProductIds($account, $chunk);
            $classifications += $chunkClassifications;
            $items = $this->runItems($workspace, $run, $chunk);

            foreach ($products as $product) {
                $productId = (int) $product->id;
                $classification = $chunkClassifications[(string) $productId] ?? null;
                $states[$productId] = $chunkStates[$productId];

                [$categoryProblem, $setProblem] = $this->classificationProblems($classification, $available, $structureIsKnown);

                if ($categoryProblem !== null) {
                    $needsCategory[$productId] = true;
                    $collector->add($productId, 'category:'.$categoryProblem, ProductChannelProblemKind::Category, __('product_channels.workbench.problems.titles.category_'.$categoryProblem), true);
                }

                if ($setProblem !== null) {
                    $needsSet[$productId] = $setProblem === 'missing';
                    $collector->add($productId, 'set:'.$setProblem, ProductChannelProblemKind::AttributeSet, __('product_channels.workbench.problems.titles.set_'.$setProblem), true);
                }

                if ($categoryProblem !== null || $setProblem !== null) {
                    $unclassified->push($product);
                }

                $this->addDataProblems($collector, $productId, $chunkStates[$productId]);

                $item = $items->get($productId);
                $findings = array_values(array_filter($item?->findings ?? [], 'is_array'));

                foreach ($findings as $finding) {
                    $code = SyncPreviewFindingCode::tryFrom((string) ($finding['code'] ?? ''));

                    if (in_array($code, self::CLASSIFICATION_CODES, true)) {
                        $isCategory = in_array($code, [SyncPreviewFindingCode::MissingCategoryMapping, SyncPreviewFindingCode::InvalidCategoryMapping], true);

                        if ($isCategory ? $categoryProblem === null : $setProblem === null) {
                            $solvedSinceCheck[$productId] = true;
                        }

                        continue;
                    }

                    $findingsByProduct[] = [$item, $code, $finding];
                }
            }
        }

        $this->addFindings($collector, $actor, $workspace, $account, $configurationId, $run, $findingsByProduct);

        $proposals = $this->proposalReadService->propose(
            $account,
            $unclassified,
            $classifications,
            $needsCategory,
            array_filter($needsSet),
            $available,
        );

        $groups = $collector->groups($proposals);

        foreach ($groups as $group) {
            if ($group->kind === ProductChannelProblemKind::Characteristic && $group->isBlocking) {
                foreach ($group->productIds as $productId) {
                    $states[$productId] = $states[$productId]->withRequiredDataMissing();
                }
            }
        }

        return new ProductChannelProblemIndex(
            groups: $groups,
            keysByProductId: $collector->keysByProductId(),
            proposals: $proposals,
            dataStates: $states,
            classifications: $classifications,
            awaitingCheckProductIds: array_keys($solvedSinceCheck),
        );
    }

    /**
     * @param  ?list<int>  $productIds
     * @return list<int>
     */
    private function channelProductIds(Workspace $workspace, string $configurationId, ?array $productIds): array
    {
        return SyncConfigurationProductSelection::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_configuration_id', $configurationId)
            ->when($productIds !== null, fn ($query) => $query->whereIntegerInRaw('product_id', $productIds))
            ->orderBy('product_id')
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    private function completedRun(Workspace $workspace, ?string $runId): ?SyncRun
    {
        $run = $runId === null ? null : SyncRun::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $runId)
            ->first();

        return $run !== null && $this->worklistQuery->isWorklistRenderable($run) ? $run : null;
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, SyncRunItem>
     */
    private function runItems(Workspace $workspace, ?SyncRun $run, array $productIds): Collection
    {
        return $run === null ? collect() : SyncRunItem::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('sync_run_id', $run->id)
            ->whereIntegerInRaw('product_id', $productIds)
            ->get()
            ->keyBy(static fn (SyncRunItem $item): int => (int) $item->product_id);
    }

    /**
     * @param  Collection<string, mixed>  $available
     * @param  bool  $structureIsKnown  before the first reading of the store nothing can be called unavailable
     * @return array{0: ?string, 1: ?string}
     */
    private function classificationProblems(?AdobeProductEffectiveClassification $classification, Collection $available, bool $structureIsKnown): array
    {
        if ($classification === null) {
            return ['missing', 'missing'];
        }

        $category = match (true) {
            $classification->externalCategoryIds === [] => 'missing',
            $structureIsKnown && ! $available->hasAny($classification->externalCategoryIds) => 'unavailable',
            default => null,
        };

        $set = match (true) {
            $classification->adobeProductAttributeSetId !== null => null,
            in_array('attribute_set_unresolved', $classification->blockers, true) => 'missing',
            default => 'unavailable',
        };

        return [$category, $set];
    }

    private function addDataProblems(ProductChannelProblemCollector $collector, int $productId, ProductListDataStateSummary $state): void
    {
        foreach ($state->missingAttributes as $label) {
            $this->addCharacteristic($collector, $productId, $label);
        }

        foreach ([
            'Назва' => ['name', ProductChannelProblemKind::Content, true],
            'Медіа' => ['photo', ProductChannelProblemKind::Photo, false],
            'Опис' => ['description', ProductChannelProblemKind::Content, false],
            'Бренд' => ['brand', ProductChannelProblemKind::Content, false],
        ] as $check => [$key, $kind, $isBlocking]) {
            if (in_array($check, $state->missing, true)) {
                $collector->add($productId, 'data:'.$key, $kind, __('product_channels.workbench.problems.titles.'.$key), $isBlocking);
            }
        }
    }

    /** One problem for all empty fields: a shop has hundreds of them, one product may miss twenty. */
    private function addCharacteristic(ProductChannelProblemCollector $collector, int $productId, string $label): void
    {
        $this->addDetailed($collector, $productId, ProductChannelProblemKind::Characteristic, true, new ProductChannelProblemDetail(trim($label)));
    }

    private function addDetailed(
        ProductChannelProblemCollector $collector,
        int $productId,
        ProductChannelProblemKind $kind,
        bool $isBlocking,
        ProductChannelProblemDetail $detail,
    ): void {
        $level = $isBlocking ? 'blocking' : 'advice';

        $collector->add($productId, $kind->value.':'.$level, $kind, __('product_channels.workbench.problems.kinds.'.$kind->value.'.'.$level), $isBlocking, $detail);
    }

    /**
     * @param  list<array{0: SyncRunItem, 1: ?SyncPreviewFindingCode, 2: array<string, mixed>}>  $entries
     */
    private function addFindings(
        ProductChannelProblemCollector $collector,
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        string $configurationId,
        ?SyncRun $run,
        array $entries,
    ): void {
        if ($run === null || $entries === []) {
            return;
        }

        $context = null;
        $details = [];

        foreach ($entries as [$item, $code, $finding]) {
            $productId = (int) $item->product_id;

            if ($code === SyncPreviewFindingCode::MissingName) {
                $collector->add($productId, 'data:name', ProductChannelProblemKind::Content, __('product_channels.workbench.problems.titles.name'), true);

                continue;
            }

            $labels = $finding['context']['attribute_labels'] ?? null;

            if ($code === SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing && is_string($labels) && $labels !== '') {
                foreach (explode(', ', $labels) as $label) {
                    $this->addCharacteristic($collector, $productId, $label);
                }

                continue;
            }

            $isBlocking = $item->previewOutcome() === SyncPreviewOutcome::Blocked && ! in_array($code, self::ADVICE_CODES, true);
            $identity = $this->findingIdentity($code, $finding);

            if (isset($details[$identity])) {
                $this->addDetailed($collector, $productId, $this->findingKind($code), $isBlocking, $details[$identity]);

                continue;
            }

            $context ??= $this->presentationContext($actor, $workspace, $account, $configurationId, $run, $entries);
            $presentation = $this->findingPresenter->present($finding, $context, (string) $productId);
            // A link to one product solves nothing for the others, a link to a setting does.
            $destination = collect($presentation->destinations)->first(
                static fn ($destination): bool => $destination->actionUrl !== null
                    && $destination->actionLabel !== null
                    && ! in_array($destination->area, [SyncPreviewRemediationArea::ProductData, SyncPreviewRemediationArea::VariantData], true),
            );

            $isEmptyField = in_array($code, [SyncPreviewFindingCode::MissingMappedProductValue, SyncPreviewFindingCode::MissingMappedVariantValue], true)
                && filled($presentation->fieldContext);
            $details[$identity] = new ProductChannelProblemDetail(
                $isEmptyField
                    ? trim((string) $presentation->fieldContext)
                    : trim($presentation->summary.(filled($presentation->fieldContext) ? ' · '.$presentation->fieldContext : '')),
                $destination?->actionLabel,
                $destination?->actionUrl,
            );
            $this->addDetailed($collector, $productId, $this->findingKind($code), $isBlocking, $details[$identity]);
        }
    }

    /**
     * @param  list<array{0: SyncRunItem, 1: ?SyncPreviewFindingCode, 2: array<string, mixed>}>  $entries
     */
    private function presentationContext(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        string $configurationId,
        SyncRun $run,
        array $entries,
    ): SyncPreviewPresentationContext {
        return $this->contextLoader->loadForRun(
            $actor,
            $workspace,
            (string) $account->id,
            SyncConfiguration::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('id', $configurationId)
                ->first(),
            $run,
            collect($entries)->pluck(0)->unique('id')->values(),
        );
    }

    /**
     * The same cause in different products has the same identity: a field, a value of a field, never a product or a variant.
     *
     * @param  array<string, mixed>  $finding
     */
    private function findingIdentity(?SyncPreviewFindingCode $code, array $finding): string
    {
        $reference = $this->referenceResolver->resolve($finding);

        return substr(sha1(json_encode([
            $code?->value,
            $reference->fieldBindingId,
            $reference->internalOptionKey,
            $reference->externalFieldKey,
            $reference->externalOptionValue,
            $code === SyncPreviewFindingCode::MissingRequiredFieldMapping ? ($finding['subject'] ?? null) : null,
            $finding['context']['attribute_labels'] ?? null,
        ], JSON_THROW_ON_ERROR)), 0, 12);
    }

    private function findingKind(?SyncPreviewFindingCode $code): ProductChannelProblemKind
    {
        return match ($code) {
            SyncPreviewFindingCode::MissingMappedProductValue,
            SyncPreviewFindingCode::MissingMappedVariantValue,
            SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing => ProductChannelProblemKind::Characteristic,
            SyncPreviewFindingCode::MalformedImageCollection,
            SyncPreviewFindingCode::MalformedImageDeclaration => ProductChannelProblemKind::Photo,
            SyncPreviewFindingCode::AdobeCreateAttributeSetUnavailable => ProductChannelProblemKind::AttributeSet,
            SyncPreviewFindingCode::MissingRequiredFieldMapping,
            SyncPreviewFindingCode::MissingOptionMapping,
            SyncPreviewFindingCode::AdobeCreateAttributeOptionInvalid,
            SyncPreviewFindingCode::ExternalOptionMissingOrStale,
            SyncPreviewFindingCode::EffectiveMappingExternalKeyConflict,
            SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet,
            SyncPreviewFindingCode::RoutingFieldMappingNotSupported,
            SyncPreviewFindingCode::InvalidConfigurableAttribute,
            SyncPreviewFindingCode::MeasureUnitMismatch,
            SyncPreviewFindingCode::MeasureUnitUnknown,
            SyncPreviewFindingCode::ShippingWeightMappedTwice,
            SyncPreviewFindingCode::NoConfigurableDimension => ProductChannelProblemKind::Mapping,
            default => ProductChannelProblemKind::Other,
        };
    }
}
