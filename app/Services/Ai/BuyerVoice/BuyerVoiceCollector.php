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

    /** Products read at once, and the newest ones looked through when none are named. It decides nothing about a title. */
    private const NEWEST = 500;

    /** Longer than that the service does not prepare reviews. */
    private const ORDER_HOURS = 2;

    /** The service takes at most 100 tasks in one request. */
    private const BATCH = 100;

    /** @var array<string, TitleMatch> by workspace, for one run */
    private array $matches = [];

    /** @var array<string, array<string, array<string, array<string, VoiceModel>>>> by workspace, brand and short key, for one run */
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

    /** What the card says about its model, whatever the dictionary makes of it. Null when there is no such card. */
    public function cardOf(Workspace $workspace, int $productId): ?string
    {
        $product = $this->catalog->products($workspace, 1, [$productId])[0] ?? null;

        return $product === null ? null : hash('sha256', json_encode([$product->brand, $product->model, $product->name, $product->original()], JSON_THROW_ON_ERROR));
    }

    private function match(Workspace $workspace): TitleMatch
    {
        return $this->matches[$workspace->id] ??= new TitleMatch(ProcessVersions::of(NameSettings::class)->settings($workspace));
    }

    /**
     * The product of the service is surely this model, by the rule of a purchase: all its titles ever seen are looked at.
     *
     * @param  list<string>  $titles
     */
    public function isProven(Workspace $workspace, VoiceModel $model, ?string $productId, array $titles): bool
    {
        $seen = $productId === null ? [] : array_column($this->offersOf($workspace, $model, [$productId]), 'title');

        return $this->match($workspace)->owns($model, array_values(array_unique([...$titles, ...$seen])), $this->sharesModel($workspace, $model));
    }

    /** Goods of another type with the same brand and model, such as a stroller and its carrycot: a title has to say which one it is. */
    private function sharesModel(Workspace $workspace, VoiceModel $model): bool
    {
        return array_any($this->modelsOfBrand($workspace, $model->brand)[$model->shortKey] ?? [], static fn (VoiceModel $other): bool => $other->type === null || $model->type === null
            ? $other->goods !== $model->goods
            : $other->type !== $model->type);
    }

    /**
     * Every card of the shop with this brand, however many there are and whenever they came: what a title proves must not depend on it.
     *
     * @return array<string, array<string, VoiceModel>> by brand and model of the card, then by the whole key
     */
    private function modelsOfBrand(Workspace $workspace, string $brand): array
    {
        if (isset($this->brandModels[$workspace->id][$brand])) {
            return $this->brandModels[$workspace->id][$brand];
        }
        $models = [];
        // «X-lander», «X Lander» and «XLander» are one brand.
        $words = '%'.implode('%', array_map(static fn (string $word): string => addcslashes($word, '%_\\'), VoiceModel::wordsOf($brand))).'%';
        Product::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->select('id')
            ->where(static fn ($query) => $query->whereLike('name', $words)->orWhereHas('brand', static fn ($query) => $query->whereLike('name', $words)))
            ->chunkById(self::NEWEST, function ($products) use ($workspace, &$models): void {
                foreach ($this->models($workspace, PHP_INT_MAX, $products->pluck('id')->map(intval(...))->all())['models'] as $key => $model) {
                    $models[$model->shortKey][$key] = isset($models[$model->shortKey][$key]) ? $models[$model->shortKey][$key]->and($model) : $model;
                }
            });

        return $this->brandModels[$workspace->id][$brand] = $models;
    }

    /**
     * What earlier answers have shown of these products, whichever model of the brand they were asked for.
     *
     * @param  list<string>  $productIds
     * @return list<array{id: ?string, title: string, reviews: int}>
     */
    private function offersOf(Workspace $workspace, VoiceModel $model, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('brand', $model->brand)
            ->where(static function ($query) use ($productIds): void {
                foreach ($productIds as $id) {
                    $query->orWhereLike('offers', '%"'.addcslashes($id, '%_\\').'"%');
                }
            })
            ->orderBy('created_at')->orderBy('id')->get(['id', 'offers'])
            ->flatMap(static fn (BuyerVoiceLookup $lookup): array => $lookup->offers ?? [])
            ->filter(static fn (array $offer): bool => in_array($offer['id'], $productIds, true))->values()->all();
    }

    /**
     * The best product for a model by this answer and all earlier ones. Reads what is saved and asks nobody.
     *
     * @param  list<array{id: ?string, title: string, reviews: int}>  $offers
     * @return array{id: ?string, title: string, reviews: int, is_sure: bool}|null
     */
    private function choose(Workspace $workspace, VoiceModel $model, BuyerVoiceSearch $by, array $offers): ?array
    {
        $offers = [...$offers, ...$this->lookups($workspace, [$model->key => true])->flatMap(static fn (BuyerVoiceLookup $lookup): array => $lookup->offers ?? [])->all()];
        $ids = array_values(array_unique(array_filter(array_map(
            static fn (array $offer): ?string => $model->isNamedIn($offer['title']) ? $offer['id'] : null,
            $offers,
        ))));

        return ShoppingAnswer::choose([...$offers, ...$this->offersOf($workspace, $model, $ids)], $model, $by, $this->match($workspace), $this->sharesModel($workspace, $model));
    }

    /**
     * A model refused before may be proven now: by a word added to the dictionary, or by a title seen in another country.
     *
     * @param  array<string, VoiceModel>  $models
     * @return list<BuyerVoiceLookup> products whose reviews can be ordered without a new search
     */
    private function provenSince(Workspace $workspace, array $models): array
    {
        $proven = [];
        foreach ($this->lookups($workspace, $models)->groupBy('model_key') as $key => $asked) {
            $refused = $asked->where('state', BuyerVoiceState::NotFound)->whereNotNull('offers');
            if ($refused->isEmpty() || $asked->contains(static fn (BuyerVoiceLookup $lookup): bool => $lookup->state->isWaiting() || $lookup->state === BuyerVoiceState::Done)) {
                continue;
            }
            $product = $this->choose($workspace, $models[$key], BuyerVoiceSearch::Name, []);
            if ($product === null || ! $product['is_sure'] || $product['reviews'] === 0) {
                continue;
            }
            $lookup = $refused->first(static fn (BuyerVoiceLookup $lookup): bool => in_array($product['id'], array_column($lookup->offers, 'id'), true));
            if ($lookup !== null) {
                $lookup->update(['state' => BuyerVoiceState::Searching, 'found_id' => $product['id'], 'found_title' => $product['title'], 'found_reviews' => $product['reviews']]);
                $proven[] = $lookup;
            }
        }

        return $proven;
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
        foreach ($this->provenSince($workspace, $models) as $lookup) {
            $found[$lookup->country][] = $lookup;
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
        $offers = ShoppingAnswer::offers($answer);
        // Kept whole for the brand, so a word added to the dictionary later needs no new search. A title without the brand may name another version of the same product.
        $ofBrand = array_filter($offers, static fn (array $offer): bool => $model->mentionsBrand($offer['title']));
        $ids = array_flip(array_filter(array_column($ofBrand, 'id'), is_string(...)));
        $lookup->update(['offers' => array_values(array_filter($offers, static fn (array $offer): bool => $model->mentionsBrand($offer['title']) || isset($ids[$offer['id'] ?? ''])))]);
        $product = $this->choose($workspace, $model, $lookup->search_by, $offers);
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
