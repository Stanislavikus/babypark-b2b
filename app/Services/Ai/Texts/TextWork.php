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
use App\Services\Localization\ChannelTexts;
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
        AiFailure::InvalidKey, AiFailure::NoCredits, AiFailure::ModelUnavailable, AiFailure::RateLimited, AiFailure::Overloaded, AiFailure::Network,
    ];

    public function __construct(
        private readonly ProductTextWriter $writer,
        private readonly TextRules $rules,
        private readonly ChannelTexts $channelTexts,
        private readonly ProductLocalizedValueWriter $values,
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
        $orders = $this->orders($workspace, $products, $launch);
        $withTexts = $texts = $onlyTitle = 0;
        $cost = '0';

        try {
            foreach ($products as $product) {
                $view = $views[$product->id] ?? null;
                $call = $view === null ? null : $this->writer->call($workspace, $product, $orders[$product->id], $view);
                if ($call === null) {
                    continue;
                }
                $withTexts++;
                $texts += array_sum(array_map(count(...), $this->writer->missing($workspace, $product, $orders[$product->id], $view)));
                $onlyTitle += count($this->writer->facts($workspace, $view)) < ProductTextWriter::MIN_FACTS ? 1 : 0;
                $cost = bcadd($cost, AiCost::of($call->model, $call->estimatedInputTokens(), $call->maxOutputTokens), 6);
            }
        } catch (AiCallFailed $failure) {
            return new TextPlan($products->count(), failure: $failure->reason);
        }

        return new TextPlan($products->count(), $withTexts, $texts, $onlyTitle, $cost);
    }

    /**
     * Orders the texts and gives the work to the queue. Null when no text is wanted.
     *
     * @param  list<int>  $productIds
     */
    public function start(Workspace $workspace, User $user, array $productIds, TextLaunch $launch): ?ProductTextRun
    {
        $ids = array_map(intval(...), $this->products($workspace, $productIds)->modelKeys());
        if ($ids === [] || array_intersect($launch->rules, ContentRule::textValues()) === []) {
            return null;
        }
        if ($launch->channelId !== null && ! array_key_exists($launch->channelId, $this->rules->channelsWithOwnTexts($workspace))) {
            throw new \InvalidArgumentException('The channel has no texts of its own.');
        }
        $run = ProductTextRun::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $user->id, 'connector_account_id' => $launch->channelId,
            'choice' => $launch->toArray(), 'pending_ids' => $ids, 'products' => count($ids),
        ]);
        WriteProductTextsJob::dispatch((string) $run->id);

        return $run;
    }

    /** Writes for one product. A product leaves the list before it is paid for, so it is never paid for twice. */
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
            $order = $this->orders($workspace, $products, TextLaunch::from($run->choice))[$productId];
            try {
                $this->keep($run, $products->sole(), $this->writer->draft($workspace, $products->sole(), $order));
            } catch (AiCallFailed $failure) {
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
        return $this->decide($workspace, $proposalIds, TextProposalState::Proposed, function (ProductTextProposal $proposal, Product $product) use ($user): bool {
            if ($this->current($product, $proposal) !== $proposal->before) {
                return false;
            }
            $this->write($product, $proposal, (string) $proposal->text, LocalizedValueOrigin::AiAccepted, $user);
            $this->mark($proposal, TextProposalState::Accepted, $user);

            return true;
        });
    }

    /** @return list<string> texts that passed the checks and replace nothing: these may be taken all at once */
    public function checked(Workspace $workspace): array
    {
        return ProductTextProposal::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->where('state', TextProposalState::Proposed)->whereNull('before')->whereNull('reason')->pluck('id')->all();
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
        return $this->decide($workspace, $proposalIds, TextProposalState::Accepted, function (ProductTextProposal $proposal, Product $product) use ($user): bool {
            if ($this->current($product, $proposal) !== $proposal->text) {
                return false;
            }
            $this->write($product, $proposal, (string) $proposal->before, $proposal->before_origin ?? LocalizedValueOrigin::Manual, $user);
            $this->mark($proposal, TextProposalState::Undone, $user);

            return true;
        });
    }

    /**
     * What to write for each product. A text that already waits for a decision is not ordered again.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, TextOrder>
     */
    private function orders(Workspace $workspace, Collection $products, TextLaunch $launch): array
    {
        $rules = $launch->byRules ? $this->rules->for($workspace, $products, $launch->channelId) : [];
        $wishes = $launch->channelId === null ? ''
            : (string) (array_column($this->rules->settings($workspace)['channels'], 'wishes', 'id')[$launch->channelId] ?? '');
        $waiting = ProductTextProposal::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->whereIntegerInRaw('product_id', $products->modelKeys())->where('state', TextProposalState::Proposed)
            ->where('connector_account_id', $launch->channelId)->get(['product_id', 'field', 'locale'])->groupBy('product_id');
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
                    // The model has written the same once more.
                    if (($before[$locale] ?? null) === $text) {
                        continue;
                    }
                    $run->proposals()->create([
                        ...$common, 'field' => $field, 'locale' => $locale, 'text' => $text, 'before' => $before[$locale] ?? null,
                        'before_origin' => isset($before[$locale]) ? $this->origin($product, $field, $locale, $run->connector_account_id) : null,
                        'state' => TextProposalState::Proposed, 'reason' => $draft->doubts[$code][$locale] ?? null,
                    ]);
                }
            }
            foreach ($draft->rejected as $rejected) {
                ProductTextProposal::withoutWorkspaceScope()->where([...$common, 'field' => $rejected['field'], 'locale' => $rejected['locale'], 'state' => TextProposalState::LeftOut])->delete();
                $run->proposals()->create([...$common, ...$rejected, 'state' => TextProposalState::LeftOut]);
            }
            ProductTextRun::withoutWorkspaceScope()->whereKey($run->id)->increment('cost_usd', $draft->costUsd);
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
