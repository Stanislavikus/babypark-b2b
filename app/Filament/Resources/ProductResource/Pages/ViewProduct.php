<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Concerns\HasMarginFormatToggle;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\Concerns\InteractsWithOdooWriteBackRetries;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewProduct extends ViewRecord
{
    use HasMarginFormatToggle;
    use InteractsWithOdooWriteBackRetries;

    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->url(fn (): string => ProductResource::getUrl('edit', [
                    'record' => $this->getRecord(),
                    ...ProductResource::listContextParameters(),
                ])),
        ];
    }
}
