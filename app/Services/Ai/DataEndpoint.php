<?php

namespace App\Services\Ai;

/** Paid requests to search data services the platform knows. Prices are in `config/ai_gateway.php`. */
enum DataEndpoint: string
{
    /** One unit is one search of up to 40 products. */
    case ShoppingSearch = 'shopping_search';

    /** One unit is 10 reviews. */
    case ShoppingReviews = 'shopping_reviews';

    /** One unit is one search. */
    case WebSearch = 'web_search';

    public function driver(): string
    {
        return $this === self::WebSearch ? 'serper' : 'dataforseo';
    }

    public function url(): string
    {
        return (string) config("ai_gateway.data_requests.{$this->value}.url");
    }

    /** Free address of the answer for services that prepare it in a queue. */
    public function resultUrl(string $taskId): string
    {
        return config("ai_gateway.data_requests.{$this->value}.result_url").'/'.rawurlencode($taskId);
    }

    public function cost(int $units): string
    {
        return bcmul((string) config("ai_gateway.data_requests.{$this->value}.price_usd"), (string) $units, 6);
    }
}
