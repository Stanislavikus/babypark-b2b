<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceDoubt;
use App\Enums\BuyerVoiceState;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reviews paid for before models were told apart. They go to a model only when the title they were bought by proves it, by the
 * same rule as a new purchase. Otherwise they are set aside: nothing is deleted or changed, and no card, analysis or text uses them until the title
 * is proven or a person confirms whose they are.
 */
final class SavedReviews
{
    /** In front of the key of a model whose reviews are set aside. No key of a product begins with it. */
    public const ASIDE = '?';

    /** Reviews are bought or on their way. */
    private const BOUGHT = [BuyerVoiceState::Done, BuyerVoiceState::Ordering, BuyerVoiceState::Reading];

    private const PORTION = 500;

    public function __construct(private readonly BuyerVoiceCollector $collector) {}

    /**
     * Gives every saved model to its owner, those set aside before too.
     *
     * @param  bool  $onlyAside  look again only at what is set aside: a word may have been added to the dictionary since
     * @param  bool  $withLost  and at models no card has any more: a type added to the dictionary changes how a card is read, and its reviews go with it
     * @return list<array{key: string, titles: list<string>, reviews: int, cards: array<int, string>, owner: ?string}> what has moved, been set aside or stays aside
     */
    public function settle(Workspace $workspace, bool $onlyAside = false, bool $withLost = false): array
    {
        $of = static fn (string $model): Builder => $model::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNotNull('model_key')
            ->unless(! $onlyAside || $withLost, static fn (Builder $query): Builder => $query->where('model_key', 'like', self::ASIDE.'%'));
        $keys = $of(BuyerVoiceLookup::class)->distinct()->pluck('model_key')->merge($of(BuyerVoiceInsight::class)->distinct()->pluck('model_key'));
        if (! $onlyAside || $withLost) {
            $keys = $keys->merge($of(BuyerVoiceQuestions::class)->distinct()->pluck('model_key'));
        }
        if ($keys->isEmpty()) {
            return [];
        }
        $models = $this->modelsOfShop($workspace);
        if ($onlyAside && $withLost) {
            $left = array_column($this->movedCards($workspace, array_map(static fn (VoiceModel $model): string => $model->key, $models)), 'model_key');
            $current = array_unique(array_map(static fn (VoiceModel $model): string => $model->key, $models));
            $keys = $keys->filter(fn (string $key): bool => str_starts_with($key, self::ASIDE) || in_array($key, $left, true)
                || (! in_array($key, $current, true) && array_any($models, fn (VoiceModel $model): bool => $this->isCandidate($model, $key) || self::mayHaveBeen($model, $key))));
        }

        return $this->settleKeys($workspace, $keys->unique()->sort()->values()->all(), $models);
    }

    /**
     * Cards whose brand, model or name was changed leave the reviews of their former model. Reads the whole shop only when there are such cards.
     *
     * @param  list<int>  $productIds
     */
    public function follow(Workspace $workspace, array $productIds): void
    {
        $keys = $this->collector->models($workspace, PHP_INT_MAX, $productIds)['products'];
        $moved = $this->movedCards($workspace, $keys, $productIds);
        if ($moved === []) {
            return;
        }
        // The card may also have found reviews set aside before: it says again what it said, or was corrected at last.
        $brands = array_unique(array_map(static fn (string $key): string => explode('|', $key, 2)[0], array_intersect_key($keys, array_flip(array_column($moved, 'product_id')))));
        $aside = BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', 'like', self::ASIDE.'%')->distinct()->pluck('model_key')
            ->filter(static fn (string $key): bool => in_array(explode('|', ltrim($key, self::ASIDE), 2)[0], $brands, true))->all();
        $left = array_values(array_unique([...array_filter(array_column($moved, 'model_key'), is_string(...)), ...$aside]));
        sort($left);
        $this->settleKeys($workspace, $left, $this->modelsOfShop($workspace));
    }

    /**
     * @param  array<int, string>  $keys  of models by product, as the cards say now
     * @param  list<int>|null  $productIds  null for all
     * @return list<BuyerVoiceQuestions> work that still stands under another model
     */
    private function movedCards(Workspace $workspace, array $keys, ?array $productIds = null): array
    {
        return BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->when($productIds !== null, static fn (Builder $query): Builder => $query->whereIn('product_id', $productIds))
            ->get(['id', 'workspace_id', 'product_id', 'model_key', 'edits'])
            ->filter(static fn (BuyerVoiceQuestions $row): bool => $row->model_key !== ($keys[$row->product_id] ?? null)
                && ($row->model_key !== null || isset($row->edits['aside'])))->values()->all();
    }

    /**
     * @param  list<string>  $keys
     * @param  array<int, VoiceModel>  $models  by product
     * @return list<array{key: string, titles: list<string>, reviews: int, cards: array<int, string>, owner: ?string}>
     */
    private function settleKeys(Workspace $workspace, array $keys, array $models): array
    {
        // The model was unknown for a while: the card had no brand, or its names spoke of different goods.
        foreach ($this->movedCards($workspace, array_map(static fn (VoiceModel $model): string => $model->key, $models)) as $row) {
            if ($row->model_key === null) {
                $row->update(['model_key' => $models[$row->product_id]->key, 'is_stale' => true]);
                $this->restore($workspace, $row->model_key);
            }
        }
        $report = [];
        foreach ($keys as $key) {
            $settled = DB::transaction(fn (): ?array => $this->settleOne($workspace, (string) $key, $models));
            if ($settled !== null) {
                $report[] = $settled;
            }
        }

        return $report;
    }

    /** A person says that reviews set aside are about this product. Nothing is searched or paid for. */
    public function confirm(Workspace $workspace, string $key, int $productId): bool
    {
        $model = array_first($this->collector->models($workspace, 1, [$productId])['models']);
        if ($model === null || ! str_starts_with($key, self::ASIDE) || ! $this->isCandidate($model, $key)
            || $this->bought($workspace, $key)->isEmpty() || $this->bought($workspace, $model->key)->isNotEmpty()) {
            return false;
        }
        $for = ['product' => $productId, 'card' => $this->collector->cardOf($workspace, $productId)];
        DB::transaction(function () use ($workspace, $key, $model, $for): void {
            $this->bought($workspace, $key)->each(static fn (BuyerVoiceLookup $lookup) => $lookup->update(['is_confirmed' => true, 'confirmed_for' => $for]));
            $this->move($workspace, $key, $model->key);
            BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', $model->key)
                ->where('doubt', BuyerVoiceDoubt::OtherVersion)->update(['doubt' => null]);
            $this->restore($workspace, $model->key);
        });

        return true;
    }

    /**
     * @param  array<int, VoiceModel>  $models  by product
     * @return array{key: string, titles: list<string>, reviews: int, cards: array<int, string>, owner: ?string}|null null when nothing changes
     */
    private function settleOne(Workspace $workspace, string $key, array $models): ?array
    {
        $cards = array_filter($models, fn (VoiceModel $model): bool => $this->isCandidate($model, $key));
        $bought = $this->bought($workspace, $key);
        if ($cards === [] && $bought->isNotEmpty()) {
            $cards = array_filter($models, static fn (VoiceModel $model): bool => self::mayHaveBeen($model, $key));
        }
        $candidates = [];
        foreach ($cards as $model) {
            $candidates[$model->key] = isset($candidates[$model->key]) ? $candidates[$model->key]->and($model) : $model;
        }
        $hasInsight = BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', $key)->exists();
        $isAside = str_starts_with($key, self::ASIDE);
        if ($bought->isEmpty() && ! $hasInsight) {
            // Searches without a result belong to whoever was searched for.
            $owner = count($candidates) === 1 ? array_key_first($candidates) : $key;
        } elseif (($owner = $this->confirmedOwner($workspace, $key, $bought, $models)) === null) {
            // The only card left is no proof: its title has to be.
            $proven = $bought->isEmpty() ? [] : array_keys(array_filter($candidates, fn (VoiceModel $model): bool => $this->isProven($workspace, $model, $bought)));
            $owner = count($proven) === 1 ? $proven[0] : null;
        }
        // The word of the person is kept with the reviews and holds again as soon as the card says what it said.
        $isConfirmed = $owner !== null && $this->confirmedOwner($workspace, $key, $bought, $models) !== null;
        foreach ($bought as $lookup) {
            if ($lookup->is_confirmed !== ($isConfirmed && $lookup->confirmed_for !== null)) {
                $lookup->update(['is_confirmed' => ! $lookup->is_confirmed]);
            }
        }
        $target = $owner ?? ($isAside ? $key : $this->asideKey($workspace, $key));
        $this->move($workspace, $key, $target);

        // Every card works on under its own model. What was made from reviews of others is put away with them.
        $rows = $isAside ? collect() : BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', $key)->get();
        foreach ($rows as $row) {
            $row->model_key = isset($models[$row->product_id]) ? $models[$row->product_id]->key : null;
            $row->is_stale = $row->is_stale || $row->model_key !== $target;
            if (($bought->isNotEmpty() || $hasInsight) && ($owner === null || $row->model_key !== $owner) && $row->items !== null) {
                $row->edits = [...$row->edits ?? [], 'aside' => ['key' => $target, 'items' => $row->items, 'facts_hash' => $row->facts_hash]];
                $row->items = $row->facts_hash = null;
            }
            $row->save();
        }
        if ($isAside && $owner !== null) {
            $this->restore($workspace, $owner);
        }
        foreach ($rows->pluck('model_key')->filter()->unique() as $new) {
            // The card is back at the model its questions were made for.
            $this->restore($workspace, $new);
        }

        return $target === $key && ! $isAside ? null : [
            'key' => $target,
            'titles' => $bought->pluck('found_title')->filter()->unique()->values()->all(),
            'reviews' => (int) $bought->max('records_count'),
            'cards' => array_map(static fn (VoiceModel $model): string => (string) $model->name, $cards),
            'owner' => $owner,
        ];
    }

    /** Reviews of two purchases may be set aside for one model. The second ones get a place of their own and are not left with the card. */
    private function asideKey(Workspace $workspace, string $key): string
    {
        $aside = self::ASIDE.$key;
        while ($this->bought($workspace, $aside)->isNotEmpty() && mb_strlen($aside) < 191) {
            $aside = self::ASIDE.$aside;
        }

        return $aside;
    }

    /**
     * A person has said whose the reviews are. It holds for that product, as long as its card means the same model: the dictionary may
     * name the model in another way, a changed card is another model.
     *
     * @param  array<int, VoiceModel>  $models  by product
     */
    private function confirmedOwner(Workspace $workspace, string $key, Collection $bought, array $models): ?string
    {
        $confirmed = $bought->filter(static fn (BuyerVoiceLookup $lookup): bool => ($lookup->confirmed_for ?? null) !== null);
        $for = $confirmed->first()?->confirmed_for;
        $model = $models[$for['product'] ?? 0] ?? null;
        if ($model === null || ! $confirmed->every(static fn (BuyerVoiceLookup $lookup): bool => $lookup->confirmed_for['product'] === $for['product'])
            || ($model->key !== ltrim($key, self::ASIDE) && $this->collector->cardOf($workspace, $for['product']) !== $for['card'])) {
            return null;
        }
        $others = $bought->filter(static fn (BuyerVoiceLookup $lookup): bool => ($lookup->confirmed_for ?? null) === null);

        return $others->isEmpty() || $this->isProven($workspace, $model, $others) ? $model->key : null;
    }

    /** Every product the reviews came from has to be proven. */
    private function isProven(Workspace $workspace, VoiceModel $model, Collection $bought): bool
    {
        return $bought->groupBy(static fn (BuyerVoiceLookup $lookup): string => $lookup->found_id ?? $lookup->id)
            ->every(fn (Collection $lookups): bool => $this->collector->isProven($workspace, $model, $lookups->first()->found_id, $lookups->pluck('found_title')->map(strval(...))->all()));
    }

    private function isCandidate(VoiceModel $model, string $key): bool
    {
        $key = ltrim($key, self::ASIDE);

        return $key === $model->shortKey || self::base($key) === self::base($model->key);
    }

    /** A word of the key that nothing explained is a type or a colour now: «bosch|gsr 12 v 15 drill». Only a proof gives reviews to such a card. */
    private static function mayHaveBeen(VoiceModel $model, string $key): bool
    {
        return str_starts_with(self::base(ltrim($key, self::ASIDE)).' ', self::base($model->shortKey).' ');
    }

    /** The key without the kind of goods: «дриль» becomes a type of the dictionary, and the model is the same. */
    private static function base(string $key): string
    {
        return explode('#', $key, 2)[0];
    }

    /** @return Collection<int, BuyerVoiceLookup> */
    private function bought(Workspace $workspace, string $key): Collection
    {
        return $this->collector->lookups($workspace, [$key => true])->whereIn('state', self::BOUGHT)->values();
    }

    private function move(Workspace $workspace, string $from, string $to): void
    {
        if ($from === $to) {
            return;
        }
        $of = static fn (string $model, string $key): Builder => $model::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', $key);
        foreach ($of(BuyerVoiceLookup::class, $from)->get() as $lookup) {
            $same = $of(BuyerVoiceLookup::class, $to)->where('country', $lookup->country)->where('search_by', $lookup->search_by)->first();
            if ($same !== null && (in_array($same->state, self::BOUGHT, true) || ! in_array($lookup->state, self::BOUGHT, true))) {
                continue;
            }
            // A search without a result gives way to bought reviews.
            $same?->delete();
            $lookup->update(['model_key' => $to]);
        }
        if (! $of(BuyerVoiceInsight::class, $to)->exists()) {
            $of(BuyerVoiceInsight::class, $from)->update(['model_key' => $to]);
        }
        if ($this->bought($workspace, $from)->isEmpty()) {
            // Questions put away know where the reviews they were made from are now.
            foreach (BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('edits->aside->key', $from)->get() as $row) {
                $row->update(['edits' => ['aside' => ['key' => $to] + $row->edits['aside']] + $row->edits]);
            }
        }
        foreach ($of(BuyerVoiceDecision::class, $from)->get() as $decision) {
            if (! $of(BuyerVoiceDecision::class, $to)->where('process', $decision->process)->where('subject', $decision->subject)->exists()) {
                $decision->update(['model_key' => $to]);
            }
        }
    }

    /** Questions put away together with these reviews come back, unless the card has got new ones since. */
    private function restore(Workspace $workspace, string $owner): void
    {
        foreach (BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('model_key', $owner)->get() as $row) {
            $edits = $row->edits ?? [];
            if (($edits['aside']['key'] ?? null) !== $owner || $row->items !== null) {
                continue;
            }
            [$row->items, $row->facts_hash] = [$edits['aside']['items'], $edits['aside']['facts_hash']];
            unset($edits['aside']);
            $row->is_stale = true;
            $row->edits = $edits === [] ? null : $edits;
            $row->save();
        }
    }

    /**
     * Products are read in the current workspace only (GAP-004): in another one nothing is proven, so its reviews are set aside and none is lost.
     *
     * @return array<int, VoiceModel> by product: cards that were never asked count too, the reviews may be about them
     */
    private function modelsOfShop(Workspace $workspace): array
    {
        $models = [];
        Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->select('id')->chunkById(self::PORTION, function ($products) use ($workspace, &$models): void {
            ['models' => $found, 'products' => $keys] = $this->collector->models($workspace, PHP_INT_MAX, $products->pluck('id')->map(intval(...))->all());
            $models += array_map(static fn (string $key): VoiceModel => $found[$key], $keys);
        });

        return $models;
    }
}
