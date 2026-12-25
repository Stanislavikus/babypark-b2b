<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\AiFailure;
use App\Enums\BuyerVoiceKind;
use App\Enums\BuyerVoiceState;
use App\Models\AiConnection;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceRecord;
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
use Illuminate\Support\Facades\DB;

/**
 * Collects reviews and questions about models from the internet, with their sources. Works in short steps: `start()` sends
 * searches that were never sent, `advance()` picks up prepared answers. Both may be called again at any time.
 */
final class BuyerVoiceCollector
{
    public const TASK = 'buyer_voice';

    /** Language in which people of a country are asked. */
    public const LANGUAGES = ['UA' => 'uk', 'PL' => 'pl', 'DE' => 'de', 'CZ' => 'cs', 'RO' => 'ro', 'GB' => 'en', 'US' => 'en'];

    /** Newest products looked through for models. */
    private const NEWEST = 500;

    /** The service takes at most 100 tasks in one request. */
    private const BATCH = 100;

    public function __construct(
        private readonly AiGateway $gateway,
        private readonly DataTransport $transport,
        private readonly NameCatalog $catalog,
    ) {}

    /**
     * Different models of the given products. The model is read by the one parser of names.
     *
     * @param  list<int>|null  $productIds
     * @return array{models: array<string, VoiceModel>, unknown: list<string>} names of products without a brand or a model
     */
    public function models(Workspace $workspace, int $limit, ?array $productIds = null): array
    {
        $parser = new NameParser(ProcessVersions::of(NameSettings::class)->settings($workspace), $this->catalog->brands($workspace));
        $models = $unknown = [];

        foreach ($this->catalog->products($workspace, self::NEWEST, $productIds) as $product) {
            if (count($models) >= $limit) {
                break;
            }
            $facts = $parser->parse($product->original() ?? $product->name, $product);
            $model = VoiceModel::of($product->brand ?? $facts->brand, $product->model ?? $facts->model);
            if ($model === null) {
                $unknown[] = $product->name;
            } else {
                $models[$model->key] ??= $model;
            }
        }

        return ['models' => $models, 'unknown' => $unknown];
    }

    /** The most a run may cost: every model found and every wanted review returned. */
    public static function estimate(int $models, int $countries, int $reviews): string
    {
        $one = bcadd(bcadd(DataEndpoint::ShoppingSearch->cost(1), DataEndpoint::WebSearch->cost(1), 6), DataEndpoint::ShoppingReviews->cost(self::units($reviews)), 6);

        return bcmul($one, (string) ($models * $countries), 6);
    }

    /**
     * @param  array<string, VoiceModel>  $models
     * @param  list<string>  $countries
     *
     * @throws AiCallFailed when nothing more can be sent; what was sent stays saved
     */
    public function start(Workspace $workspace, array $models, array $countries, string $limitUsd): void
    {
        // Planned in the same portions as sent, so a refusal leaves nothing planned and forgotten.
        foreach ($countries as $country) {
            foreach (array_chunk($models, self::BATCH, true) as $portion) {
                $lookups = $this->plan($workspace, BuyerVoiceKind::Reviews, $portion, $country);
                if ($lookups !== []) {
                    $this->send($workspace, DataEndpoint::ShoppingSearch, $lookups, BuyerVoiceState::Searching, 1, $limitUsd, static fn (BuyerVoiceLookup $lookup): array => [
                        'keyword' => $models[$lookup->model_key]->query(),
                    ]);
                }
            }
            foreach ($models as $model) {
                foreach ($this->plan($workspace, BuyerVoiceKind::Questions, [$model], $country) as $lookup) {
                    $this->ask($workspace, $lookup, $model, $limitUsd);
                }
            }
        }
    }

    /**
     * @return int how many answers are still being prepared
     *
     * @throws AiCallFailed
     */
    public function advance(Workspace $workspace, int $reviews, string $limitUsd): int
    {
        $found = [];
        foreach ($this->lookups($workspace)->filter(static fn (BuyerVoiceLookup $lookup): bool => $lookup->state->isWaiting()) as $lookup) {
            if ($lookup->state === BuyerVoiceState::Reading) {
                $this->readReviews($workspace, $lookup);
            } elseif ($this->readProduct($workspace, $lookup)) {
                $found[$lookup->country][] = $lookup;
            }
        }
        foreach ($found as $lookups) {
            foreach (array_chunk($lookups, self::BATCH) as $chunk) {
                // Taken only now, so a refusal leaves no other portion taken and forgotten.
                $chunk = array_values(array_filter($chunk, $this->claim(...)));
                if ($chunk !== []) {
                    $this->send($workspace, DataEndpoint::ShoppingReviews, $chunk, BuyerVoiceState::Reading, self::units($reviews), $limitUsd, static fn (BuyerVoiceLookup $lookup): array => [
                        'gid' => $lookup->found_id,
                        'depth' => self::units($reviews) * 10,
                    ]);
                }
            }
        }

        return $this->lookups($workspace)->filter(static fn (BuyerVoiceLookup $lookup): bool => $lookup->state->isWaiting())->count();
    }

    /** @return Collection<int, BuyerVoiceLookup> */
    public function lookups(Workspace $workspace): Collection
    {
        return BuyerVoiceLookup::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->withCount('records')->orderBy('model_key')->orderBy('country')->get();
    }

    /**
     * Saves what is about to be paid for. A model asked before in this country is left out.
     *
     * @param  array<string, VoiceModel>  $models
     * @return list<BuyerVoiceLookup>
     */
    private function plan(Workspace $workspace, BuyerVoiceKind $kind, array $models, string $country): array
    {
        $planned = [];
        foreach ($models as $model) {
            $lookup = BuyerVoiceLookup::withoutWorkspaceScope()->createOrFirst(
                ['workspace_id' => $workspace->id, 'kind' => $kind, 'country' => $country, 'model_key' => $model->key],
                ['brand' => $model->brand, 'model' => $model->model, 'state' => BuyerVoiceState::Planned],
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
    private function send(Workspace $workspace, DataEndpoint $endpoint, array $lookups, BuyerVoiceState $state, int $units, string $limitUsd, callable $body): void
    {
        $answer = $this->paid($workspace, $endpoint, $lookups, $units * count($lookups), $limitUsd, array_map(static fn (BuyerVoiceLookup $lookup): array => [
            ...$body($lookup),
            'location_code' => KeywordSettings::COUNTRIES[$lookup->country],
            'language_code' => self::LANGUAGES[$lookup->country],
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

    private function ask(Workspace $workspace, BuyerVoiceLookup $lookup, VoiceModel $model, string $limitUsd): void
    {
        $answer = $this->paid($workspace, DataEndpoint::WebSearch, [$lookup], 1, $limitUsd, [
            'q' => $model->query(),
            'gl' => strtolower($lookup->country),
            'hl' => self::LANGUAGES[$lookup->country],
        ]);
        $this->store($lookup, ShoppingAnswer::questions($answer));
    }

    /**
     * @param  list<BuyerVoiceLookup>  $lookups  marked as failed when the request fails
     * @param  array<mixed>  $body
     * @return array<string, mixed>
     */
    private function paid(Workspace $workspace, DataEndpoint $endpoint, array $lookups, int $units, string $limitUsd, array $body): array
    {
        try {
            return $this->gateway->data(new DataCall(
                connection: $this->connection($workspace, $endpoint),
                workspaceId: (string) $workspace->id,
                task: self::TASK,
                endpoint: $endpoint,
                body: $body,
                estimateUsd: $endpoint->cost($units),
                taskLimitUsd: $limitUsd,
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

    /** Only one of several runs gets the lookup. */
    private function claim(BuyerVoiceLookup $lookup): bool
    {
        $isClaimed = BuyerVoiceLookup::withoutWorkspaceScope()->whereKey($lookup->id)->where('state', BuyerVoiceState::Searching)
            ->update(['state' => BuyerVoiceState::Ordering]) === 1;
        $lookup->refresh();

        return $isClaimed;
    }

    /** @return bool whether reviews of the found product are to be read */
    private function readProduct(Workspace $workspace, BuyerVoiceLookup $lookup): bool
    {
        $answer = $this->prepared($workspace, DataEndpoint::ShoppingSearch, $lookup);
        if ($answer === null) {
            return false;
        }
        $product = ShoppingAnswer::product($answer, VoiceModel::of($lookup->brand, $lookup->model));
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

    private static function units(int $reviews): int
    {
        return max(1, intdiv($reviews + 9, 10));
    }
}
