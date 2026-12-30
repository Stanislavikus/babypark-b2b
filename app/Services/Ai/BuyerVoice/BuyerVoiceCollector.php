<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceSearch;
use App\Enums\BuyerVoiceState;
use App\Models\AiConnection;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceRecord;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiGateway;
use App\Services\Ai\DataCall;
use App\Services\Ai\DataEndpoint;
use App\Services\Ai\DataServiceCheck;
use App\Services\Ai\DataTransport;
use App\Services\Ai\Keywords\KeywordSettings;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameParser;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;

/**
 * Collects reviews of models from the internet with their sources, in short steps that may be repeated at any time.
 *
 * One product has the same number and the same reviews in every country, so another country is asked only while the product
 * is not found. The search goes by name and then by barcode, in the country of the shop and then in one more.
 */
final class BuyerVoiceCollector
{
    public const TASK = 'buyer_voice';

    /** Paid by ten. In stored data the first twenty of fifty missed up to a half of the shops. */
    public const REVIEWS = 50;

    /** Newest products looked through for models. */
    private const NEWEST = 500;

    /** Longer than that the service does not prepare reviews. */
    private const ORDER_HOURS = 2;

    /** The service takes at most 100 tasks in one request. */
    private const BATCH = 100;

    /** @var array<string, TitleMatch> by workspace, for one run */
    private array $matches = [];

    /** @var array<string, array<string, array<string, VoiceModel>>> by workspace and brand, for one run */
    private array $brandModels = [];

    public function __construct(
        private readonly AiGateway $gateway,
        private readonly DataTransport $transport,
        private readonly NameCatalog $catalog,
    ) {}

    /**
     * Different models of the given products. The model is read by the one parser of names.
     *
     * @param  list<int>|null  $productIds
     * @return array{models: array<string, VoiceModel>, products: array<int, string>, unknown: list<string>} key of the model by product, names of products without a brand or a model
     */
    public function models(Workspace $workspace, int $limit, ?array $productIds = null): array
    {
        $parser = new NameParser(ProcessVersions::of(NameSettings::class)->settings($workspace), $this->catalog->brands($workspace));
        $models = $products = $unknown = [];

        foreach ($this->catalog->products($workspace, max(self::NEWEST, count($productIds ?? [])), $productIds) as $product) {
            if (count($models) >= $limit) {
                break;
            }
            $facts = $parser->parse($product->original() ?? $product->name, $product);
            $barcode = array_find(array_map(VoiceMarket::barcode(...), $product->codes), static fn (?string $code): bool => $code !== null);
            $model = $this->match($workspace)->model($product, $product->brand ?? $facts->brand, $product->model ?? $facts->model, $barcode);
            if ($model === null) {
                $unknown[] = $product->name;
            } else {
                $models[$model->key] = isset($models[$model->key]) ? $models[$model->key]->and($model) : $model;
                $products[(int) $product->key] = $model->key;
            }
        }

        return ['models' => $models, 'products' => $products, 'unknown' => $unknown];
    }

    private function match(Workspace $workspace): TitleMatch
    {
        return $this->matches[$workspace->id] ??= new TitleMatch(ProcessVersions::of(NameSettings::class)->settings($workspace));
    }

    /** The title is surely about this model, by the rule of a purchase. */
    public function isProven(Workspace $workspace, VoiceModel $model, string $title, bool $needsType = false): bool
    {
        return $this->match($workspace)->of($model, $title, $needsType) === true;
    }

    /** Goods of another type with the same brand and model, such as a stroller and its carrycot: a title has to say which one it is. */
    private function sharesModel(Workspace $workspace, VoiceModel $model): bool
    {
        $ids = fn (): array => Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->where(static fn ($query) => $query->whereLike('name', '%'.addcslashes($model->brand, '%_\\').'%')->orWhereRelation('brand', 'name', $model->brand))
            ->latest('id')->limit(self::NEWEST)->pluck('id')->all();
        $this->brandModels[$workspace->id][$model->brand] ??= $this->models($workspace, PHP_INT_MAX, $ids())['models'];

        return array_any($this->brandModels[$workspace->id][$model->brand], static fn (VoiceModel $other): bool => $other->shortKey === $model->shortKey
            && ($other->type === null || $model->type === null ? $other->goods !== $model->goods : $other->type !== $model->type));
    }

    /** Collected before the check of titles was as strict as today: the title that was paid for names another model. */
    public function isOfAnotherModel(Workspace $workspace, string $modelKey): bool
    {
        $lookup = $this->lookups($workspace, [$modelKey => true])->firstWhere('state', BuyerVoiceState::Done);
        $model = $lookup === null ? null : VoiceModel::of($lookup->brand, $lookup->model);

        return $model !== null && $this->match($workspace)->of($model, (string) $lookup->found_title) === false;
    }

    /** The most the search may cost: every model is found at the last step and has every wanted review. */
    public static function estimate(int $models): string
    {
        $steps = 2 * count(BuyerVoiceSearch::cases());

        return bcmul(bcadd(DataEndpoint::ShoppingSearch->cost($steps), DataEndpoint::ShoppingReviews->cost(self::units()), 6), (string) $models, 6);
    }

    /**
     * Picks up prepared answers and sends what has to be asked next.
     *
     * @param  array<string, VoiceModel>  $models
     * @return int how many models are still waiting for an answer
     *
     * @throws AiCallFailed when nothing more can be sent; what was sent stays saved
     */
    public function advance(Workspace $workspace, array $models): int
    {
        $found = [];
        foreach ($this->lookups($workspace, $models)->filter(static fn (BuyerVoiceLookup $lookup): bool => $lookup->state->isWaiting()) as $lookup) {
            if ($lookup->state === BuyerVoiceState::Reading) {
                $this->readReviews($workspace, $lookup);
            } elseif ($this->readProduct($workspace, $lookup, $models[$lookup->model_key])) {
                $found[$lookup->country][] = $lookup;
            }
        }
        foreach ($found as $lookups) {
            // Two models may lead to one product: the second one takes its reviews on the next run.
            foreach (array_chunk(collect($lookups)->unique('found_id')->values()->all(), self::BATCH) as $chunk) {
                // Taken only now, so a refusal leaves no other portion taken and forgotten.
                $chunk = array_values(array_filter($chunk, fn (BuyerVoiceLookup $lookup): bool => ! $this->reuse($lookup) && ! $this->isOrdered($lookup) && $this->claim($lookup)));
                if ($chunk !== []) {
                    $this->send($workspace, DataEndpoint::ShoppingReviews, $chunk, BuyerVoiceState::Reading, self::units(), static fn (BuyerVoiceLookup $lookup): array => [
                        'gid' => $lookup->found_id,
                        'depth' => self::REVIEWS,
                    ]);
                }
            }
        }
        $this->search($workspace, $models);

        return $this->lookups($workspace, $models)->filter(static fn (BuyerVoiceLookup $lookup): bool => $lookup->state->isWaiting())->pluck('model_key')->unique()->count();
    }

    /**
     * @param  array<string, VoiceModel>|null  $models
     * @return Collection<int, BuyerVoiceLookup> in the order they were asked
     */
    public function lookups(Workspace $workspace, ?array $models = null): Collection
    {
        return BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->when($models !== null, static fn ($query) => $query->whereIn('model_key', array_map(strval(...), array_keys($models))))
            ->withCount('records')->orderBy('model_key')->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Different reviews of a model, whichever lookup has paid for them.
     *
     * @return BaseCollection<int, BuyerVoiceRecord>
     */
    public function reviews(Workspace $workspace, string $modelKey): BaseCollection
    {
        $product = BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->where('model_key', $modelKey)->where('state', BuyerVoiceState::Done)->value('found_id');

        return ReviewText::different(BuyerVoiceRecord::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->whereIn('buyer_voice_lookup_id', BuyerVoiceLookup::withoutWorkspaceScope()->select('id')
                ->where('workspace_id', $workspace->id)->where('found_id', $product ?? ''))
            ->orderBy('created_at')->orderBy('id')->get())->take(self::REVIEWS);
    }

    /** @param array<string, VoiceModel> $models */
    private function search(Workspace $workspace, array $models): void
    {
        $main = (string) ProcessVersions::of(KeywordSettings::class)->settings($workspace)['country'];
        $asked = $this->lookups($workspace, $models)->groupBy('model_key');
        $next = [];
        foreach ($models as $key => $model) {
            $step = $this->nextStep($workspace, $model, $asked->get($key) ?? new Collection, $main);
            if ($step !== null) {
                $next[$step[0]][$step[1]->value][$key] = $model;
            }
        }
        foreach ($next as $country => $searches) {
            foreach ($searches as $by => $wanted) {
                foreach (array_chunk($wanted, self::BATCH, true) as $portion) {
                    // Planned in the same portions as sent, so a refusal leaves nothing planned and forgotten.
                    $lookups = $this->plan($workspace, $portion, $country, BuyerVoiceSearch::from($by));
                    if ($lookups !== []) {
                        $this->send($workspace, DataEndpoint::ShoppingSearch, $lookups, BuyerVoiceState::Searching, 1, static fn (BuyerVoiceLookup $lookup): array => [
                            'keyword' => $lookup->search_by === BuyerVoiceSearch::Barcode ? $models[$lookup->model_key]->barcode : $models[$lookup->model_key]->query(),
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  Collection<int, BuyerVoiceLookup>  $asked
     * @return array{string, BuyerVoiceSearch}|null null when the model is found, is being looked for or cannot be looked for any more
     */
    private function nextStep(Workspace $workspace, VoiceModel $model, Collection $asked, string $main): ?array
    {
        if ($asked->contains(static fn (BuyerVoiceLookup $lookup): bool => ! in_array($lookup->state, [BuyerVoiceState::NotFound, BuyerVoiceState::Nothing, BuyerVoiceState::Failed], true))) {
            return null;
        }
        $searches = array_filter(BuyerVoiceSearch::cases(), static fn (BuyerVoiceSearch $by): bool => $by === BuyerVoiceSearch::Barcode
            ? $model->barcode !== null
            : ! $model->isAccessory);
        // The second country is chosen once: what other models have shown in the meantime does not add a third.
        $second = $asked->pluck('country')->first(static fn (string $country): bool => $country !== $main);
        foreach ([$main, fn (): ?string => $second ?? $this->secondCountry($workspace, $model, $main)] as $country) {
            $country = $country instanceof \Closure ? $country() : $country;
            if ($country === null || ! VoiceMarket::isKnown($country)) {
                continue;
            }
            foreach ($searches as $by) {
                if (! $asked->contains(static fn (BuyerVoiceLookup $lookup): bool => $lookup->country === $country && $lookup->search_by === $by)) {
                    return [$country, $by];
                }
            }
        }

        return null;
    }

    /** Where products of the brand were found before, else where its barcode was registered, else nowhere. */
    private function secondCountry(Workspace $workspace, VoiceModel $model, string $main): ?string
    {
        $known = BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->where('brand', $model->brand)->where('state', BuyerVoiceState::Done)->where('country', '!=', $main)
            ->pluck('country')->countBy()->sortDesc()->keys()->first();
        $registered = VoiceMarket::ofBarcode($model->barcode);

        return $known ?? ($registered === $main ? null : $registered);
    }

    /**
     * Saves what is about to be paid for. A step asked before is left out.
     *
     * @param  array<string, VoiceModel>  $models
     * @return list<BuyerVoiceLookup>
     */
    private function plan(Workspace $workspace, array $models, string $country, BuyerVoiceSearch $by): array
    {
        $planned = [];
        foreach ($models as $model) {
            $lookup = BuyerVoiceLookup::withoutWorkspaceScope()->createOrFirst(
                ['workspace_id' => $workspace->id, 'model_key' => $model->key, 'country' => $country, 'search_by' => $by],
                ['brand' => $model->brand, 'model' => $model->full, 'state' => BuyerVoiceState::Planned],
            );
            if ($lookup->wasRecentlyCreated) {
                $planned[] = $lookup;
            }
        }

        return $planned;
    }

    /**
     * @param  list<BuyerVoiceLookup>  $lookups  of one country
     * @param  callable(BuyerVoiceLookup): array<string, mixed>  $body
     */
    private function send(Workspace $workspace, DataEndpoint $endpoint, array $lookups, BuyerVoiceState $state, int $units, callable $body): void
    {
        $answer = $this->paid($workspace, $endpoint, $lookups, $units * count($lookups), array_map(static fn (BuyerVoiceLookup $lookup): array => [
            ...$body($lookup),
            'location_code' => VoiceMarket::location($lookup->country),
            'language_code' => VoiceMarket::language($lookup->country),
            // Tells the answers apart: their order is not promised.
            'tag' => $lookup->id,
        ], $lookups));

        $tasks = collect($answer['tasks'] ?? [])->keyBy(static fn (array $task): string => (string) ($task['data']['tag'] ?? ''));
        foreach ($lookups as $lookup) {
            $task = $tasks->get($lookup->id);
            $code = (int) ($task['status_code'] ?? 0);
            $lookup->update($code === 20100 && filled($task['id'] ?? null)
                ? ['state' => $state, 'task_id' => $task['id']]
                : ['state' => BuyerVoiceState::Failed, 'failure' => DataServiceCheck::failure($code), 'task_id' => null]);
        }
    }

    /**
     * @param  list<BuyerVoiceLookup>  $lookups  marked as failed when the request fails
     * @param  array<mixed>  $body
     * @return array<string, mixed>
     */
    private function paid(Workspace $workspace, DataEndpoint $endpoint, array $lookups, int $units, array $body): array
    {
        try {
            return $this->gateway->data(new DataCall(
                connection: $this->connection($workspace, $endpoint),
                workspaceId: (string) $workspace->id,
                task: self::TASK,
                endpoint: $endpoint,
                body: $body,
                estimateUsd: $endpoint->cost($units),
            ));
        } catch (AiCallFailed $failure) {
            foreach ($lookups as $lookup) {
                // Refused before sending: nothing was paid, so the next run may ask again.
                $failure->httpStatus === null && ! $failure->mayHaveBeenCharged
                    ? $this->postpone($lookup)
                    : $lookup->update(['state' => BuyerVoiceState::Failed, 'failure' => $failure->reason]);
            }

            throw $failure;
        }
    }

    private function postpone(BuyerVoiceLookup $lookup): void
    {
        // A found product goes back to the search state: its prepared answer is free to read again.
        $lookup->state === BuyerVoiceState::Planned
            ? $lookup->delete()
            : $lookup->update(['state' => BuyerVoiceState::Searching]);
    }

    /** Another model or country may have paid for the reviews of the same product already. */
    private function reuse(BuyerVoiceLookup $lookup): bool
    {
        $isPaid = BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $lookup->workspace_id)
            ->where('found_id', $lookup->found_id)->where('state', BuyerVoiceState::Done)->exists();
        if ($isPaid) {
            $lookup->update(['state' => BuyerVoiceState::Done, 'task_id' => null]);
        }

        return $isPaid;
    }

    /** Reviews of the same product are on their way for another model: they are taken when they come. */
    private function isOrdered(BuyerVoiceLookup $lookup): bool
    {
        return BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $lookup->workspace_id)->whereKeyNot($lookup->id)
            ->where('found_id', $lookup->found_id)->whereIn('state', [BuyerVoiceState::Ordering, BuyerVoiceState::Reading])
            // An order lost with its worker does not hold the others for ever.
            ->where('updated_at', '>', now()->subHours(self::ORDER_HOURS))->exists();
    }

    /** Only one of several runs gets the lookup. */
    private function claim(BuyerVoiceLookup $lookup): bool
    {
        $isClaimed = BuyerVoiceLookup::withoutWorkspaceScope()->whereKey($lookup->id)->where('state', BuyerVoiceState::Searching)
            ->update(['state' => BuyerVoiceState::Ordering]) === 1;
        $lookup->refresh();

        return $isClaimed;
    }

    /** @return bool whether reviews of the found product are to be read */
    private function readProduct(Workspace $workspace, BuyerVoiceLookup $lookup, VoiceModel $model): bool
    {
        $answer = $this->prepared($workspace, DataEndpoint::ShoppingSearch, $lookup);
        if ($answer === null) {
            return false;
        }
        $product = ShoppingAnswer::product($answer, $model, $lookup->search_by, $this->match($workspace), $this->sharesModel($workspace, $model));
        if ($product !== null && ! $product['is_sure']) {
            // Only its title is kept, so a person sees what was refused. Nothing is ordered.
            $lookup->fill(['state' => BuyerVoiceState::NotFound, 'found_title' => $product['title'], 'task_id' => null])->save();

            return false;
        }
        $lookup->fill(['found_id' => $product['id'] ?? null, 'found_title' => $product['title'] ?? null, 'found_reviews' => $product['reviews'] ?? null]);

        if (($product['reviews'] ?? 0) > 0) {
            // Saves only what was found: the state may already belong to another run.
            $lookup->save();

            return true;
        }
        $lookup->fill(['state' => $product === null ? BuyerVoiceState::NotFound : BuyerVoiceState::Nothing, 'task_id' => null])->save();

        return false;
    }

    private function readReviews(Workspace $workspace, BuyerVoiceLookup $lookup): void
    {
        $answer = $this->prepared($workspace, DataEndpoint::ShoppingReviews, $lookup);
        if ($answer !== null) {
            $this->store($lookup, ShoppingAnswer::reviews($answer));
        }
    }

    /** @return array<string, mixed>|null null while the answer is being prepared or when the service gave none */
    private function prepared(Workspace $workspace, DataEndpoint $endpoint, BuyerVoiceLookup $lookup): ?array
    {
        $answer = $this->transport->result($endpoint, $this->connection($workspace, $endpoint)->credentials, (string) $lookup->task_id);
        $code = ShoppingAnswer::code($answer);

        if (ShoppingAnswer::isWaiting($answer)) {
            return null;
        }
        if ($code !== 20000 && $code !== ShoppingAnswer::NOTHING) {
            $lookup->update(['state' => BuyerVoiceState::Failed, 'failure' => DataServiceCheck::failure($code), 'task_id' => null]);

            return null;
        }

        return $answer;
    }

    /** @param list<array<string, mixed>> $records */
    private function store(BuyerVoiceLookup $lookup, array $records): void
    {
        DB::transaction(function () use ($lookup, $records): void {
            foreach ($records as $record) {
                BuyerVoiceRecord::withoutWorkspaceScope()->createOrFirst(
                    ['buyer_voice_lookup_id' => $lookup->id, 'fingerprint' => $record['fingerprint']],
                    [...$record, 'workspace_id' => $lookup->workspace_id],
                );
            }
            $lookup->update(['state' => $records === [] ? BuyerVoiceState::Nothing : BuyerVoiceState::Done, 'task_id' => null, 'failure' => null]);
        });
    }

    private function connection(Workspace $workspace, DataEndpoint $endpoint): AiConnection
    {
        return AiConnection::usableBy((string) $workspace->id)
            ->where('driver', $endpoint->driver())->where('is_enabled', true)
            // The own connection of the workspace goes first.
            ->orderByRaw('workspace_id is null')->oldest()->first()
            ?? throw new AiCallFailed(AiFailure::ConnectionDisabled);
    }

    private static function units(): int
    {
        return intdiv(self::REVIEWS + 9, 10);
    }
}
