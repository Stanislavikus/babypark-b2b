<?php

namespace App\Services\Sync;

use App\Enums\ProductLifecycleStatus;
use App\Models\AdobeProductAttributeLineage;
use App\Models\AdobeProductAttributeOptionLineage;
use App\Models\Brand;
use App\Models\ChannelOptionCreation;
use App\Models\ConnectorAccount;
use App\Models\FieldMapping;
use App\Models\FieldOptionMapping;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Connectors\AdobePaaS\AdobeFieldOptionMappingOptionContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\Command\AdobeAttributeOptionClient;
use App\Support\Connectors\ConnectorAccountOperationLock;
use App\Support\Sync\Exceptions\FieldOptionMappingConflictException;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Explicit merchant action: adds Brands that a Magento list does not have yet and maps them.
 * It only adds options. Transfers never call it, and existing options are never renamed or deleted.
 */
final class AdobeBrandOptionCreationService
{
    public const int MAX_BRANDS = 25;

    /** Magento may still finish a request after we stopped waiting, so the same value is not sent again meanwhile. */
    public const int UNRESOLVED_MINUTES = 15;

    public function __construct(
        private readonly AdobeProductRemoteDeleteAuthorizationService $remoteAuthorization,
        private readonly WorkspaceAuthorization $workspaceAuthorization,
        private readonly FieldDefinitionOptionCatalog $optionCatalog,
        private readonly FieldOptionMappingEligibilityResolver $eligibilityResolver,
        private readonly FieldOptionMappingMutationService $mappingService,
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeAttributeOptionClient $optionClient,
        private readonly AdobeFieldOptionMappingOptionContext $optionContext,
    ) {}

    public function canCreate(User $actor, Workspace $workspace, ConnectorAccount $account, FieldMapping $mapping): bool
    {
        $mapping->loadMissing('fieldBinding.fieldDefinition');

        return $account->workspace_id === $workspace->id
            && $account->connectorDefinition?->code === 'adobe_commerce'
            && $mapping->fieldBinding !== null
            && $this->optionCatalog->isBrandBinding($mapping->fieldBinding)
            && $this->workspaceAuthorization->allows($actor, $workspace, WorkspacePermissions::MANAGE_SYNC_MAPPINGS)
            && $this->remoteAuthorization->canExecute($actor, $workspace, $account->id);
    }

    /**
     * Active Brands without a mapping and without an equal name among the known channel labels.
     *
     * @param  list<string>  $channelLabels
     * @return array<string, array{name: string, products: int}> keyed by Brand id, used Brands first
     */
    public function missingBrands(FieldMapping $mapping, array $channelLabels): array
    {
        $known = array_fill_keys(array_map($this->normalize(...), $channelLabels), true);
        $mapped = FieldOptionMapping::withoutWorkspaceScope()
            ->where('field_mapping_id', $mapping->id)
            ->pluck('internal_option_key')
            ->all();
        $products = Product::withoutWorkspaceScope()
            ->where('workspace_id', $mapping->workspace_id)
            // Drafts are sent to the channel too, only archived products are not.
            ->where('lifecycle_status', '!=', ProductLifecycleStatus::Archived->value)
            ->whereNotNull('brand_id')
            ->selectRaw('brand_id, count(*) as aggregate')
            ->groupBy('brand_id')
            ->pluck('aggregate', 'brand_id');

        return Brand::withoutWorkspaceScope()
            ->where('workspace_id', $mapping->workspace_id)
            ->where('is_active', true)
            ->whereNotIn('id', $mapped)
            ->orderBy('name')
            ->get()
            ->reject(fn (Brand $brand): bool => isset($known[$this->normalize($brand->name)]))
            ->mapWithKeys(static fn (Brand $brand): array => [(string) $brand->id => [
                'name' => $brand->name,
                'products' => (int) ($products[$brand->id] ?? 0),
            ]])
            ->sortByDesc('products')
            ->all();
    }

    /** @param  list<string>  $brandIds */
    public function create(
        User $actor,
        Workspace $workspace,
        ConnectorAccount $account,
        FieldMapping $mapping,
        array $brandIds,
    ): AdobeBrandOptionCreationResult {
        $mapping->loadMissing('syncConfiguration');

        if (! $this->canCreate($actor, $workspace, $account, $mapping)
            || $mapping->workspace_id !== $workspace->id
            || $mapping->syncConfiguration?->connector_account_id !== $account->id
            || ! $this->eligibilityResolver->isEligibleMapping($mapping)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $brandIds = array_values(array_unique($brandIds));

        if (count($brandIds) > self::MAX_BRANDS) {
            throw new InvalidArgumentException('Too many brands for one request.');
        }

        $brands = Brand::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('is_active', true)
            ->whereIn('id', $brandIds)
            ->orderBy('name')
            ->get();

        try {
            [$created, $found, $refused] = Cache::lock(
                ConnectorAccountOperationLock::cacheKey($account->id),
                max(180, (int) config('sync_runtime.live_job_timeout_seconds')
                    + (int) config('sync_runtime.max_inflight_external_request_seconds')),
            )->block(5, fn (): array => $this->createLocked($actor, $account, (string) $mapping->external_field_key, $brands));
        } catch (LockTimeoutException) {
            return new AdobeBrandOptionCreationResult([], [], $brands->mapWithKeys(
                static fn (Brand $brand): array => [$brand->name => 'account_busy'],
            )->all(), 0);
        }

        $names = $brands->pluck('name', 'id');

        return new AdobeBrandOptionCreationResult(
            created: array_values(array_map(static fn (string $id): string => $names[$id], array_keys($created))),
            found: array_values(array_map(static fn (string $id): string => $names[$id], array_keys($found))),
            refused: $refused,
            mapped: $this->map($account, $mapping, $created + $found),
        );
    }

    /**
     * @param  Collection<int, Brand>  $brands
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}
     */
    private function createLocked(User $actor, ConnectorAccount $account, string $fieldKey, Collection $brands): array
    {
        $context = $this->contextFactory->create($account->workspace_id, $account->id);
        $adminLabels = $this->optionClient->adminLabels($context, $fieldKey);
        $storeLabels = $this->optionClient->storeLabels($context, $fieldKey);
        $created = $found = $refused = [];

        if ($adminLabels === null || $storeLabels === null) {
            return [[], [], $brands->mapWithKeys(
                static fn (Brand $brand): array => [$brand->name => 'magento_unavailable'],
            )->all()];
        }

        /** @var array<string, ChannelOptionCreation> $sent */
        $sent = [];
        $sentNames = [];
        $stopped = false;
        $unresolved = $this->unresolvedAttempts($account, $fieldKey);

        foreach ($brands as $brand) {
            $matches = $this->matches($brand->name, $adminLabels, $storeLabels);

            if (count($matches) > 1) {
                $refused[$brand->name] = 'several_equal_options';

                continue;
            }

            if ($matches !== []) {
                $found[(string) $brand->id] = $matches[0];
                $this->journal($actor, $account, $fieldKey, $brand, ChannelOptionCreation::FOUND, $matches[0]);
                $unresolved->get($this->normalize($brand->name))?->each->update([
                    'status' => ChannelOptionCreation::CREATED,
                    'reason' => null,
                    'external_option_value' => $matches[0],
                ]);

                continue;
            }

            if (isset($sentNames[$this->normalize($brand->name)])) {
                $refused[$brand->name] = 'several_equal_brands';

                continue;
            }

            $attempts = $unresolved->get($this->normalize($brand->name));

            if ($attempts?->contains(static fn (ChannelOptionCreation $attempt): bool => $attempt->created_at
                ->gt(now()->subMinutes(self::UNRESOLVED_MINUTES)))) {
                $refused[$brand->name] = 'result_unknown';

                continue;
            }

            if ($stopped) {
                $refused[$brand->name] = 'magento_unavailable';

                continue;
            }

            // Magento had enough time and still does not show the value.
            $attempts?->each->update(['status' => ChannelOptionCreation::FAILED]);

            // Recorded before the request, so an interrupted write is never invisible.
            $entry = $this->journal($actor, $account, $fieldKey, $brand, ChannelOptionCreation::SENT);
            $entry->http_status = $this->optionClient->create($context, $fieldKey, $brand->name);
            $entry->save();
            $sent[(string) $brand->id] = $entry;
            $sentNames[$this->normalize($brand->name)] = true;

            // No answer, no access or a server error: do not keep writing.
            $stopped = $entry->http_status === null
                || in_array($entry->http_status, [401, 403, 429], true)
                || $entry->http_status >= 500;
        }

        if ($sent !== []) {
            // Only what Magento shows afterwards counts, whatever the write answered.
            $adminLabels = $this->optionClient->adminLabels($context, $fieldKey);

            foreach ($sent as $brandId => $entry) {
                $matches = $adminLabels === null ? [] : $this->matches($entry->label, $adminLabels);

                if (count($matches) === 1) {
                    $created[$brandId] = $matches[0];
                    $entry->update(['status' => ChannelOptionCreation::CREATED, 'external_option_value' => $matches[0]]);

                    continue;
                }

                $reason = match (true) {
                    $adminLabels === null => 'result_unknown',
                    $matches !== [] => 'several_equal_options',
                    in_array($entry->http_status, [401, 403], true) => 'magento_no_access',
                    $entry->http_status === null, $entry->http_status >= 500 => 'result_unknown',
                    $entry->http_status === 429 => 'magento_unavailable',
                    default => 'magento_rejected',
                };
                $refused[$entry->label] = $reason;
                $entry->update([
                    'status' => $reason === 'result_unknown' ? ChannelOptionCreation::SENT : ChannelOptionCreation::FAILED,
                    'reason' => $reason,
                ]);
            }
        }

        $this->rememberOptions($account, $fieldKey, $brands, $created + $found);
        $this->optionContext->invalidateCachedCatalogsForAccount($account->workspace_id, $account->id);

        return [$created, $found, $refused];
    }

    /** @return Collection<string, Collection<int, ChannelOptionCreation>> attempts without a known result, by name */
    private function unresolvedAttempts(ConnectorAccount $account, string $fieldKey): Collection
    {
        return ChannelOptionCreation::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('external_field_key', $fieldKey)
            ->where('status', ChannelOptionCreation::SENT)
            ->get()
            ->groupBy(fn (ChannelOptionCreation $attempt): string => $this->normalize($attempt->label));
    }

    /**
     * @param  array<array-key, string>  ...$labelSets
     * @return list<string> ids of the options with this name
     */
    private function matches(string $name, array ...$labelSets): array
    {
        $ids = [];

        foreach ($labelSets as $labels) {
            foreach ($labels as $id => $label) {
                if ($this->normalize($label) === $this->normalize($name)) {
                    $ids[(string) $id] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    /**
     * Options read back from Magento are known to checks and transfers at once, without a structure refresh.
     *
     * @param  Collection<int, Brand>  $brands
     * @param  array<string, string>  $options  Brand id => option id
     */
    private function rememberOptions(ConnectorAccount $account, string $fieldKey, Collection $brands, array $options): void
    {
        $lineages = AdobeProductAttributeLineage::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->where('connector_account_id', $account->id)
            ->where('last_external_field_key', $fieldKey)
            ->whereNull('missing_since')
            ->get();
        $names = $brands->pluck('name', 'id');

        foreach ($lineages as $lineage) {
            foreach ($options as $brandId => $optionId) {
                $option = AdobeProductAttributeOptionLineage::withoutWorkspaceScope()->firstOrNew([
                    'workspace_id' => $account->workspace_id,
                    'connector_account_id' => $account->id,
                    'connector_schema_source_id' => $lineage->connector_schema_source_id,
                    'adobe_product_attribute_lineage_id' => $lineage->id,
                    'provider_option_id' => $optionId,
                ]);

                if (! $option->exists) {
                    $option->fill([
                        'default_label' => $names[$brandId],
                        'labels_by_store' => [(string) $account->store_code => $names[$brandId]],
                        'first_seen_at' => now(),
                    ]);
                }

                $option->fill(['last_seen_at' => now(), 'missing_since' => null])->save();
            }
        }
    }

    /**
     * One Magento attribute serves several attribute sets, so the new option is mapped in each of them.
     *
     * @param  array<string, string>  $options  Brand id => option id
     */
    private function map(ConnectorAccount $account, FieldMapping $mapping, array $options): int
    {
        $mapped = 0;

        if ($options === []) {
            return $mapped;
        }

        $mappings = FieldMapping::withoutWorkspaceScope()
            ->where('workspace_id', $mapping->workspace_id)
            ->where('sync_configuration_id', $mapping->sync_configuration_id)
            ->where('field_binding_id', $mapping->field_binding_id)
            ->where('external_field_key', $mapping->external_field_key)
            ->with('optionMappings')
            ->orderBy('id')
            ->get();

        foreach ($mappings as $target) {
            $existing = $target->optionMappings->pluck('internal_option_key')->all();

            foreach ($options as $brandId => $optionId) {
                // A pair the merchant already chose is never replaced.
                if (in_array($brandId, $existing, true)) {
                    continue;
                }

                try {
                    $this->mappingService->confirm(
                        $account,
                        $target->sync_configuration_id,
                        $target->id,
                        $brandId,
                        $optionId,
                        keepExisting: true,
                    );
                    $mapped++;
                } catch (FieldOptionMappingConflictException) {
                    // The merchant chose a pair meanwhile; it stays.
                } catch (RuntimeException|InvalidArgumentException $exception) {
                    // The option exists in Magento now; the pair can still be confirmed by hand on the page.
                    report($exception);
                }
            }
        }

        return $mapped;
    }

    private function journal(
        User $actor,
        ConnectorAccount $account,
        string $fieldKey,
        Brand $brand,
        string $status,
        ?string $optionId = null,
    ): ChannelOptionCreation {
        return ChannelOptionCreation::withoutWorkspaceScope()->create([
            'workspace_id' => $account->workspace_id,
            'connector_account_id' => $account->id,
            'external_field_key' => $fieldKey,
            'internal_option_key' => (string) $brand->id,
            'label' => $brand->name,
            'status' => $status,
            'external_option_value' => $optionId,
            'requested_by_user_id' => $actor->id,
        ]);
    }

    private function normalize(string $label): string
    {
        return mb_strtolower(Str::squish($label));
    }
}
