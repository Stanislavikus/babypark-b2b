<?php

namespace App\Services\Ai;

use App\Models\AiModel;

final class AiCost
{
    /** USD with six decimals, rounded up so the ledger never understates spending. */
    public static function of(AiModel $model, int $inputTokens, int $outputTokens): string
    {
        $micros = bcadd(
            bcmul((string) $inputTokens, (string) $model->input_price_per_mtok, 6),
            bcmul((string) $outputTokens, (string) $model->output_price_per_mtok, 6),
            6,
        );
        $whole = bcadd($micros, '0', 0);

        return bcdiv(bccomp($micros, $whole, 6) > 0 ? bcadd($whole, '1', 0) : $whole, '1000000', 6);
    }

    /** Dollars and cents a person is told before the start, rounded up: nothing costs more than was shown. */
    public static function shown(string $usd): string
    {
        $cents = bcadd($usd, '0', 2);

        return bccomp($usd, $cents, 6) > 0 ? bcadd($cents, '0.01', 2) : $cents;
    }
}
