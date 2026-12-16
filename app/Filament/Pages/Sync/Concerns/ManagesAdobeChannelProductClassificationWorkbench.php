<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Models\AdobeProductAttributeSet;
use App\Models\AdobeProductCategory;
use App\Models\ConnectorAccount;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Sync\AdobeProductClassificationMutationService;
use App\Services\Sync\AdobeProductClassificationReadService;
use App\Support\Sync\AdobeProductEffectiveClassification;
use App\Support\Sync\Exceptions\AdobeProductClassificationException;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

trait ManagesAdobeChannelProductClassificationWorkbench
{
    public const BULK_CLASSIFICATION_PRODUCT_LIMIT = 200;

    /** @var array<string, AdobeProductEffectiveClassification>|null */
    private ?array $pageClassificationsByProductId = null;

    /** @var array<string, string> */
    private array $pageCategoryBreadcrumbByExternalId = [];

    private bool $pageClassificationsLoaded = false;

    private bool $pageClassificationsLoading = false;

    protected function resetPageClassificationPresentation(): void
    {
        $this->pageClassificationsByProductId = null;
        $this->pageCategoryBreadcrumbByExternalId = [];
        $this->pageClassificationsLoaded = false;
        $this->pageClassificationsLoading = false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function classificationPresentationForProduct(string $productId): ?array
    {
        $this->ensurePageClassificationPresentationLoaded();
        $classification = $this->pageClassificationsByProductId[$productId] ?? null;

        if (! $classification instanceof AdobeProductEffectiveClassification) {
            return null;
        }

        $chips = collect($classification->externalCategoryIds)
            ->map(function (string $externalId): string {
                $label = $this->pageCategoryBreadcrumbByExternalId[$externalId] ?? null;

                return is_string($label) && $label !== '' ? $label : $externalId;
            })
            ->values()
            ->all();

        return [
            'category_chips' => $chips,
            'category_source_label' => $this->categorySourceLabel($classification),
            'category_unresolved' => in_array('category_unresolved', $classification->blockers, true),
            'attribute_set_name' => $classification->attributeSetName,
            'attribute_set_source_label' => $this->attributeSetSourceLabel($classification),
        ];
    }

    private function ensurePageClassificationPresentationLoaded(): void
    {
        if ($this->pageClassificationsLoaded || $this->pageClassificationsLoading) {
            return;
        }

        $this->pageClassificationsLoading = true;
        $this->pageClassificationsByProductId = [];
        $this->pageCategoryBreadcrumbByExternalId = [];

        try {
            $records = $this->getTableRecords();

            if ($records->isEmpty()) {
                return;
            }

            $workspace = $this->resolveSyncDataSetupLandingWorkspace();
            $account = ConnectorAccount::withoutWorkspaceScope()
                ->where('workspace_id', $workspace->id)
                ->where('id', $this->accountId)
                ->first();

            if (! $account instanceof ConnectorAccount) {
                return;
            }

            $productIds = $records->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            $this->pageClassificationsByProductId = app(AdobeProductClassificationReadService::class)
                ->resolveForProductIds($account, $productIds);

            $externalCategoryIds = collect($this->pageClassificationsByProductId)
                ->flatMap(static fn (AdobeProductEffectiveClassification $item): array => $item->externalCategoryIds)
                ->unique()
                ->values()
                ->all();

            if ($externalCategoryIds !== []) {
                $this->pageCategoryBreadcrumbByExternalId = AdobeProductCategory::withoutWorkspaceScope()
                    ->where('workspace_id', $workspace->id)
                    ->where('connector_account_id', $account->id)
                    ->whereIn('external_category_id', $externalCategoryIds)
                    ->get()
                    ->mapWithKeys(function (AdobeProductCategory $category): array {
                        $label = filled($category->breadcrumb)
                            ? (string) $category->breadcrumb
                            : (filled($category->name)
                                ? (string) $category->name
                                : (string) $category->external_category_id);

                        return [(string) $category->external_category_id => $label];
                    })
                    ->all();
            }
        } finally {
            $this->pageClassificationsLoading = false;
            $this->pageClassificationsLoaded = true;
        }
    }

    private function categorySourceLabel(AdobeProductEffectiveClassification $classification): ?string
    {
        if ($classification->externalCategoryIds === [] && in_array('category_unresolved', $classification->blockers, true)) {
            return __('product_channels.workbench.classification.category_source.unresolved');
        }

        return match ($classification->categorySource) {
            'category_mapping' => __('product_channels.workbench.classification.category_source.category_mapping'),
            'product_override' => __('product_channels.workbench.classification.category_source.product_override'),
            'observed_remote' => __('product_channels.workbench.classification.category_source.observed_remote'),
            default => null,
        };
    }

    private function attributeSetSourceLabel(AdobeProductEffectiveClassification $classification): ?string
    {
        if ($classification->providerAttributeSetId === null) {
            return null;
        }

        return match ($classification->attributeSetSource) {
            'product_override' => __('product_channels.workbench.classification.attribute_set_source.product_override'),
            'category_mapping_default' => __('product_channels.workbench.classification.attribute_set_source.category_mapping_default'),
            'product_type_default' => __('product_channels.workbench.classification.attribute_set_source.product_type_default'),
            'observed_remote' => __('product_channels.workbench.classification.attribute_set_source.observed_remote'),
            default => null,
        };
    }

    /** @return array<string, string> */
    protected function channelMagentoCategoryOptions(): array
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        return AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $this->accountId)
            ->whereNull('missing_since')
            ->where('is_active', true)
            ->where('level', '>=', 2)
            ->orderBy('breadcrumb')
            ->orderBy('external_category_id')
            ->get()
            ->mapWithKeys(function (AdobeProductCategory $category): array {
                $path = filled($category->breadcrumb)
                    ? (string) $category->breadcrumb
                    : (filled($category->name)
                        ? (string) $category->name
                        : (string) $category->external_category_id);

                return [(string) $category->external_category_id => $path];
            })
            ->all();
    }

    /** @return array<string, string> */
    protected function channelMagentoAttributeSetOptions(): array
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();

        return AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $this->accountId)
            ->whereNull('missing_since')
            ->orderBy('name')
            ->orderBy('provider_attribute_set_id')
            ->get()
            ->mapWithKeys(fn (AdobeProductAttributeSet $set): array => [
                (string) $set->id => (string) ($set->name ?: 'Attribute Set '.$set->provider_attribute_set_id),
            ])
            ->all();
    }

    /** @param  Collection<int, Product>  $records */
    private function bulkAssignMagentoCategories(Collection $records, array $data): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $externalCategoryIds = $this->normalizeExternalMagentoCategoryIds($data['external_category_ids'] ?? null);

        if ($externalCategoryIds === []) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.bulk.category_required'))
                ->send();

            return;
        }

        try {
            $this->assertMagentoCategoriesAvailable($account, $externalCategoryIds);
        } catch (AdobeProductClassificationException $exception) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.bulk.category_unavailable'))
                ->body($exception->getMessage())
                ->send();

            return;
        }

        $products = $this->normalizeBulkClassificationProducts($records, $workspace);
        $mutation = app(AdobeProductClassificationMutationService::class);
        $updated = 0;
        $skipped = 0;

        foreach ($products as $product) {
            try {
                $mutation->replaceProductCategoryOverrides(
                    $user,
                    $workspace,
                    $account,
                    $product,
                    $externalCategoryIds,
                );
                $updated++;
            } catch (AuthorizationException) {
                Notification::make()
                    ->warning()
                    ->title(__('product_channels.workbench.bulk.unauthorized'))
                    ->send();

                return;
            } catch (AdobeProductClassificationException) {
                $skipped++;

                continue;
            }
        }

        $this->afterBulkClassificationMutation($user, $updated, $skipped);
    }

    /** @param  Collection<int, Product>  $records */
    private function bulkAssignMagentoAttributeSet(Collection $records, array $data): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $attributeSetId = trim((string) ($data['adobe_product_attribute_set_id'] ?? ''));
        $attributeSet = AdobeProductAttributeSet::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->whereKey($attributeSetId)
            ->whereNull('missing_since')
            ->first();

        if (! $attributeSet instanceof AdobeProductAttributeSet) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.bulk.attribute_set_unavailable'))
                ->send();

            return;
        }

        $products = $this->normalizeBulkClassificationProducts($records, $workspace);
        $mutation = app(AdobeProductClassificationMutationService::class);
        $updated = 0;
        $skipped = 0;

        foreach ($products as $product) {
            $classification = app(AdobeProductClassificationReadService::class)->resolve($account, $product);

            if ($classification->hasTrustedRemoteSubject) {
                $skipped++;

                continue;
            }

            try {
                $mutation->setProductAttributeSetOverride(
                    $user,
                    $workspace,
                    $account,
                    $product,
                    $attributeSet,
                );
                $updated++;
            } catch (AuthorizationException) {
                Notification::make()
                    ->warning()
                    ->title(__('product_channels.workbench.bulk.unauthorized'))
                    ->send();

                return;
            } catch (AdobeProductClassificationException) {
                $skipped++;

                continue;
            }
        }

        $this->afterBulkClassificationMutation($user, $updated, $skipped);
    }

    /** @param  Collection<int, Product>  $records */
    private function bulkResetMagentoClassificationToRule(Collection $records): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('id', $this->accountId)
            ->firstOrFail();

        $products = $this->normalizeBulkClassificationProducts($records, $workspace);
        $mutation = app(AdobeProductClassificationMutationService::class);
        $updated = 0;
        $skipped = 0;

        foreach ($products as $product) {
            try {
                $mutation->resetProductCategoryOverrides($user, $workspace, $account, $product);

                $classification = app(AdobeProductClassificationReadService::class)->resolve($account, $product->fresh());

                if (! $classification->hasTrustedRemoteSubject) {
                    $mutation->resetProductAttributeSetOverride($user, $workspace, $account, $product);
                }

                $updated++;
            } catch (AuthorizationException) {
                Notification::make()
                    ->warning()
                    ->title(__('product_channels.workbench.bulk.unauthorized'))
                    ->send();

                return;
            } catch (AdobeProductClassificationException) {
                $skipped++;

                continue;
            }
        }

        $this->afterBulkClassificationMutation($user, $updated, $skipped);
    }

    /**
     * @param  Collection<int, Product>  $records
     * @return list<Product>
     */
    private function normalizeBulkClassificationProducts(Collection $records, Workspace $workspace): array
    {
        $products = $records
            ->unique('id')
            ->values()
            ->filter(fn (Product $product): bool => (string) $product->workspace_id === (string) $workspace->id)
            ->values();

        if ($products->count() > self::BULK_CLASSIFICATION_PRODUCT_LIMIT) {
            $this->notifyBulkClassificationLimit();
            $products = $products->take(self::BULK_CLASSIFICATION_PRODUCT_LIMIT);
        }

        return $products->all();
    }

    /** @param  list<string>  $externalCategoryIds */
    private function assertMagentoCategoriesAvailable(ConnectorAccount $account, array $externalCategoryIds): void
    {
        $workspace = $this->resolveSyncDataSetupLandingWorkspace();
        $normalized = array_values(array_unique(array_map(
            static fn (string $id): string => trim($id),
            $externalCategoryIds,
        )));
        sort($normalized, SORT_STRING);

        $available = AdobeProductCategory::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('connector_account_id', $account->id)
            ->whereIn('external_category_id', $normalized)
            ->whereNull('missing_since')
            ->where('is_active', true)
            ->where('level', '>=', 2)
            ->orderBy('external_category_id')
            ->pluck('external_category_id')
            ->map(static fn ($value): string => (string) $value)
            ->all();

        sort($available, SORT_STRING);

        if ($available !== $normalized) {
            throw AdobeProductClassificationException::categoryUnavailable();
        }
    }

    private function notifyBulkClassificationLimit(): void
    {
        Notification::make()
            ->warning()
            ->title(__('product_channels.workbench.bulk.selection_limit', [
                'max' => self::BULK_CLASSIFICATION_PRODUCT_LIMIT,
            ]))
            ->send();
    }

    /**
     * @return list<string>
     */
    private function normalizeExternalMagentoCategoryIds(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $normalized = [];

        foreach ($raw as $id) {
            if (! is_scalar($id)) {
                continue;
            }

            $stringId = trim((string) $id);

            if ($stringId !== '') {
                $normalized[] = $stringId;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function afterBulkClassificationMutation(User $user, int $updated, int $skipped = 0): void
    {
        if ($updated === 0 && $skipped === 0) {
            Notification::make()
                ->warning()
                ->title(__('product_channels.workbench.bulk.no_eligible_products'))
                ->send();

            return;
        }

        if ($updated > 0) {
            $this->resetPageClassificationPresentation();
            $this->resetPageWorklistPresentation();
            $this->refreshChannelState($user);
        }

        $notification = Notification::make()->success();

        if ($updated > 0) {
            $notification->title(__('product_channels.workbench.bulk.updated_products', ['count' => $updated]));
        }

        if ($skipped > 0) {
            $skippedMessage = __('product_channels.workbench.bulk.skipped_products', ['count' => $skipped]);

            if ($updated > 0) {
                $notification->body($skippedMessage);
            } else {
                $notification->title($skippedMessage)->warning();
            }
        }

        $notification->send();

        if ($updated > 0) {
            $this->deselectAllTableRecords();
        }
    }
}
