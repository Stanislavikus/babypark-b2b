<?php

namespace App\Filament\Resources\FieldDefinitionResource\Livewire;

use App\Enums\AttributeStatus;
use App\Enums\FieldObjectType;
use App\Enums\MeasureOrigin;
use App\Filament\Resources\FieldDefinitionResource;
use App\Models\FieldDefinition;
use App\Models\ProductTypeFieldPlacement;
use App\Models\User;
use App\Services\Fields\FieldCardChangedException;
use App\Services\Fields\FieldCardService;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Services\Sync\ChannelUnitService;
use App\Services\Workspace\WorkspaceAuthorization;
use App\Support\Catalog\Exceptions\ProductVariantStructureException;
use App\Support\Fields\MeasureUnits;
use App\Support\Sync\Exceptions\FieldDefinitionReferencedByFieldMappingException;
use App\Support\Workspace\WorkspaceContext;
use App\Support\Workspace\WorkspacePermissions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component as SchemaComponent;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/** The card of one field: beside the list of fields and over the mapping of a channel. The only place where a field is changed. */
final class FieldMeasurePanel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    #[Locked]
    public ?string $fieldId = null;

    /** A person has opened it; until then a narrow screen shows the list alone. */
    #[Locked]
    public bool $isOpened = false;

    /** @var list<string> the fields of the list as it is shown: its tab, filters, search and order */
    #[Reactive]
    public array $queue = [];

    /** Closed by a person, so another list does not open it again. */
    #[Locked]
    public bool $isClosed = false;

    /** Opened over another page, which has its own way to close it. */
    #[Locked]
    public bool $isEmbedded = false;

    private ?FieldDefinition $field = null;

    /** @var Collection<string, array<string, mixed>>|null */
    private ?Collection $channels = null;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed> what the card has shown, so that only what a person changes is saved */
    #[Locked]
    public array $seen = [];

    /** The example compares two sources and is never saved. */
    public string $first = '';

    public string $second = '';

    public string $secondUnit = '';

    /** @param list<string> $queue */
    public function mount(?string $fieldId = null, array $queue = [], bool $isEmbedded = false): void
    {
        $this->isEmbedded = $isEmbedded;
        $this->queue = $queue;
        $this->isOpened = $fieldId !== null;
        $this->show($fieldId ?? $this->waiting() ?? $this->queue[0] ?? null);
    }

    #[On('field-measure-open')]
    public function open(string $fieldId): void
    {
        $this->isOpened = true;
        $this->isClosed = false;
        $this->show($fieldId);
    }

    public function step(int $by): void
    {
        $queue = $this->queue;
        if ($queue !== []) {
            $at = array_search($this->fieldId, $queue, true);
            $this->show($queue[(($at === false ? 0 : $at) + ($by < 0 ? -1 : 1) + count($queue)) % count($queue)]);
        }
    }

    public function close(): void
    {
        $this->isOpened = false;
        $this->isClosed = true;
        $this->show(null);
    }

    public function form(Schema $schema): Schema
    {
        [$unit, $tolerance, $other, $safety] = FieldDefinitionResource::measureComponents(fn (): ?FieldDefinition => $this->draft());
        $isNumeric = (bool) $this->field()?->isNumeric();
        $canEdit = $this->canEdit();

        return $schema
            ->record($this->field())
            ->statePath('data')
            ->components([
                TextInput::make('label')
                    ->label(__('field_card.name'))
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn () => $this->example())
                    ->disabled(! $canEdit),
                $unit->live()->afterStateUpdated(fn () => $this->example())->disabled(! $canEdit),
                Checkbox::make('unit_confirmed')
                    ->label(__('field_measure.confirm'))
                    ->belowLabel(fn (Get $get): string => $this->warning($get('unit')) ?? '')
                    ->visible(fn (Get $get): bool => $canEdit && $this->warning($get('unit')) !== null),
                Section::make(__('field_card.channels'))
                    ->schema($this->channelComponents())
                    ->compact(),
                Section::make(__('field_measure.advanced'))
                    ->schema([$tolerance->live(debounce: 500), $safety, $other])
                    ->compact()
                    ->collapsible()
                    ->visible($isNumeric)
                    ->disabled(! $canEdit)
                    ->collapsed(fn (): bool => ! ($this->field()?->is_safety || $this->field()?->tolerance_percent > 0 || filled($this->field()?->other_measures))),
                Section::make(__('field_card.show'))
                    ->schema($this->displayComponents())
                    ->compact()
                    ->collapsible()
                    ->collapsed()
                    ->disabled(! $canEdit),
            ]);
    }

    /** @return list<SchemaComponent> one unit for each attribute that receives the field */
    private function channelComponents(): array
    {
        $rows = $this->channels();
        if ($rows->isEmpty()) {
            return [Text::make(__('field_card.channels_none'))];
        }
        $components = [];
        foreach ($rows as $id => $row) {
            $about = __($row['label'] === $row['key'] ? 'field_card.channel_unit_code' : 'field_card.channel_unit_help', ['label' => $row['label'], 'key' => $row['key']]);
            if (! $this->field()?->isNumeric() || $row['fixed']) {
                $components[] = Text::make($row['channel'].'. '.$about.($row['fixed'] ? '. '.__('field_card.fixed') : ''));

                continue;
            }
            $components[] = FieldDefinitionResource::channelUnit("channels.{$id}", fn (): ?FieldDefinition => $this->draft(), fn (): ?string => $row['stated'], $row['unit'])
                ->label(__('field_card.channel_unit', ['channel' => $row['channel']]))
                ->belowLabel($about)
                ->disabled(! $this->canMap());
        }

        return $components;
    }

    /** @return list<SchemaComponent> */
    private function displayComponents(): array
    {
        $bindings = $this->field()?->fieldBindings->whereIn('object_type', [FieldObjectType::Product, FieldObjectType::ProductVariant]) ?? collect();
        $components = [Grid::make(2)->schema([
            Toggle::make('visibility.admin')->label(__('field_card.admin')),
            Toggle::make('visibility.b2b')->label(__('field_card.b2b')),
        ])];
        foreach ($bindings as $binding) {
            $type = $binding->object_type->value;
            $level = $bindings->count() > 1 ? __('field_card.level.'.$type).': ' : '';
            $components[] = Grid::make(2)->schema([
                ...array_map(static fn (string $name): Toggle => Toggle::make("bindings.{$type}.{$name}")->label($level.__('field_card.'.$name)), ['is_required', 'is_filterable', 'is_sortable']),
                TextInput::make("bindings.{$type}.sort_order")->label($level.__('field_card.sort_order'))->integer()->minValue(0),
            ]);
        }

        return $components;
    }

    public function archiveAction(): Action
    {
        return Action::make('archive')
            ->label(__('field_card.archive'))
            ->link()
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('field_card.archive_help'))
            ->visible(fn (): bool => $this->canEdit() && $this->field()?->status === AttributeStatus::Active)
            ->action(function (): void {
                $field = $this->field();
                $actor = auth()->user();
                $workspace = app(WorkspaceContext::class)->current();
                abort_unless($field !== null && $actor instanceof User && $workspace !== null && $this->canEdit(), 403);
                try {
                    app(FieldDefinitionMutationService::class)->archive($actor, $workspace, $field);
                } catch (ProductVariantStructureException|FieldDefinitionReferencedByFieldMappingException $exception) {
                    Notification::make()->title(__('field_card.archive_failed'))->body($exception->getMessage())->danger()->send();

                    return;
                }
                Notification::make()->title(__('field_card.archived'))->success()->send();
                $this->dispatch('field-measure-saved');
                $this->show($field->id);
            });
    }

    public function choose(string $unit): void
    {
        if (MeasureUnits::has($unit) && $this->canEdit()) {
            $this->data['unit'] = $unit;
            $this->example();
        }
    }

    public function save(): void
    {
        $field = $this->field();
        $actor = auth()->user();
        $workspace = app(WorkspaceContext::class)->current();
        abort_unless($field !== null && $actor instanceof User && $workspace !== null && ($this->canEdit() || $this->canMap()), 403);
        $wasMissing = $field->measureOrigin() === MeasureOrigin::Missing;
        $data = $this->form->getState();
        $typed = [];
        foreach (array_keys($this->seen) as $name) {
            if (Arr::has($data, $name) && ($this->canMap() || ! str_starts_with($name, 'channels.'))) {
                $typed[$name] = data_get($data, $name);
            }
        }
        try {
            $field = app(FieldCardService::class)->save($actor, $workspace, $field, $typed, $this->seen, (bool) ($data['unit_confirmed'] ?? false));
        } catch (FieldCardChangedException $exception) {
            // The person has seen the new value now, so the second «save» is a decision.
            $this->seen = [...$this->seen, ...$exception->now];
            throw ValidationException::withMessages(collect($exception->now)->mapWithKeys(fn (mixed $value, string $name): array => [
                'data.'.$name => __('field_card.changed_by_other', ['value' => $this->inWords($name, $value)]),
            ])->all());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(array_combine(
                array_map(static fn (string $name): string => 'data.'.$name, array_keys($exception->errors())),
                $exception->errors(),
            ));
        }
        Notification::make()->title(__('field_measure.saved', ['field' => $field->localizedLabel()]))->success()->send();
        $this->dispatch('field-measure-saved');
        // After an answer about an unknown unit, the next one that waits for a person; otherwise the same field stays open.
        $this->show(($wasMissing ? $this->waiting($field->id) : null) ?? $field->id);
    }

    public function render(): View
    {
        // The list has changed and no longer has the open field.
        if (! $this->isClosed && ! in_array($this->fieldId, $this->queue, true)) {
            $this->show($this->waiting() ?? $this->queue[0] ?? null);
        }
        $field = $this->field();
        if ($field === null) {
            return view('filament.field-measure-panel', ['field' => null]);
        }
        $locale = app()->getLocale();
        $unit = $this->chosenUnit();

        return view('filament.field-measure-panel', [
            'field' => $field,
            'position' => (int) array_search($field->id, $this->queue, true) + 1,
            'total' => count($this->queue),
            'canEdit' => $this->canEdit(),
            'canSave' => $this->canEdit() || ($this->canMap() && $field->isNumeric() && $this->channels()->contains('fixed', false)),
            'usage' => $this->usage($field),
            'origin' => match ($this->data['unit'] ?? null) {
                null, '' => $this->draft()?->fill(['unit' => null])->measureOrigin(),
                MeasureUnits::NONE => MeasureOrigin::NotNeeded,
                default => MeasureOrigin::Chosen,
            },
            'symbol' => $unit === null ? null : MeasureUnits::symbol($unit, $locale),
            'spellings' => $unit === null ? [] : MeasureUnits::examples($unit, $locale),
            'units' => $unit === null ? [] : [$unit => MeasureUnits::symbol($unit, $locale), ...$this->symbols(MeasureUnits::comparable($unit), $locale)],
            'suggested' => $unit !== null || ($this->data['unit'] ?? null) !== null || ! $this->canEdit() || $this->draft()?->measureOrigin() !== MeasureOrigin::Missing
                ? [] : $this->symbols(MeasureUnits::suggestions($this->draft()->localized_labels ?? []), $locale),
            'verdict' => $this->verdict($unit),
        ]);
    }

    private function show(?string $fieldId): void
    {
        $this->resetErrorBag();
        $this->fieldId = $fieldId;
        $this->field = null;
        $this->channels = null;
        $field = $this->field();
        if ($field === null) {
            $this->fieldId = null;

            return;
        }
        // The schema was built for the field shown before.
        $this->cacheSchema('form', null);
        $this->seen = app(FieldCardService::class)->read($field, (string) app(WorkspaceContext::class)->current()?->id);
        $this->form->fill([...Arr::undot($this->seen), 'unit_confirmed' => false]);
        $this->example();
    }

    private function inWords(string $name, mixed $value): string
    {
        return match (true) {
            $value === null && str_starts_with($name, 'channels.') => __('field_card.no_choice'),
            is_bool($value) => __($value ? 'field_card.yes' : 'field_card.no'),
            is_array($value) => $value === [] ? '—' : implode(', ', $value),
            is_float($value) => self::plain($value),
            is_string($value) && ($name === 'unit' || str_starts_with($name, 'channels.')) => $value === MeasureUnits::NONE ? mb_strtolower(__('field_measure.without')) : MeasureUnits::symbol($value, app()->getLocale()),
            default => filled($value) ? (string) $value : '—',
        };
    }

    /** «7 кг» against «7000 г», the unit people meet most often first. The smaller unit gets the larger number. */
    private function example(): void
    {
        $unit = $this->chosenUnit();
        [$this->first, $this->second, $this->secondUnit] = ['7', '7', $unit ?? ''];
        $best = null;
        foreach ($unit === null ? [] : MeasureUnits::comparable($unit) as $place => $other) {
            $value = (float) MeasureUnits::convert(7, $unit, $other);
            $pair = $value >= 1 ? [7.0, $value] : [(float) MeasureUnits::convert(7, $other, $unit), 7.0];
            $rank = [MeasureUnits::isCommon($other) ? 0 : 1, max($pair) <= 1e5 ? 0 : 1, floor(max($pair)) === max($pair) ? 0 : 1, $place];
            if ($best === null || $rank < $best) {
                $best = $rank;
                [$this->first, $this->second, $this->secondUnit] = [...array_map(self::plain(...), $pair), $other];
            }
        }
    }

    private static function plain(float $number): string
    {
        return str_replace('.', ',', rtrim(rtrim(sprintf('%.6F', $number), '0'), '.'));
    }

    /** @return array{is: string, percent: string}|null */
    private function verdict(?string $unit): ?array
    {
        [$first, $second] = array_map(static fn (string $text): string => str_replace([' ', ',', "\u{00A0}"], ['', '.', ''], trim($text)), [$this->first, $this->second]);
        if ($unit === null || ! is_numeric($first) || ! is_numeric($second)) {
            return null;
        }
        $converted = MeasureUnits::convert((float) $second, $this->secondUnit, $unit);
        if ($converted === null) {
            return null;
        }
        $percent = MeasureUnits::differencePercent((float) $first, $converted);
        $isSafety = (bool) ($this->data['is_safety'] ?? false);
        $tolerance = $isSafety ? 0.0 : min(100.0, max(0.0, (float) ($this->data['tolerance_percent'] ?? 0)));

        return [
            'is' => match (true) {
                $percent === 0.0 => 'same',
                $percent <= $tolerance => 'near',
                default => 'differ',
            },
            'percent' => str_replace('.', ',', (string) round($percent, $percent < 0.01 ? 4 : 2)),
        ];
    }

    private function chosenUnit(): ?string
    {
        $unit = $this->data['unit'] ?? null;
        if ($unit === MeasureUnits::NONE) {
            return null;
        }

        return is_string($unit) && MeasureUnits::has($unit) ? $unit : $this->draft()?->automaticUnit();
    }

    /** What a new unit would do to numbers that are already there. */
    private function warning(?string $unit): ?string
    {
        $field = $this->field();
        $old = $field?->measureUnit();
        $new = $unit === MeasureUnits::NONE ? null : ($unit ?: $this->draft()?->automaticUnit());
        if ($field === null || $old === $new || ($count = app(FieldDefinitionMutationService::class)->filledCount($field)) === 0) {
            return null;
        }
        $name = static fn (?string $unit): string => $unit === null ? '('.mb_strtolower(__('field_measure.without')).')' : MeasureUnits::symbol($unit, app()->getLocale());

        return __($old === null ? 'field_measure.filled_first' : 'field_measure.filled', ['count' => $count, 'number' => 12, 'from' => $name($old), 'to' => $name($new)]);
    }

    /**
     * @param  list<string>  $units
     * @return array<string, string>
     */
    private function symbols(array $units, string $locale): array
    {
        return array_combine($units, array_map(static fn (string $unit): string => MeasureUnits::symbol($unit, $locale), $units));
    }

    /** The next field of the list whose unit only a person can tell. */
    private function waiting(?string $after = null): ?string
    {
        $at = $after === null ? false : array_search($after, $this->queue, true);
        $ids = $at === false ? $this->queue : [...array_slice($this->queue, $at + 1), ...array_slice($this->queue, 0, $at)];
        $fields = FieldDefinitionResource::numericFields()->keyBy('id');

        return array_find($ids, static fn (string $id): bool => $fields->get($id)?->measureOrigin() === MeasureOrigin::Missing);
    }

    private function canEdit(): bool
    {
        $field = $this->field();

        return $field !== null && FieldDefinitionResource::canEditRecord($field);
    }

    /** The channels belong to the mapping of fields, whoever may change the field itself. */
    private function canMap(): bool
    {
        $workspace = app(WorkspaceContext::class)->current();

        return auth()->user() instanceof User && $workspace !== null
            && app(WorkspaceAuthorization::class)->allows(auth()->user(), $workspace, WorkspacePermissions::MANAGE_SYNC_MAPPINGS);
    }

    /** @return Collection<string, array<string, mixed>> */
    private function channels(): Collection
    {
        $workspace = app(WorkspaceContext::class)->current();

        return $this->channels ??= $this->field() === null || $workspace === null ? collect() : app(ChannelUnitService::class)->of($this->field(), (string) $workspace->id);
    }

    /** The field as it would be with the name and the unit on the screen. */
    private function draft(): ?FieldDefinition
    {
        $field = $this->field();
        if ($field === null) {
            return null;
        }
        $draft = clone $field;
        $label = trim((string) ($this->data['label'] ?? ''));
        $unit = $this->data['unit'] ?? null;

        return $draft->fill([
            'unit' => filled($unit) ? $unit : null,
            ...($label === '' || $label === $field->localizedLabel() ? [] : ['localized_labels' => [...$field->localized_labels ?? [], app()->getLocale() => $label]]),
        ]);
    }

    /** @return array{filled: int, types: list<string>} */
    private function usage(FieldDefinition $field): array
    {
        $workspace = app(WorkspaceContext::class)->current();

        return [
            'filled' => app(FieldDefinitionMutationService::class)->productCount($field, (string) $workspace?->id),
            'types' => ProductTypeFieldPlacement::query()->whereIn('field_binding_id', $field->fieldBindings->modelKeys())->with('productType')->get()
                ->map(static fn (ProductTypeFieldPlacement $placement): string => (string) ($placement->productType?->localized_labels['uk'] ?? $placement->productType?->code))
                ->filter()->unique()->sort()->values()->all(),
        ];
    }

    private function field(): ?FieldDefinition
    {
        if ($this->fieldId !== $this->field?->id) {
            $this->field = $this->fieldId === null ? null : FieldDefinitionResource::getEloquentQuery()
                ->with('createdByConnectorAccount')->find($this->fieldId);
        }

        return $this->field;
    }
}
