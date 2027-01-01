<?php

namespace App\Support\Sync\Preview;

/** A connector whose answer about a product stays valid while the product and this signature stay the same. */
interface ReusesSyncPreviewResults
{
    /**
     * Everything outside the product that the answer depends on: the store and the structure of its attribute set.
     *
     * @param  array<string, mixed>|null  $classification
     */
    public function contextSignature(object $runContext, ?array $classification): string;
}
