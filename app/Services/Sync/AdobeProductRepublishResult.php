<?php

namespace App\Services\Sync;

final readonly class AdobeProductRepublishResult
{
    /**
     * @param  list<int>  $prepared  Product IDs whose stale links were released.
     * @param  list<int>  $stillInMagento  Product IDs that need nothing: all their records exist.
     * @param  array<int, string>  $refused  Product ID => reason code.
     */
    public function __construct(
        public array $prepared,
        public array $stillInMagento,
        public array $refused,
    ) {}
}
