<?php

namespace App\Services\ProductImport;

use App\Jobs\ProductImport\ApplyProductImportJob;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Workspace\WorkspacePermissions;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ProductImportApplier
{
    public const APPLY_PROGRESS_EVERY = 200;

    public const APPLY_STALE_SECONDS = 600;

    public function __construct(
        private readonly ProductImportWorkbench $workbench,
        private readonly ProductImportApplyEngine $engine,
        private readonly WorkspaceAuthorization $authorization,
    ) {}

    public function plan(User $user, Workspace $workspace, string $sessionId): ProductImportApplyPlan
    {
        $meta = $this->workbench->sessionInfo($user, $workspace, $sessionId);
        $this->assertDraftWithMapping($meta);
        $context = new ProductImportApplyContext($workspace, is_array($meta['mapping'] ?? null) ? $meta['mapping'] : []);

        $plan = $this->engine->plan(
            $context,
            $this->workbench->stagedApplyRows($user, $workspace, $sessionId),
            (string) ($meta['original_name'] ?? ''),
        );
        // A page opened again while the file is being applied must not change what the run is compared with.
        if (! in_array($meta['apply_status'] ?? 'none', ['running', 'done'], true)) {
            Storage::disk('local')->put($this->planPath($workspace, $user, $sessionId), json_encode($plan->seen, JSON_THROW_ON_ERROR));
        }

        return $plan;
    }

    public function applyStatus(User $user, Workspace $workspace, string $sessionId): array
    {
        $meta = $this->reconcileInterruptedRunningApply($user, $workspace, $sessionId);

        return $this->formatApplyStatus($meta);
    }

    public function dispatchApply(
        User $user,
        Workspace $workspace,
        string $sessionId,
        string $mappingStructureSignature,
        string $mappingContextFingerprint,
        ?bool $createsNew = null,
    ): void {
        $this->assertCanManageProducts($user, $workspace);
        $meta = $this->reconcileInterruptedRunningApply($user, $workspace, $sessionId);
        $this->assertDraftWithMapping($meta);
        $this->assertStructureSignature($meta, $mappingStructureSignature, $mappingContextFingerprint);

        $status = (string) ($meta['apply_status'] ?? 'none');
        if ($status === 'running') {
            throw new RuntimeException(__('product_import.apply.errors.running'));
        }
        if ($status === 'done') {
            throw new RuntimeException(__('product_import.apply.errors.already_done'));
        }

        if (! Storage::disk('local')->exists($this->planPath($workspace, $user, $sessionId))) {
            $this->plan($user, $workspace, $sessionId);
        }

        $rowCount = (int) ($meta['row_count'] ?? 0);
        $now = now()->toIso8601String();
        $this->workbench->writeSessionMeta($user, $workspace, $sessionId, [
            'create_new' => $createsNew,
            'apply_status' => 'running',
            'apply_started_at' => $now,
            'apply_progress_at' => $now,
            'apply_finished_at' => null,
            'apply_interrupted' => false,
            'apply_applied_by' => (string) $user->getAuthIdentifier(),
            'apply_progress' => [
                'processed' => 0,
                'created' => 0,
                'filled' => 0,
                'asked' => 0,
                'skipped' => 0,
                'warnings' => 0,
                'total' => $rowCount,
            ],
        ]);

        // Each apply run starts a fresh apply_report.jsonl; existing SKUs are skipped on retry.
        Storage::disk('local')->delete($this->reportLinesPath($workspace, $user, $sessionId));

        ApplyProductImportJob::dispatch(
            (string) $workspace->id,
            (string) $user->getAuthIdentifier(),
            $sessionId,
        );
    }

    /** @return list<int> created products */
    public function runApply(User $user, Workspace $workspace, string $sessionId): array
    {
        $this->assertCanManageProducts($user, $workspace);

        $lock = Cache::lock($this->lockKey($sessionId), 3600);
        if (! $lock->get()) {
            throw new RuntimeException(__('product_import.apply.errors.parallel'));
        }

        try {
            $meta = $this->workbench->sessionInfo($user, $workspace, $sessionId);
            if (($meta['apply_status'] ?? null) !== 'running') {
                $lock->release();

                return [];
            }

            $directory = $this->sessionDirectory($workspace, $user, $sessionId);
            $context = new ProductImportApplyContext($workspace, is_array($meta['mapping'] ?? null) ? $meta['mapping'] : []);
            $plan = json_decode((string) Storage::disk('local')->get($this->planPath($workspace, $user, $sessionId)), true);
            $context->expect(is_array($plan) ? $plan : null);
            $this->engine->learn($context, $this->workbench->stagedApplyRows($user, $workspace, $sessionId));
            $createsNew = (bool) ($meta['create_new'] ?? ($plan['rows'] ?? []) === []);
            $reportPath = $directory.'/apply_report.jsonl';
            $reportAbsolute = Storage::disk('local')->path($reportPath);
            $reportHandle = fopen($reportAbsolute, 'ab');
            if ($reportHandle === false) {
                throw new RuntimeException(__('product_import.apply.errors.report'));
            }

            $processed = 0;
            $created = 0;
            $skipped = 0;
            $filled = 0;
            $asked = 0;
            $warnings = 0;
            $lastProgressWrite = microtime(true);
            $seenSkus = [];
            $createdIds = [];

            try {
                foreach ($this->workbench->stagedApplyRows($user, $workspace, $sessionId) as $row) {
                    $outcome = $this->engine->applySingleRow($workspace, $context, $row, $seenSkus, $user, (string) ($meta['original_name'] ?? ''), $createsNew);
                    $processed++;
                    $asked += $outcome->asked;
                    if ($outcome->result === ProductImportApplyRowOutcome::RESULT_SKIPPED) {
                        $skipped++;
                    } elseif ($outcome->result === ProductImportApplyRowOutcome::RESULT_FILLED) {
                        $filled++;
                    } elseif ($outcome->result !== ProductImportApplyRowOutcome::RESULT_ASKED) {
                        $created++;
                        $createdIds[] = (int) $outcome->productId;
                        if ($outcome->result === ProductImportApplyRowOutcome::RESULT_CREATED_WITH_WARNINGS) {
                            $warnings++;
                        }
                    }

                    $reason = $outcome->reason;
                    if ($reason === '' && $outcome->warnings !== []) {
                        $reason = implode(' | ', $outcome->warnings);
                    }

                    fwrite($reportHandle, json_encode([
                        'source_row' => $outcome->sourceRow,
                        'sku' => $outcome->sku,
                        'result' => $this->resultLabel($outcome->result),
                        'reason' => $reason,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);

                    $shouldWriteProgress = $processed % self::APPLY_PROGRESS_EVERY === 0
                        || (microtime(true) - $lastProgressWrite) >= 2.0;

                    if ($outcome->result !== ProductImportApplyRowOutcome::RESULT_SKIPPED
                        && $outcome->sku !== null
                        && $outcome->sku !== ''
                        && in_array($outcome->result, [
                            ProductImportApplyRowOutcome::RESULT_CREATED,
                            ProductImportApplyRowOutcome::RESULT_CREATED_WITH_WARNINGS,
                        ], true)) {
                        $seenSkus[mb_strtolower($outcome->sku)] = $outcome->sourceRow;
                    }

                    if ($shouldWriteProgress) {
                        $lastProgressWrite = microtime(true);
                        $this->workbench->writeSessionMeta($user, $workspace, $sessionId, [
                            'apply_progress' => [
                                'processed' => $processed,
                                'created' => $created,
                                'filled' => $filled,
                                'asked' => $asked,
                                'skipped' => $skipped,
                                'warnings' => $warnings,
                                'total' => (int) ($meta['row_count'] ?? $processed),
                            ],
                            'apply_progress_at' => now()->toIso8601String(),
                        ]);
                    }
                }
            } finally {
                fclose($reportHandle);
            }

            $finishedAt = now()->toIso8601String();
            $this->workbench->writeSessionMeta($user, $workspace, $sessionId, [
                'apply_status' => 'done',
                'apply_finished_at' => $finishedAt,
                'apply_progress_at' => $finishedAt,
                'apply_progress' => [
                    'processed' => $processed,
                    'created' => $created,
                    'filled' => $filled,
                    'asked' => $asked,
                    'skipped' => $skipped,
                    'warnings' => $warnings,
                    'total' => (int) ($meta['row_count'] ?? $processed),
                ],
            ]);

            return $createdIds;
        } catch (Throwable $throwable) {
            $this->workbench->writeSessionMeta($user, $workspace, $sessionId, [
                'apply_status' => 'failed',
                'apply_finished_at' => now()->toIso8601String(),
            ]);

            throw $throwable;
        } finally {
            $lock->release();
        }
    }

    public function applyReportCsv(User $user, Workspace $workspace, string $sessionId): string
    {
        $meta = $this->workbench->sessionInfo($user, $workspace, $sessionId);
        $this->assertDraftWithMapping($meta);

        $path = $this->sessionDirectory($workspace, $user, $sessionId).'/apply_report.jsonl';
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            throw new RuntimeException(__('product_import.apply.errors.report_missing'));
        }

        $outcomes = [];
        $handle = fopen($disk->path($path), 'rb');
        if ($handle === false) {
            throw new RuntimeException(__('product_import.apply.errors.report_missing'));
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    $outcomes[] = $decoded;
                }
            }
        } finally {
            fclose($handle);
        }

        return $this->workbench->applyReportCsv($outcomes);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function formatApplyStatus(array $meta): array
    {
        $progress = is_array($meta['apply_progress'] ?? null) ? $meta['apply_progress'] : [];

        return [
            'status' => (string) ($meta['apply_status'] ?? 'none'),
            'interrupted' => (bool) ($meta['apply_interrupted'] ?? false),
            'progress' => [
                'processed' => (int) ($progress['processed'] ?? 0),
                'created' => (int) ($progress['created'] ?? 0),
                'filled' => (int) ($progress['filled'] ?? 0),
                'asked' => (int) ($progress['asked'] ?? 0),
                'skipped' => (int) ($progress['skipped'] ?? 0),
                'warnings' => (int) ($progress['warnings'] ?? 0),
                'total' => (int) ($progress['total'] ?? ($meta['row_count'] ?? 0)),
            ],
            'started_at' => $meta['apply_started_at'] ?? null,
            'finished_at' => $meta['apply_finished_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reconcileInterruptedRunningApply(User $user, Workspace $workspace, string $sessionId): array
    {
        $meta = $this->workbench->sessionInfo($user, $workspace, $sessionId);
        if (($meta['apply_status'] ?? '') !== 'running' || ! $this->isApplyHeartbeatStale($meta)) {
            return $meta;
        }

        $lock = Cache::lock($this->lockKey($sessionId), 3600);
        if (! $lock->get()) {
            return $meta;
        }

        try {
            $meta = $this->workbench->sessionInfo($user, $workspace, $sessionId);
            if (($meta['apply_status'] ?? '') !== 'running' || ! $this->isApplyHeartbeatStale($meta)) {
                return $meta;
            }

            $finishedAt = now()->toIso8601String();

            return $this->workbench->writeSessionMeta($user, $workspace, $sessionId, [
                'apply_status' => 'failed',
                'apply_finished_at' => $finishedAt,
                'apply_progress_at' => $finishedAt,
                'apply_interrupted' => true,
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function isApplyHeartbeatStale(array $meta): bool
    {
        $heartbeat = $meta['apply_progress_at'] ?? $meta['apply_started_at'] ?? null;
        if (! is_string($heartbeat) || trim($heartbeat) === '') {
            return false;
        }

        return now()->greaterThan(Carbon::parse($heartbeat)->addSeconds(self::APPLY_STALE_SECONDS));
    }

    private function resultLabel(string $result): string
    {
        return match ($result) {
            ProductImportApplyRowOutcome::RESULT_CREATED => __('product_import.apply.result.created'),
            ProductImportApplyRowOutcome::RESULT_CREATED_WITH_WARNINGS => __('product_import.apply.result.created_with_warnings'),
            ProductImportApplyRowOutcome::RESULT_FILLED => __('product_import.apply.result.filled'),
            ProductImportApplyRowOutcome::RESULT_ASKED => __('product_import.apply.result.asked'),
            default => __('product_import.apply.result.skipped'),
        };
    }

    private function lockKey(string $sessionId): string
    {
        return 'product-import:apply:'.$sessionId;
    }

    private function sessionDirectory(Workspace $workspace, User $user, string $sessionId): string
    {
        return 'product-imports/'.$workspace->getKey().'/'.$user->getAuthIdentifier().'/'.$sessionId;
    }

    private function reportLinesPath(Workspace $workspace, User $user, string $sessionId): string
    {
        return $this->sessionDirectory($workspace, $user, $sessionId).'/apply_report.jsonl';
    }

    private function planPath(Workspace $workspace, User $user, string $sessionId): string
    {
        return $this->sessionDirectory($workspace, $user, $sessionId).'/plan.json';
    }

    private function assertCanManageProducts(User $user, Workspace $workspace): void
    {
        if (! $this->authorization->allows($user, $workspace, WorkspacePermissions::MANAGE_PRODUCTS)) {
            throw new RuntimeException(__('product_import.apply.errors.forbidden'));
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function assertDraftWithMapping(array $meta): void
    {
        if (! ($meta['draft_ready'] ?? false) || ! is_array($meta['mapping'] ?? null)) {
            throw new RuntimeException(__('product_import.errors.draft_missing'));
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function assertStructureSignature(array $meta, string $mappingStructureSignature, string $mappingContextFingerprint): void
    {
        $stored = is_string($meta['mapping_structure_signature'] ?? null) ? $meta['mapping_structure_signature'] : '';

        $expectedContextFingerprint = hash('sha256', ($meta['id'] ?? '')."\0".$mappingStructureSignature);

        if (
            $stored === ''
            || ! hash_equals($stored, $mappingStructureSignature)
            || ! hash_equals($expectedContextFingerprint, $mappingContextFingerprint)
        ) {
            throw new RuntimeException(__('product_import.errors.source_changed'));
        }
    }
}
