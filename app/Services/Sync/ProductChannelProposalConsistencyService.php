<?php

namespace App\Services\Sync;

use App\Models\AdobeProductCategory;
use App\Models\ConnectorAccount;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Looks for reasons to doubt a proposed category: the name of the product speaks of another category of the store,
 * or the product is of another type than the rest of its category. It knows no trade and no word list:
 * the names of the store's own categories and the products of the same category say what is usual.
 */
final class ProductChannelProposalConsistencyService
{
    /** The first products of a category say what is usual in it, a page and the whole channel read the same ones. */
    private const int SAMPLE = 50;

    private const int MIN_SAMPLE = 5;

    private const float USUAL_SHARE = 0.8;

    /** @var array<string, list<string>> stems of the words of a name, by external category ID */
    private array $categoryStems = [];

    /** @var array<string, list<string>> external category IDs by the beginning of a word */
    private array $categoriesByBeginning = [];

    /** @var array<int, array{names: list<string>, type: ?string}> by category of the platform */
    private array $usual = [];

    /** @var array<string, float> */
    private array $foreignShares = [];

    /**
     * @param  Collection<string, AdobeProductCategory>  $available
     * @param  list<int>  $masterCategoryIds
     */
    public function prepare(ConnectorAccount $account, Collection $available, array $masterCategoryIds): void
    {
        $this->categoryStems = $this->categoriesByBeginning = $this->usual = $this->foreignShares = [];

        foreach ($available as $externalId => $category) {
            $stems = array_map($this->stem(...), $this->words((string) $category->name));

            if ($stems !== []) {
                $this->categoryStems[(string) $externalId] = $stems;
                $this->categoriesByBeginning[mb_substr($stems[0], 0, 3)][] = (string) $externalId;
            }
        }

        $ranked = Product::withoutWorkspaceScope()
            ->where('workspace_id', $account->workspace_id)
            ->whereIntegerInRaw('category_id', $masterCategoryIds)
            ->toBase()
            ->selectRaw('category_id, name, merchant_type, ROW_NUMBER() OVER (PARTITION BY category_id ORDER BY id) AS place');

        foreach (DB::query()->fromSub($ranked, 'ranked')->where('place', '<=', self::SAMPLE)->get()->groupBy('category_id') as $categoryId => $rows) {
            $types = array_count_values($rows->pluck('merchant_type')->filter()->map(fn ($type): string => mb_strtolower(trim((string) $type)))->all());
            arsort($types);
            $isUsual = $rows->count() >= self::MIN_SAMPLE && $types !== [] && reset($types) / $rows->count() >= self::USUAL_SHARE;
            $this->usual[(int) $categoryId] = [
                'names' => $rows->pluck('name')->map(strval(...))->all(),
                'type' => $isUsual ? (string) array_key_first($types) : null,
            ];
        }
    }

    /** @return ?string the type usual in the category, when the product is of another one */
    public function unusualType(Product $product): ?string
    {
        $usual = $this->usual[(int) $product->category_id]['type'] ?? null;
        $own = mb_strtolower(trim((string) $product->merchant_type));

        return $usual !== null && $own !== '' && $own !== $usual ? $usual : null;
    }

    /**
     * @param  Collection<string, AdobeProductCategory>  $available
     * @return array{category: ?AdobeProductCategory, usual: bool} another category named in the product; usual when many products of the category are named so
     */
    public function namedCategory(Product $product, string $proposedId, Collection $available): array
    {
        $namedId = $this->foreignCategory((string) $product->name, $proposedId, $available);

        if ($namedId === null) {
            return ['category' => null, 'usual' => false];
        }

        $names = $this->usual[(int) $product->category_id]['names'] ?? [];
        // "Battery for a drill" in the category of parts: all products there name another category, it says nothing.
        $share = $this->foreignShares[$product->category_id.'|'.$proposedId] ??= $names === [] ? 0.0 : count(array_filter(
            $names,
            fn (string $name): bool => $this->foreignCategory($name, $proposedId, $available) !== null,
        )) / count($names);

        return [
            'category' => $available->get($namedId),
            'usual' => count($names) >= self::MIN_SAMPLE && $share > 1 - self::USUAL_SHARE,
        ];
    }

    /** @param  Collection<string, AdobeProductCategory>  $available */
    private function foreignCategory(string $name, string $proposedId, Collection $available): ?string
    {
        $words = $this->words($name);

        if (! isset($this->categoryStems[$proposedId]) || $this->names($words, $this->categoryStems[$proposedId])) {
            return null;
        }

        foreach ($words as $word) {
            foreach ($this->categoriesByBeginning[mb_substr($word, 0, 3)] ?? [] as $externalId) {
                if ($this->names($words, $this->categoryStems[$externalId])
                    && ! $this->areRelated($available->get($externalId), $available->get($proposedId))) {
                    return $externalId;
                }
            }
        }

        return null;
    }

    private function areRelated(AdobeProductCategory $left, AdobeProductCategory $right): bool
    {
        [$left, $right] = ['/'.$left->provider_path.'/', '/'.$right->provider_path.'/'];

        return str_starts_with($left, $right) || str_starts_with($right, $left);
    }

    /**
     * @param  list<string>  $words
     * @param  list<string>  $stems
     */
    private function names(array $words, array $stems): bool
    {
        foreach ($stems as $stem) {
            foreach ($words as $word) {
                if (str_starts_with($word, $stem)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /** @return list<string> */
    private function words(string $value): array
    {
        return array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($value)) ?: [],
            static fn (string $word): bool => mb_strlen($word) >= 4 && preg_match('/\p{L}/u', $word) === 1,
        ));
    }

    /** The end of a word changes with its form in most languages, the beginning does not. */
    private function stem(string $word): string
    {
        return mb_substr($word, 0, max(4, mb_strlen($word) - 2));
    }
}
