<?php

namespace Tests\Feature\Ai;

use App\Enums\AiDemandState;
use App\Enums\AiKeywordDecision;
use App\Enums\AiKeywordReason;
use App\Enums\AiProcessVersionStatus;
use App\Enums\AiSearchIntent;
use App\Filament\Pages\Ai\ManageAi;
use App\Filament\Pages\Ai\ManageKeywords;
use App\Models\AiProcessVersion;
use App\Services\Ai\Keywords\DemoKeywords;
use App\Services\Ai\Keywords\KeywordSettings;
use App\Services\Ai\Process\ProcessVersions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;

final class ManageKeywordsTest extends AiTestCase
{
    private function versions(): ProcessVersions
    {
        return ProcessVersions::of(KeywordSettings::class);
    }

    /** @param array<string, mixed> $settings */
    private function publishStandard(array $settings): void
    {
        $draft = $this->versions()->saveDraft($this->owner, null, $settings);
        $this->versions()->activate($this->owner, null, $draft->id);
    }

    #[Test]
    public function the_screen_shows_every_tab_and_product_without_any_request(): void
    {
        Http::fake();
        $this->get(ManageKeywords::getUrl())->assertRedirect();
        $this->actingAs($this->owner)->get(ManageAi::getUrl())->assertOk()->assertSee(ManageKeywords::getUrl());
        $this->actingAs($this->owner)->get(ManageKeywords::getUrl())->assertOk()->assertSee(__('ai.keywords.demo'));

        foreach (array_keys(app(DemoKeywords::class)->names()) as $product) {
            foreach (['settings', 'test', 'versions'] as $tab) {
                Livewire::actingAs($this->owner)
                    ->withQueryParams(['product' => $product, 'tab' => $tab])
                    ->test(ManageKeywords::class)
                    ->assertOk();
            }
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function fields_do_not_repeat_the_same_queries(): void
    {
        $page = Livewire::actingAs($this->manager)->test(ManageKeywords::class);
        DB::enableQueryLog();
        $page->set('data.min_demand', 100)->assertOk();

        $this->assertLessThan(40, count(DB::getQueryLog()));
    }

    #[Test]
    public function all_five_demand_states_are_told_apart_on_the_screen(): void
    {
        Livewire::actingAs($this->owner)->withQueryParams(['tab' => 'test', 'product' => 'known_model'])->test(ManageKeywords::class)
            ->assertSee('320')->assertSee(__('ai.demand.no_data'))->assertSee(__('ai.demand.not_checked'))
            ->assertSee(__('ai.demand.corrected', ['phrase' => 'cybex priam коляска']));
        Livewire::actingAs($this->owner)->withQueryParams(['tab' => 'test', 'product' => 'no_brand'])->test(ManageKeywords::class)
            ->assertSee(__('ai.demand.error'));
    }

    #[Test]
    public function a_draft_changes_nothing_in_force_until_it_is_published_and_the_old_version_can_return(): void
    {
        $page = Livewire::actingAs($this->manager)->test(ManageKeywords::class)
            ->set('data.min_demand', 100)
            ->assertSee(__('ai.keywords.changes', ['count' => 1]))
            ->callAction('saveDraft')
            ->assertHasNoActionErrors();
        $this->assertSame(10, $this->versions()->settings($this->workspace)['min_demand']);

        $page->callAction('publish')->assertHasNoActionErrors();
        $this->assertSame(100, $this->versions()->settings($this->workspace)['min_demand']);

        $page->set('data.min_demand', 50)->callAction('publish');
        $first = AiProcessVersion::ownedBy($this->workspace, KeywordSettings::PROCESS)->where('version', 1)->sole();
        $this->assertSame(AiProcessVersionStatus::Archived, $first->status);
        $page->set('tab', 'versions')->callAction('activateVersion', arguments: ['version' => $first->id]);

        $this->assertSame(100, $this->versions()->settings($this->workspace)['min_demand']);
        $this->assertSame(1, AiProcessVersion::query()->where('status', AiProcessVersionStatus::Active)->count());
    }

    #[Test]
    public function a_workspace_keeps_only_its_own_changes_and_receives_later_changes_of_the_standard(): void
    {
        $draft = $this->versions()->saveDraft($this->manager, $this->workspace, ['min_demand' => 100, 'country' => 'UA']);
        $this->versions()->activate($this->manager, $this->workspace, $draft->id);
        $this->assertSame(['min_demand' => 100], $draft->settings);

        $this->publishStandard(['min_demand' => 30, 'stop_words' => ['Кредит'], 'merge_similar' => false]);

        $own = $this->versions()->settings($this->workspace);
        $this->assertSame([100, ['кредит'], false], [$own['min_demand'], $own['stop_words'], $own['merge_similar']]);
        $this->assertSame(30, $this->versions()->settings($this->otherWorkspace())['min_demand']);
    }

    #[Test]
    public function one_workspace_does_not_see_or_change_the_settings_of_another_or_of_the_platform(): void
    {
        $other = $this->otherWorkspace();
        $foreign = AiProcessVersion::query()->create([
            'workspace_id' => $other->id, 'process' => KeywordSettings::PROCESS, 'version' => 1,
            'status' => AiProcessVersionStatus::Draft, 'settings' => ['stop_words' => ['secret-word']],
        ]);

        foreach ([$other, null] as $level) {
            foreach ([
                fn () => $this->versions()->saveDraft($this->manager, $level, []),
                fn () => $this->versions()->activate($this->manager, $level, $foreign->id),
                fn () => $this->versions()->discardDraft($this->manager, $level),
            ] as $forbidden) {
                try {
                    $forbidden();
                    $this->fail('Must be refused.');
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        // The level comes from the browser: a manager who asks for the platform still edits only the workspace.
        Livewire::actingAs($this->manager)->withQueryParams(['level' => 'platform', 'tab' => 'versions'])->test(ManageKeywords::class)
            ->assertDontSee('secret-word')
            ->set('data.min_demand', 77)
            ->callAction('publish');
        $this->assertSame(10, $this->versions()->settings(null)['min_demand']);
        $this->assertSame(77, $this->versions()->settings($this->workspace)['min_demand']);

        $this->expectException(ModelNotFoundException::class);
        $this->versions()->activate($this->manager, $this->workspace, $foreign->id);
    }

    #[Test]
    public function a_workspace_cannot_change_a_platform_setting_even_with_a_forged_form(): void
    {
        Livewire::actingAs($this->manager)->test(ManageKeywords::class)
            ->assertFormFieldDisabled('merge_similar')
            ->set('data.merge_similar', false)
            ->assertSee(__('ai.keywords.no_changes'))
            ->callAction('saveDraft');
        $draft = $this->versions()->saveDraft($this->manager, $this->workspace, ['merge_similar' => false, 'unknown' => 1]);

        $this->assertSame([], $draft->settings);
    }

    #[Test]
    public function a_phrase_can_be_brought_back_and_a_repeat_or_an_unknown_phrase_cannot(): void
    {
        $page = Livewire::actingAs($this->manager)->withQueryParams(['tab' => 'test', 'product' => 'known_model'])
            ->test(ManageKeywords::class)
            ->call('keepPhrase', 'коляска anex')
            ->assertSee(AiKeywordReason::Exception->label());
        $this->assertSame(
            ['always_keep' => ['коляска anex']],
            $this->versions()->find($this->workspace, AiProcessVersionStatus::Draft)->settings,
        );

        $page->call('keepPhrase', 'щось інше')->assertStatus(404);
    }

    #[Test]
    public function the_database_allows_one_draft_and_one_version_in_force_per_level(): void
    {
        $this->publishStandard(['min_demand' => 20]);

        $this->expectException(QueryException::class);
        AiProcessVersion::query()->create([
            'process' => KeywordSettings::PROCESS, 'version' => 2, 'status' => AiProcessVersionStatus::Active, 'settings' => [],
        ]);
    }

    #[Test]
    public function the_browser_can_call_only_what_it_needs(): void
    {
        $public = array_map(
            fn (\ReflectionMethod $method): string => $method->getName(),
            array_filter(
                (new \ReflectionClass(ManageKeywords::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
                fn (\ReflectionMethod $method): bool => str_starts_with((string) $method->getFileName(), app_path('Filament/Pages/Ai'))
                    && ! $method->isStatic(),
            ),
        );

        $this->assertEqualsCanonicalizing(
            ['getTitle', 'getSubheading', 'getBreadcrumbs', 'mount', 'updatedLevel', 'form', 'activateVersionAction', 'keepPhrase'],
            array_values($public),
        );
    }

    #[Test]
    public function every_text_is_translated_in_all_languages(): void
    {
        $keys = [];
        foreach ([app_path('Filament/Pages/Ai/ManageKeywords.php'), app_path('Filament/Pages/Ai/ProcessPage.php'), resource_path('views/filament/pages/ai/manage-keywords.blade.php'), ...glob(resource_path('views/filament/pages/ai/partials/*.php'))] as $file) {
            preg_match_all("/__\\('(ai\\.[a-z_.]+[a-z_])'/", (string) file_get_contents($file), $found);
            $keys = [...$keys, ...$found[1]];
        }
        foreach (['no_data', 'not_checked', 'error'] as $state) {
            $keys[] = 'ai.demand.'.AiDemandState::from($state)->value;
        }
        foreach ([[AiKeywordDecision::class, 'keyword_decision'], [AiKeywordReason::class, 'keyword_reason'],
            [AiSearchIntent::class, 'intent'], [AiProcessVersionStatus::class, 'version_status']] as [$enum, $group]) {
            $keys = [...$keys, ...array_map(static fn (\BackedEnum $case): string => "ai.{$group}.{$case->value}", $enum::cases())];
        }
        foreach (array_keys(KeywordSettings::defaults()) as $setting) {
            $keys = [...$keys, "ai.keywords.fields.{$setting}", "ai.keywords.hints.{$setting}"];
        }
        foreach (array_keys(app(DemoKeywords::class)->names()) as $product) {
            $keys[] = 'ai.keywords.case.'.$product;
        }
        $keys = [...$keys,
            ...array_map(static fn (string $code): string => 'ai.language.'.$code, KeywordSettings::LANGUAGES),
            ...array_map(static fn (string $code): string => 'ai.country.'.$code, array_keys(KeywordSettings::COUNTRIES)),
            ...array_map(static fn (string $group): string => 'ai.keywords.groups.'.$group, array_keys(KeywordSettings::GROUPS)),
        ];

        foreach (['uk', 'ru', 'en'] as $locale) {
            foreach (array_unique($keys) as $key) {
                $this->assertTrue(Lang::hasForLocale($key, $locale), "{$locale}: {$key}");
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(KeywordSettings::defaults()), array_merge(...array_values(KeywordSettings::GROUPS)));
    }
}
