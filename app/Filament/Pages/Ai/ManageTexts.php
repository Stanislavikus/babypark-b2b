<?php

namespace App\Filament\Pages\Ai;

use App\Enums\ContentRule;
use App\Filament\Resources\ProductResource\Support\ProductTextActions;
use App\Models\Brand;
use App\Models\Product;
use App\Services\Ai\Texts\TextRules;
use App\Services\Ai\Texts\TextSettings;
use App\Services\Catalog\CategoryHierarchyService;
use App\Services\Catalog\ProductCategoryTreeOptions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/** Which descriptions and SEO texts are written, and where it differs. Saving never starts paid work. */
class ManageTexts extends ProcessPage
{
    protected static ?string $slug = 'ai/texts';

    protected string $view = 'filament.pages.ai.manage-texts';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public function getTitle(): string|Htmlable
    {
        return __('ai.texts.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('ai.texts.subtitle');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageAi::getUrl() => __('ai.page.title'), __('ai.texts.title')];
    }

    protected static function settingsClass(): string
    {
        return TextSettings::class;
    }

    protected function load(array $settings): void
    {
        $settings = TextSettings::normalize($settings);
        $saved = array_column($settings['channels'], null, 'id');
        $settings['channels'] = array_map(
            static fn (string $id): array => $saved[$id] ?? ['id' => $id, 'own_texts' => false, 'wishes' => ''],
            array_keys($this->channels()),
        );
        foreach ($settings['sets'] as &$set) {
            $set['rules'] = [...array_fill_keys(ContentRule::switchableValues(), TextSettings::INHERIT), ...$set['rules']];
        }
        $this->form->fill($settings);
    }

    protected function input(): array
    {
        $input = $this->form->getState();
        foreach (TextSettings::TARGETS as $target) {
            $chosen = collect($input['sets'] ?? [])->pluck($target)->flatten()->filter();
            if ($chosen->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(['data.sets' => __('ai.texts.errors.two_sets', ['names' => implode(', ', array_map(
                    fn (string $id): string => $this->targets($target)[$id] ?? $id,
                    $chosen->duplicates()->unique()->map(strval(...))->all(),
                ))])]);
            }
        }

        return $input;
    }

    public function form(Schema $schema): Schema
    {
        $isOfShop = fn (): bool => $this->levelWorkspace() !== null;

        return $schema->statePath('data')->components([
            Section::make(__('ai.texts.fields.rules'))
                ->description(__('ai.texts.hints.rules'))
                ->schema([
                    CheckboxList::make('rules')
                        ->hiddenLabel()
                        ->options(ProductTextActions::rules($listed = array_values(array_filter(
                            ContentRule::cases(),
                            static fn (ContentRule $rule): bool => $rule !== ContentRule::BuyerVoice,
                        ))))
                        ->descriptions(ProductTextActions::hints($listed))
                        ->disableOptionWhen(static fn (string $value): bool => ! ContentRule::from($value)->isReady())
                        ->live(),
                    CheckboxList::make('languages')
                        ->label(__('ai.texts.fields.languages'))
                        ->helperText(__('ai.texts.hints.languages'))
                        ->options(ProductTextActions::languages())
                        ->columns(4)
                        ->live(),
                ]),
            Section::make(__('ai.texts.fields.sets'))
                ->description(__('ai.texts.hints.sets'))
                ->schema([
                    Repeater::make('sets')
                        ->hiddenLabel()
                        ->live()
                        ->cloneable()
                        ->cloneAction(static fn ($action) => $action->after(static function (Repeater $component): void {
                            // A copy keeps the rules, but a brand, a category or a channel stays with one set.
                            $sets = $component->getRawState();
                            $copy = array_key_last($sets);
                            $sets[$copy] = [...$sets[$copy], 'id' => null, 'name' => '', 'brands' => [], 'categories' => [], 'channels' => []];
                            $component->rawState($sets);
                        }))
                        ->reorderable(false)
                        ->collapsible()
                        ->addActionLabel(__('ai.texts.actions.add_set'))
                        ->itemLabel(fn (array $state): string => $this->labelOfSet($state))
                        ->columns(3)
                        ->schema([
                            Hidden::make('id'),
                            TextInput::make('name')
                                ->label(__('ai.texts.fields.set_name'))
                                ->placeholder(static fn (Hidden|TextInput $component): string => TextSettings::setName(['id' => (string) data_get($component->getContainer()->getRawState(), 'id'), 'name' => '']))
                                ->maxLength(80)
                                ->live(onBlur: true)
                                ->columnSpanFull(),
                            ...array_map(static fn (ContentRule $rule): ToggleButtons => ToggleButtons::make('rules.'.$rule->value)
                                ->label($rule->label())
                                ->options([
                                    TextSettings::INHERIT => __('ai.texts.set_state.inherit'),
                                    TextSettings::ON => __('ai.texts.set_state.on'),
                                    TextSettings::OFF => __('ai.texts.set_state.off'),
                                ])
                                ->colors([TextSettings::INHERIT => 'gray', TextSettings::ON => 'success', TextSettings::OFF => 'warning'])
                                ->default(TextSettings::INHERIT)
                                ->grouped()
                                // A set of channels alone has nothing to say about texts that are the same everywhere.
                                ->visible(static fn (Get $get): bool => ! $rule->isSharedByChannels() || blank($get('channels')) || filled($get('brands')) || filled($get('categories')))
                                ->live(), ContentRule::switchable()),
                            ...array_map(fn (string $target): Select => Select::make($target)
                                ->label(__('ai.texts.fields.'.$target))
                                ->multiple()
                                ->searchable()
                                ->preload()
                                ->options(fn (): array => $this->targets($target))
                                ->visible($isOfShop)
                                ->live(), TextSettings::TARGETS),
                        ]),
                ]),
            Section::make(__('ai.texts.fields.own_channels'))
                ->description(__('ai.texts.hints.own_channels'))
                ->visible(fn (): bool => $isOfShop() && $this->channels() !== [])
                ->schema([
                    Repeater::make('channels')
                        ->hiddenLabel()
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->itemLabel(fn (array $state): string => $this->channels()[$state['id'] ?? ''] ?? '')
                        ->live()
                        ->schema([
                            Hidden::make('id'),
                            Toggle::make('own_texts')->label(__('ai.texts.fields.own_texts'))->helperText(__('ai.texts.hints.own_texts'))->live(),
                            Textarea::make('wishes')->label(__('ai.texts.fields.wishes'))->helperText(__('ai.texts.hints.wishes'))
                                ->placeholder(__('ai.texts.wishes_example'))->maxLength(TextSettings::MAX_WISHES)->rows(3)->live(onBlur: true),
                        ]),
                ]),
            Section::make(__('ai.texts.fields.automatic'))
                ->description(__('ai.texts.hints.automatic'))
                ->schema([
                    Toggle::make('automatic')->label(__('ai.texts.fields.automatic_toggle'))->disabled()->dehydrated(false),
                ]),
        ]);
    }

    protected function changes(): array
    {
        $changes = [];
        $edited = TextSettings::normalize([...$this->base(), ...($this->data ?? [])]);

        foreach (TextSettings::normalize($this->active()) as $key => $value) {
            if ($value !== $edited[$key]) {
                $changes[$key] = ['active' => $this->display($key, $value), 'edited' => $this->display($key, $edited[$key])];
            }
        }

        return $changes;
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** @return array<string, string> */
    protected function channels(): array
    {
        return $this->once('channels', static fn (): array => app(TextRules::class)->channels(self::workspace()));
    }

    /** @return array<int|string, string> what a set can be given to */
    protected function targets(string $target): array
    {
        return $this->once($target, fn (): array => match ($target) {
            'brands' => Brand::query()->where('workspace_id', self::workspace()->id)->orderBy('name')->pluck('name', 'id')->all(),
            'categories' => app(ProductCategoryTreeOptions::class)->selectableOptions((string) self::workspace()->id),
            default => $this->channels(),
        });
    }

    /** @param array<string, mixed> $state */
    private function labelOfSet(array $state): string
    {
        $name = TextSettings::setName(['id' => (string) ($state['id'] ?? ''), 'name' => trim((string) ($state['name'] ?? ''))]);
        $brands = array_values((array) ($state['brands'] ?? []));
        $categories = array_values((array) ($state['categories'] ?? []));
        if ($brands === [] && $categories === []) {
            return $name;
        }

        return $name.' · '.__('ai.texts.set_products', ['count' => $this->once('count.'.sha1(json_encode([$brands, $categories])), static function () use ($brands, $categories): int {
            $categories = app(CategoryHierarchyService::class)->activeDescendantIds((string) self::workspace()->id, $categories);

            return Product::query()->where('workspace_id', self::workspace()->id)
                ->where(static fn ($query) => $query->whereIn('brand_id', $brands)->orWhereIn('category_id', $categories))->count();
        })]);
    }

    /** @param array<mixed> $value */
    private function display(string $key, array $value): string
    {
        return match ($key) {
            'rules' => implode(', ', array_map(static fn (string $rule): string => ContentRule::from($rule)->label(), $value)) ?: __('ai.texts.none'),
            'languages' => implode(', ', array_map(static fn (string $locale): string => __('ai.language.'.$locale), $value)) ?: __('ai.texts.all_languages'),
            'sets' => implode('; ', array_map(fn (array $set): string => TextSettings::setName($set).': '.$this->displaySet($set), $value)) ?: __('ai.texts.none'),
            default => implode('; ', array_map(fn (array $channel): string => ($this->channels()[$channel['id']] ?? $channel['id']).': '
                .implode(', ', array_filter([$channel['own_texts'] ? __('ai.texts.fields.own_texts') : null, $channel['wishes']])), $value)) ?: __('ai.texts.none'),
        };
    }

    /** @param array<string, mixed> $set */
    private function displaySet(array $set): string
    {
        $parts = [];
        foreach ($set['rules'] as $rule => $state) {
            $parts[] = ContentRule::from($rule)->label().' '.mb_strtolower(__('ai.texts.set_state.'.$state));
        }
        foreach (TextSettings::TARGETS as $target) {
            foreach ($set[$target] as $id) {
                $parts[] = $this->targets($target)[$id] ?? $id;
            }
        }

        return implode(', ', $parts) ?: __('ai.texts.none');
    }
}
