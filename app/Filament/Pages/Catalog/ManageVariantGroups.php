<?php

namespace App\Filament\Pages\Catalog;

use App\Enums\AiProcessVersionStatus;
use App\Enums\VariantGroupRole;
use App\Enums\VariantGroupTrust;
use App\Filament\Pages\Ai\ProcessPage;
use App\Models\ProductType;
use App\Models\VariantGroupRejection;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameResult;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\VariantGroups\GroupCatalog;
use App\Services\Catalog\VariantGroups\GroupField;
use App\Services\Catalog\VariantGroups\GroupFinder;
use App\Services\Catalog\VariantGroups\GroupItem;
use App\Services\Catalog\VariantGroups\GroupNames;
use App\Services\Catalog\VariantGroups\GroupProposal;
use App\Services\Catalog\VariantGroups\GroupResult;
use App\Services\Catalog\VariantGroups\GroupSettings;
use App\Services\Localization\ContentLocaleResolver;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/** Rules by which separate products are proposed as variants of one product. The screen changes no product. */
class ManageVariantGroups extends ProcessPage
{
    /** Products compared at once, the newest first. */
    protected const CHECKED = 2000;

    protected const SHOWN = 50;

    protected const FILTERS = ['all', 'ready', 'check', 'decide'];

    protected static ?string $slug = 'variant-groups';

    protected static bool $shouldRegisterNavigation = true;

    protected static string|\UnitEnum|null $navigationGroup = 'Каталог';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.catalog.manage-variant-groups';

    #[Url]
    public string $tab = 'proposals';

    #[Url]
    public string $filter = 'all';

    /** Kind of product whose rule is edited; empty is the common rule. */
    #[Url]
    public string $type = '';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('variant_groups.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('variant_groups.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('variant_groups.subtitle');
    }

    protected static function settingsClass(): string
    {
        return GroupSettings::class;
    }

    protected function load(array $settings): void
    {
        $this->data = GroupSettings::normalize($settings);
    }

    protected function input(): array
    {
        return $this->edited();
    }

    /** An empty role takes the characteristic out of the rule. */
    public function setRole(string $code, string $role): void
    {
        abort_unless(array_key_exists($code, $this->characteristics()), 404);
        $settings = $this->edited();
        $roles = GroupSettings::withRole(GroupSettings::rolesFor($settings, $this->typeId()), $code, VariantGroupRole::tryFrom($role));

        if ($this->typeId() === null) {
            $settings['roles'] = $roles;
        } else {
            $settings['type_roles'][$this->typeId()] = $roles;
        }
        $this->change($settings);
    }

    public function useCommonRule(): void
    {
        $settings = $this->edited();
        unset($settings['type_roles'][$this->typeId() ?? '']);
        $this->change($settings);
    }

    public function openRule(string $type): void
    {
        $this->type = $type;
        $this->tab = 'rules';
    }

    /** The proposal comes back by itself when its products, their values or the rule change. */
    public function reject(string $fingerprint): void
    {
        $this->authorizeWorkspace();
        $proposal = array_find($this->result()->proposals, static fn (GroupProposal $proposal): bool => $proposal->fingerprint === $fingerprint);
        abort_if($proposal === null, 404);
        VariantGroupRejection::query()->firstOrCreate(
            ['workspace_id' => self::workspace()->id, 'fingerprint' => $fingerprint],
            ['product_ids' => $proposal->productIds(), 'rejected_by' => $this->user()->id],
        );
        $this->read = [];
    }

    public function restore(string $fingerprint): void
    {
        $this->authorizeWorkspace();
        VariantGroupRejection::query()->where('fingerprint', $fingerprint)->delete();
        $this->read = [];
    }

    // Readers used by the view are protected: Livewire lets the browser call any public method and returns its result.

    /** @return array<string, mixed> settings of the screen, saved or not */
    protected function edited(): array
    {
        return GroupSettings::normalize($this->data);
    }

    protected function active(): array
    {
        return $this->once('normalized', fn (): array => GroupSettings::normalize(parent::active()));
    }

    protected function changes(): array
    {
        $changes = [];
        $edited = $this->edited();
        foreach ($this->active() as $key => $value) {
            if ($value !== $edited[$key]) {
                $changes[$key] = ['active' => $this->display($key, $value), 'edited' => $this->display($key, $edited[$key])];
            }
        }

        return $changes;
    }

    /** @return array<string, mixed> names are read by the rule in force, or by its draft while nothing is published */
    protected function nameSettings(): array
    {
        return $this->once('names', function (): array {
            $versions = ProcessVersions::of(NameSettings::class);
            $draft = $this->usesNameDraft() ? $versions->find($this->levelWorkspace(), AiProcessVersionStatus::Draft) : null;

            return NameSettings::normalize($versions->settings($this->levelWorkspace(), $draft));
        });
    }

    protected function usesNameDraft(): bool
    {
        return $this->once('names.draft', function (): bool {
            $versions = ProcessVersions::of(NameSettings::class);

            return $versions->find($this->levelWorkspace(), AiProcessVersionStatus::Active) === null
                && $versions->find($this->levelWorkspace(), AiProcessVersionStatus::Draft) !== null;
        });
    }

    /** @return array<string, GroupField> */
    protected function fields(): array
    {
        return $this->once('fields', static fn (): array => app(GroupCatalog::class)->fields(self::workspace()));
    }

    /** @return array<string, string> code => name of everything a rule may use */
    protected function characteristics(): array
    {
        return $this->once('characteristics', function (): array {
            $names = [];
            foreach (GroupSettings::STANDARD as $code) {
                $names[$code] = __('variant_groups.characteristic.'.$code);
            }
            foreach ($this->fields() as $code => $field) {
                if (! $field->isLongText && ! in_array($code, GroupSettings::STANDARD, true)) {
                    $names[GroupSettings::FIELD.$code] = $field->label;
                }
            }

            return $names;
        });
    }

    protected function name(string $code): string
    {
        return $this->characteristics()[$code] ?? $this->fields()[GroupSettings::fieldCode($code) ?? '']->label ?? $code;
    }

    /** @return array<string, string> kinds of products: words of the dictionary, then product types of the card */
    protected function types(): array
    {
        return $this->once('types', function (): array {
            $primary = $this->primaryLanguage();
            $types = [];
            foreach ($this->nameSettings()['types'] as $row) {
                $types[$row['id']] = $row['words'][$primary] ?: (string) array_find($row['words'], filled(...));
            }
            foreach ($this->cardTypes() as $id => $label) {
                $types[GroupSettings::CARD_TYPE.$id] = __('variant_groups.card_type_option', ['type' => $label]);
            }

            return $types;
        });
    }

    /** @return array<string, string> */
    protected function cardTypes(): array
    {
        return $this->levelWorkspace() === null ? [] : $this->once('card_types', fn (): array => ProductType::query()
            ->where('is_default', false)->get()
            ->mapWithKeys(fn (ProductType $type): array => [$type->id => $type->localized_labels[$this->primaryLanguage()] ?? $type->code])
            ->sort()->all());
    }

    /** Null is the common rule. */
    protected function typeId(): ?string
    {
        return array_key_exists($this->type, $this->types()) ? $this->type : null;
    }

    protected function primaryLanguage(): string
    {
        return $this->once('primary', static fn (): string => app(ContentLocaleResolver::class)->primary(self::workspace()));
    }

    protected function result(): GroupResult
    {
        return $this->once('result', function (): GroupResult {
            if ($this->levelWorkspace() === null) {
                return new GroupResult([], []);
            }
            $names = $this->nameSettings();
            $items = app(GroupCatalog::class)->items(self::workspace(), $this->edited(), $names, GroupNames::fields($names), static::CHECKED);

            return (new GroupFinder($this->edited(), $this->fields()))->find($items, array_keys($this->rejections()));
        });
    }

    /** @return array<string, VariantGroupRejection> by fingerprint */
    protected function rejections(): array
    {
        return $this->once('rejections', static fn (): array => VariantGroupRejection::query()->latest()->get()->keyBy('fingerprint')->all());
    }

    /** @return list<GroupProposal> */
    protected function proposals(bool $rejected = false): array
    {
        return array_values(array_filter(
            $this->result()->proposals,
            fn (GroupProposal $proposal): bool => isset($this->rejections()[$proposal->fingerprint]) === $rejected,
        ));
    }

    /** At least two of its products were declined together earlier, and something has changed since. */
    protected function wasRejected(GroupProposal $proposal): bool
    {
        return array_any(
            array_diff_key($this->rejections(), [$proposal->fingerprint => true]),
            static fn (VariantGroupRejection $rejection): bool => count(array_intersect($rejection->product_ids, $proposal->productIds())) > 1,
        );
    }

    /** @return array{common: NameResult, variants: array<int, NameResult>} */
    protected function names(GroupProposal $proposal): array
    {
        $names = $this->once('composer', function (): GroupNames {
            $catalog = app(NameCatalog::class);
            $products = array_merge([], ...array_map(static fn (GroupProposal $proposal): array => array_column($proposal->items, 'product'), $this->result()->proposals));

            return new GroupNames($this->nameSettings(), $catalog->brands(self::workspace()), $catalog->composer(self::workspace(), $this->nameSettings(), $products));
        });

        return $names->of($proposal);
    }

    /** Until the name can be composed, the group is called by what its products share. */
    protected function heading(GroupProposal $proposal, NameResult $common): string
    {
        return $common->names[$this->primaryLanguage()]
            ?? (implode(' ', array_map(static fn (string $code): string => $proposal->common[$code]->text, array_intersect(['type', 'brand', 'model', 'words'], array_keys($proposal->common))))
                ?: $proposal->items[0]->product->name);
    }

    /** @return list<array{item: GroupItem, missing: list<string>}> products the rule knows the kind of, then the rest */
    protected function incomplete(): array
    {
        $rows = $this->result()->incomplete;
        usort($rows, static fn (array $a, array $b): int => count($a['missing']) <=> count($b['missing']));

        return $rows;
    }

    protected function total(): int
    {
        return $this->levelWorkspace() === null ? 0 : app(NameCatalog::class)->count(self::workspace());
    }

    private function authorizeWorkspace(): void
    {
        abort_unless($this->levelWorkspace() !== null && $this->versions()->canManage($this->user(), self::workspace()), 403);
    }

    /** @param array<string, mixed> $settings */
    private function change(array $settings): void
    {
        $this->data = GroupSettings::normalize($settings);
        $this->read = [];
    }

    private function display(string $key, mixed $value): string
    {
        return match ($key) {
            'roles' => implode('; ', array_filter(array_map(function (VariantGroupRole $role) use ($value): string {
                $codes = GroupSettings::codes($value, $role);

                return $codes === [] ? '' : $role->label().': '.implode(', ', array_map($this->name(...), $codes));
            }, VariantGroupRole::cases()))),
            'type_roles', 'card_types' => implode(', ', array_map(fn (int|string $id): string => $this->types()[$id] ?? (string) $id, array_keys($value))) ?: __('ai.keywords.none'),
            'trust' => VariantGroupTrust::from($value)->label(),
            'group_field' => $value === '' ? __('ai.keywords.none') : $this->name(GroupSettings::FIELD.$value),
            default => (string) $value,
        };
    }
}
