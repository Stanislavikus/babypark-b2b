<?php

namespace App\Services\Ai\Texts;

use App\Enums\AiFailure;
use App\Enums\ContentRule;
use App\Enums\LocalizedProductField;
use App\Enums\LocalizedValueOrigin;
use App\Enums\TextProposalState;
use App\Jobs\Ai\WriteProductTextsJob;
use App\Models\Product;
use App\Models\ProductChannelText;
use App\Models\ProductLocalizedValueProvenance;
use App\Models\ProductTextProposal;
use App\Models\ProductTextRun;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiCost;
use App\Services\Ai\Names\NameProduct;
use App\Services\Localization\ChannelTexts;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\ProductLocalizedValueWriter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** From a click to texts in the products: what it costs, writing in the queue, and the decision of a person. */
final class TextWork
{
    /** One start never pays for more products. */
    public const int MAX_PRODUCTS = 200;

    /** The settings of the shop decide about these; another product may still go through. */
    private const array ENDS_THE_RUN = [
        AiFailure::PlatformDisabled, AiFailure::PlatformLimitNotSet, AiFailure::PlatformLimitExceeded, AiFailure::WorkspaceDisabled,
        AiFailure::ConnectionDisabled, AiFailure::ModelDisabled, AiFailure::ModelWithoutPrice, AiFailure::BudgetNotSet, AiFailure::BudgetExceeded,
        AiFailure::ChannelTextsOff, AiFailure::InvalidKey, AiFailure::NoCredits, AiFailure::ModelUnavailable, AiFailure::RateLimited, AiFailure::Overloaded, AiFailure::Network,
    ];

    public function __construct(
        private readonly ProductTextWriter $writer,
        private readonly TextRules $rules,
        private readonly ChannelTexts $channelTexts,
        private readonly ProductLocalizedValueWriter $values,
        private readonly ContentLocaleResolver $locales,
    ) {}

    /**
     * What a start would write and its highest cost. Sends nothing.
     *
     * @param  list<int>  $productIds
     */
    public function plan(Workspace $workspace, array $productIds, TextLaunch $launch): TextPlan
    {
        $products = $this->products($workspace, $productIds);
        $views = $products->isEmpty() ? [] : $this->writer->views($workspace, array_map(intval(...), $products->modelKeys()));
        $orders = $this->orders($workspace, $products, $launch, $views);
        $withTexts = $texts = $onlyTitle = 0;
        $cost = '0';
        $items = [];

        try {
            foreach ($products as $product) {
                $view = $views[$product->id] ?? null;
                $call = $view === null ? null : $this->writer->call($workspace, $product, $orders[$product->id], $view);
                if ($call === null) {
                    continue;
                }
                $withTexts++;
                $items[$product->id] = $this->writer->missing($workspace, $product, $orders[$product->id], $view);
                $texts += array_sum(array_map(count(...), $items[$product->id]));
                $onlyTitle += count($this->writer->facts($workspace, $view)) < ProductTextWriter::MIN_FACTS ? 1 : 0;
                $cost = bcadd($cost, ProductTextWriter::highestCost($call), 6);
            }
        } catch (AiCallFailed $failure) {
            return new TextPlan($products->count(), failure: $failure->reason);
        }

        return new TextPlan($products->count(), $withTexts, $texts, $onlyTitle, $cost, items: $items);
    }

    /**
     * Orders the texts and gives the work to the queue: exactly the texts of the plan, for its highest cost. Null when no text is
     * wanted, or when more is wanted by now than the person has seen.
     *
     * @param  list<int>  $productIds
     * @param  ?string  $agreement  of the plan the person has seen
     */
    public function start(Workspace $workspace, User $user, array $productIds, TextLaunch $launch, ?string $agreement = null): ?ProductTextRun
    {
        if ($launch->channelId !== null && ! array_key_exists($launch->channelId, $this->rules->channelsWithOwnTexts($workspace))) {
            throw new \InvalidArgumentException('The channel has no texts of its own.');
        }
        $plan = $this->plan($workspace, $productIds, $launch);
        if ($plan->items === [] || ($agreement !== null && ! $plan->isWithin($agreement))) {
            return null;
        }
        $run = ProductTextRun::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $user->id, 'connector_account_id' => $launch->channelId,
            'choice' => $launch->toArray(), 'pending_ids' => array_keys($plan->items), 'products' => $plan->withTexts,
            'ordered' => $plan->items, 'agreed_usd' => AiCost::shown($plan->costUsd),
        ]);
        WriteProductTextsJob::dispatch((string) $run->id);

        return $run;
    }

    /** Writes for one product, never more than was ordered and paid for in advance. A product leaves the list before it is paid for, so it is never paid for twice. */
    public function step(ProductTextRun $run): bool
    {
        $productId = DB::transaction(static function () use ($run): ?int {
            $locked = ProductTextRun::withoutWorkspaceScope()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->finished_at !== null) {
                return null;
            }
            $ids = $locked->pending_ids;
            $id = array_shift($ids);
            $locked->update($id === null ? ['finished_at' => now(), 'current_product_id' => null] : ['pending_ids' => $ids, 'current_product_id' => $id]);

            return $id;
        });
        if ($productId === null) {
            return false;
        }
        $workspace = Workspace::query()->findOrFail($run->workspace_id);
        $products = $this->products($workspace, [$productId]);

        if ($products->isNotEmpty()) {
            $order = $this->orders($workspace, $products, TextLaunch::from($run->choice), agreed: $run->ordered)[$productId];
            try {
                // The shop may have changed its mind while the work was waiting: then nothing is paid for.
                if ($run->connector_account_id !== null && ! isset($this->rules->channelsWithOwnTexts($workspace)[$run->connector_account_id])) {
                    throw new AiCallFailed(AiFailure::ChannelTextsOff);
                }
                $left = bcsub((string) $run->agreed_usd, (string) $run->cost_usd, 6);
                $this->keep($run, $products->sole(), $this->writer->draft($workspace, $products->sole(), $order, $left));
            } catch (AiCallFailed $failure) {
                if ($failure->mayHaveBeenCharged || $failure->reason === AiFailure::InvalidOutput) {
                    // No usable answer, but its price counts.
                    $call = $this->writer->call($workspace, $products->sole(), $order);
                    $run->increment('cost_usd', $call === null ? $left : ProductTextWriter::highestCost($call));
                }
                $run->update(['failure' => $failure->reason]);
                if (in_array($failure->reason, self::ENDS_THE_RUN, true)) {
                    $run->update(['finished_at' => now()]);

                    return false;
                }
            }
        }

        return true;
    }

    /** Takes the chosen texts into the products. One that was changed in the meantime is left for a new look. */
    public function accept(Workspace $workspace, User $user, array $proposalIds): int
    {
        return $this->decide($workspace, $proposalIds, TextProposalState::Proposed, function (ProductTextProposal $proposal, Product $product) use ($workspace, $user): bool {
            if ($this->current($product, $proposal) !== $proposal->before || $this->obstacles($workspace, [$proposal]) !== []) {
                return false;
            }
            $this->write($product, $proposal, (string) $proposal->text, LocalizedValueOrigin::AiAccepted, $user);
            $this->mark($proposal, TextProposalState::Accepted, $user);

            return true;
        });
    }

    /**
     * Texts that passed the checks, replace nothing and were written from the data of today: these may be taken all at once.
     *
     * @param  ?list<string>  $among  only of these
     * @return list<string>
     */
    public function checked(Workspace $workspace, ?array $among = null): array
    {
        $found = ProductTextProposal::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->when($among !== null, static fn ($query) => $query->whereIn('id', $among))
            ->where('state', TextProposalState::Proposed)->whereNull('before')->whereNull('reason')->get(['id', 'product_id', 'connector_account_id', 'locale', 'data_hash', 'other_texts', 'state']);

        return array_values(array_diff($found->modelKeys(), array_keys($this->obstacles($workspace, $found))));
    }

    /**
     * Why a waiting text cannot be accepted any more: the data it was written from is different by now, also a common text the text of a channel says in other words, or the shop has switched off
     * its language or the own texts of its channel.
     *
     * @param  iterable<ProductTextProposal>  $proposals
     * @param  array<int, NameProduct>  $views  read already
     * @return array<string, 'outdated'|'language_off'|'channel_off'> by proposal
     */
    public function obstacles(Workspace $workspace, iterable $proposals, array $views = []): array
    {
        $waiting = collect($proposals)->where('state', TextProposalState::Proposed)->groupBy('product_id');
        $obstacles = [];
        $languages = $this->locales->enabled($workspace);
        $channels = $waiting->flatten(1)->contains(static fn (ProductTextProposal $proposal): bool => $proposal->connector_account_id !== null) ? $this->rules->channelsWithOwnTexts($workspace) : [];
        $fields = $waiting->isEmpty() ? [] : $this->writer->namedFields($workspace);
        foreach ($waiting->keys()->chunk(self::MAX_PRODUCTS) as $ids) {
            $missing = array_values(array_diff($ids->map(intval(...))->all(), array_keys($views)));
            $known = $views + ($missing === [] ? [] : $this->writer->views($workspace, $missing));
            foreach (Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIntegerInRaw('id', $ids)->with('category')->get() as $product) {
                $hash = isset($known[$product->id]) ? $this->writer->dataHash($workspace, $product, $known[$product->id], $fields) : null;
                foreach ($waiting[$product->id] as $proposal) {
                    $obstacle = match (true) {
                        $proposal->data_hash !== $hash || $this->isSourceChanged($product, $proposal) => 'outdated',
                        ! in_array($proposal->locale, $languages, true) => 'language_off',
                        $proposal->connector_account_id !== null && ! isset($channels[$proposal->connector_account_id]) => 'channel_off',
                        default => null,
                    };
                    if ($obstacle !== null) {
                        $obstacles[$proposal->id] = $obstacle;
                    }
                }
            }
        }

        return $obstacles;
    }

    private function isSourceChanged(Product $product, ProductTextProposal $proposal): bool
    {
        foreach ($proposal->other_texts ?? [] as $place => $hash) {
            [$code, $locale] = explode('.', $place, 2);
            if ($this->writer->textHash($product, $code, $locale) !== $hash) {
                return true;
            }
        }

        return false;
    }

    public function decline(Workspace $workspace, User $user, array $proposalIds): int
    {
        return $this->decide($workspace, $proposalIds, TextProposalState::Proposed, function (ProductTextProposal $proposal) use ($user): bool {
            $this->mark($proposal, TextProposalState::Declined, $user);

            return true;
        });
    }

    /** Puts back what was there before, unless somebody has changed the accepted text since. */
    public function undo(Workspace $workspace, User $user, array $proposalIds): int
    {
        return $this->decide($workspace, $proposalIds, TextProposalState::Accepted, function (ProductTextProposal $proposal, Product $product) use ($workspace, $user): bool {
            if ($this->current($product, $proposal) !== $proposal->text || ! $this->locales->isEnabled($workspace, $proposal->locale)) {
                return false;
            }
            $this->write($product, $proposal, (string) $proposal->before, $proposal->before_origin ?? LocalizedValueOrigin::Manual, $user);
            $this->mark($proposal, TextProposalState::Undone, $user);

            return true;
        });
    }

    /**
     * What to write for each product. A text that already waits for a decision is not ordered again, unless its data has changed.
     *
     * @param  Collection<int, Product>  $products
     * @param  array<int, NameProduct>  $views  read already
     * @param  ?array<int, array<string, list<string>>>  $agreed  product => field => languages
     * @return array<int, TextOrder>
     */
    private function orders(Workspace $workspace, Collection $products, TextLaunch $launch, array $views = [], ?array $agreed = null): array
    {
        $rules = $launch->byRules ? $this->rules->for($workspace, $products, $launch->channelId) : [];
        $wishes = $launch->channelId === null ? ''
            : (string) (array_column($this->rules->settings($workspace)['channels'], 'wishes', 'id')[$launch->channelId] ?? '');
        $waiting = ProductTextProposal::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->whereIntegerInRaw('product_id', $products->modelKeys())->where('state', TextProposalState::Proposed)
            ->where('connector_account_id', $launch->channelId)->get(['id', 'product_id', 'connector_account_id', 'field', 'locale', 'state', 'data_hash', 'other_texts']);
        $waiting = $waiting->except(array_keys($this->obstacles($workspace, $waiting, $views), 'outdated', true))->groupBy('product_id');
        $orders = [];

        foreach ($products as $product) {
            $orders[$product->id] = new TextOrder(
                fields: array_values(array_map(
                    static fn (ContentRule $rule): LocalizedProductField => $rule->field(),
                    array_filter(ContentRule::texts(), static fn (ContentRule $rule): bool => $launch->has($rule) && ($rules[$product->id][$rule->value]->isOn ?? true)),
                )),
                languages: $launch->languages === [] ? null : $launch->languages,
                withFilled: $launch->withFilled,
                channelId: $launch->channelId,
                wishes: $wishes,
                except: $waiting->get($product->id, collect())->map(static fn (ProductTextProposal $proposal): string => $proposal->field->value.'.'.$proposal->locale)->values()->all(),
                agreed: $agreed === null ? null : ($agreed[$product->id] ?? []),
            );
        }

        return $orders;
    }

    private function keep(ProductTextRun $run, Product $product, ProductTextDraft $draft): void
    {
        DB::transaction(function () use ($run, $product, $draft): void {
            $common = ['workspace_id' => $run->workspace_id, 'product_id' => $product->id, 'connector_account_id' => $run->connector_account_id];
            $product->refresh();

            foreach ($draft->texts as $code => $texts) {
                $field = LocalizedProductField::from($code);
                $before = $this->writer->texts($product, $field, $run->connector_account_id);
                foreach ($texts as $locale => $text) {
                    // An older text for the same place is ordered anew only when its data has changed.
                    ProductTextProposal::withoutWorkspaceScope()->where([...$common, 'field' => $field, 'locale' => $locale, 'state' => TextProposalState::Proposed])->delete();
                    // The model has written the same once more.
                    if (($before[$locale] ?? null) === $text) {
                        continue;
                    }
                    $run->proposals()->create([
                        ...$common, 'field' => $field, 'locale' => $locale, 'text' => $text, 'data_hash' => $draft->dataHash, 'other_texts' => $draft->otherTexts ?: null, 'before' => $before[$locale] ?? null,
                        'before_origin' => isset($before[$locale]) ? $this->origin($product, $field, $locale, $run->connector_account_id) : null,
                        'state' => TextProposalState::Proposed, 'reason' => $draft->doubts[$code][$locale] ?? null,
                    ]);
                }
            }
            foreach ($draft->rejected as $rejected) {
                ProductTextProposal::withoutWorkspaceScope()->where([...$common, 'field' => $rejected['field'], 'locale' => $rejected['locale'], 'state' => TextProposalState::LeftOut])->delete();
                $run->proposals()->create([...$common, ...$rejected, 'state' => TextProposalState::LeftOut]);
            }
            $run->increment('cost_usd', $draft->costUsd);
        });
    }

    private function origin(Product $product, LocalizedProductField $field, string $locale, ?string $channelId): ?LocalizedValueOrigin
    {
        $query = $channelId === null
            ? ProductLocalizedValueProvenance::withoutWorkspaceScope()
            : ProductChannelText::withoutWorkspaceScope()->where('connector_account_id', $channelId);

        return $query->where('workspace_id', $product->workspace_id)->where('product_id', $product->id)
            ->where('field', $field)->where('locale', $locale)->first()?->origin;
    }

    private function current(Product $product, ProductTextProposal $proposal): ?string
    {
        return $this->writer->texts($product, $proposal->field, $proposal->connector_account_id)[$proposal->locale] ?? null;
    }

    private function write(Product $product, ProductTextProposal $proposal, string $text, LocalizedValueOrigin $origin, User $user): void
    {
        $proposal->connector_account_id === null
            ? $this->values->set($product, $proposal->field, $proposal->locale, $text, $origin, actorId: $user->id)
            : $this->channelTexts->set($product, $proposal->connector_account_id, $proposal->field, $proposal->locale, $text, $origin, $user->id);
    }

    private function mark(ProductTextProposal $proposal, TextProposalState $state, User $user): void
    {
        $proposal->update(['state' => $state, 'decided_by_user_id' => $user->id, 'decided_at' => now()]);
    }

    /**
     * @param  array<string>  $proposalIds
     * @param  callable(ProductTextProposal, Product): bool  $change
     */
    private function decide(Workspace $workspace, array $proposalIds, TextProposalState $from, callable $change): int
    {
        $done = 0;
        foreach ($proposalIds as $id) {
            $done += (int) DB::transaction(static function () use ($workspace, $id, $from, $change): bool {
                $proposal = ProductTextProposal::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($id)->first();
                if ($proposal === null) {
                    return false;
                }
                // The product goes first, as in every other writer of its texts.
                $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($proposal->product_id)->lockForUpdate()->firstOrFail();
                $proposal = ProductTextProposal::withoutWorkspaceScope()->whereKey($id)->lockForUpdate()->first();

                return $proposal !== null && $proposal->state === $from && $change($proposal, $product);
            }, 3);
        }

        return $done;
    }

    /**
     * @param  list<int>  $productIds
     * @return Collection<int, Product>
     */
    private function products(Workspace $workspace, array $productIds): Collection
    {
        return Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIntegerInRaw('id', $productIds)
            ->with('category')->orderBy('id')->limit(self::MAX_PRODUCTS)->get();
    }
}
