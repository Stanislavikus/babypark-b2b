<?php

namespace App\Filament\Resources;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Enums\FieldOrigin;
use App\Enums\MeasureOrigin;
use App\Filament\Resources\FieldDefinitionResource\Pages\CreateFieldDefinition;
use App\Filament\Resources\FieldDefinitionResource\Pages\EditFieldDefinition;
use App\Filament\Resources\FieldDefinitionResource\Pages\ListFieldDefinitions;
use App\Models\ConnectorAccount;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\FieldMapping;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspaceContext;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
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
            ->with(['fieldBindings.fieldMappings.syncConfiguration.connectorAccount', 'createdByConnectorAccount'])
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

    /**
     * @param  (Closure(): ?FieldDefinition)|null  $draft  the field with what is typed on the screen
     * @return list<Component> what belongs to a number: its unit and how far two sources may differ
     */
    public static function measureComponents(?Closure $draft = null): array
    {
        // A field that is being created has only what is in the form.
        $field = static fn (Get $get, ?FieldDefinition $record): FieldDefinition => ($draft === null ? null : $draft()) ?? $record
            ?? new FieldDefinition(['localized_labels' => array_filter((array) $get('localized_labels')), 'data_type' => AttributeDataType::Decimal, 'code' => (string) $get('code'), 'scope' => AttributeScope::WorkspaceCustom]);
        // The type is a field of the form only while a field is being created.
        $isNumeric = static function (Get $get, ?FieldDefinition $record): bool {
            $type = $record->data_type ?? $get('data_type');

            return in_array($type instanceof AttributeDataType ? $type : AttributeDataType::tryFrom((string) $type), AttributeDataType::measurable(), true);
        };

        return [
            Select::make('unit')
                ->label(__('field_measure.unit'))
                ->options(static fn (Get $get, ?FieldDefinition $record): array => [MeasureUnits::NONE => __('field_measure.without'), ...MeasureUnits::options(app()->getLocale(), $field($get, $record)->allowedUnits())])
                ->helperText(static fn (Get $get, ?FieldDefinition $record): ?string => $field($get, $record)->unitHelp())
                ->searchable()
                ->native(false)
                ->placeholder(static function (Get $get, ?FieldDefinition $record) use ($field): string {
                    $automatic = $field($get, $record)->fill(['unit' => null]);
                    $unit = $automatic->automaticUnit();

                    return $automatic->measureOrigin() === MeasureOrigin::Missing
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

    /**
     * The unit in which an attribute of a channel expects the number. The same in the card of a field and in a new mapping.
     *
     * @param  Closure(): ?FieldDefinition  $field
     * @param  Closure(): ?string  $stated  the unit the attribute names itself; it is used when nobody chooses another
     * @param  string|null  $current  the unit saved now
     */
    public static function channelUnit(string $name, Closure $field, Closure $stated, ?string $current = null): Select
    {
        $catalogue = static fn (): ?string => $field()?->measureUnit();
        $symbol = static fn (string $unit): string => MeasureUnits::symbol($unit, app()->getLocale());

        return Select::make($name)
            ->options(static fn (): array => ($unit = $catalogue() ?? $current ?? $stated()) === null ? [] : MeasureUnits::options(app()->getLocale(), [$unit, ...MeasureUnits::comparable($unit)]))
            ->searchable()
            ->native(false)
            ->live()
            ->placeholder(static fn (): string => match (true) {
                ($says = $stated()) !== null => __('field_card.automatic_unit', ['unit' => $symbol($says)]),
                ($unit = $catalogue()) !== null => __('field_card.same_unit_named', ['unit' => $symbol($unit)]),
                default => __('field_card.same_unit'),
            })
            ->helperText(static function (?string $state) use ($catalogue, $stated, $symbol): string {
                $from = $catalogue();
                $says = $stated();
                $to = filled($state) ? $state : $says;
                $hint = $says === null ? '' : ' '.__('field_card.stated', ['unit' => $symbol($says)]);
                if ($from === null) {
                    return __($to === null ? 'field_card.no_unit' : 'field_card.unknown_unit').$hint;
                }
                if ($to !== null && ! MeasureUnits::isConvertible($from, $to)) {
                    return __('field_card.other_measure', ['unit' => $symbol($to)]);
                }
                $value = $to === null || $to === $from ? null : MeasureUnits::convert(32, $from, $to);

                return ($value === null ? __('field_card.sends_same') : __('field_card.sends', [
                    'from' => '32 '.$symbol($from),
                    'to' => str_replace('.', ',', rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.')).' '.$symbol($to),
                ])).$hint;
            });
    }

    public static function table(Table $table): Table
    {
        $isMeasuring = static fn (HasTable $livewire): bool => $livewire instanceof ListFieldDefinitions && $livewire->isMeasuring();

        return $table
            ->recordUrl(null)
            ->recordAction('openMeasure')
            ->recordClasses('bp-measure-row')
            ->columns([
                TextColumn::make('localized_label')
                    ->description(fn (FieldDefinition $record): string => $record->code)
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

                TextColumn::make('measure_unit')
                    ->label('Одиниця')
                    ->badge()
                    ->color('info')
                    ->state(fn (FieldDefinition $record): ?string => ($unit = $record->measureUnit()) === null ? null : MeasureUnits::symbol($unit, app()->getLocale()))
                    ->placeholder('—'),

                TextColumn::make('origin')
                    ->label(__('field_card.origin'))
                    ->badge()
                    ->state(fn (FieldDefinition $record): string => self::originLabel($record))
                    ->color(fn (FieldDefinition $record): string => $record->origin()->getColor())
                    ->wrap()
                    ->tooltip(fn (FieldDefinition $record): ?string => $record->origin() === FieldOrigin::Unknown ? __('field_card.origin_unknown_help') : null)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderByRaw("case when scope <> 'workspace_custom' then 'a' else coalesce(created_via, 'z') end ".($direction === 'desc' ? 'desc' : 'asc'))
                        ->orderBy(ConnectorAccount::withoutWorkspaceScope()->select('name')->whereColumn('connector_accounts.id', 'field_definitions.created_by_connector_account_id'), $direction)),

                TextColumn::make('channels')
                    ->label(__('field_card.channel'))
                    ->badge()
                    ->color('gray')
                    ->state(fn (FieldDefinition $record): array => self::channelNames($record))
                    ->placeholder(__('field_card.no_channel'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(self::channelsOfField()->selectRaw('min(connector_accounts.name)'), $direction)),

                TextColumn::make('data_type')
                    ->label('Тип')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->label() ?? (string) $state)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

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
                    ->label('Рівень')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (FieldDefinition $record): string => $record->computedValueLevelLabel()),

                TextColumn::make('field_group')
                    ->label('Група')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(function (FieldDefinition $record): string {
                        $group = $record->fieldBindings
                            ->first(fn (FieldBinding $b) => in_array($b->object_type, [FieldObjectType::Product, FieldObjectType::ProductVariant], true))
                            ?->field_group;

                        return config('attribute_dictionary.groups.'.$group, $group ?? '—');
                    }),

                TextColumn::make('scope')
                    ->label('Кому належить')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state?->label() ?? (string) $state)
                    ->sortable(),

                IconColumn::make('visibility_settings.admin')
                    ->label('Показувати в адмінці')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->boolean()
                    ->state(fn (FieldDefinition $record): bool => (bool) ($record->fieldBindings->first()?->visibility_settings['admin'] ?? false)),

                IconColumn::make('visibility_settings.b2b')
                    ->label('Показувати в B2B')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->boolean()
                    ->state(fn (FieldDefinition $record): bool => (bool) ($record->fieldBindings->first()?->visibility_settings['b2b'] ?? false)),

                TextColumn::make('status')
                    ->label('Статус')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->badge()
                    ->color(fn ($state) => $state === AttributeStatus::Active ? 'success' : 'gray')
                    ->formatStateUsing(fn ($state) => $state?->label() ?? (string) $state)
                    ->sortable(),
            ])
            ->defaultSort('code')
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('origin')
                    ->label(__('field_card.origin'))
                    ->options(collect(FieldOrigin::cases())->mapWithKeys(fn (FieldOrigin $origin): array => [$origin->value => $origin->getLabel()])->all())
                    ->query(fn (Builder $query, array $data): Builder => match (FieldOrigin::tryFrom((string) ($data['value'] ?? ''))) {
                        null => $query,
                        FieldOrigin::Platform => $query->where('scope', '<>', AttributeScope::WorkspaceCustom),
                        FieldOrigin::Unknown => $query->where('scope', AttributeScope::WorkspaceCustom)->whereNull('created_via'),
                        default => $query->where('scope', AttributeScope::WorkspaceCustom)->where('created_via', $data['value']),
                    }),

                SelectFilter::make('channel')
                    ->label(__('field_card.channel'))
                    ->options(fn (): array => ['none' => __('field_card.no_channel'), ...ConnectorAccount::query()->whereHas('syncConfigurations.fieldMappings')->orderBy('name')->pluck('name', 'id')->all()])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'none' => $query->whereNotExists(self::channelsOfField()->toBase()),
                        default => $query->whereExists(self::channelsOfField()->where('connector_accounts.id', $data['value'])->toBase()),
                    }),

                SelectFilter::make('scope')
                    ->label('Кому належить')
                    ->options(collect(AttributeScope::cases())->mapWithKeys(fn (AttributeScope $scope) => [$scope->value => $scope->label()])->all()),

                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(collect(AttributeStatus::cases())->mapWithKeys(fn (AttributeStatus $status) => [$status->value => $status->label()])->all()),
            ])
            ->toolbarActions([]);
    }

    public static function originLabel(FieldDefinition $field): string
    {
        $account = $field->origin() === FieldOrigin::Connector ? $field->createdByConnectorAccount?->name : null;

        return $account ?? $field->origin()->getLabel();
    }

    /** @return list<string> */
    private static function channelNames(FieldDefinition $field): array
    {
        return $field->fieldBindings->flatMap->fieldMappings
            ->map(static fn (FieldMapping $mapping): ?string => $mapping->syncConfiguration?->connectorAccount?->name)
            ->filter()->unique()->sort()->values()->all();
    }

    /** Channels of this company into which a field of the list goes. */
    private static function channelsOfField(): Builder
    {
        return ConnectorAccount::query()
            ->join('sync_configurations', 'sync_configurations.connector_account_id', '=', 'connector_accounts.id')
            ->join('field_mappings', 'field_mappings.sync_configuration_id', '=', 'sync_configurations.id')
            ->join('field_bindings as mapped_bindings', 'mapped_bindings.id', '=', 'field_mappings.field_binding_id')
            ->whereColumn('mapped_bindings.field_definition_id', 'field_definitions.id');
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
