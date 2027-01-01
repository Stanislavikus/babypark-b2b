<?php

namespace App\Services\Localization;

use App\Models\Workspace;
use App\Services\Localization\Exceptions\LocalizedValueException;

/**
 * Single answer to "which language is the CONTENT of this workspace in?".
 *
 * The interface locale (`app()->getLocale()`, lang/*.json) NEVER selects a content locale: code that
 * reads or writes a stored value must ask this resolver
 * (docs/03-DOMAIN_MODEL.md → "Multilingual product content" §1).
 *
 * The set of languages the platform knows about is configuration only (config/content_locales.php);
 * which of them a workspace uses is workspaces.content_primary_locale / content_locales.
 * The resolver reads the database on every call and keeps no cache, so a settings change is seen at once.
 */
final class ContentLocaleResolver
{
    /** @return list<string> every language the platform supports (config), in config order */
    public function supported(): array
    {
        return array_values(array_unique(array_map('strval', (array) config('content_locales.locales', []))));
    }

    /** Primary locale a NEW workspace starts with (config), not any workspace's own setting. */
    public function defaultPrimary(): string
    {
        return (string) config('content_locales.primary', 'uk');
    }

    public function isSupported(string $locale): bool
    {
        return in_array($locale, $this->supported(), true);
    }

    public function settings(Workspace|string $workspace): ContentLocaleSettings
    {
        if ($workspace instanceof Workspace) {
            $attributes = $workspace->getAttributes();
            if (array_key_exists('content_primary_locale', $attributes) && array_key_exists('content_locales', $attributes)) {
                return $this->build((string) $workspace->getKey(), $workspace->content_primary_locale, $workspace->content_locales);
            }

            $workspace = (string) $workspace->getKey();
        }

        $row = Workspace::query()->whereKey($workspace)->first(['id', 'content_primary_locale', 'content_locales']);
        if (! $row instanceof Workspace) {
            throw LocalizedValueException::workspaceNotFound($workspace);
        }

        return $this->build((string) $row->getKey(), $row->content_primary_locale, $row->content_locales);
    }

    public function primary(Workspace|string $workspace): string
    {
        return $this->settings($workspace)->primary;
    }

    /** @return list<string> ordered, always contains the primary locale */
    public function enabled(Workspace|string $workspace): array
    {
        return $this->settings($workspace)->enabled;
    }

    public function isEnabled(Workspace|string $workspace, string $locale): bool
    {
        return $this->settings($workspace)->isEnabled($locale);
    }

    /**
     * @throws LocalizedValueException when the locale is unsupported or not enabled for the workspace
     */
    public function assertEnabled(Workspace|string $workspace, string $locale): ContentLocaleSettings
    {
        $settings = $this->settings($workspace);
        $this->assertEnabledIn($settings, $locale);

        return $settings;
    }

    public function assertEnabledIn(ContentLocaleSettings $settings, string $locale): void
    {
        if (! $this->isSupported($locale)) {
            throw LocalizedValueException::unsupportedLocale($locale);
        }

        if (! $settings->isEnabled($locale)) {
            throw LocalizedValueException::localeNotEnabled($locale, $settings->workspaceId);
        }
    }

    private function build(string $workspaceId, mixed $primary, mixed $locales): ContentLocaleSettings
    {
        $primary = is_string($primary) && $primary !== '' ? $primary : $this->defaultPrimary();

        if (! $this->isSupported($primary)) {
            throw LocalizedValueException::unsupportedLocale($primary);
        }

        if (is_string($locales)) {
            $locales = json_decode($locales, true);
        }

        $enabled = [];
        foreach (is_array($locales) ? $locales : [] as $locale) {
            if (is_string($locale) && $this->isSupported($locale) && ! in_array($locale, $enabled, true)) {
                $enabled[] = $locale;
            }
        }

        if (! in_array($primary, $enabled, true)) {
            array_unshift($enabled, $primary);
        }

        return new ContentLocaleSettings($workspaceId, $primary, $enabled);
    }
}
