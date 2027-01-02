<?php

namespace App\Filament\Pages\Sources\Concerns;

use App\Models\User;
use App\Services\Sources\Odoo\Exceptions\OdooAccessDeniedException;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooManualReadDispatchService;
use App\Services\Sources\Odoo\OdooProductReader;
use App\Services\Sources\Odoo\OdooReconciler;
use App\Services\Sources\Odoo\OdooSourceHealth;
use App\Services\Sources\Odoo\OdooSourceReadFromStartService;
use App\Services\Sources\Odoo\Write\OdooNameAutoReturn;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Sources\Odoo\OdooUiExceptionMapper;
use App\Support\Workspace\WorkspaceContext;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

trait InteractsWithOdooSourceHealth
{
    public ?array $healthView = null;

    public function dispatchReadFromStart(
        OdooManualReadDispatchService $dispatch,
        OdooDataSourceLocator $locator,
        OdooSourceReadFromStartService $fromStart,
    ): void {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);

        if ($source === null) {
            return;
        }

        try {
            $dispatch->dispatchFromStart($user, $workspace, $source, $fromStart);
            Notification::make()->title(__('odoo.health.read_from_start.queued'))->success()->send();
            $this->refreshOdooHealth();
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
        }
    }

    public function dispatchReadNow(OdooManualReadDispatchService $dispatch, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        $source = $locator->forWorkspace($workspace);

        if ($source === null) {
            return;
        }

        try {
            $dispatch->dispatch($user, $workspace, $source);
            Notification::make()->title(__('odoo.health.read_now.queued'))->success()->send();
            $this->refreshOdooHealth();
        } catch (\Throwable $throwable) {
            OdooUiExceptionMapper::notify($this, $throwable);
        }
    }

    public function refreshHealth(): void
    {
        $this->refreshOdooHealth();
    }

    public function acknowledgeShrink(OdooReconciler $reconciler, OdooDataSourceLocator $locator): void
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();
        if (! app(ConnectorAuthorization::class)->canManage($user, $workspace)) {
            OdooUiExceptionMapper::notify($this, new OdooAccessDeniedException);

            return;
        }

        $source = $locator->forWorkspace($workspace);
        if ($source === null) {
            return;
        }

        $reconciler->acknowledgeShrink($source, OdooProductReader::SCOPE_TEMPLATE);
        $reconciler->acknowledgeShrink($source, OdooProductReader::SCOPE_VARIANT);

        Notification::make()->title(__('odoo.health.shrink.acknowledged'))->success()->send();
        $this->refreshOdooHealth();
    }

    protected function refreshOdooHealth(): void
    {
        $workspace = app(WorkspaceContext::class)->current();
        $user = Auth::user();
        $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

        if ($source === null) {
            $this->healthView = null;

            return;
        }

        $canManage = $user instanceof User
            && app(ConnectorAuthorization::class)->canManage($user, $workspace);

        $health = app(OdooSourceHealth::class);
        $report = $health->for($source);

        $failingHours = null;
        foreach ($report->scopes as $scopeHealth) {
            if (! empty($scopeHealth['failing_since'])) {
                $since = CarbonImmutable::parse($scopeHealth['failing_since']);
                $failingHours = max($failingHours ?? 0, $since->diffInHours(CarbonImmutable::now()));
            }
        }

        $shrinkPercent = null;
        foreach ($report->scopes as $scopeHealth) {
            if (($scopeHealth['state'] ?? '') === 'reconcile_shrink_suspected') {
                $shrinkPercent = $scopeHealth['shrink_percent'] ?? null;
                break;
            }
        }

        $this->healthView = [
            'chip' => $health->chipStatus($source, $report),
            'queued' => $health->queuedUnlinkedCount($source),
            'dismissed' => $health->dismissedCount($source),
            'conflicts' => $health->openConflictCount($source),
            'last_success' => $health->lastSuccessfulReadAt($source)?->toIso8601String(),
            'next_read' => $health->nextScheduledReadAt($source)?->toIso8601String(),
            'key_warning' => $this->mostUrgentKeyWarning($report->keyWarnings),
            'scopes' => $report->scopes,
            'can_manage' => $canManage,
            'can_read_now' => $canManage && app(OdooManualReadDispatchService::class)->canDispatchNow($source),
            'failing_hours' => $failingHours,
            'silent_hours' => $health->silentHours($source),
            'shrink_percent' => $shrinkPercent,
            'waiting_names' => app(OdooNameAutoReturn::class)->waiting($source),
        ];
    }

    /**
     * @param  list<string>  $warnings
     */
    private function mostUrgentKeyWarning(array $warnings): ?string
    {
        foreach (['expired', '1', '7', '14'] as $level) {
            if (in_array($level, $warnings, true)) {
                return $level;
            }
        }

        return null;
    }
}
