<?php

namespace App\Services\Catalog\Preparation;

use App\Enums\AiNameAction;
use App\Enums\AiNameBlock;
use App\Enums\AiProcessVersionStatus;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\ProductLifecycleStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductPreparation;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameResult;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\BrandManager;
use App\Services\Localization\Exceptions\LocalizedValueException;
use App\Services\Localization\ProductLocalizedValueWriter;
use App\Services\ProductStructure\CategoryByName;
use App\Support\Workspace\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Fills the category, the brand, the name and the stated characteristics of a draft from a source by the names dictionary of the shop.
 * No AI and no request. Only empty fields are filled, except a name nobody corrected by hand. Every field is filled
 * once: what a person changed or took back is never filled again.
 */
final class ProductPreparationService
{
    public const int LIMIT = 200;

    private const string CATEGORY = 'category';

    private const string BRAND = 'brand';

    public function __construct(
        private readonly NameCatalog $catalog,
        private readonly BrandManager $brands,
        private readonly ProductLocalizedValueWriter $names,
        private readonly WorkspaceContext $context,
        private readonly PreparedFieldValues $fields,
    ) {}

    /** Prepares products created since the shop switched it on. Does nothing while it is off. */
    public function prepareNew(Workspace $workspace, string $sourceId): int
    {
        return $this->prepare($workspace, fn (Builder $query) => $query->where('data_source_id', $sourceId));
    }

    /**
     * The same for products an import without a source of its own has just created: a file, a catalogue of a shop. A name that
     * is not the one of a supplier is kept, because it is stored as written by a person.
     *
     * @param  list<int>  $productIds
     */
    public function prepareImported(Workspace $workspace, array $productIds): int
    {
        return array_sum(array_map(
            fn (array $ids): int => $this->prepare($workspace, static fn (Builder $query) => $query->whereKey($ids)),
            array_chunk($productIds, self::LIMIT),
        ));
    }

    /** @param \Closure(Builder<Product>): mixed $which */
    private function prepare(Workspace $workspace, \Closure $which): int
    {
        $versions = ProcessVersions::of(NameSettings::class);
        $settings = NameSettings::normalize($versions->settings($workspace));

        if ($settings['prepare_since'] === '') {
            return 0;
        }

        $ids = $this->drafts($workspace)
            ->tap($which)
            ->where('created_at', '>=', CarbonImmutable::parse($settings['prepare_since'])->setTimezone(config('app.timezone')))
            ->whereNotIn('id', ProductPreparation::withoutWorkspaceScope()->select('product_id')->where('workspace_id', $workspace->id))
            ->latest('id')
            ->limit(self::LIMIT)
            ->pluck('id')
            ->all();
        $actor = $versions->find($workspace, AiProcessVersionStatus::Active)?->publisher;

        return $actor === null ? 0 : count($this->apply($workspace, $this->plan($workspace, $ids, $settings), $actor));
    }

    /**
     * What would be filled. Reads only.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $settings
     * @return list<PreparationPlan>
     */
    public function plan(Workspace $workspace, array $ids, array $settings): array
    {
        // The names catalogue reads the current company only.
        if ($ids === [] || $this->context->id() !== (string) $workspace->id) {
            return [];
        }

        $products = $this->drafts($workspace)->whereKey($ids)->get(['id', 'category_id', 'brand_id', 'data_source_id'])->keyBy('id');
        $done = ProductPreparation::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)->whereIn('product_id', $products->modelKeys())->get()->keyBy('product_id');
        $categories = Category::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('is_active', true)->pluck('id')->flip();
        $brands = Brand::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('is_active', true)->pluck('id', 'name');
        $codes = array_values(array_filter(array_map(AiNameBlock::fieldCode(...), NameSettings::usedBlocks($settings))));
        $named = $this->catalog->products($workspace, count($ids), $products->modelKeys(), $codes);
        $composer = $this->catalog->composer($workspace, $settings, $named);
        $results = NameResult::markSameNames(array_map($composer->compose(...), $named), $composer->neighbours());
        // What a doubtful name states is doubtful too; a doubt about a translation is not about the facts.
        $fields = $this->fields->plan($workspace, array_values(array_filter(
            $results,
            static fn (NameResult $result): bool => $result->isCertainIn(NameSettings::languages()[0]),
        )));
        $byName = CategoryByName::in((string) $workspace->id);
        $plans = [];

        foreach ($results as $result) {
            $product = $products[(int) $result->product->key];
            // The current name of a source may be a name the platform sent there. A file has no such way back.
            if (blank($result->product->source) && ($product->data_source_id !== null || $result->product->original() === null)) {
                continue;
            }

            $filled = array_keys($done->get($product->id)?->changes ?? []);
            $category = $byName->categoryOf((string) $result->product->original(), $result->facts, $product->brand_id === null ? null : (string) $product->brand_id);
            $brand = $result->facts->brand;

            $plans[] = new PreparationPlan(
                (int) $product->id,
                (string) $result->product->original(),
                $result->facts->type['words'][NameSettings::languages()[0]] ?? null,
                $product->category_id === null && $category !== null && isset($categories[$category]) && ! in_array(self::CATEGORY, $filled, true) ? $category : null,
                $product->brand_id === null && $brand !== null && isset($brands[$brand]) && ! in_array(self::BRAND, $filled, true) ? (string) $brands[$brand] : null,
                array_diff_key($this->certainNames($result), array_flip(array_map(static fn (string $key): string => substr($key, 5), array_filter($filled, static fn (string $key): bool => str_starts_with($key, 'name.'))))),
                array_diff_key($fields[$product->id] ?? [], array_flip($filled)),
            );
        }

        return $plans;
    }

    /**
     * @param  list<PreparationPlan>  $plans
     * @return list<int> products that were changed
     */
    public function apply(Workspace $workspace, array $plans, User $actor): array
    {
        $changed = [];

        foreach ($plans as $plan) {
            if (! $plan->isEmpty() && $this->applyOne($workspace, $plan, $actor)) {
                $changed[] = $plan->productId;
            }
        }

        return $changed;
    }

    /** @return bool false when somebody has changed every value since */
    public function undo(Workspace $workspace, ProductPreparation $preparation, User $actor): bool
    {
        return DB::transaction(function () use ($workspace, $preparation, $actor): bool {
            $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($preparation->product_id)->lockForUpdate()->firstOrFail();
            $restored = false;

            foreach ($preparation->changes as $key => $change) {
                if (str_starts_with($key, 'field.')) {
                    $restored = $this->fields->clear($workspace, $change) || $restored;

                    continue;
                }

                if ($key === self::CATEGORY || $key === self::BRAND) {
                    $column = $key.'_id';
                    if ((string) $product->{$column} === (string) $change['after']) {
                        $product->update([$column => $change['before']]);
                        $restored = true;
                    }

                    continue;
                }

                // "name.uk", "meta_title.de"
                [$code, $locale] = explode('.', $key, 2);
                $field = LocalizedProductField::from($code);
                if (($product->{$field->translationsColumn()}[$locale] ?? null) !== $change['after']) {
                    continue;
                }

                if ($change['before'] === null) {
                    $this->names->clear($product, $field, $locale);
                } else {
                    $this->names->set($product, $field, $locale, $change['before'], LocalizedValueOrigin::from($change['origin']), actorId: $actor->id);
                }
                $product->refresh();
                $restored = true;
            }

            $preparation->update(['undone_at' => now()]);

            return $restored;
        });
    }

    private function applyOne(Workspace $workspace, PreparationPlan $plan, User $actor): bool
    {
        return DB::transaction(function () use ($workspace, $plan, $actor): bool {
            $product = $this->drafts($workspace)->whereKey($plan->productId)->lockForUpdate()->first();

            if ($product === null) {
                return false;
            }

            $changes = [];

            if ($plan->brandId !== null && $this->brands->fillEmptyFromSource($workspace, $plan->productId, $plan->brandId)) {
                $changes[self::BRAND] = ['before' => null, 'after' => $plan->brandId];
                $product->refresh();
            }

            if ($plan->categoryId !== null && $product->category_id === null) {
                $product->update(['category_id' => $plan->categoryId]);
                $changes[self::CATEGORY] = ['before' => null, 'after' => $plan->categoryId];
            }

            $origins = ProductLocalizedValueProvenance::withoutGlobalScopes()
                ->where('workspace_id', $workspace->id)->where('product_id', $product->id)->where('field', LocalizedProductField::Name)
                ->get()->keyBy('locale');

            foreach ($plan->names as $locale => $name) {
                $before = $product->name_translations[$locale] ?? null;
                $origin = $origins->get($locale)?->origin;

                // A person may have corrected the name after the plan was made.
                if ($before === $name || (filled($before) && $origin === LocalizedValueOrigin::Manual)) {
                    continue;
                }

                try {
                    $this->names->set($product, LocalizedProductField::Name, $locale, $name, LocalizedValueOrigin::AiAccepted, actorId: $actor->id);
                } catch (LocalizedValueException) {
                    continue;
                }

                $changes['name.'.$locale] = [
                    'before' => filled($before) ? $before : null,
                    'after' => $name,
                    'origin' => ($origin ?? LocalizedValueOrigin::Import)->value,
                ];
                $product->refresh();
            }

            foreach ($plan->fields as $key => $value) {
                if ($this->fields->fill($workspace, $value)) {
                    $changes[$key] = $value;
                }
            }

            if ($changes === []) {
                return false;
            }

            $preparation = ProductPreparation::withoutWorkspaceScope()->firstOrNew(['workspace_id' => $workspace->id, 'product_id' => $product->id]);
            $preparation->fill(['changes' => [...($preparation->changes ?? []), ...$changes], 'undone_at' => null])->save();

            return true;
        });
    }

    /** @return array<string, string> language => name nothing speaks against */
    private function certainNames(NameResult $result): array
    {
        return array_filter(array_intersect_key($result->names, $result->product->values), static fn (?string $name, string $locale): bool => $result->isCertainIn($locale) && in_array(
            $result->action($locale, true),
            [AiNameAction::Create, AiNameAction::Update, AiNameAction::Replace],
            true,
        ), ARRAY_FILTER_USE_BOTH);
    }

    private function drafts(Workspace $workspace)
    {
        return Product::withoutWorkspaceScope()
            ->where('workspace_id', $workspace->id)
            ->where('lifecycle_status', ProductLifecycleStatus::Draft);
    }
}
