<?php

namespace App\Services\Ai;

use App\Models\AiModel;

final class AiCost
{
    /**
     * USD with six decimals, rounded up so the ledger never understates spending. A model that charges more for a long
     * prompt charges it for the whole request, input and output.
     */
    public static function of(AiModel $model, int $inputTokens, int $outputTokens): string
    {
        $micros = bcadd(
            bcmul((string) $inputTokens, (string) $model->input_price_per_mtok, 6),
            bcmul((string) $outputTokens, (string) $model->output_price_per_mtok, 6),
            6,
        );
        $long = config('ai_gateway.long_prompts.'.str_replace('.', '_', (string) $model->model_id));
        if (is_array($long) && $inputTokens > (int) $long['above']) {
            $micros = bcmul($micros, (string) $long['times'], 6);
        }
        $whole = bcadd($micros, '0', 0);

        return bcdiv(bccomp($micros, $whole, 6) > 0 ? bcadd($whole, '1', 0) : $whole, '1000000', 6);
    }

    /** Searches a model made by itself are billed by its provider apart from tokens. Null: the provider has no such price here. */
    public static function ofWebSearches(string $driver, int $searches): ?string
    {
        $price = config("ai_gateway.drivers.{$driver}.web_search_price_usd");

        return $price === null ? null : bcmul((string) $searches, (string) $price, 6);
    }
}
