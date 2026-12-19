<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordOutcome;
use App\Jobs\Sources\OdooReadJob;
use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooBadRequestException;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use App\Services\Sources\Odoo\Exceptions\OdooNotFoundException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Odoo\Exceptions\OdooTransientException;
use App\Services\Sources\Records\SourceCursorStore;
use App\Services\Sources\Records\SourceRecordConflictDetector;
use App\Services\Sources\Records\SourceRecordUpserter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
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

        foreach ($scopes as $currentScope) {
            if ($aggregate->errorCode === 'auth_failed') {
                break;
            }

            $runPageKey = null;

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

                if ($pageResult->errorCode === 'auth_failed') {
                    break 2;
                }

                if ($pageResult->lastPageKey !== null) {
                    $runPageKey = $pageResult->lastPageKey;
                }

                if (! $pageResult->hasMorePages) {
                    break;
                }
            }
        }

        if ($aggregate->hasMorePages && ! $dryRun && $aggregate->success) {
            OdooReadJob::dispatch((string) $dataSource->id, $scope);
        }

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
        $windowStart = $firstPageOfScopeRun && $runPageKey === null
            ? $this->cursorStore->windowStart($storedCursor, $settings->overlapSeconds)
            : null;

        $lastWrite = $runPageKey['write_date'] ?? null;
        $lastId = $runPageKey['id'] ?? null;

        $domain = $this->buildDomain($windowStart, is_string($lastWrite) ? $lastWrite : null, is_int($lastId) ? $lastId : null);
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
        } catch (OdooAuthException $exception) {
            if ($token !== null) {
                $this->cursorStore->fail($dataSource, $scope, $token, 'auth_failed', $exception->getMessage());
            }

            return new OdooRunCounters(success: false, errorCode: 'auth_failed');
        } catch (OdooForbiddenException $exception) {
            if ($token !== null) {
                $this->cursorStore->fail($dataSource, $scope, $token, 'forbidden:'.$scope, $exception->getMessage());
            }

            return new OdooRunCounters(success: false, errorCode: 'forbidden');
        } catch (OdooNotFoundException|OdooBadRequestException $exception) {
            if ($token !== null) {
                $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', $exception->getMessage());
            }

            return new OdooRunCounters(success: false, errorCode: 'protocol');
        } catch (OdooTransientException $exception) {
            if ($token !== null) {
                $this->cursorStore->fail($dataSource, $scope, $token, 'transient', $exception->getMessage());
            }

            return new OdooRunCounters(success: false, errorCode: 'transient');
        } catch (OdooProtocolException|OdooClientException $exception) {
            if ($token !== null) {
                $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', $exception->getMessage());
            }

            return new OdooRunCounters(success: false, errorCode: 'protocol');
        }

        $records = $this->extractRecords($response);

        if ($records === null) {
            if ($token !== null) {
                $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', 'Unexpected search_read payload.');
            }

            return new OdooRunCounters(success: false, errorCode: 'protocol');
        }

        $singleTemplateIds = $scope === self::SCOPE_VARIANT
            ? $this->singleVariantTemplateIds($account, $settings, $records)
            : [];

        $counters = new OdooRunCounters;
        $lastRecord = null;

        foreach ($records as $row) {
            if (! is_array($row)) {
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', 'Record row is invalid.');
                }

                return new OdooRunCounters(success: false, errorCode: 'protocol');
            }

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
                    : $this->mapper->mapVariant($row, $settings->fieldMap, $settings->hashExclude, $intakeState);
            } catch (OdooProtocolException $exception) {
                if ($token !== null) {
                    $this->cursorStore->fail($dataSource, $scope, $token, 'protocol', $exception->getMessage());
                }

                return new OdooRunCounters(success: false, errorCode: 'protocol');
            }

            $counters->read++;

            if ($dryRun) {
                $lastRecord = $row;

                continue;
            }

            $result = $this->upserter->upsert($dataSource, $input);

            if ($result->outcome === SourceRecordOutcome::Created) {
                $counters->created++;
            } elseif ($result->outcome === SourceRecordOutcome::Changed) {
                $counters->changed++;
            }

            $lastRecord = $row;
        }

        if ($token !== null) {
            $this->conflictDetector->reapplyForDataSource(
                (string) $dataSource->workspace_id,
                (string) $dataSource->id,
            );

            $advanceCursor = $this->advanceCursorPayload($lastRecord, $records !== []);
            $this->cursorStore->advance($dataSource, $scope, $token, $advanceCursor);
        }

        $hasMore = count($records) >= $settings->pageSize;
        $counters->hasMorePages = $hasMore;

        if ($lastRecord !== null && isset($lastRecord['write_date'], $lastRecord['id']) && is_string($lastRecord['write_date']) && is_int($lastRecord['id'])) {
            $counters->lastPageKey = [
                'write_date' => $lastRecord['write_date'],
                'id' => $lastRecord['id'],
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

        try {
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
        } catch (OdooClientException $exception) {
            Log::warning('Failed to load template variant counts.', ['message' => $exception->getMessage()]);

            return [];
        }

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
     * @param  array<string, mixed>|null  $lastRecord
     * @return array<string, mixed>|null
     */
    private function advanceCursorPayload(?array $lastRecord, bool $hadRecords): ?array
    {
        if (! $hadRecords || $lastRecord === null) {
            return null;
        }

        $writeDate = $lastRecord['write_date'] ?? null;
        $id = $lastRecord['id'] ?? null;

        if (! is_string($writeDate) || ! is_int($id)) {
            return null;
        }

        return [
            'write_date' => $writeDate,
            'id' => $id,
        ];
    }
}
