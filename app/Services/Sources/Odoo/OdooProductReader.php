<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordOutcome;
use App\Jobs\Sources\OdooReadJob;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Records\SourceCursorStore;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

final class OdooProductReader
{
    public const SCOPE_TEMPLATE = 'product.template';

    public const SCOPE_VARIANT = 'product.product';

    public function __construct(
        private readonly OdooJson2Client $client,
        private readonly OdooFieldAllowlist $fieldAllowlist,
        private readonly OdooProductRecordMapper $mapper,
        private readonly SourceCursorStore $cursorStore,
        private readonly SourceRecordUpserter $upserter,
        private readonly SourceRecordConflictDetector $conflictDetector,
        private readonly OdooIntakeSinceService $intakeSinceService,
        private readonly OdooSyncFailureHandler $failureHandler,
        private readonly OdooTemplateAttributeValueResolver $attributeValueResolver,
        private readonly OdooSourceRecordUpsertPreparer $upsertPreparer,
    ) {}

    public function run(DataSource $dataSource, ?string $scope, bool $dryRun = false): OdooRunCounters
    {
        $account = $this->resolveAccount($dataSource);
        $settings = OdooSourceSettings::from($dataSource, $account);
        $settings->assertAccountInSameWorkspace($dataSource, $account);

        $scopes = $scope !== null ? [$scope] : [self::SCOPE_TEMPLATE, self::SCOPE_VARIANT];

        $aggregate = new OdooRunCounters;
        $intakeBoundary = null;
        $intakeInitialized = false;
        $runMutated = false;

        $continuationScopes = [];

        foreach ($scopes as $currentScope) {
            if ($aggregate->errorCode === 'auth_failed') {
                break;
            }

            $runPageKey = null;
            $cursorAtScopeStart = $this->cursorPayloadForScope($dataSource, $currentScope);
            $scopeRunFailed = false;

            for ($page = 0; $page < $settings->maxPagesPerRun; $page++) {
                if (! $intakeInitialized) {
                    if ($dryRun) {
                        $raw = is_array($dataSource->settings) ? $dataSource->settings : [];
                        $intakeBoundary = $raw['intake_since'] ?? null;
                    } else {
                        $intakeBoundary = $this->intakeSinceService->ensureInitialized($dataSource);
                        $dataSource->refresh();
                    }

                    $intakeInitialized = true;
                }

                $pageResult = $this->readScopePage(
                    $dataSource,
                    $account,
                    $settings,
                    $currentScope,
                    $intakeBoundary,
                    $dryRun,
                    $page === 0,
                    $runPageKey,
                );

                $aggregate = $aggregate->merge($pageResult);

                if ($pageResult->created > 0 || $pageResult->changed > 0) {
                    $runMutated = true;
                }

                if ($pageResult->errorCode === 'auth_failed') {
                    break 2;
                }

                if (! $pageResult->success) {
                    $scopeRunFailed = true;
                    break;
                }

                if ($pageResult->lastPageKey !== null) {
                    $runPageKey = $pageResult->lastPageKey;
                }

                if (! $pageResult->hasMorePages) {
                    break;
                }
            }

            if (
                ! $dryRun
                && ! $scopeRunFailed
                && $this->shouldScheduleContinuation($dataSource, $currentScope, $cursorAtScopeStart)
            ) {
                $continuationScopes[] = $currentScope;
            }
        }

        if (! $dryRun && $runMutated) {
            $this->conflictDetector->reapplyForDataSource(
                (string) $dataSource->workspace_id,
                (string) $dataSource->id,
            );
        }

        if ($continuationScopes !== [] && ! $dryRun) {
            foreach ($continuationScopes as $continuationScope) {
                OdooReadJob::dispatch(
                    (string) $dataSource->id,
                    $continuationScope,
                    skipCategoryRead: true,
                );
            }
        }

        $aggregate->scopesWithMorePages = array_values(array_unique([
            ...$aggregate->scopesWithMorePages,
            ...$continuationScopes,
        ]));
        $aggregate->hasMorePages = $aggregate->scopesWithMorePages !== [];

        return $aggregate;
    }

    /**
     * @param  array{write_date: string, id: int}|null  $runPageKey
     */
    private function readScopePage(
        DataSource $dataSource,
        ConnectorAccount $account,
        OdooSourceSettings $settings,
        string $scope,
        string|bool|null $intakeBoundary,
        bool $dryRun,
        bool $firstPageOfScopeRun,
        ?array $runPageKey,
    ): OdooRunCounters {
        $token = $dryRun ? null : $this->cursorStore->acquire($dataSource, $scope);

        if (! $dryRun && $token === null) {
            return new OdooRunCounters;
        }

        $cursorRow = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('scope', $scope)
            ->first();

        $storedCursor = is_array($cursorRow?->cursor) ? $cursorRow->cursor : null;
        $windowStart = null;
        $lastWrite = $runPageKey['write_date'] ?? null;
        $lastId = $runPageKey['id'] ?? null;

        if ($firstPageOfScopeRun && $runPageKey === null) {
            if ($this->cursorHasOpenResumeChain($storedCursor)) {
                $lastWrite = $storedCursor['write_date'];
                $lastId = $storedCursor['id'];
            } else {
                $windowStart = $this->cursorStore->windowStart($storedCursor, $settings->overlapSeconds);
            }
        }

        if ($scope === self::SCOPE_TEMPLATE && $settings->readScope->maxTemplates !== null) {
            $storedTemplates = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('external_model', self::SCOPE_TEMPLATE)
                ->count();

            if ($storedTemplates >= $settings->readScope->maxTemplates) {
                if ($token !== null) {
                    $this->cursorStore->advance(
                        $dataSource,
                        $scope,
                        $token,
                        $this->cursorPayloadWithReadScopeLimit($storedCursor),
                    );
                }

                return new OdooRunCounters(readScopeLimitReached: true);
            }
        }

        $domain = $this->buildDomain($windowStart, is_string($lastWrite) ? $lastWrite : null, is_int($lastId) ? $lastId : null);
        $domain = $settings->readScope->mergeWithPaginationDomain($domain, $scope === self::SCOPE_VARIANT);
        $fields = $this->fieldAllowlist->allowedFieldsFor($scope, $settings->fieldMap);

        try {
            $response = $this->client->call(
                $account,
                $scope,
                'search_read',
                [
                    'domain' => $domain,
                    'fields' => $fields,
                    'limit' => $settings->pageSize,
                    'order' => 'write_date asc, id asc',
                    'context' => $this->odooContext($settings),
                ],
                $settings->odooDatabase,
                $settings->fieldMap,
            );
        } catch (OdooClientException $exception) {
            return $this->failureHandler->failPage($dataSource, $scope, $token, $exception);
        }

        $records = $this->extractRecords($response);

        if ($records === null) {
            return $this->failureHandler->failPageWithCode($dataSource, $scope, $token, 'protocol', 'Unexpected search_read payload.');
        }

        $singleTemplateIds = [];
        if ($scope === self::SCOPE_VARIANT && $records !== []) {
            try {
                $singleTemplateIds = $this->singleVariantTemplateIds($account, $settings, $records);
            } catch (OdooClientException $exception) {
                return $this->failureHandler->failPage($dataSource, $scope, $token, $exception);
            }
        }

        $attributeMap = [];
        if ($scope === self::SCOPE_VARIANT && $records !== []) {
            try {
                $attributeMap = $this->attributeValueResolver->resolveForVariantRows($account, $settings, $records);
            } catch (OdooClientException $exception) {
                return $this->failureHandler->failPage($dataSource, $scope, $token, $exception);
            }
        }

        $counters = new OdooRunCounters;
        $lastSeenRow = null;

        foreach ($records as $row) {
            if (! is_array($row)) {
                return $this->failureHandler->failPageWithCode($dataSource, $scope, $token, 'protocol', 'Record row is invalid.');
            }

            $lastSeenRow = $row;

            if ($scope === self::SCOPE_VARIANT) {
                $tmplId = $this->templateIdFromVariant($row);

                if ($tmplId !== null && isset($singleTemplateIds[$tmplId])) {
                    continue;
                }
            }

            try {
                $createDate = $this->parseCreateDate($row);
                $intakeState = $this->intakeSinceService->resolveForCreateDate($intakeBoundary, $createDate);

                $input = $scope === self::SCOPE_TEMPLATE
                    ? $this->mapper->mapTemplate($row, $settings->fieldMap, $settings->hashExclude, $intakeState)
                    : $this->mapper->mapVariant(
                        $row,
                        $settings->fieldMap,
                        $settings->hashExclude,
                        $intakeState,
                        $this->attributeValueResolver->pairsForRow($row, $attributeMap),
                    );
            } catch (OdooProtocolException $exception) {
                return $this->failureHandler->failPageWithCode($dataSource, $scope, $token, 'protocol', $exception->getMessage());
            }

            $counters->read++;

            if ($dryRun) {
                continue;
            }

            try {
                $result = $this->upserter->upsert($dataSource, $this->upsertPreparer->prepare($dataSource, $input));
            } catch (QueryException $exception) {
                if ($this->failureHandler->isDatabaseLockFailure($exception)) {
                    return $this->failureHandler->failPageFromDatabaseLock($dataSource, $scope, $token);
                }

                throw $exception;
            }

            if ($result->outcome === SourceRecordOutcome::Created) {
                $counters->created++;
            } elseif ($result->outcome === SourceRecordOutcome::Changed) {
                $counters->changed++;
            }
        }

        $pageFull = count($records) >= $settings->pageSize;
        $extractedKey = $this->extractCursorKey($lastSeenRow, $records !== []);
        $resume = $records !== [] && $pageFull && $extractedKey !== null;

        $limitReachedAfterPage = false;
        if ($scope === self::SCOPE_TEMPLATE && $settings->readScope->maxTemplates !== null) {
            $storedTemplates = SourceRecord::withoutWorkspaceScope()
                ->where('workspace_id', $dataSource->workspace_id)
                ->where('data_source_id', $dataSource->id)
                ->where('external_model', self::SCOPE_TEMPLATE)
                ->count();

            if ($storedTemplates >= $settings->readScope->maxTemplates) {
                $limitReachedAfterPage = true;
                $resume = false;
            }
        }

        if ($records !== [] && $extractedKey === null) {
            Log::warning('Odoo read page returned rows without a cursor key; not scheduling continuation.', [
                'data_source_id' => $dataSource->id,
                'scope' => $scope,
            ]);
        }

        if ($token !== null) {
            $basePayload = $extractedKey !== null
                ? $this->cursorPayloadWithResume($extractedKey, $resume)
                : $this->cursorPayloadWithResume($storedCursor, false);

            $cursorToPersist = $limitReachedAfterPage
                ? $this->cursorPayloadWithReadScopeLimit($basePayload)
                : $basePayload;

            $this->cursorStore->advance($dataSource, $scope, $token, $cursorToPersist);
        }

        $counters->hasMorePages = $resume;
        $counters->readScopeLimitReached = $limitReachedAfterPage;

        if ($lastSeenRow !== null && isset($lastSeenRow['write_date'], $lastSeenRow['id']) && is_string($lastSeenRow['write_date']) && is_int($lastSeenRow['id'])) {
            $counters->lastPageKey = [
                'write_date' => $lastSeenRow['write_date'],
                'id' => $lastSeenRow['id'],
            ];
        }

        return $counters;
    }

    private function resolveAccount(DataSource $dataSource): ConnectorAccount
    {
        $settings = OdooSourceSettings::from($dataSource);

        $account = ConnectorAccount::withoutWorkspaceScope()
            ->whereKey($settings->connectorAccountId)
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('is_enabled', true)
            ->first();

        if ($account === null) {
            throw new \InvalidArgumentException('Odoo connector account is missing or disabled.');
        }

        return $account;
    }

    /**
     * @return array<int, mixed>
     */
    private function buildDomain(?Carbon $windowStart, ?string $lastWrite, ?int $lastId): array
    {
        if ($lastWrite === null || $lastId === null) {
            if ($windowStart === null) {
                return [];
            }

            return [['write_date', '>=', $windowStart->format('Y-m-d H:i:s')]];
        }

        return [
            '|',
            ['write_date', '>', $lastWrite],
            '&',
            ['write_date', '=', $lastWrite],
            ['id', '>', $lastId],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function odooContext(OdooSourceSettings $settings): array
    {
        $context = ['active_test' => false];

        if ($settings->companyIds !== null && $settings->companyIds !== []) {
            $context['allowed_company_ids'] = $settings->companyIds;
        }

        return $context;
    }

    /**
     * @param  array<int|string, mixed>  $response
     * @return list<array<string, mixed>>|null
     */
    private function extractRecords(array $response): ?array
    {
        if (array_is_list($response)) {
            /** @var list<array<string, mixed>> $response */
            return $response;
        }

        if (isset($response['records']) && is_array($response['records'])) {
            return array_values(array_filter($response['records'], is_array(...)));
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $variantRows
     * @return array<string, true>
     */
    private function singleVariantTemplateIds(ConnectorAccount $account, OdooSourceSettings $settings, array $variantRows): array
    {
        $templateIds = [];

        foreach ($variantRows as $row) {
            $id = $this->templateIdFromVariant($row);

            if ($id !== null) {
                $templateIds[$id] = true;
            }
        }

        if ($templateIds === []) {
            return [];
        }

        $templates = $this->client->call(
            $account,
            self::SCOPE_TEMPLATE,
            'read',
            [
                'ids' => array_map(intval(...), array_keys($templateIds)),
                'fields' => ['id', 'product_variant_count'],
                'context' => $this->odooContext($settings),
            ],
            $settings->odooDatabase,
            $settings->fieldMap,
        );

        $rows = $this->extractRecords($templates) ?? [];

        $single = [];
        foreach ($rows as $template) {
            $count = (int) ($template['product_variant_count'] ?? 1);
            $id = $template['id'] ?? null;

            if (is_int($id) && $count === 1) {
                $single[(string) $id] = true;
            }
        }

        return $single;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function templateIdFromVariant(array $row): ?string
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
     * @param  array<string, mixed>  $row
     */
    private function parseCreateDate(array $row): ?CarbonImmutable
    {
        try {
            return (new OdooValueNormalizer)->parseWriteDateUtc($row['create_date'] ?? $row['write_date'] ?? null);
        } catch (OdooProtocolException) {
            return null;
        }
    }

    /**
     * @return array{write_date: string, id: int}|null
     */
    private function extractCursorKey(?array $lastSeenRow, bool $hadRecords): ?array
    {
        if (! $hadRecords || $lastSeenRow === null) {
            return null;
        }

        $writeDate = $lastSeenRow['write_date'] ?? null;
        $id = $lastSeenRow['id'] ?? null;

        if (! is_string($writeDate) || ! is_int($id)) {
            return null;
        }

        return [
            'write_date' => $writeDate,
            'id' => $id,
        ];
    }

    /**
     * @param  array{write_date: string, id: int}|array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function cursorPayloadWithResume(?array $payload, bool $resume): ?array
    {
        if ($payload === null) {
            return null;
        }

        $writeDate = $payload['write_date'] ?? null;
        $id = $payload['id'] ?? null;

        if (! is_string($writeDate) || ! is_int($id)) {
            return null;
        }

        return [
            'write_date' => $writeDate,
            'id' => $id,
            'resume' => $resume,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $cursor
     */
    private function cursorHasOpenResumeChain(?array $cursor): bool
    {
        if ($this->cursorReadScopeLimitReached($cursor)) {
            return false;
        }

        return is_array($cursor)
            && ($cursor['resume'] ?? false) === true
            && isset($cursor['write_date'], $cursor['id'])
            && is_string($cursor['write_date'])
            && is_int($cursor['id']);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>|null
     */
    private function cursorPayloadWithReadScopeLimit(?array $payload): ?array
    {
        if ($payload === null) {
            return [
                'read_scope_limit_reached' => true,
                'resume' => false,
            ];
        }

        $payload['read_scope_limit_reached'] = true;
        $payload['resume'] = false;

        return $payload;
    }

    /**
     * @param  array<string, mixed>|null  $cursor
     */
    private function cursorReadScopeLimitReached(?array $cursor): bool
    {
        return is_array($cursor) && ($cursor['read_scope_limit_reached'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>|null  $cursorAtScopeStart
     */
    private function shouldScheduleContinuation(
        DataSource $dataSource,
        string $scope,
        ?array $cursorAtScopeStart,
    ): bool {
        $cursorNow = $this->cursorPayloadForScope($dataSource, $scope);

        if ($this->cursorReadScopeLimitReached($cursorNow)) {
            return false;
        }

        if (! $this->cursorHasOpenResumeChain($cursorNow)) {
            return false;
        }

        return $this->cursorPositionAdvanced($cursorAtScopeStart, $cursorNow);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cursorPayloadForScope(DataSource $dataSource, string $scope): ?array
    {
        $row = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $dataSource->workspace_id)
            ->where('data_source_id', $dataSource->id)
            ->where('scope', $scope)
            ->first();

        return is_array($row?->cursor) ? $row->cursor : null;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function cursorPositionAdvanced(?array $before, ?array $after): bool
    {
        $afterKey = $this->extractCursorKey($after, true);
        if ($afterKey === null) {
            return false;
        }

        $beforeKey = $this->extractCursorKey($before, true);
        if ($beforeKey === null) {
            return true;
        }

        if ($afterKey['write_date'] !== $beforeKey['write_date']) {
            return $afterKey['write_date'] > $beforeKey['write_date'];
        }

        return $afterKey['id'] > $beforeKey['id'];
    }
}
