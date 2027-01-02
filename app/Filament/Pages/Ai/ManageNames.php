<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiNameAction;
use App\Enums\AiNameBlock;
use App\Enums\AiNameScope;
use App\Jobs\Ai\SettleBuyerVoiceJob;
use App\Models\BuyerVoiceLookup;
use App\Models\Category;
use App\Models\FieldDefinition;
use App\Services\Ai\BuyerVoice\TitleWords;
use App\Services\Ai\Names\DemoNames;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameComposer;
use App\Services\Ai\Names\NameLanguage;
use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameProduct;
use App\Services\Ai\Names\NameResult;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Names\NameValue;
use App\Services\Localization\ContentLocaleResolver;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/** Rules of product names. The screen shows composed names and changes no product. */
class ManageNames extends ProcessPage
{
    /** Products checked in the list at once. */
    protected const CHECKED = 500;

    protected const SHOWN = 100;

    protected const FILTERS = ['all', 'ready', 'check', 'missing'];

    protected static ?string $slug = 'ai/names';

    protected string $view = 'filament.pages.ai.manage-names';

    #[Url]
    public string $product = '';

    #[Url]
    public string $filter = 'all';

    /** @var list<string> languages chosen for one product and for the list alike */
    public array $languages = [];

    public string $scope = AiNameScope::Missing->value;

    /** @var list<string> products chosen in the list of translations; none means all */
    public array $selected = [];

    /** Product type whose rule is edited; empty is the common rule. */
    public string $type = '';

    /** @var array<string, mixed> */
    public array $data = [];

    public function mount(): void
    {
        parent::mount();
        $this->languages = $this->enabledLanguages();
    }

    public function getTitle(): string|Htmlable
    {
        return __('ai.names.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('ai.names.subtitle');
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [ManageAi::getUrl() => __('ai.page.title'), __('ai.names.title')];
    }

    protected static function settingsClass(): string
    {
        return NameSettings::class;
    }

    protected function load(array $settings): void
    {
        $this->show(NameSettings::normalize($settings));
        $this->type = '';
    }

    protected function input(): array
    {
        return $this->edited();
    }

    /** @param array<mixed> $blocks the whole new order of one language */
    public function setOrder(string $locale, array $blocks): void
    {
        abort_unless(in_array($locale, NameSettings::languages(), true), 404);
        $settings = $this->edited();
        $orders = [...NameSettings::ordersFor($settings, $this->typeId()), $locale => $blocks];

        if ($this->typeId() === null) {
            $settings['blocks'] = $orders;
        } else {
            $settings['type_blocks'][$this->typeId()] = $orders;
        }
        $this->change($settings);
    }

    /** Adds a field of the matrix to the rule in every language; its place is then changed like any other. */
    public function addField(string $code): void
    {
        abort_unless(array_key_exists($code, $this->fields()), 404);
        $settings = $this->edited();
        $block = AiNameBlock::FIELD.$code;
        $orders = array_map(
            static fn (array $order): array => in_array($block, $order, true) ? $order : [...$order, $block],
            NameSettings::ordersFor($settings, $this->typeId()),
        );

        if ($this->typeId() === null) {
            $settings['blocks'] = $orders;
        } else {
            $settings['type_blocks'][$this->typeId()] = $orders;
        }
        $this->change($settings);
    }

    public function useCommonOrder(): void
    {
        $settings = $this->edited();
        unset($settings['type_blocks'][$this->typeId() ?? '']);
        $this->change($settings);
    }

    public function addWord(string $dictionary, string $word = ''): void
    {
        abort_unless(in_array($dictionary, NameSettings::DICTIONARIES, true), 404);
        $rows = (array) ($this->data[$dictionary] ?? []);

        if (count($rows) < NameSettings::MAX_WORDS) {
            $this->data[$dictionary] = [NameSettings::newWord(mb_strtolower(mb_substr($word, 0, 60))), ...$rows];
        }
        $this->tab = 'dictionary';
    }

    public function removeWord(string $dictionary, string $id): void
    {
        abort_unless(in_array($dictionary, NameSettings::DICTIONARIES, true), 404);
        $this->data[$dictionary] = array_values(array_filter(
            (array) ($this->data[$dictionary] ?? []),
            static fn (mixed $row): bool => is_array($row) && ($row['id'] ?? null) !== $id,
        ));
    }

    /** The word goes into the dictionary of the screen: it works when a person has saved and published the version. */
    public function acceptShopWord(string $kind, string $type, string $text): void
    {
        $proposal = array_find($this->shopWords(), static fn (array $row): bool => [$row['kind'], $row['type'], $row['text']] === [$kind, $type, $text]);
        abort_if($proposal === null, 404);
        $this->takeShopWords([$proposal]);
    }

    /** Words proven by several products. */
    public function acceptSureShopWords(): void
    {
        $this->takeShopWords(array_filter($this->shopWords(), static fn (array $row): bool => $row['is_sure']));
    }

    public function removeSameType(string $id, string $same): void
    {
        foreach ((array) ($this->data['types'] ?? []) as $index => $row) {
            if (($row['id'] ?? null) === $id) {
                $this->data['types'][$index]['same'] = array_values(array_diff((array) ($row['same'] ?? []), [$same]));
            }
        }
    }

    /** From now on new products of a source are filled by the dictionary, or not any more. Works after the version is in force. */
    public function togglePreparation(): void
    {
        abort_if($this->levelWorkspace() === null, 404);
        $this->data['prepare_since'] = $this->edited()['prepare_since'] === '' ? now()->toIso8601String() : '';
    }

    public function showProduct(string $key): void
    {
        $this->product = $key;
        $this->tab = 'settings';
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** A type the dictionary has learned changes how cards are read: their paid reviews go with them, and refused ones may be proven. */
    protected function activated(): void
    {
        foreach ($this->levelWorkspace() === null ? BuyerVoiceLookup::withoutWorkspaceScope()->distinct()->pluck('workspace_id') : [self::workspace()->id] as $workspace) {
            SettleBuyerVoiceJob::dispatch((string) $workspace);
        }
    }

    /** @return list<array{kind: string, type: string, text: string, products: int, is_sure: bool, titles: list<string>}> how shops call our types of goods, not in the dictionary yet */
    protected function shopWords(): array
    {
        return $this->levelWorkspace() === null ? [] : app(TitleWords::class)->proposals(self::workspace(), $this->edited());
    }

    /** @param array<array{kind: string, type: string, text: string}> $proposals */
    private function takeShopWords(array $proposals): void
    {
        foreach ($proposals as $proposal) {
            foreach ((array) ($this->data['types'] ?? []) as $index => $row) {
                if (($row['id'] ?? null) !== $proposal['type']) {
                    continue;
                }
                if ($proposal['kind'] === 'same') {
                    $this->data['types'][$index]['same'] = [...(array) ($row['same'] ?? []), $proposal['text']];
                } else {
                    $this->data['types'][$index]['also'] = implode(', ', array_filter([trim((string) ($row['also'] ?? ''), ' ,'), $proposal['text']], filled(...)));
                }
            }
        }
    }

    /** @return array<string, mixed> settings of the screen, saved or not */
    protected function edited(): array
    {
        return NameSettings::normalize($this->data);
    }

    /** @return array<string, string> code => name of a matrix field a rule may use */
    protected function fields(): array
    {
        return $this->once('fields', fn (): array => array_map(
            static fn (FieldDefinition $definition): string => $definition->localizedLabel(),
            app(NameCatalog::class)->fields($this->levelWorkspace()),
        ));
    }

    /** @return array<int, string> categories of the shop; the platform standard has none */
    protected function categories(): array
    {
        return $this->levelWorkspace() === null ? [] : $this->once('categories', static fn (): array => Category::query()
            ->where('workspace_id', self::workspace()->id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all());
    }

    protected function blockLabel(string $block): string
    {
        $code = AiNameBlock::fieldCode($block);

        return $code === null ? AiNameBlock::from($block)->label() : ($this->fields()[$code] ?? __('ai.names.field_missing', ['code' => $code]));
    }

    protected function fieldLabel(string $code): string
    {
        return $code === 'color' ? AiNameBlock::Color->label() : ($this->fields()[$code] ?? $code);
    }

    /** @return list<string> parts of the shown rule whose look can be changed */
    protected function shownBlocks(): array
    {
        return array_values(array_unique(array_merge(...array_values(NameSettings::ordersFor($this->edited(), $this->typeId())))));
    }

    protected function changes(): array
    {
        $changes = [];
        $edited = $this->edited();

        foreach ($this->active() as $key => $value) {
            if ($value !== $edited[$key]) {
                $changes[$key] = match ($key) {
                    'blocks' => $this->changedOrders($value, $edited[$key]),
                    'types', 'values', 'colors', 'units' => self::changedWords($value, $edited[$key]),
                    default => ['active' => $this->display($key, $value), 'edited' => $this->display($key, $edited[$key])],
                };
            }
        }

        return $changes;
    }

    protected function active(): array
    {
        return $this->once('normalized', fn (): array => NameSettings::normalize(parent::active()));
    }

    /** Null is the common rule. */
    protected function typeId(): ?string
    {
        return array_key_exists($this->type, $this->types()) ? $this->type : null;
    }

    /** @return array<string, string> */
    protected function types(): array
    {
        $primary = $this->primaryLanguage();

        return collect($this->edited()['types'])->mapWithKeys(static fn (array $row): array => [
            $row['id'] => $row['words'][$primary] !== '' ? $row['words'][$primary] : (string) collect($row['words'])->first(static fn (string $word): bool => $word !== ''),
        ])->all();
    }

    protected function primaryLanguage(): string
    {
        return $this->once('primary', static fn (): string => app(ContentLocaleResolver::class)->primary(self::workspace()));
    }

    /** @return list<string> content languages of the shop */
    protected function enabledLanguages(): array
    {
        return $this->once('enabled', static fn (): array => app(ContentLocaleResolver::class)->enabled(self::workspace()));
    }

    /** @return list<string> */
    protected function chosenLanguages(): array
    {
        return array_values(array_intersect($this->enabledLanguages(), $this->languages));
    }

    protected function chosenScope(): AiNameScope
    {
        return AiNameScope::tryFrom($this->scope) ?? AiNameScope::Missing;
    }

    /**
     * What a run would do. Nothing is written.
     *
     * @param  list<NameResult>  $results
     * @return array<string, array{ready: int, check: int, blocked: int, skipped: int}> by language
     */
    protected function plan(array $results): array
    {
        $scope = $this->chosenScope();
        $keepManual = $this->edited()['keep_manual'];
        $chosen = array_filter($results, fn (NameResult $result): bool => $this->selected === [] || in_array($result->product->key, $this->selected, true));
        $plan = [];
        foreach ($this->chosenLanguages() as $locale) {
            $plan[$locale] = ['ready' => 0, 'check' => 0, 'blocked' => 0, 'skipped' => 0];
            foreach ($chosen as $result) {
                $action = $result->action($locale, $keepManual);
                $plan[$locale][match (true) {
                    $action === AiNameAction::Blocked => 'blocked',
                    ! $scope->includes($action) => 'skipped',
                    default => $result->isCertainIn($locale) ? 'ready' : 'check',
                }]++;
            }
        }

        return $plan;
    }

    /**
     * Texts written in another language than the one they are stored under.
     *
     * @param  list<NameResult>  $results
     * @return list<array{product: string, text: string, declared: string, detected: string}>
     */
    protected function doubtfulLanguages(array $results): array
    {
        $language = new NameLanguage($this->edited());
        $found = [];
        foreach ($results as $result) {
            $texts = array_map(static fn (NameValue $value): string => $value->text, $result->product->values);
            // A source gives its texts in the primary language unless it says otherwise.
            foreach ([[$this->primaryLanguage(), (string) $result->product->source], ...array_map(null, array_keys($texts), $texts)] as [$declared, $text]) {
                $detected = $language->detect($text);
                if ($detected !== null && $detected !== $declared) {
                    $found[$text.$declared] = ['product' => $result->product->key, 'text' => $text, 'declared' => $declared, 'detected' => $detected];
                }
            }
        }

        return array_values($found);
    }

    /** @return array<string, string> what was read from the original name and where it came from */
    protected function facts(NameResult $result): array
    {
        [$product, $facts] = [$result->product, $result->facts];
        $primary = $this->primaryLanguage();
        $language = (new NameLanguage($this->edited()))->detect((string) $product->original());
        $base = NameComposer::filterColor($facts->color);
        $filterColor = array_find($this->edited()['colors'], static fn (array $row): bool => $row['id'] === $base);
        $from = static fn (?string $field, ?string $name): string => match (true) {
            filled($field) => $field.' ('.__('ai.names.facts.from_field').')',
            $name !== null => $name.' ('.__('ai.names.facts.from_name').')',
            default => __('ai.names.facts.none'),
        };

        return [
            'original' => (string) $product->original(),
            'stored' => __('ai.names.source.'.match (true) {
                filled($product->source) => 'supplier',
                $product->original() === null => 'lost',
                default => 'current',
            }),
            'language' => $language === null ? __('ai.names.facts.language_unknown') : __('ai.language.'.$language),
            'type' => $facts->type === null ? __('ai.names.facts.none') : ltrim($facts->type['found'].' → '.$facts->type['words'][$primary], ' →'),
            'brand' => $from($product->brand, $facts->brand),
            'model' => $from($product->model, $facts->model),
            'color' => $facts->originalColor ?? __('ai.names.facts.none'),
            'filter_color' => $filterColor === null ? __('ai.names.facts.to_check') : trim(explode('/', $filterColor['words'][$primary])[0]),
            'values' => implode(', ', array_map(
                fn (array $row): string => $row['found'].($row['field'] === '' ? '' : ' ('.($this->fields()[$row['field']] ?? $row['field']).')'),
                $facts->values,
            )) ?: __('ai.names.facts.none'),
            'removed' => implode(', ', $facts->removed) ?: __('ai.names.facts.none'),
            'field_color' => $product->colors === [] ? __('ai.names.facts.none') : implode(', ', $product->colors),
        ];
    }

    /** @return array<string, array<string, string>> group => key => name */
    protected function productOptions(): array
    {
        $names = static fn (array $products): array => array_map(static fn (NameProduct $product): string => $product->name, $products);

        return array_filter([
            __('ai.names.demo_products') => $names(app(DemoNames::class)->products()),
            __('ai.names.shop_products') => $names($this->shopProducts(self::SHOWN) + array_filter([$this->product => $this->chosenShopProduct()])),
        ]);
    }

    protected function chosen(): NameResult
    {
        $product = $this->chosenShopProduct();
        if ($product !== null) {
            // From the list, because only there it is seen that another product gets the same name.
            return array_find($this->results(static::CHECKED), static fn (NameResult $result): bool => $result->product->key === $product->key)
                ?? $this->composer([$product])->compose($product);
        }
        $demo = app(DemoNames::class);
        $products = $demo->products();

        return (new NameComposer($demo->settings($this->edited())))->compose($products[$this->product] ?? reset($products));
    }

    /** @return list<NameResult> the newest products of the shop with their composed names */
    protected function results(int $limit): array
    {
        return $this->once('results.'.$limit, fn (): array => NameResult::markSameNames(
            array_map($this->composer($this->shopProducts($limit))->compose(...), array_values($this->shopProducts($limit))),
            $this->composer($this->shopProducts($limit))->neighbours(),
        ));
    }

    protected function shopTotal(): int
    {
        return $this->levelWorkspace() === null ? 0 : app(NameCatalog::class)->count(self::workspace());
    }

    protected static function state(NameResult $result): string
    {
        return $result->isReady() ? 'ready' : ($result->lacksData() ? 'missing' : 'check');
    }

    /**
     * @param  list<NameResult>  $results
     * @return array<string, int> first words of names whose type is not in the dictionary, the most frequent first
     */
    protected static function unknownTypes(array $results): array
    {
        return collect($results)
            ->filter(static fn (NameResult $result): bool => $result->facts->type === null && $result->facts->firstWord !== '')
            ->countBy(static fn (NameResult $result): string => mb_strtolower($result->facts->firstWord))
            ->sortDesc()->take(20)->all();
    }

    /**
     * @param  list<NameResult>  $results
     * @return array<string, int> words no rule could place, the most frequent first
     */
    protected static function unknownWords(array $results): array
    {
        return collect($results)
            ->flatMap(static fn (NameResult $result): array => array_unique(array_map(
                static fn (string $word): string => mb_strtolower(trim(NameParser::unquoted($word), ' .,;:!()')),
                $result->facts->extra,
            )))
            ->filter(static fn (string $word): bool => mb_strlen($word) > 2)
            ->countBy()->sortDesc()->take(30)->all();
    }

    /** @param array<NameProduct> $products */
    private function composer(array $products): NameComposer
    {
        return $this->levelWorkspace() === null
            ? new NameComposer($this->edited())
            : $this->once('composer.'.md5(implode(',', array_column($products, 'key'))), fn (): NameComposer => app(NameCatalog::class)->composer(self::workspace(), $this->edited(), array_values($products)));
    }

    /** @return array<string, NameProduct> */
    private function shopProducts(int $limit): array
    {
        // The platform standard belongs to every shop, so the products of one shop are not shown there.
        return $this->levelWorkspace() === null ? [] : $this->once('products.'.$limit, fn (): array => self::byKey(
            app(NameCatalog::class)->products(self::workspace(), $limit, codes: $this->usedFields()),
        ));
    }

    private function chosenShopProduct(): ?NameProduct
    {
        if ($this->levelWorkspace() === null || ! ctype_digit($this->product)) {
            return null;
        }

        return $this->once('product.'.$this->product, fn (): ?NameProduct => app(NameCatalog::class)
            ->products(self::workspace(), 1, [(int) $this->product], $this->usedFields())[0] ?? null);
    }

    /** @return list<string> codes of the matrix fields the rules use */
    private function usedFields(): array
    {
        return array_values(array_filter(array_map(AiNameBlock::fieldCode(...), NameSettings::usedBlocks($this->edited()))));
    }

    /**
     * @param  list<NameProduct>  $products
     * @return array<string, NameProduct>
     */
    private static function byKey(array $products): array
    {
        return array_column(array_map(static fn (NameProduct $product): array => [$product->key, $product], $products), 1, 0);
    }

    /** @param array<string, mixed> $settings */
    private function change(array $settings): void
    {
        $settings = NameSettings::normalize($settings);
        // Only the rules: a word being typed in the dictionary must not disappear.
        $this->data['blocks'] = $settings['blocks'];
        $this->data['type_blocks'] = $settings['type_blocks'];
        $this->showOptions($settings);
    }

    /** @param array<string, mixed> $settings */
    private function show(array $settings): void
    {
        $this->data = $settings;
        $this->showOptions($settings);
    }

    /**
     * Settings keep only what differs from the usual look, the form needs a row for every part.
     *
     * @param  array<string, mixed>  $settings
     */
    private function showOptions(array $settings): void
    {
        foreach (NameSettings::usedBlocks($settings) as $block) {
            $this->data['block_options'][$block] ??= NameSettings::optionsFor($settings, $block);
        }
    }

    /**
     * @param  array<string, list<string>>  $active
     * @param  array<string, list<string>>  $edited
     * @return array{active: string, edited: string}
     */
    private function changedOrders(array $active, array $edited): array
    {
        $locales = array_keys(array_filter($edited, static fn (array $order, string $locale): bool => $order !== $active[$locale], ARRAY_FILTER_USE_BOTH));
        $text = fn (array $orders): string => implode('; ', array_map(
            fn (string $locale): string => __('ai.language.'.$locale).': '.$this->blockNames($orders[$locale]),
            $locales,
        ));

        return ['active' => $text($active), 'edited' => $text($edited)];
    }

    /**
     * @param  list<array<string, mixed>>  $active
     * @param  list<array<string, mixed>>  $edited
     * @return array{active: string, edited: string}
     */
    private static function changedWords(array $active, array $edited): array
    {
        $before = array_column($active, null, 'id');
        $after = array_column($edited, null, 'id');
        $changed = array_filter(array_intersect_key($after, $before), static fn (array $row): bool => $row !== $before[$row['id']]);

        return [
            'active' => __('ai.names.rows', ['count' => count($active)]),
            'edited' => __('ai.names.rows_changed', [
                'added' => count(array_diff_key($after, $before)),
                'changed' => count($changed),
                'removed' => count(array_diff_key($before, $after)),
            ]),
        ];
    }

    private function display(string $key, mixed $value): string
    {
        return match ($key) {
            'required' => $this->blockNames($value) ?: __('ai.keywords.none'),
            'keep_manual', 'trust_color_field' => $value ? __('ai.keywords.yes') : __('ai.keywords.no'),
            'prepare_since' => $value !== '' ? __('ai.keywords.yes') : __('ai.keywords.no'),
            'type_blocks' => __('ai.names.own_rules', ['count' => count($value)]),
            'block_options' => $this->blockNames(array_keys($value)) ?: __('ai.keywords.none'),
            default => (string) $value,
        };
    }

    /** @param list<string> $blocks */
    private function blockNames(array $blocks): string
    {
        return implode(', ', array_map($this->blockLabel(...), $blocks));
    }
}
