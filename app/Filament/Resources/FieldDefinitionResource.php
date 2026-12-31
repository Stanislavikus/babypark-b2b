<?php

namespace App\Filament\Resources;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Enums\MeasureOrigin;
use App\Filament\Resources\FieldDefinitionResource\Pages\CreateFieldDefinition;
use App\Filament\Resources\FieldDefinitionResource\Pages\EditFieldDefinition;
use App\Filament\Resources\FieldDefinitionResource\Pages\ListFieldDefinitions;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class FieldDefinitionResource extends Resource
{
    public const MEASURE_FIELDS = ['unit', 'tolerance_percent', 'is_safety', 'other_measures'];

    protected static ?string $model = FieldDefinition::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static string|\UnitEnum|null $navigationGroup = 'Система';

    protected static ?string $navigationLabel = 'Поля товару';

    protected static ?string $modelLabel = 'поле товару';

    protected static ?string $pluralModelLabel = 'Поля товару';

    protected static ?int $navigationSort = 11;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['fieldBindings'])
            ->whereHas('fieldBindings', fn (Builder $query) => $query->whereIn('object_type', [
                FieldObjectType::Product,
                FieldObjectType::ProductVariant,
            ]));
    }

    /** @return Collection<int, FieldDefinition> fields of products whose value is a number */
    public static function numericFields(): Collection
    {
        return static::getEloquentQuery()->whereIn('data_type', AttributeDataType::measurable())->orderBy('code')->get();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Видимість')
                    ->schema([
                        Toggle::make('visibility_settings.admin')
                            ->label('Показувати в адмінці')
                            ->disabled(fn (FieldDefinition $record): bool => $record->visibilityRestricted())
                            ->dehydrated(fn (FieldDefinition $record): bool => ! $record->visibilityRestricted()),

                        Toggle::make('visibility_settings.b2b')
                            ->label('Показувати в B2B')
                            ->disabled(fn (FieldDefinition $record): bool => $record->visibilityRestricted())
                            ->dehydrated(fn (FieldDefinition $record): bool => ! $record->visibilityRestricted()),
                    ])
                    ->columns(2)
                    ->visible(fn (?FieldDefinition $record): bool => $record !== null),

                static::bindingSection('Товар', FieldObjectType::Product),
                static::bindingSection('Варіант', FieldObjectType::ProductVariant),
            ]);
    }

    /** @return list<Component> what belongs to a number: its unit and how far two sources may differ */
    public static function measureComponents(): array
    {
        // The type is a field of the form only while a field is being created.
        $isNumeric = static function (Get $get, ?FieldDefinition $record): bool {
            $type = $record->data_type ?? $get('data_type');

            return in_array($type instanceof AttributeDataType ? $type : AttributeDataType::tryFrom((string) $type), AttributeDataType::measurable(), true);
        };

        return [
            Select::make('unit')
                ->label(__('field_measure.unit'))
                ->options([MeasureUnits::NONE => __('field_measure.without'), ...MeasureUnits::options(app()->getLocale())])
                ->searchable()
                ->native(false)
                ->placeholder(function (Get $get, ?FieldDefinition $record): string {
                    $labels = $record->localized_labels ?? $get('localized_labels') ?? [];
                    $unit = $record === null ? MeasureUnits::fromLabels($labels) : $record->automaticUnit();
                    $isCountless = $unit === null && ($record?->scope === AttributeScope::System || MeasureUnits::isCountless($labels));

                    return $unit === null && ! $isCountless
                        ? __('field_measure.not_found')
                        : __('field_measure.automatic', ['unit' => $unit === null ? mb_strtolower(__('field_measure.without')) : MeasureUnits::symbol($unit, app()->getLocale())]);
                })
                ->visible($isNumeric),

            TextInput::make('tolerance_percent')
                ->label(__('field_measure.tolerance_field'))
                ->numeric()
                ->minValue(0)
                ->maxValue(100)
                ->default(0)
                ->required()
                ->disabled(fn (Get $get): bool => (bool) $get('is_safety'))
                ->helperText(__('field_measure.tolerance_help'))
                ->visible($isNumeric),

            TagsInput::make('other_measures')
                ->label(__('field_measure.other_measures'))
                ->helperText(__('field_measure.other_measures_help'))
                ->placeholder(__('field_measure.other_measures_add'))
                ->nestedRecursiveRules(['string', 'min:3', 'max:60'])
                ->visible($isNumeric),

            Toggle::make('is_safety')
                ->label(__('field_measure.is_safety'))
                ->helperText(__('field_measure.safety_help'))
                ->live()
                ->afterStateUpdated(fn (bool $state, Set $set) => $state ? $set('tolerance_percent', 0) : null)
                ->visible($isNumeric),
        ];
    }

    private static function bindingSection(string $label, FieldObjectType $objectType): Section
    {
        return Section::make($label)
            ->schema([
                TextInput::make("binding_{$objectType->value}.storage_path")
                    ->label('Шлях зберігання')
                    ->disabled(),

                TextInput::make("binding_{$objectType->value}.field_group")
                    ->label('Група')
                    ->formatStateUsing(fn (?string $state): string => config('attribute_dictionary.groups.'.$state, $state ?? '—'))
                    ->disabled(),

                Toggle::make("binding_{$objectType->value}.is_required")
                    ->label('Обов\'язкове'),

                Toggle::make("binding_{$objectType->value}.is_filterable")
                    ->label('Фільтрувати'),

                Toggle::make("binding_{$objectType->value}.is_sortable")
                    ->label('Сортувати'),

                TextInput::make("binding_{$objectType->value}.sort_order")
                    ->label('Порядок')
                    ->numeric(),
            ])
            ->columns(2)
            ->visible(fn (?FieldDefinition $record): bool => $record?->fieldBindings
                ->contains(fn (FieldBinding $binding): bool => $binding->object_type === $objectType) ?? false);
    }

    public static function table(Table $table): Table
    {
        $isMeasuring = static fn (HasTable $livewire): bool => $livewire instanceof ListFieldDefinitions && $livewire->isMeasuring();

        return $table
            ->recordUrl(fn (FieldDefinition $record, HasTable $livewire): ?string => ! $isMeasuring($livewire) && self::canEditRecord($record) ? self::getUrl('edit', ['record' => $record]) : null)
            ->recordAction(fn (HasTable $livewire): ?string => $isMeasuring($livewire) ? 'openMeasure' : null)
            ->recordClasses(fn (HasTable $livewire): ?string => $isMeasuring($livewire) ? 'bp-measure-row' : null)
            ->columns([
                TextColumn::make('localized_label')
                    ->description(fn (FieldDefinition $record, HasTable $livewire): ?string => $isMeasuring($livewire) ? $record->code : null)
                    ->label('Назва поля')
                    ->state(fn (FieldDefinition $record): string => $record->localizedLabel())
                    ->searchable(query: function ($query, string $search) {
                        $query->where('localized_labels->uk', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    })
                    ->sortable(query: function ($query, string $direction) {
                        $query->orderBy(
                            FieldBinding::query()
                                ->select('sort_order')
                                ->whereColumn('field_bindings.field_definition_id', 'field_definitions.id')
                                ->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant])
                                ->orderBy('sort_order')
                                ->limit(1),
                            $direction
                        );
                    }),

                TextColumn::make('data_type')
                    ->label('Тип')
                    ->badge()
                    ->hidden($isMeasuring)
                    ->formatStateUsing(fn ($state) => $state?->label() ?? (string) $state)
                    ->sortable(),

                TextColumn::make('measure_unit')
                    ->label('Одиниця')
                    ->badge()
                    ->color('info')
                    ->state(fn (FieldDefinition $record): ?string => ($unit = $record->measureUnit()) === null ? null : MeasureUnits::symbol($unit, app()->getLocale()))
                    ->placeholder('—'),

                TextColumn::make('measure_origin')
                    ->label(__('field_measure.origin'))
                    ->badge()
                    ->state(fn (FieldDefinition $record): ?MeasureOrigin => $record->measureOrigin())
                    ->visible($isMeasuring),

                TextColumn::make('tolerance_percent')
                    ->label(__('field_measure.tolerance'))
                    ->state(fn (FieldDefinition $record): string => ($percent = $record->automaticTolerancePercent()) === 0.0
                        ? __('field_measure.exact')
                        : __('field_measure.up_to', ['percent' => str_replace('.', ',', (string) $percent)]))
                    ->icon(fn (FieldDefinition $record): ?string => $record->is_safety ? 'heroicon-m-shield-check' : null)
                    ->iconColor('danger')
                    ->tooltip(fn (FieldDefinition $record): ?string => $record->is_safety ? __('field_measure.is_safety') : null)
                    ->visible($isMeasuring),

                TextColumn::make('computed_value_level')
                    ->hidden($isMeasuring)
                    ->label('Product / Variant / Both')
                    ->state(fn (FieldDefinition $record): string => $record->computedValueLevelLabel()),

                TextColumn::make('field_group')
                    ->label('Група')
                    ->hidden($isMeasuring)
                    ->state(function (FieldDefinition $record): string {
                        $group = $record->fieldBindings
                            ->first(fn (FieldBinding $b) => in_array($b->object_type, [FieldObjectType::Product, FieldObjectType::ProductVariant], true))
                            ?->field_group;

                        return config('attribute_dictionary.groups.'.$group, $group ?? '—');
                    }),

                TextColumn::make('scope')
                    ->label('Походження поля')
                    ->hidden($isMeasuring)
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->label() ?? (string) $state)
                    ->sortable(),

                IconColumn::make('visibility_settings.admin')
                    ->label('Показувати в адмінці')
                    ->boolean()
                    ->hidden($isMeasuring)
                    ->state(fn (FieldDefinition $record): bool => (bool) ($record->fieldBindings->first()?->visibility_settings['admin'] ?? false)),

                IconColumn::make('visibility_settings.b2b')
                    ->label('Показувати в B2B')
                    ->boolean()
                    ->hidden($isMeasuring)
                    ->state(fn (FieldDefinition $record): bool => (bool) ($record->fieldBindings->first()?->visibility_settings['b2b'] ?? false)),

                TextColumn::make('status')
                    ->hidden($isMeasuring)
                    ->label('Статус')
                    ->badge()
                    ->color(fn ($state) => $state === AttributeStatus::Active ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state) => $state?->label() ?? (string) $state)
                    ->sortable(),
            ])
            ->defaultSort('code')
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('scope')
                    ->label('Походження поля')
                    ->options(collect(AttributeScope::cases())->mapWithKeys(fn (AttributeScope $scope) => [$scope->value => $scope->label()])->all()),

                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(collect(AttributeStatus::cases())->mapWithKeys(fn (AttributeStatus $status) => [$status->value => $status->label()])->all()),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (FieldDefinition $record, HasTable $livewire): bool => ! $isMeasuring($livewire) && self::canEditRecord($record)),
            ])
            ->toolbarActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListFieldDefinitions::route('/'),
            'create' => CreateFieldDefinition::route('/create'),
            'edit' => EditFieldDefinition::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function productFieldGroupOptions(): array
    {
        return collect(config('attribute_dictionary.groups'))
            ->except(['contacts', 'commercial_terms'])
            ->all();
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        $user = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();

        if (! $user instanceof User || ! $workspace instanceof Workspace) {
            return Response::deny();
        }

        return app(FieldDefinitionGovernance::class)->creatableScopes($user, $workspace) !== []
            ? Response::allow()
            : Response::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        if (! $record instanceof FieldDefinition) {
            return Response::deny();
        }

        return self::canEditRecord($record)
            ? Response::allow()
            : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return Response::deny();
    }

    public static function canEditRecord(FieldDefinition $record): bool
    {
        $user = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();

        if (! $user instanceof User || ! $workspace instanceof Workspace) {
            return false;
        }

        return app(FieldDefinitionGovernance::class)->canEdit($user, $workspace, $record);
    }
}
