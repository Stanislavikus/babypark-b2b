<?php

namespace App\Services\Ai;

/** The only way the application makes a paid AI call: budget, switches and ledger always apply. */
interface AiGateway
{
    /** @throws AiCallFailed */
    public function run(AiCall $call): AiResult;
}
