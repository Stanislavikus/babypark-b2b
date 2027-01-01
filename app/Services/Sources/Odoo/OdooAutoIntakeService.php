<?php

namespace App\Services\Sources\Odoo;

use App\Enums\SourceRecordState;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class OdooAutoIntakeService
{
    private const int LOCK_SECONDS = 900;

    private const int RUN_TIME_BUDGET_SECONDS = 20;

    private const int SCAN_CHUNK = 200;

    public function __construct(
        private readonly OdooIntakeQueueQuery $queueQuery,
        private readonly OdooIntakeQueueService $intakeQueueService,
        private readonly OdooAutoIntakeActorResolver $actorResolver,
        private readonly OdooConnectorAccess $access,
    ) {}

    /**
     * @return array{created: int, skipped: int, failed: int, errors: list<string>, ran: bool}
     */
    public function runForSource(DataSource $source, bool $dryRun = false): array
    {
        $lock = Cache::lock('odoo-auto-intake:'.(string) $source->id, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $this->emptyResult(ran: false);
        }

        try {
            return $this->runForSourceUnlocked($source, $dryRun);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{created: int, skipped: int, failed: int, errors: list<string>, ran: bool}
     */
    private function runForSourceUnlocked(DataSource $source, bool $dryRun): array
    {
        $workspace = $source->workspace;

        if ($workspace === null) {
            return $this->emptyResult(ran: false);
        }

        $settings = is_array($source->settings) ? $source->settings : [];
        $autoIntake = OdooAutoIntakeSettings::fromDataSourceSettings($settings);
        $odooSettings = OdooSourceSettings::from($source);

        if (! $autoIntake->enabled) {
            return $this->emptyResult(ran: false);
        }

        if (! $source->is_active) {
            return $this->emptyResult(ran: false);
        }

        $actor = $this->actorResolver->resolveCanManageActor($workspace);

        if ($actor === null) {
            return [
                'created' => 0,
                'skipped' => 0,
                'failed' => 0,
                'errors' => [__('odoo.auto_intake.errors.no_actor')],
                'ran' => false,
            ];
        }

        if ($dryRun) {
            $eligible = 0;

            foreach ($this->eligibleNewRecordIds($source, $odooSettings) as $_) {
                if (++$eligible >= $autoIntake->maxPerRun) {
                    break;
                }
            }

            return [
                'created' => $eligible,
                'skipped' => 0,
                'failed' => 0,
                'errors' => [],
                'ran' => true,
            ];
        }

        try {
            $this->access->assertCanManage($actor, $workspace);
        } catch (\Throwable) {
            return [
                'created' => 0,
                'skipped' => 0,
                'failed' => 0,
                'errors' => [__('odoo.auto_intake.errors.access_denied')],
                'ran' => false,
            ];
        }

        $result = $this->createCards($actor, $workspace, $source, $odooSettings, $autoIntake->maxPerRun);

        $this->persistRunStats(
            $source,
            $autoIntake,
            created: $result['created'],
            errors: $result['failed'],
        );

        return [...$result, 'ran' => true];
    }

    /**
     * Walks the queue until the run limit of created cards is reached, so records that cannot
     * become a card (incomplete family, conflict) never block healthy records behind them.
     *
     * @return array{created: int, skipped: int, failed: int, errors: list<string>}
     */
    private function createCards(
        User $actor,
        Workspace $workspace,
        DataSource $source,
        OdooSourceSettings $odooSettings,
        int $maxPerRun,
    ): array {
        $total = ['created' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];
        $deadline = now()->addSeconds(self::RUN_TIME_BUDGET_SECONDS);
        $candidates = $this->eligibleNewRecordIds($source, $odooSettings);

        while ($candidates->valid() && $total['created'] < $maxPerRun && now()->lessThan($deadline)) {
            $batchSize = min($maxPerRun - $total['created'], OdooIntakeQueueService::BULK_LIMIT);
            $batch = [];

            while ($candidates->valid() && count($batch) < $batchSize) {
                $batch[] = $candidates->current();
                $candidates->next();
            }

            $result = $this->intakeQueueService->bulkCreateCards($actor, $workspace, $source, $batch, []);

            $total['created'] += $result['created'];
            $total['skipped'] += $result['skipped'];
            $total['failed'] += $result['failed'];
            $total['errors'] = array_slice([...$total['errors'], ...$result['errors']], 0, 5);
        }

        return $total;
    }

    public function setEnabled(DataSource $source, bool $enabled): DataSource
    {
        return DB::transaction(function () use ($source, $enabled): DataSource {
            $locked = DataSource::withoutWorkspaceScope()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $autoIntake = OdooAutoIntakeSettings::fromDataSourceSettings($settings);
            $autoIntake = new OdooAutoIntakeSettings(
                enabled: $enabled,
                maxPerRun: $autoIntake->maxPerRun,
                createdTotal: $autoIntake->createdTotal,
                lastRunCreated: $autoIntake->lastRunCreated,
                lastRunErrors: $autoIntake->lastRunErrors,
                lastRunAt: $autoIntake->lastRunAt,
            );
            $locked->settings = $autoIntake->mergeIntoSettingsArray($settings);
            $locked->save();

            return $locked->fresh();
        });
    }

    /**
     * @return Generator<int, string>
     */
    private function eligibleNewRecordIds(DataSource $source, OdooSourceSettings $odooSettings): Generator
    {
        $candidates = $this->queueQuery->base($source, OdooIntakeQueueQuery::TAB_NEW)
            ->whereNull('conflict_code')
            ->whereNotIn('source_state', [SourceRecordState::Missing, SourceRecordState::Archived])
            ->lazyById(self::SCAN_CHUNK);

        /** @var SourceRecord $record */
        foreach ($candidates as $record) {
            if ($odooSettings->readScope->isEligibleForMissingDetection($record)) {
                yield (string) $record->id;
            }
        }
    }

    /**
     * @return array{created: int, skipped: int, failed: int, errors: list<string>, ran: bool}
     */
    private function emptyResult(bool $ran): array
    {
        return [
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
            'ran' => $ran,
        ];
    }

    private function persistRunStats(DataSource $source, OdooAutoIntakeSettings $previous, int $created, int $errors): void
    {
        DB::transaction(function () use ($source, $created, $errors): void {
            $locked = DataSource::withoutWorkspaceScope()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            $settings = is_array($locked->settings) ? $locked->settings : [];
            $current = OdooAutoIntakeSettings::fromDataSourceSettings($settings);

            $updated = new OdooAutoIntakeSettings(
                enabled: $current->enabled,
                maxPerRun: $current->maxPerRun,
                createdTotal: $current->createdTotal + $created,
                lastRunCreated: $created,
                lastRunErrors: $errors,
                lastRunAt: CarbonImmutable::now()->toIso8601String(),
            );

            $locked->settings = $updated->mergeIntoSettingsArray($settings);
            $locked->save();
        });
    }
}
