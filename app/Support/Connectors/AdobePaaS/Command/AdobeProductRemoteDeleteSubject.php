<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Models\ExternalRecordLink;

final readonly class AdobeProductRemoteDeleteSubject
{
    public function __construct(
        public ExternalRecordLink $link,
        public string $sku,
        public bool $isConfigurableParent,
        public bool $isConfigurableChild,
    ) {}
}
