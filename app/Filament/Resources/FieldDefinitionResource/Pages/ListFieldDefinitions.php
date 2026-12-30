<?php

namespace App\Filament\Resources\FieldDefinitionResource\Pages;

use App\Enums\MeasureOrigin;
use App\Filament\Resources\FieldDefinitionResource;
use App\Filament\Resources\FieldDefinitionResource\Livewire\FieldMeasurePanel;
use App\Models\FieldDefinition;
use App\Support\Fields\MeasureUnits;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class ListFieldDefinitions extends ListRecords
{
    protected static string $resource = FieldDefinitionResource::class;

    /** A link to the unit of one field. */
    #[Url(as: 'field')]
    public ?string $measuredField = null;

    /** @var Collection<int, FieldDefinition>|null */
    private ?Collection $numericFields = null;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('units')
                ->label(__('field_measure.dictionary'))
                ->icon('heroicon-o-book-open')
                ->color('gray')
                ->slideOver()
                ->modalContent(fn (): View => $this->dictionary())
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('field_measure.close')),
            CreateAction::make()
                ->label('Створити поле')
                ->visible(fn (): bool => FieldDefinitionResource::getCreateAuthorizationResponse()->allowed()),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Group::make([
                Group::make(parent::content($schema)->getComponents(withHidden: true)),
                LivewireComponent::make(FieldMeasurePanel::class, fn (): array => ['fieldId' => $this->measuredField, 'queue' => $this->measuredFields()])->key('field-measure')
                    ->visible(fn (): bool => $this->isMeasuring()),
            ])->extraAttributes(['class' => 'bp-brand-workspace']),
        ]);
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make(__('field_measure.tabs.all'))->badge(fn (): int => FieldDefinitionResource::getEloquentQuery()->count())];
        foreach (['numbers', 'missing', 'safety'] as $name) {
            $tabs[$name] = Tab::make(__('field_measure.tabs.'.$name))
                ->badge(fn (): int => $this->fieldsOf($name)->count())
                ->badgeColor($name === 'missing' && $this->fieldsOf($name)->isNotEmpty() ? 'warning' : null)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereKey($this->fieldsOf($name)->modelKeys()));
        }

        return $tabs;
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return $this->measuredField === null ? 'all' : 'numbers';
    }

    /** The tabs of numbers show the panel of units beside the list. */
    public function isMeasuring(): bool
    {
        return $this->activeTab !== null && $this->activeTab !== 'all';
    }

    /** @return list<string> the numeric fields of the list in its order, all its pages */
    private function measuredFields(): array
    {
        $numbers = $this->fieldsOf('numbers')->modelKeys();

        return array_values(array_intersect(array_map(strval(...), $this->getFilteredSortedTableQuery()->pluck('id')->all()), $numbers));
    }

    public function openMeasure(string $record): void
    {
        $this->dispatch('field-measure-open', fieldId: $record)->to(FieldMeasurePanel::class);
    }

    #[On('field-measure-saved')]
    public function measureSaved(): void
    {
        unset($this->cachedTabs);
        $this->numericFields = null;
        $this->flushCachedTableRecords();
    }

    /** @return Collection<int, FieldDefinition> */
    private function fieldsOf(string $tab): Collection
    {
        $this->numericFields ??= FieldDefinitionResource::numericFields();

        return $this->numericFields->filter(static fn (FieldDefinition $field): bool => match ($tab) {
            'missing' => $field->measureOrigin() === MeasureOrigin::Missing,
            'safety' => $field->is_safety,
            default => true,
        });
    }

    private function dictionary(): View
    {
        $locale = app()->getLocale();
        $families = [];
        foreach (MeasureUnits::options($locale) as $family => $units) {
            foreach ($units as $unit => $name) {
                $families[$family][] = ['name' => $name, 'words' => MeasureUnits::examples($unit, $locale)];
            }
        }

        return view('filament.measure-dictionary', ['families' => $families, 'units' => array_sum(array_map(count(...), $families)), 'spellings' => MeasureUnits::spellingCount()]);
    }
}
