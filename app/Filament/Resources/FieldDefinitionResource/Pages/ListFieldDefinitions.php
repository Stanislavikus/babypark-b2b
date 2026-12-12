<?php

namespace App\Filament\Resources\FieldDefinitionResource\Pages;

use App\Filament\Resources\FieldDefinitionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFieldDefinitions extends ListRecords
{
    protected static string $resource = FieldDefinitionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Створити поле')
                ->visible(fn (): bool => FieldDefinitionResource::getCreateAuthorizationResponse()->allowed()),
        ];
    }
}
