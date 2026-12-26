<?php

namespace App\Services\Sync;

use App\Enums\ChannelCorrectionKind;
use App\Enums\ProductChannelProblemKind;
use App\Models\AdobeProductAttributeSet;
use App\Models\ChannelCorrection;
use App\Models\ChannelProposalRejection;
use App\Models\ConnectorAccount;
use App\Models\ConnectorCategoryMapping;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Sync\Exceptions\AdobeProductClassificationException;
use App\Support\Sync\ProductChannel\ProductChannelProposal;

/**
 * Writes what a person accepted, through the services that own the category and the set of a channel.
 * As a decision about the products it becomes their exception; as a rule it becomes the mapping of the category.
 */
final class ProductChannelProposalAcceptanceService
{
    public function __construct(
        private readonly AdobeProductClassificationMutationService $classificationMutationService,
        private readonly ConnectorCategoryMappingMutationService $categoryMappingMutationService,
        private readonly ChannelCorrectionHistoryService $history,
    ) {}

    /**
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals  by product and kind
     * @return array{accepted: int, skipped: int, problems: int, correction: ?ChannelCorrection}
     */
    public function accept(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        array $proposals,
        bool $asRule = false,
        ChannelCorrectionKind $kind = ChannelCorrectionKind::Confirmed,
    ): array {
        $correction = $this->history->begin($actor, $workspace, $account, $kind);

        if ($asRule) {
            $this->history->track($correction, [], $this->categoriesOfRules($proposals), fn () => $this->saveRules($actor, $workspace, $account, $proposals));
        }

        $accepted = 0;
        $problems = 0;
        $skipped = 0;
        $sets = $this->attributeSets($workspace, $account, $proposals);

        foreach (array_chunk($proposals, 500, true) as $chunk) {
            $products = Product::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->whereIntegerInRaw('id', array_keys($chunk))
                ->get()
                ->keyBy('id');

            $this->history->track($correction, array_keys($chunk), [], function () use ($actor, $workspace, $account, $chunk, $products, $asRule, $sets, &$accepted, &$skipped, &$problems): void {
                foreach ($chunk as $productId => $byKind) {
                    $product = $products->get($productId);

                    if (! $product instanceof Product) {
                        $skipped++;

                        continue;
                    }

                    try {
                        foreach ($byKind as $proposal) {
                            // An exception of the product would hide the rule, so the rule takes its place.
                            $followsRule = $asRule && $proposal->masterCategoryId !== null;
                            $this->write($actor, $workspace, $account, $product, $proposal, $followsRule, $sets);
                            $problems++;
                        }

                        $accepted++;
                    } catch (AdobeProductClassificationException) {
                        $skipped++;
                    }
                }
            }, $this->reasons($chunk));
        }

        return [
            'accepted' => $accepted,
            'skipped' => $skipped,
            'problems' => $problems,
            'correction' => $this->history->finish($correction, $accepted, $problems),
        ];
    }

    /**
     * The rejected values are not proposed for these products again.
     *
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals  by product and kind
     */
    public function reject(User $actor, Workspace $workspace, ConnectorAccount $account, array $proposals): ?ChannelCorrection
    {
        $correction = $this->history->begin($actor, $workspace, $account, ChannelCorrectionKind::Rejected);
        $count = 0;

        foreach (array_chunk($proposals, 500, true) as $chunk) {
            $this->history->track($correction, array_keys($chunk), [], function () use ($workspace, $account, $chunk, &$count): void {
                foreach ($chunk as $productId => $byKind) {
                    foreach ($byKind as $kind => $proposal) {
                        ChannelProposalRejection::withoutWorkspaceScope()->firstOrCreate([
                            'workspace_id' => $workspace->id,
                            'connector_account_id' => $account->id,
                            'product_id' => $productId,
                            'field' => $kind,
                            'proposed_value' => $proposal->proposedValue,
                        ]);
                        $count++;
                    }
                }
            });
        }

        return $this->history->finish($correction, count($proposals), $count);
    }

    /**
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals
     * @return array<int, array<string, string>>
     */
    private function reasons(array $proposals): array
    {
        return array_map(
            static fn (array $byKind): array => array_map(static fn (ProductChannelProposal $proposal): string => $proposal->reason, $byKind),
            $proposals,
        );
    }

    /**
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals
     * @return list<int>
     */
    private function categoriesOfRules(array $proposals): array
    {
        $ids = [];

        foreach ($proposals as $byKind) {
            foreach ($byKind as $proposal) {
                if ($proposal->masterCategoryId !== null) {
                    $ids[$proposal->masterCategoryId] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /** @param  array<string, AdobeProductAttributeSet>  $sets */
    private function write(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        Product $product,
        ProductChannelProposal $proposal,
        bool $followsRule,
        array $sets,
    ): void {
        if ($proposal->kind === ProductChannelProblemKind::Category) {
            $followsRule
                ? $this->classificationMutationService->resetProductCategoryOverrides($actor, $workspace, $account, $product)
                : $this->classificationMutationService->replaceProductCategoryOverrides($actor, $workspace, $account, $product, [$proposal->proposedValue]);

            return;
        }

        if ($followsRule) {
            $this->classificationMutationService->resetProductAttributeSetOverride($actor, $workspace, $account, $product);

            return;
        }

        $set = $sets[$proposal->proposedValue] ?? throw AdobeProductClassificationException::attributeSetUnavailable();
        $this->classificationMutationService->setProductAttributeSetOverride($actor, $workspace, $account, $product, $set);
    }

    /**
     * One mapping per category of the platform. What the mapping already says about the other value is kept while it exists in the channel.
     *
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals
     */
    private function saveRules(User $actor, Workspace $workspace, ConnectorAccount $account, array $proposals): void
    {
        $rules = [];

        foreach ($proposals as $byKind) {
            foreach ($byKind as $kind => $proposal) {
                if ($proposal->masterCategoryId !== null) {
                    $rules[$proposal->masterCategoryId][$kind] = $proposal->proposedValue;
                }
            }
        }

        $existing = ConnectorCategoryMapping::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->whereIn('category_id', array_keys($rules))
            ->get()
            ->keyBy('category_id');
        $usableSetIds = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->whereNull('missing_since')
            ->pluck('id')
            ->all();
        $rows = [];

        foreach ($rules as $masterCategoryId => $values) {
            $mapping = $existing->get($masterCategoryId);
            $externalCategoryId = $values[ProductChannelProblemKind::Category->value] ?? $mapping?->external_category_id;

            if ($externalCategoryId === null) {
                continue;
            }

            $setId = $values[ProductChannelProblemKind::AttributeSet->value] ?? $mapping?->adobe_product_attribute_set_id;

            $rows[] = [
                'category_id' => $masterCategoryId,
                'external_category_id' => (string) $externalCategoryId,
                'adobe_product_attribute_set_id' => in_array($setId, $usableSetIds, true) ? $setId : null,
            ];
        }

        $this->categoryMappingMutationService->saveMany($actor, $workspace, $account, $rows);
    }

    /**
     * @param  array<int, array<string, ProductChannelProposal>>  $proposals
     * @return array<string, AdobeProductAttributeSet>
     */
    private function attributeSets(Workspace $workspace, ConnectorAccount $account, array $proposals): array
    {
        $ids = [];

        foreach ($proposals as $byKind) {
            $proposal = $byKind[ProductChannelProblemKind::AttributeSet->value] ?? null;

            if ($proposal !== null) {
                $ids[$proposal->proposedValue] = true;
            }
        }

        return $ids === [] ? [] : AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->whereIn('id', array_keys($ids))
            ->get()
            ->keyBy(static fn (AdobeProductAttributeSet $set): string => (string) $set->id)
            ->all();
    }
}
