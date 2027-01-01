<?php

namespace App\Services\Ai\Keywords;

use App\Enums\AiDemandState;

/** Known demand by country, language and phrase. A phrase that is not in the book was not checked. */
final class DemandBook
{
    /** @var array<string, Demand> */
    private array $demands = [];

    public function put(int $locationCode, string $language, string $phrase, Demand $demand): void
    {
        $key = self::key($locationCode, $language, $phrase);
        $known = $this->demands[$key] ?? null;

        // A failed or partial repeat must not erase an answer the service has already given.
        if ($known === null || $demand->state->isMeasured()
            || in_array($known->state, [AiDemandState::Error, AiDemandState::NotChecked], true)) {
            $this->demands[$key] = $demand;
        }
    }

    public function find(int $locationCode, string $language, string $phrase): Demand
    {
        return $this->demands[self::key($locationCode, $language, $phrase)] ?? Demand::notChecked();
    }

    private static function key(int $locationCode, string $language, string $phrase): string
    {
        return $locationCode.'|'.$language.'|'.Phrase::normalize($phrase);
    }
}
