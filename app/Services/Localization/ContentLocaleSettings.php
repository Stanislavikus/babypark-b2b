<?php

namespace App\Services\Localization;

/**
 * Content-locale settings of one workspace.
 *
 * @phpstan-type LocaleList list<string>
 */
final readonly class ContentLocaleSettings
{
    /**
     * @param  list<string>  $enabled  ordered; always contains $primary
     */
    public function __construct(
        public string $workspaceId,
        public string $primary,
        public array $enabled,
    ) {}

    public function isEnabled(string $locale): bool
    {
        return in_array($locale, $this->enabled, true);
    }
}
