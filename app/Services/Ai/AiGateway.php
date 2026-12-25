<?php

namespace App\Services\Ai;

/** The only way the application makes a paid call, to a model or to a search data service: budget, switches and ledger always apply. */
interface AiGateway
{
    /** @throws AiCallFailed */
    public function run(AiCall $call): AiResult;

    /**
     * @return array<string, mixed> answer of the service as it is
     *
     * @throws AiCallFailed
     */
    public function data(DataCall $call): array;
}
