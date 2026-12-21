<?php

namespace App\Services\Sources\Odoo;

use App\Models\DataSource;
use App\Models\SourceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class OdooAutoIntakeService
{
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
        $lock = Cache::lock('odoo-auto-intake:'.(string) $source->id, 900);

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

        $recordIds = $this->eligibleNewRecordIds($source, $odooSettings, $autoIntake->maxPerRun);

        if ($recordIds === []) {
            if (! $dryRun) {
                $this->persistRunStats($source, $autoIntake, created: 0, errors: 0);
            }

            return $this->emptyResult(ran: true);
        }

        if ($dryRun) {
            return [
                'created' => count($recordIds),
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
                'failed' => count($recordIds),
                'errors' => [__('odoo.auto_intake.errors.access_denied')],
                'ran' => false,
            ];
        }

        $result = $this->intakeQueueService->bulkCreateCards(
            $actor,
            $workspace,
            $source,
            $recordIds,
            [],
        );

        $this->persistRunStats(
            $source,
            $autoIntake,
            created: $result['created'],
            errors: $result['failed'],
        );

        return [
            'created' => $result['created'],
            'skipped' => $result['skipped'],
            'failed' => $result['failed'],
            'errors' => $result['errors'],
            'ran' => true,
        ];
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
     * @return list<string>
     */
    private function eligibleNewRecordIds(DataSource $source, OdooSourceSettings $odooSettings, int $maxPerRun): array
    {
        $ids = [];
        $readScope = $odooSettings->readScope;

        $candidates = $this->queueQuery->base($source, OdooIntakeQueueQuery::TAB_NEW)
            ->orderBy('id')
            ->limit($maxPerRun * 10)
            ->get();

        /** @var SourceRecord $record */
        foreach ($candidates as $record) {
            if ($record->conflict_code !== null) {
                continue;
            }

            if (! $readScope->isEligibleForMissingDetection($record)) {
                continue;
            }

            $ids[] = (string) $record->id;

            if (count($ids) >= $maxPerRun) {
                break;
            }
        }

        return $ids;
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
