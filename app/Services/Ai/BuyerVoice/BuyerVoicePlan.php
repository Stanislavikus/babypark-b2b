<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceState;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceQuestions;
use App\Models\Workspace;

/** What the preparation of products would ask and the most it may cost. Asks nothing itself. */
final readonly class BuyerVoicePlan
{
    /**
     * @param  int  $products  chosen
     * @param  int  $unknown  of them without a brand or a model
     * @param  int  $models  different ones
     * @param  int  $collected  of them with reviews already paid for
     * @param  list<int>  $collectedProducts
     * @param  string  $costOfCollecting  the search and the reviews of new models, without any AI model
     * @param  string|null  $costOfCollected  null when no AI model may be used
     */
    private function __construct(
        public int $products,
        public int $unknown,
        public int $models,
        public int $collected,
        public array $collectedProducts,
        public string $costOfCollecting,
        public ?string $costOfCollected,
        public ?string $cost,
    ) {}

    /** @param list<int>|null $productIds  null for the newest products of the shop */
    public static function of(Workspace $workspace, ?array $productIds = null): self
    {
        $collector = app(BuyerVoiceCollector::class);
        $analyst = app(BuyerVoiceAnalyst::class);
        ['models' => $models, 'products' => $products, 'unknown' => $unknown] = $collector->models($workspace, PHP_INT_MAX, $productIds);
        $collected = $collector->lookups($workspace, $models)->where('state', BuyerVoiceState::Done)->pluck('model_key')->unique()->all();
        $analysed = BuyerVoiceInsight::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('model_key', $collected)
            ->whereNotNull('themes')->where('version', BuyerVoiceAnalyst::VERSION)->pluck('model_key')->all();
        $collectedProducts = array_keys(array_intersect($products, $collected));
        // Answers of a product are asked again only when its questions or its set of characteristics are others.
        $answered = BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereIn('product_id', $collectedProducts)
            ->whereIn('model_key', $analysed)->whereNotNull('items')->count();
        $analysis = $analyst->analysisCost($workspace);
        $answers = $analyst->answersCost($workspace);
        $ofCollected = $analysis === null || $answers === null ? null : bcadd(
            bcmul($analysis, (string) (count($collected) - count($analysed)), 6),
            bcmul($answers, (string) (count($collectedProducts) - $answered), 6),
            6,
        );
        $new = count($models) - count($collected);
        $collecting = BuyerVoiceCollector::estimate($new);

        return new self(
            products: count($products) + count($unknown),
            unknown: count($unknown),
            models: count($models),
            collected: count($collected),
            collectedProducts: $collectedProducts,
            costOfCollecting: $collecting,
            costOfCollected: $ofCollected,
            cost: $ofCollected === null ? null : array_reduce([
                $collecting,
                bcmul($analysis, (string) $new, 6),
                bcmul($answers, (string) (count($products) - count($collectedProducts)), 6),
            ], static fn (string $sum, string $part): string => bcadd($sum, $part, 6), $ofCollected),
        );
    }

    /** Rounded up, so the shop never pays more than it was told. */
    public static function dollars(string $cost): string
    {
        return number_format(ceil((float) $cost * 100) / 100, 2, '.', '');
    }
}
