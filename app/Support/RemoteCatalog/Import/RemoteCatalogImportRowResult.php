<?php

namespace App\Support\RemoteCatalog\Import;

final readonly class RemoteCatalogImportRowResult
{
    public const OUTCOME_CREATED_LINKED = 'created_linked';

    public const OUTCOME_SKIPPED_EXISTS = 'skipped_exists';

    public const OUTCOME_SKIPPED_REMOTE_CHANGED = 'skipped_remote_changed';

    public const OUTCOME_FAILED = 'failed';

    public function __construct(
        public string $snapshotItemId,
        public string $sku,
        public string $name,
        public string $outcome,
        public ?string $productId = null,
        public ?string $messageKey = null,
        public array $messageReplace = [],
        public ?string $failureCode = null,
    ) {}
}
