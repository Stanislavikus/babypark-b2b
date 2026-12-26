<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Records\SourceCursorStore;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordReconciler;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class OdooReconciler
{
    private const int HYDRATE_BATCH = 100;

    private const int EXISTENCE_CHECK_BATCH = 500;

    /** Longer than the job may run, so a second worker never enters a listing that is still being read. */
    private const int LEASE_SECONDS = 1000;

    public function __construct(
        private readonly OdooJson2Client $client,
        private readonly OdooFieldAllowlist $fieldAllowlist,
        private readonly OdooProductRecordMapper $mapper,
        private readonly SourceRecordUpserter $upserter,
        private readonly SourceRecordReconciler $recordReconciler,
        private readonly SourceCursorStore $cursorStore,
        private readonly OdooIntakeSinceService $intakeSinceService,
        private readonly OdooValueNormalizer $valueNormalizer,
        private readonly OdooTemplateAttributeValueResolver $attributeValueResolver,
        private readonly OdooSourceRecordUpsertPreparer $upsertPreparer,
        private readonly OdooSyncFailureHandler $failureHandler,
        private readonly SourceRecordConflictDetector $conflictDetector,
    ) {}

    public function run(DataSource $dataSource, bool $dryRun = false): OdooRunCounters
    {
        $account = $this->resolveAccount($dataSource);
        $settings = OdooSourceSettings::from($dataSource, $account);

        $templateVariantCounts = [];

        $aggregate = $this->reconcileModel(
            $dataSource,
            $account,
            $settings,
            OdooProductReader::SCOPE_TEMPLATE,
            $dryRun,
            $templateVariantCounts,
            [],
        );

        if (! $aggregate->success) {
            return $aggregate;
        }

        $variantCountsUnused = [];

        $aggregate = $aggregate->merge($this->reconcileModel(
            $dataSource,
            $account,
            $settings,
            OdooProductReader::SCOPE_VARIANT,
            $dryRun,
            $variantCountsUnused,
            $templateVariantCounts,
        ));

        if (! $dryRun && $aggregate->success) {
            $this->conflictDetector->reapplyForDataSource(
                (string) $dataSource->workspace_id,
                (string) $dataSource->id,
            );
        }

        return $aggregate;
    }

    public function acknowledgeShrink(DataSource $dataSource, string $scope): void
    {
        $reconcileScope = $this->reconcileScope($scope);

        DB::transaction(function () use ($dataSource, $reconcileScope): void {
            $row = SourceSyncCursor::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('scope', $reconcileScope)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return;
            }

            $cursor = is_array($row->cursor) ? $row->cursor : [];
            $cursor['shrink_acknowledged'] = true;
            $row->cursor = $cursor;
            $row->save();
        });
    }

    /**
     * The limit is for old products: a product created after the start of work is never held back by it.
     *
     * @param  array<string, mixed>  $row
     */
    private function isCreatedSince(array $row, ?CarbonImmutable $since): bool
    {
        $created = $row['create_date'] ?? null;

        return $since !== null && is_string($created) && CarbonImmutable::parse($created, 'UTC')->gte($since);
    }

    /**
     * @param  array<string, int>  $templateVariantCounts
     * @param  array<string, int>  $variantCountsFromTemplatePass
     */
    private function reconcileModel(
        DataSource $dataSource,
        ConnectorAccount $account,
        OdooSourceSettings $settings,
        string $model,
        bool $dryRun,
        array &$templateVariantCounts,
        array $variantCountsFromTemplatePass,
    ): OdooRunCounters {
        $scope = $this->reconcileScope($model);
        $token = $dryRun ? null : $this->cursorStore->acquire($dataSource, $scope, self::LEASE_SECONDS);

        if (! $dryRun && $token === null) {
            return new OdooRunCounters;
        }

        $seenActive = [];
        $seenAll = [];
        $changedIds = [];
        $listingComplete = true;
        $lastId = 0;
        $counters = new OdooRunCounters;
        $skippedNewHydrates = 0;

        $maxTemplatesRemaining = null;
        if (
            $model === OdooProductReader::SCOPE_TEMPLATE
            && $settings->readScope->maxTemplates !== null
        ) {
            $storedTemplates = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
                ->count();

            $maxTemplatesRemaining = max(0, $settings->readScope->maxTemplates - $storedTemplates);
        }

        $newSince = $this->intakeSinceService->boundary($dataSource->settings['intake_since'] ?? null);

        $fields = $model === OdooProductReader::SCOPE_TEMPLATE
            ? ['id', 'write_date', 'create_date', 'active', 'product_variant_count']
            : ['id', 'write_date', 'active', 'product_tmpl_id'];

        while (true) {
            try {
                $response = $this->client->call(
                    $account,
                    $model,
                    'search_read',
                    [
                        'domain' => $settings->readScope->buildReconcileListingDomain($lastId, $model === OdooProductReader::SCOPE_VARIANT),
                        'fields' => $fields,
                        'limit' => 1000,
                        'order' => 'id asc',
                        'context' => ['active_test' => false],
                    ],
                    $settings->odooDatabase,
                    $settings->fieldMap,
                );
            } catch (OdooAuthException $exception) {
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'auth_failed', $exception->getMessage());
                }

                return new OdooRunCounters(success: false, errorCode: 'auth_failed');
            } catch (OdooClientException $exception) {
                $listingComplete = false;
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'transient', $exception->getMessage());
                }

                return new OdooRunCounters(success: false, errorCode: 'transient');
            }

            $rows = array_is_list($response) ? $response : ($response['records'] ?? null);

            if (! is_array($rows)) {
                $listingComplete = false;
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', 'Invalid reconcile listing.');
                }

                return new OdooRunCounters(success: false, errorCode: 'protocol');
            }

            if ($rows === []) {
                break;
            }

            $existingRecords = $this->existingRecordsForPage($dataSource, $model, $rows);

            foreach ($rows as $row) {
                if (! is_array($row) || ! isset($row['id']) || ! is_int($row['id'])) {
                    $listingComplete = false;
                    break 2;
                }

                $externalId = (string) $row['id'];
                $lastId = (int) $row['id'];

                if ($model === OdooProductReader::SCOPE_TEMPLATE) {
                    $templateVariantCounts[$externalId] = (int) ($row['product_variant_count'] ?? 1);
                }

                if ($model === OdooProductReader::SCOPE_VARIANT) {
                    $tmplId = $this->templateIdFromVariantRow($row);

                    if ($tmplId !== null) {
                        if (! array_key_exists($tmplId, $variantCountsFromTemplatePass)) {
                            $seenAll[$externalId] = true;
                            if ((bool) ($row['active'] ?? true)) {
                                $seenActive[$externalId] = true;
                            }

                            continue;
                        }

                        if ($variantCountsFromTemplatePass[$tmplId] === 1) {
                            // E-3: N→1 variant shrink is handled when operators reconcile catalog changes.
                            continue;
                        }
                    }
                }

                $seenAll[$externalId] = true;
                $active = (bool) ($row['active'] ?? true);

                if ($active) {
                    $seenActive[$externalId] = true;
                }

                $existing = $existingRecords[$externalId] ?? null;

                $writeDate = $row['write_date'] ?? null;
                $changed = $existing === null;

                if ($existing !== null && is_string($writeDate)) {
                    $stored = $existing->source_updated_at?->format('Y-m-d H:i:s');
                    $changed = $stored !== $writeDate;

                    if ($model === OdooProductReader::SCOPE_TEMPLATE && ! $changed) {
                        $snapshotCount = is_array($existing->source_snapshot) ? ($existing->source_snapshot['variant_count'] ?? null) : null;
                        $liveCount = (int) ($row['product_variant_count'] ?? 1);
                        $changed = (int) $snapshotCount !== $liveCount;
                    }
                }

                if ($changed) {
                    if ($existing === null && $maxTemplatesRemaining !== null && ! $this->isCreatedSince($row, $newSince)) {
                        if ($maxTemplatesRemaining > 0) {
                            $changedIds[] = (int) $row['id'];
                            $maxTemplatesRemaining--;
                        } else {
                            $skippedNewHydrates++;
                        }
                    } else {
                        $changedIds[] = (int) $row['id'];
                    }
                }
            }

            if (count($rows) < 1000) {
                break;
            }
        }

        if ($skippedNewHydrates > 0) {
            Log::info('Odoo reconcile skipped new template hydrates due to read_scope.max_templates.', [
                'skipped_new' => $skippedNewHydrates,
            ]);
        }

        if (! $dryRun && $changedIds !== []) {
            try {
                $this->hydrateChangedRecordsInBatches($dataSource, $account, $settings, $model, $changedIds);
            } catch (OdooClientException $exception) {
                return $this->failureHandler->failPage($dataSource, $scope, $token, $exception);
            } catch (OdooProtocolException $exception) {
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', $exception->getMessage());
                }

                return new OdooRunCounters(success: false, errorCode: 'protocol');
            } catch (QueryException $exception) {
                if ($this->failureHandler->isDatabaseLockFailure($exception)) {
                    return $this->failureHandler->failPageFromDatabaseLock($dataSource, $scope, $token);
                }

                throw $exception;
            }

            $counters->changed = count($changedIds);
        } elseif ($dryRun) {
            $counters->changed = count($changedIds);
        }

        if (! $dryRun && $listingComplete && $counters->success) {
            $shrinkBlocked = $this->shrinkGuardBlocks($dataSource, $model, $scope, $seenActive, $settings);

            if ($shrinkBlocked) {
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'reconcile_shrink_suspected', 'Reconcile shrink guard triggered.');
                }

                return new OdooRunCounters(success: false, errorCode: 'reconcile_shrink_suspected');
            }

            try {
                $readScope = $settings->readScope;
                $outOfScopeExisting = $this->resolveOutOfScopeStillInOdoo(
                    $dataSource,
                    $account,
                    $settings,
                    $model,
                    $seenAll,
                    $readScope,
                );

                if ($outOfScopeExisting === null) {
                    if ($token !== null) {
                        $this->cursorStore->fail($dataSource, $scope, $token, 'transient', 'Out-of-scope existence check failed.');
                    }

                    return new OdooRunCounters(success: false, errorCode: 'transient');
                }

                $this->recordReconciler->applyFullListing(
                    $dataSource,
                    $model,
                    array_keys($seenAll),
                    true,
                    $settings->missingThreshold,
                    fn (SourceRecord $record): bool => $readScope->isEligibleForMissingDetection($record)
                        && ! isset($outOfScopeExisting[$record->external_id]),
                );
            } catch (QueryException $exception) {
                if ($this->failureHandler->isDatabaseLockFailure($exception)) {
                    return $this->failureHandler->failPageFromDatabaseLock($dataSource, $scope, $token);
                }

                throw $exception;
            }

            if ($token !== null) {
                $this->cursorStore->advance($dataSource, $scope, $token, [
                    'last_reconcile_at' => Carbon::now()->toIso8601String(),
                    'shrink_acknowledged' => false,
                ]);

                SourceSyncCursor::withoutWorkspaceScope()
                    ->where('workspace_id', $dataSource->workspace_id)
                    ->where('data_source_id', $dataSource->id)
                    ->where('scope', $scope)
                    ->update(['last_full_reconcile_at' => Carbon::now()]);
            }
        } elseif ($token !== null && ! $listingComplete) {
            $this->cursorStore->fail($dataSource, $scope, $token, 'transient', 'Incomplete reconcile listing.');
        }

        return $counters;
    }

    /**
     * One query per page of the listing: a query per row does not finish on a large catalogue.
     *
     * @param  array<int, mixed>  $rows
     * @return array<string, SourceRecord>
     */
    private function existingRecordsForPage(DataSource $dataSource, string $model, array $rows): array
    {
        $externalIds = [];

        foreach ($rows as $row) {
            if (is_array($row) && is_int($row['id'] ?? null)) {
                $externalIds[] = (string) $row['id'];
            }
        }

        if ($externalIds === []) {
            return [];
        }

        return SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', $model)
            ->whereIn('external_id', $externalIds)
            ->get(['id', 'external_id', 'source_updated_at', 'source_snapshot'])
            ->keyBy('external_id')
            ->all();
    }

    /**
     * @param  list<int>  $changedIds
     */
    private function hydrateChangedRecordsInBatches(
        DataSource $dataSource,
        ConnectorAccount $account,
        OdooSourceSettings $settings,
        string $model,
        array $changedIds,
    ): void {
        $fields = $this->fieldAllowlist->allowedFieldsFor($model, $settings->fieldMap);
        $rawSettings = is_array($dataSource->settings) ? $dataSource->settings : [];
        $intakeBoundary = $rawSettings['intake_since'] ?? null;

        foreach (array_chunk($changedIds, self::HYDRATE_BATCH) as $chunk) {
            $response = $this->client->call(
                $account,
                $model,
                'read',
                [
                    'ids' => $chunk,
                    'fields' => $fields,
                    'context' => ['active_test' => false],
                ],
                $settings->odooDatabase,
                $settings->fieldMap,
            );

            $rows = array_is_list($response) ? $response : ($response['records'] ?? []);

            if (! is_array($rows)) {
                throw new OdooProtocolException('Invalid reconcile hydrate payload.');
            }

            $attributeMap = [];
            if ($model === OdooProductReader::SCOPE_VARIANT) {
                $attributeMap = $this->attributeValueResolver->resolveForVariantRows($account, $settings, $rows);
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new OdooProtocolException('Invalid reconcile hydrate row.');
                }

                $createDate = $this->parseCreateDate($row);
                $intakeState = $this->intakeSinceService->resolveForCreateDate($intakeBoundary, $createDate);

                $input = $model === OdooProductReader::SCOPE_TEMPLATE
                    ? $this->mapper->mapTemplate($row, $settings->fieldMap, $settings->hashExclude, $intakeState)
                    : $this->mapper->mapVariant(
                        $row,
                        $settings->fieldMap,
                        $settings->hashExclude,
                        $intakeState,
                        $this->attributeValueResolver->pairsForRow($row, $attributeMap),
                    );

                $this->upserter->upsert($dataSource, $this->upsertPreparer->prepare($dataSource, $input));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function parseCreateDate(array $row): ?CarbonImmutable
    {
        try {
            return $this->valueNormalizer->parseWriteDateUtc($row['create_date'] ?? $row['write_date'] ?? null);
        } catch (OdooProtocolException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function templateIdFromVariantRow(array $row): ?string
    {
        $template = $row['product_tmpl_id'] ?? null;

        if (is_array($template) && isset($template[0])) {
            return (string) $template[0];
        }

        if (is_int($template)) {
            return (string) $template;
        }

        return null;
    }

    /**
     * @param  array<string, true>  $seenActive
     */
    private function shrinkGuardBlocks(
        DataSource $dataSource,
        string $model,
        string $scope,
        array $seenActive,
        OdooSourceSettings $settings,
    ): bool {
        $cursorRow = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('scope', $scope)
            ->first();

        $cursor = is_array($cursorRow?->cursor) ? $cursorRow->cursor : [];

        if (($cursor['shrink_acknowledged'] ?? false) === true) {
            return false;
        }

        $readScope = $settings->readScope;

        if (! $readScope->hasRestrictions()) {
            $knownActive = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('external_model', $model)
                ->where('source_state', SourceRecordState::Active)
                ->count();

            if ($knownActive < 20) {
                return false;
            }

            $unseen = 0;
            SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('external_model', $model)
                ->where('source_state', SourceRecordState::Active)
                ->select(['external_id'])
                ->orderBy('id')
                ->each(function (SourceRecord $record) use ($seenActive, &$unseen): void {
                    if (! isset($seenActive[$record->external_id])) {
                        $unseen++;
                    }
                });

            $percent = ($unseen / max($knownActive, 1)) * 100;

            return $percent > $settings->reconcileShrinkGuardPercent;
        }

        $knownActive = 0;
        $unseen = 0;

        SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', $model)
            ->where('source_state', SourceRecordState::Active)
            ->select(['id', 'external_id', 'external_model', 'parent_external_id', 'source_snapshot'])
            ->orderBy('id')
            ->chunkById(200, function ($records) use ($readScope, $seenActive, &$knownActive, &$unseen): void {
                foreach ($records as $record) {
                    if (! $readScope->isEligibleForMissingDetection($record)) {
                        continue;
                    }

                    $knownActive++;

                    if (! isset($seenActive[$record->external_id])) {
                        $unseen++;
                    }
                }
            });

        if ($knownActive < 20) {
            return false;
        }

        $percent = ($unseen / max($knownActive, 1)) * 100;

        return $percent > $settings->reconcileShrinkGuardPercent;
    }

    /**
     * @param  array<string, true>  $seenAll
     * @return array<string, true>|null
     */
    private function resolveOutOfScopeStillInOdoo(
        DataSource $dataSource,
        ConnectorAccount $account,
        OdooSourceSettings $settings,
        string $model,
        array $seenAll,
        OdooReadScope $readScope,
    ): ?array {
        if (! $readScope->hasRestrictions() || ! $readScope->onlyWithPrepState) {
            return [];
        }

        $candidateIds = [];

        SourceRecord::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('external_model', $model)
            ->select(['id', 'external_id', 'external_model', 'parent_external_id', 'source_snapshot'])
            ->orderBy('id')
            ->chunkById(200, function ($records) use ($readScope, $seenAll, &$candidateIds): void {
                foreach ($records as $record) {
                    if (! $readScope->isEligibleForMissingDetection($record)) {
                        continue;
                    }

                    if (isset($seenAll[$record->external_id])) {
                        continue;
                    }

                    $candidateIds[] = (int) $record->external_id;
                }
            });

        $candidateIds = array_values(array_unique($candidateIds));

        if ($candidateIds === []) {
            return [];
        }

        $stillInOdoo = [];

        foreach (array_chunk($candidateIds, self::EXISTENCE_CHECK_BATCH) as $chunk) {
            try {
                $response = $this->client->call(
                    $account,
                    $model,
                    'search_read',
                    [
                        'domain' => [['id', 'in', $chunk]],
                        'fields' => ['id'],
                        'limit' => self::EXISTENCE_CHECK_BATCH,
                        'context' => ['active_test' => false],
                    ],
                    $settings->odooDatabase,
                    $settings->fieldMap,
                );
            } catch (OdooClientException) {
                return null;
            }

            $rows = array_is_list($response) ? $response : ($response['records'] ?? null);

            if (! is_array($rows)) {
                return null;
            }

            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id']) && is_int($row['id'])) {
                    $stillInOdoo[(string) $row['id']] = true;
                }
            }
        }

        return $stillInOdoo;
    }

    private function reconcileScope(string $model): string
    {
        return $model.':reconcile';
    }

    private function resolveAccount(DataSource $dataSource): ConnectorAccount
    {
        $settings = OdooSourceSettings::from($dataSource);

        return ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($settings->connectorAccountId)
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('is_enabled', true)
            ->firstOrFail();
    }
}
