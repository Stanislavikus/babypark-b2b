<?php

namespace App\Filament\Resources\ProductResource\Support;

use App\Models\Product;
use App\Models\User;
use App\Services\Sources\Odoo\OdooDataSourceLocator;
use App\Services\Sources\Odoo\OdooWriteSourceSettings;
use App\Services\Sources\Odoo\Write\OdooProductWriteBackService;
use App\Support\Connectors\ConnectorAuthorization;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

final class OdooWriteBackBulkAction
{
    public const MAX_SELECTED_RECORDS = 20;

    public static function make(): BulkAction
    {
        return BulkAction::make('odoo_write_back')
            ->label(__('odoo.products.bulk.odoo_write_back'))
            ->icon('heroicon-o-cloud-arrow-up')
            ->color('gray')
            ->deselectRecordsAfterCompletion()
            ->visible(function (): bool {
                $user = auth()->user();
                $workspace = app(WorkspaceContext::class)->current();

                if (! $user instanceof User || ! app(ConnectorAuthorization::class)->canManage($user, $workspace)) {
                    return false;
                }

                $source = app(OdooDataSourceLocator::class)->forWorkspace($workspace);

                return $source !== null && OdooWriteSourceSettings::from($source)->isOperational();
            })
            ->requiresConfirmation()
            ->modalHeading(__('odoo.products.bulk.odoo_write_back'))
            ->modalDescription(function (Collection $records): string {
                $preview = self::preview($records);

                return __('odoo.products.bulk.preview', [
                    'names' => $preview['names'],
                    'statuses' => $preview['statuses'],
                    'skipped' => $preview['skipped'],
                ]);
            })
            ->action(function (Collection $records): void {
                $user = auth()->user();
                abort_unless($user instanceof User, 403);

                $workspace = app(WorkspaceContext::class)->current();
                $service = app(OdooProductWriteBackService::class);

                $limited = $records->take(self::MAX_SELECTED_RECORDS);
                $accepted = ['name' => 0, 'status' => 0];
                $skipped = 0;
                $attention = 0;

                foreach ($limited as $record) {
                    if (! $record instanceof Product) {
                        continue;
                    }

                    $pair = $service->pushAll($user, $workspace, $record, dryRun: false);
                    foreach ($pair as $part => $result) {
                        if ($result->kind === 'skipped') {
                            $skipped++;
                        } elseif ($result->isAccepted()) {
                            $accepted[$part]++;
                        } else {
                            $attention++;
                        }
                    }
                }

                Notification::make()
                    ->title(__('odoo.products.bulk.finished_title'))
                    ->body(__('odoo.products.bulk.finished_body', [
                        'names' => $accepted['name'],
                        'statuses' => $accepted['status'],
                        'skipped' => $skipped,
                        'attention' => $attention,
                    ]))
                    ->status($attention === 0 ? 'success' : 'warning')
                    ->send();
            });
    }

    /**
     * @param  Collection<int, Product>  $records
     * @return array{names:int,statuses:int,skipped:int}
     */
    private static function preview(Collection $records): array
    {
        $user = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();

        if (! $user instanceof User) {
            return ['names' => 0, 'statuses' => 0, 'skipped' => (int) $records->count()];
        }

        $service = app(OdooProductWriteBackService::class);
        $names = 0;
        $statuses = 0;
        $skipped = 0;

        foreach ($records->take(self::MAX_SELECTED_RECORDS) as $record) {
            if (! $record instanceof Product) {
                continue;
            }

            $pair = $service->pushAll($user, $workspace, $record, dryRun: true);
            foreach ($pair as $part => $result) {
                if ($result->kind === 'skipped') {
                    $skipped++;
                } elseif ($part === 'name') {
                    $names++;
                } else {
                    $statuses++;
                }
            }
        }

        return ['names' => $names, 'statuses' => $statuses, 'skipped' => $skipped];
    }
}
