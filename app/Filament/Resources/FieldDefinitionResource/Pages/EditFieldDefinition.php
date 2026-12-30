<?php

namespace App\Filament\Resources\FieldDefinitionResource\Pages;

use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Filament\Resources\FieldDefinitionResource;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;

class EditFieldDefinition extends EditRecord
{
    protected static string $resource = FieldDefinitionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('measure')
                ->label(__('field_measure.title'))
                ->icon('heroicon-o-scale')
                ->color('gray')
                ->visible(fn (): bool => $this->getRecord()->isNumeric())
                ->url(fn (): string => FieldDefinitionResource::getUrl('index', ['field' => $this->getRecord()->getKey()])),
            Action::make('archive')
                ->label('Архівувати')
                ->color('warning')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->canArchive())
                ->action(function (): void {
                    $actor = auth()->user();
                    $workspace = app(WorkspaceContext::class)->current();
                    $record = $this->getRecord();

                    if (! $actor instanceof User || ! $workspace instanceof Workspace || ! $record instanceof FieldDefinition) {
                        throw new AuthorizationException('This action is unauthorized.');
                    }

                    try {
                        app(FieldDefinitionMutationService::class)->archive($actor, $workspace, $record);
                    } catch (\Throwable $exception) {
                        Notification::make()
                            ->title('Не вдалося архівувати')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Поле архівовано')
                        ->success()
                        ->send();

                    $this->redirect(FieldDefinitionResource::getUrl('index'));
                }),
        ];
    }

    private function canArchive(): bool
    {
        $actor = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();
        $record = $this->getRecord();

        if (! $actor instanceof User || ! $workspace instanceof Workspace || ! $record instanceof FieldDefinition) {
            return false;
        }

        return $record->status === AttributeStatus::Active
            && app(FieldDefinitionGovernance::class)->canArchive($actor, $workspace, $record);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var FieldDefinition $record */
        $record = $this->getRecord();

        foreach ([FieldObjectType::Product, FieldObjectType::ProductVariant] as $objectType) {
            $binding = $record->fieldBindings->firstWhere('object_type', $objectType);

            if ($binding !== null) {
                $data["binding_{$objectType->value}"] = $binding->only([
                    'storage_path',
                    'field_group',
                    'is_required',
                    'is_filterable',
                    'is_sortable',
                    'sort_order',
                    'visibility_settings',
                ]);
            }
        }

        $firstBinding = $record->fieldBindings->first();

        if ($firstBinding !== null) {
            $data['visibility_settings'] = $firstBinding->visibility_settings;
        }

        return $data;
    }

    protected function handleRecordUpdate($record, array $data): FieldDefinition
    {
        /** @var FieldDefinition $record */
        $actor = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();

        if (! $actor instanceof User || ! $workspace instanceof Workspace) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! app(FieldDefinitionGovernance::class)->canEdit($actor, $workspace, $record)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        foreach ([FieldObjectType::Product, FieldObjectType::ProductVariant] as $objectType) {
            $bindingData = $data["binding_{$objectType->value}"] ?? null;

            if ($bindingData === null) {
                continue;
            }

            /** @var FieldBinding|null $binding */
            $binding = $record->fieldBindings->firstWhere('object_type', $objectType);

            if ($binding === null) {
                continue;
            }

            $visibility = $data['visibility_settings'] ?? $binding->visibility_settings;

            $binding->update([
                'is_required' => $bindingData['is_required'] ?? $binding->is_required,
                'is_filterable' => $bindingData['is_filterable'] ?? $binding->is_filterable,
                'is_sortable' => $bindingData['is_sortable'] ?? $binding->is_sortable,
                'sort_order' => $bindingData['sort_order'] ?? $binding->sort_order,
                'visibility_settings' => $visibility,
            ]);
        }

        $record->update(collect($data)->only([
            'status',
        ])->all());

        return $record->refresh();
    }
}
