<?php

namespace App\Filament\Resources\FieldDefinitionResource\Livewire;

use App\Enums\AttributeDataType;
use App\Enums\MeasureOrigin;
use App\Filament\Resources\FieldDefinitionResource;
use App\Models\FieldDefinition;
use App\Models\User;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Support\Fields\MeasureUnits;
use App\Support\Workspace\WorkspaceContext;
use Filament\Forms\Components\Checkbox;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Component;

/** The unit and the tolerance of one numeric field, beside the list of fields. */
final class FieldMeasurePanel extends Component implements HasSchemas
{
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

    private ?FieldDefinition $field = null;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** The example compares two sources and is never saved. */
    public string $first = '';

    public string $second = '';

    public string $secondUnit = '';

    /** @param list<string> $queue */
    public function mount(?string $fieldId = null, array $queue = []): void
    {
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
        [$unit, $tolerance, $other, $safety] = FieldDefinitionResource::measureComponents();

        return $schema
            ->record($this->field())
            ->disabled(! $this->canEdit())
            ->statePath('data')
            ->components([
                $unit->live()->afterStateUpdated(fn () => $this->example()),
                Checkbox::make('unit_confirmed')
                    ->label(__('field_measure.confirm'))
                    ->belowLabel(fn (Get $get): string => $this->warning($get('unit')) ?? '')
                    ->visible(fn (Get $get): bool => $this->warning($get('unit')) !== null),
                Section::make(__('field_measure.advanced'))
                    ->schema([$tolerance->live(debounce: 500), $safety, $other])
                    ->compact()
                    ->collapsible()
                    ->collapsed(fn (): bool => ! ($this->field()?->is_safety || $this->field()?->tolerance_percent > 0 || filled($this->field()?->other_measures))),
            ]);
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
        abort_unless($field !== null && $actor instanceof User && $workspace !== null && $this->canEdit(), 403);
        $data = $this->form->getState();
        try {
            app(FieldDefinitionMutationService::class)->setMeasure(
                $actor, $workspace, $field,
                filled($data['unit'] ?? null) ? (string) $data['unit'] : null,
                (float) ($data['tolerance_percent'] ?? 0),
                (bool) ($data['is_safety'] ?? false),
                (bool) ($data['unit_confirmed'] ?? false),
                array_values((array) ($data['other_measures'] ?? [])),
            );
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['data.unit_confirmed' => $exception->errors()['unit_confirmed'] ?? $exception->getMessage()]);
        }
        Notification::make()->title(__('field_measure.saved', ['field' => $field->localizedLabel()]))->success()->send();
        $this->dispatch('field-measure-saved');
        // The next one that waits for a person; otherwise the same field stays open.
        $this->show($this->waiting($field->id) ?? $field->id);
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
            'origin' => match ($this->data['unit'] ?? null) {
                null, '' => $field->unit === null ? $field->measureOrigin() : (clone $field)->fill(['unit' => null])->measureOrigin(),
                MeasureUnits::NONE => MeasureOrigin::NotNeeded,
                default => MeasureOrigin::Chosen,
            },
            'symbol' => $unit === null ? null : MeasureUnits::symbol($unit, $locale),
            'spellings' => $unit === null ? [] : MeasureUnits::examples($unit, $locale),
            'units' => $unit === null ? [] : [$unit => MeasureUnits::symbol($unit, $locale), ...$this->symbols(MeasureUnits::comparable($unit), $locale)],
            'suggested' => $unit !== null || ($this->data['unit'] ?? null) !== null || ! $this->canEdit() || $field->measureOrigin() !== MeasureOrigin::Missing
                ? [] : $this->symbols(MeasureUnits::suggestions($field->localized_labels ?? []), $locale),
            'verdict' => $this->verdict($unit),
        ]);
    }

    private function show(?string $fieldId): void
    {
        $this->resetErrorBag();
        $this->fieldId = $fieldId;
        $this->field = null;
        $field = $this->field();
        if ($field === null) {
            $this->fieldId = null;

            return;
        }
        // The schema was built for the field shown before.
        $this->cacheSchema('form', null);
        $this->form->fill([...$field->only(FieldDefinitionResource::MEASURE_FIELDS), 'unit_confirmed' => false]);
        $this->example();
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

        return is_string($unit) && MeasureUnits::has($unit) ? $unit : $this->field()?->automaticUnit();
    }

    /** What a new unit would do to numbers that are already there. */
    private function warning(?string $unit): ?string
    {
        $field = $this->field();
        $old = $field?->measureUnit();
        $new = $unit === MeasureUnits::NONE ? null : ($unit ?: $field?->automaticUnit());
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

    private function field(): ?FieldDefinition
    {
        if ($this->fieldId !== $this->field?->id) {
            $this->field = $this->fieldId === null ? null : FieldDefinitionResource::getEloquentQuery()
                ->whereIn('data_type', AttributeDataType::measurable())->find($this->fieldId);
        }

        return $this->field;
    }
}
