<?php

namespace App\Filament\Resources\ProductResource\Pages\Concerns;

use App\Models\Product;
use App\Models\User;
use App\Services\Sources\Odoo\Write\OdooNameWriteBackService;
use App\Services\Sources\Odoo\Write\OdooStatusWriteBackService;
use App\Services\Sources\Odoo\Write\OdooWriteOperationPresenter;
use App\Support\Workspace\WorkspaceContext;
use Filament\Notifications\Notification;

trait InteractsWithOdooWriteBackRetries
{
    public function retryOdooNameWriteBack(): void
    {
        $this->retryOdooWriteBack('name');
    }

    public function retryOdooStatusWriteBack(): void
    {
        $this->retryOdooWriteBack('status');
    }

    private function retryOdooWriteBack(string $which): void
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return;
        }

        $record = $this->getRecord();
        if (! $record instanceof Product) {
            return;
        }

        $workspace = app(WorkspaceContext::class)->current();

        $result = $which === 'name'
            ? app(OdooNameWriteBackService::class)->push($user, $workspace, $record)
            : app(OdooStatusWriteBackService::class)->push($user, $workspace, $record);

        Notification::make()
            ->title(__('odoo.product.notifications.retry_finished'))
            ->body(app(OdooWriteOperationPresenter::class)->resultLabel($result))
            ->status($result->isAccepted() ? 'success' : 'warning')
            ->send();
    }
}
