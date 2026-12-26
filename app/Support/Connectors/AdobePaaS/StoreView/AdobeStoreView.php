<?php

namespace App\Support\Connectors\AdobePaaS\StoreView;

final readonly class AdobeStoreView
{
    /** @param ?string $locale as Magento names it, for example de_DE */
    public function __construct(public string $code, public string $name, public ?string $locale) {}

    public function language(): ?string
    {
        return $this->locale === null ? null : strtolower(explode('_', $this->locale)[0]);
    }
}
