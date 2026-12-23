<?php

namespace Tests\Feature\Localization;

use App\Models\Workspace;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Localization\Exceptions\LocalizedValueException;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

final class ContentLocaleResolverTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use RefreshDatabase;

    private function resolver(): ContentLocaleResolver
    {
        return app(ContentLocaleResolver::class);
    }

    #[Test]
    public function the_supported_set_comes_only_from_the_config_file(): void
    {
        $this->assertSame(['uk', 'ru', 'en', 'de'], $this->resolver()->supported());
        $this->assertSame('uk', $this->resolver()->defaultPrimary());

        // Adding a language later is one more line in config/content_locales.php.
        config(['content_locales.locales' => ['uk', 'ru', 'en', 'de', 'pl']]);

        $this->assertTrue($this->resolver()->isSupported('pl'));
        $this->assertFalse($this->resolver()->isSupported('fr'));
        $this->assertFalse($this->resolver()->isSupported('ua'));
        $this->assertFalse($this->resolver()->isSupported('uk_UA'));
    }

    #[Test]
    public function a_new_workspace_starts_with_the_config_primary_as_its_only_enabled_locale(): void
    {
        $workspace = Workspace::query()->create(['name' => 'New', 'is_default' => false]);

        $this->assertSame('uk', $workspace->fresh()->content_primary_locale);
        $this->assertSame(['uk'], $workspace->fresh()->content_locales);
        $this->assertSame('uk', $this->resolver()->primary($workspace->id));
        $this->assertSame(['uk'], $this->resolver()->enabled($workspace->id));
    }

    #[Test]
    public function the_seeded_default_workspace_mirrors_the_production_backfill(): void
    {
        $this->seed(WorkspaceSeeder::class);
        $workspace = Workspace::query()->where('is_default', true)->sole();

        $this->assertSame('uk', $this->resolver()->primary($workspace));
        $this->assertSame(['uk', 'ru', 'en', 'de'], $this->resolver()->enabled($workspace));
    }

    #[Test]
    public function the_primary_locale_is_always_enabled_and_unsupported_entries_are_ignored(): void
    {
        $workspace = $this->localizedWorkspace(['uk'], 'uk');
        DB::table('workspaces')->where('id', $workspace->id)->update([
            'content_primary_locale' => 'ru',
            'content_locales' => json_encode(['de', 'xx', 'uk', 'de', 5]),
        ]);

        $settings = $this->resolver()->settings($workspace->id);

        $this->assertSame('ru', $settings->primary);
        $this->assertSame(['ru', 'de', 'uk'], $settings->enabled);
    }

    #[Test]
    public function a_missing_list_falls_back_to_the_primary_alone(): void
    {
        $workspace = $this->localizedWorkspace(['uk'], 'uk');
        DB::table('workspaces')->where('id', $workspace->id)->update(['content_locales' => null]);

        $this->assertSame(['uk'], $this->resolver()->enabled($workspace->id));
    }

    #[Test]
    public function a_workspace_with_an_unsupported_primary_is_rejected_not_guessed(): void
    {
        $workspace = $this->localizedWorkspace();
        DB::table('workspaces')->where('id', $workspace->id)->update(['content_primary_locale' => 'pl']);

        try {
            $this->resolver()->primary($workspace->id);
            $this->fail('Expected rejection of an unsupported primary locale.');
        } catch (LocalizedValueException $exception) {
            $this->assertSame(LocalizedValueException::UNSUPPORTED_LOCALE, $exception->reason);
        }
    }

    #[Test]
    public function supported_and_enabled_checks_are_separate(): void
    {
        $workspace = $this->localizedWorkspace(['uk', 'ru']);

        $this->assertTrue($this->resolver()->isEnabled($workspace, 'ru'));
        $this->assertFalse($this->resolver()->isEnabled($workspace, 'de'));
        $this->assertTrue($this->resolver()->isSupported('de'));

        $this->resolver()->assertEnabled($workspace, 'ru');

        foreach (['de' => LocalizedValueException::LOCALE_NOT_ENABLED, 'xx' => LocalizedValueException::UNSUPPORTED_LOCALE] as $locale => $reason) {
            try {
                $this->resolver()->assertEnabled($workspace, $locale);
                $this->fail("Expected [{$locale}] to be rejected.");
            } catch (LocalizedValueException $exception) {
                $this->assertSame($reason, $exception->reason);
            }
        }
    }

    #[Test]
    public function a_settings_change_is_seen_at_once_because_nothing_is_cached(): void
    {
        $workspace = $this->localizedWorkspace(['uk', 'ru']);
        $this->assertSame(['uk', 'ru'], $this->resolver()->enabled($workspace->id));

        Workspace::query()->whereKey($workspace->id)->update(['content_locales' => json_encode(['uk', 'ru', 'en'])]);

        $this->assertSame(['uk', 'ru', 'en'], $this->resolver()->enabled($workspace->id));
    }

    #[Test]
    public function an_unknown_workspace_is_reported_as_such(): void
    {
        try {
            $this->resolver()->primary('00000000-0000-4000-8000-000000000000');
            $this->fail('Expected workspace_not_found.');
        } catch (LocalizedValueException $exception) {
            $this->assertSame(LocalizedValueException::WORKSPACE_NOT_FOUND, $exception->reason);
        }
    }
}
