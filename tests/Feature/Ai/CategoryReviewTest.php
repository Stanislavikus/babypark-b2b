<?php

namespace Tests\Feature\Ai;

use App\Enums\AiProcessVersionStatus;
use App\Filament\Pages\Ai\ManageCategories;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Models\AiProcessVersion;
use App\Models\Brand;
use App\Models\Category;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\ProductCategoryVersion;
use App\Models\User;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\Classification\CategoryDecision;
use App\Services\ProductStructure\CategoryReview;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;

/** A tool shop on purpose: nothing here may depend on the trade of the first client. */
final class CategoryReviewTest extends AiTestCase
{
    private User $actor;

    private Category $drills;

    private Category $saws;

    private Brand $bosch;

    private DataSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS, WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->source = DataSource::query()->create(['workspace_id' => $this->workspace->id, 'code' => 'erp', 'type' => 'odoo', 'name' => 'ERP', 'is_active' => true]);
        [$this->drills, $this->saws] = [$this->category('Дрилі'), $this->category('Пилки')];
        $this->bosch = Brand::query()->create(['workspace_id' => $this->workspace->id, 'name' => 'Bosch', 'is_active' => true]);
        $versions = ProcessVersions::of(NameSettings::class);
        $draft = $versions->saveDraft($this->manager, $this->workspace, [...NameSettings::defaults(), 'types' => [
            [...NameSettings::newWord('дриль'), 'id' => 'drill', 'category' => $this->drills->id],
            [...NameSettings::newWord('пилка'), 'id' => 'saw', 'category' => $this->saws->id],
            [...NameSettings::newWord('рівень'), 'id' => 'level'],
        ]]);
        $versions->activate($this->manager, $this->workspace, $draft->id);
    }

    private function category(string $name, bool $active = true): Category
    {
        return Category::query()->create(['workspace_id' => $this->workspace->id, 'name' => $name, 'is_active' => $active]);
    }

    private function product(string $name, ?Category $category = null, ?Brand $brand = null, bool $byHand = false): Product
    {
        return Product::query()->create(['workspace_id' => $this->workspace->id, 'sku' => Str::random(8), 'name' => $name,
            'category_id' => $category?->id, 'brand_id' => $brand?->id, 'is_active' => true, 'data_source_id' => $byHand ? null : $this->source->id]);
    }

    private function review(): CategoryReview
    {
        return app(CategoryReview::class);
    }

    /** @return array{changed: list<int>, stale: int} */
    private function acceptAll(): array
    {
        $viewed = [];
        foreach ($this->review()->read($this->workspace)['proposals'] as $group) {
            $viewed += array_map(static fn (int $version): array => ['to' => $group['to'], 'version' => $version], array_column($group['products'], 'version', 'id'));
        }

        return $this->review()->accept($this->actor, $this->workspace, $viewed, array_keys($viewed));
    }

    /** @return list<array<string, mixed>> */
    private function history(Product $product): array
    {
        return ProductCategoryVersion::query()->where('product_id', $product->id)->orderBy('version')->get()
            ->map(static fn (ProductCategoryVersion $version): array => [$version->version, $version->operation, $version->category_id, $version->source->value, $version->state->value])->all();
    }

    #[Test]
    public function every_product_is_right_or_proposed_or_asked_about(): void
    {
        $right = $this->product('Дриль Bosch X1', $this->drills);
        $child = $this->category('Акумуляторні');
        $child->update(['parent_id' => $this->drills->id]);
        $this->product('Дриль Bosch X2', $child);
        $wrong = $this->product('Пилка Bosch X3', $this->drills);
        $empty = $this->product('Пилка Bosch X4');
        $this->product('Рівень Bosch X5', $this->drills);
        $this->product('Рівень Bosch X6');
        $this->product('Bosch X7');
        $unknown = $this->product('Luna 12', $this->drills);

        $state = $this->review()->read($this->workspace);

        $this->assertSame([8, 2], [$state['checked'], $state['right']]);
        $this->assertSame([$wrong->id], array_column($state['proposals'][$this->drills->id.'-'.$this->saws->id]['products'], 'id'));
        $this->assertSame([$empty->id], array_column($state['proposals']['0-'.$this->saws->id]['products'], 'id'));
        $this->assertSame(['type-level', 'brand-'.$this->bosch->id, 'product-'.$unknown->id], collect(array_keys($state['questions']))->sortBy(fn (string $key): int => match (Str::before($key, '-')) {
            'type' => 0, 'brand' => 1, default => 2,
        })->values()->all());
        $this->assertCount(2, $state['questions']['type-level']['products']);
        $this->assertSame($this->drills->id, $right->refresh()->category_id);
    }

    #[Test]
    public function a_card_made_by_hand_is_doubted_but_not_asked_about(): void
    {
        $this->product('Товар 5', $this->drills, byHand: true);
        $this->product('Рівень Bosch X5', byHand: true);
        $doubted = $this->product('Пилка Bosch X3', $this->drills, byHand: true);

        $state = $this->review()->read($this->workspace);

        $this->assertSame([0, 0, []], [$state['checked'], $state['right'], $state['questions']]);
        $this->assertSame([$doubted->id], array_column(array_values($state['proposals'])[0]['products'], 'id'));
    }

    #[Test]
    public function a_type_inside_the_name_is_enough_for_a_category_unless_it_says_what_the_thing_is_for(): void
    {
        $this->product('Потужна акумуляторна дриль Bosch X1');
        $this->product('Кейс для дриль Bosch X2');
        $this->product('Кейс "Дриль" Bosch X3');

        $state = $this->review()->read($this->workspace);

        $this->assertSame(['Потужна акумуляторна дриль Bosch X1'], array_column(array_merge(...array_column($state['proposals'], 'products')), 'name'));
        $this->assertCount(2, $state['questions']['brand-'.$this->bosch->id]['products']);
    }

    #[Test]
    public function proposals_are_accepted_on_the_screen_and_taken_back(): void
    {
        $wrong = $this->product('Пилка Bosch X3', $this->drills);
        $kept = $this->product('Пилка Bosch X4', $this->drills);

        $page = Livewire::actingAs($this->actor)->test(ManageCategories::class)->assertSee('Дрилі → Пилки')
            ->call('keep', $kept->id)
            ->callAction('acceptAll');
        $this->assertSame([$this->saws->id, $this->drills->id], [$wrong->refresh()->category_id, $kept->refresh()->category_id]);
        $this->assertTrue($kept->category_confirmed);
        $this->assertSame(2, $this->review()->read($this->workspace)['right']);

        $page->set('tab', 'changes')->assertSee('Пилка Bosch X3')->call('undo', $wrong->id);
        $this->assertSame($this->drills->id, $wrong->refresh()->category_id);
        $this->assertSame([], $this->review()->changes($this->workspace));
    }

    #[Test]
    public function one_answer_about_a_type_holds_for_new_products_and_keeps_an_unfinished_draft(): void
    {
        $tools = $this->category('Вимірювання');
        $products = [$this->product('Рівень Bosch X5', $this->drills), $this->product('Рівень Bosch X6')];
        $versions = ProcessVersions::of(NameSettings::class);
        $versions->saveDraft($this->manager, $this->workspace, [...$versions->settings($this->workspace), 'max_length' => 77]);

        Livewire::actingAs($this->actor)->test(ManageCategories::class, ['tab' => 'questions'])->set('tab', 'questions')->assertSee('рівень')
            ->set('answers.type-level', (string) $tools->id)->call('answer', 'type-level');

        foreach ($products as $product) {
            $this->assertSame($tools->id, $product->refresh()->category_id);
        }
        $this->product('Рівень Makita Z1');
        $this->assertSame($tools->id, array_values($this->review()->read($this->workspace)['proposals'])[0]['to']);
        $this->assertSame(150, $versions->settings($this->workspace)['max_length']);
        $draft = $versions->find($this->workspace, AiProcessVersionStatus::Draft);
        $this->assertSame(77, $draft->settings['max_length']);
        $this->assertSame($tools->id, collect($draft->settings['types'])->firstWhere('id', 'level')['category']);
        $this->assertSame(1, AiProcessVersion::ownedBy($this->workspace, 'name')->where('status', AiProcessVersionStatus::Active)->count());
    }

    #[Test]
    public function the_answer_about_a_brand_is_used_only_when_the_name_states_no_type(): void
    {
        $byName = $this->product('Bosch X7');
        $byCard = $this->product('Luna 12', brand: $this->bosch);
        $this->product('Пилка Bosch X8', $this->saws);
        $this->product('Рівень Bosch X9');

        $this->review()->answerBrand($this->actor, $this->workspace, $this->bosch->id, $this->drills->id);
        $this->assertCount(2, $this->acceptAll()['changed']);

        $this->assertSame([$this->drills->id, $this->drills->id], [$byName->refresh()->category_id, $byCard->refresh()->category_id]);
        $state = $this->review()->read($this->workspace);
        $this->assertSame(3, $state['right']);
        // A type without a category is still a question: the brand does not hide it.
        $this->assertSame(['type-level'], array_keys($state['questions']));
    }

    #[Test]
    public function a_person_answers_for_one_product_and_the_brand_card_shows_the_answer(): void
    {
        $one = $this->product('Luna 12');
        Livewire::actingAs($this->actor)->test(ManageCategories::class)->set('tab', 'questions')
            ->call('answer', 'product-'.$one->id)
            ->set('answers.product-'.$one->id, (string) $this->saws->id)->call('answer', 'product-'.$one->id);
        $this->assertSame([$this->saws->id, true], [$one->refresh()->category_id, $one->category_confirmed]);

        Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->bosch->id])
            ->fillForm(['category_id' => $this->saws->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($this->saws->id, (int) $this->bosch->refresh()->category_id);
    }

    #[Test]
    public function another_company_an_inactive_category_and_a_person_without_the_right_change_nothing(): void
    {
        $other = $this->otherWorkspace();
        $foreign = Product::withoutWorkspaceScope()->create(['workspace_id' => $other->id, 'sku' => 'F1', 'name' => 'Пилка Bosch', 'is_active' => true]);
        $foreignCategory = Category::withoutWorkspaceScope()->create(['workspace_id' => $other->id, 'name' => 'Чужа', 'is_active' => true]);
        $product = $this->product('Пилка Bosch X3', $this->drills);
        $this->assertSame([$product->id], $this->acceptAll()['changed']);
        $this->assertNull(Product::withoutWorkspaceScope()->find($foreign->id)->category_id);

        foreach ([$foreignCategory->id, $this->category('Закрита', active: false)->id] as $category) {
            $this->assertThrows(fn () => $this->review()->choose($this->actor, $this->workspace, $product->id, $category, $product->refresh()->category_version), ValidationException::class);
            $this->assertThrows(fn () => $this->review()->answerBrand($this->actor, $this->workspace, $this->bosch->id, $category), ValidationException::class);
        }
        $this->saws->update(['is_active' => false]);
        $this->product('Пилка Bosch X4');
        $this->assertSame([], $this->review()->read($this->workspace)['proposals']);

        $this->assertThrows(fn () => $this->review()->undo($this->manager, $this->workspace, [$product->id => 2]), AuthorizationException::class);
        $this->actingAs($this->manager);
        $this->assertFalse(ManageCategories::canAccess());
    }

    #[Test]
    public function a_second_choice_of_a_person_is_confirmed_too_and_the_first_stays_in_the_history(): void
    {
        $product = $this->product('Пилка Bosch X3', $this->drills);
        $this->review()->choose($this->actor, $this->workspace, $product->id, $this->drills->id, 1);
        $this->review()->choose($this->actor, $this->workspace, $product->id, $this->saws->id, 2);

        $this->assertSame([$this->saws->id, true], [$product->refresh()->category_id, $product->category_confirmed]);
        $this->assertSame([
            [1, 'set', $this->drills->id, 'unknown', 'unverified'],
            [2, 'set', $this->drills->id, 'person', 'verified'],
            [3, 'set', $this->saws->id, 'person', 'verified'],
        ], $this->history($product));
    }

    #[Test]
    public function an_old_undo_does_not_touch_a_newer_word_of_a_person(): void
    {
        $product = $this->product('Пилка Bosch X3', $this->drills);
        $page = Livewire::actingAs($this->actor)->test(ManageCategories::class)->call('acceptOne', $product->id)->set('tab', 'changes');
        $this->assertSame([2, 'set', $this->saws->id, 'rule', 'verified'], $this->history($product)[1]);

        $this->review()->choose($this->actor, $this->workspace, $product->id, $this->saws->id, 2);
        $page->call('undo', $product->id);

        $this->assertSame([$this->saws->id, true], [$product->refresh()->category_id, $product->category_confirmed]);
        $this->assertSame([], $this->review()->changes($this->workspace));
    }

    #[Test]
    public function a_category_switched_off_after_the_look_is_neither_confirmed_nor_chosen(): void
    {
        $child = $this->category('Дротові');
        $child->update(['parent_id' => $this->drills->id]);
        $kept = $this->product('Пилка Bosch X3', $child);
        $proposed = $this->product('Пилка Bosch X4');
        $quiet = $this->product('Дриль Bosch X5', $this->drills);
        $page = Livewire::actingAs($this->actor)->test(ManageCategories::class);

        // Once the category above it, once the category itself.
        $this->drills->update(['is_active' => false]);
        $this->saws->update(['is_active' => false]);
        $page->call('keep', $kept->id)->assertNotified(__('categories_page.unknown_category'))->call('acceptOne', $proposed->id);
        $page->call('confirmGroup', $this->drills->id);

        $this->assertSame([false, null, false], [$kept->refresh()->category_confirmed, $proposed->refresh()->category_id, $quiet->refresh()->category_confirmed]);
    }

    #[Test]
    public function only_what_was_on_the_screen_is_accepted(): void
    {
        [$moved, $seen] = [$this->product('Пилка Bosch X3', $this->drills), $this->product('Пилка Bosch X4', $this->drills)];
        $other = $this->category('Інша');
        $key = $this->drills->id.'-'.$this->saws->id;
        $page = Livewire::actingAs($this->actor)->test(ManageCategories::class)->assertSee('Дрилі → Пилки');

        $new = $this->product('Пилка Bosch X7', $this->drills);
        $moved->decideCategory(CategoryDecision::unknown())->update(['category_id' => $other->id]);
        $moved->update(['category_id' => $this->drills->id]);
        $page->call('acceptGroup', $key);
        $this->assertSame([$this->drills->id, $this->saws->id, $this->drills->id], [$moved->refresh()->category_id, $seen->refresh()->category_id, $new->refresh()->category_id]);

        // The page now shows both. The rule changes its mind before the button is pressed, also while the question is open.
        $page->mountAction('acceptAll');
        $this->review()->answerType($this->actor, $this->workspace, 'saw', $other->id);
        $page->callMountedAction();
        $this->assertSame([$this->drills->id, $this->drills->id], [$moved->refresh()->category_id, $new->refresh()->category_id]);
    }

    #[Test]
    public function products_of_a_category_are_confirmed_together_and_the_source_of_the_category_is_kept(): void
    {
        [$one, $two, $out] = [$this->product('Дриль Bosch X1', $this->drills), $this->product('Дриль Bosch X2', $this->drills), $this->product('Дриль Bosch X3', $this->drills)];
        $one->decideCategory(CategoryDecision::fromSource('import'))->save();
        $two->decideCategory(CategoryDecision::seed())->save();

        Livewire::actingAs($this->actor)->test(ManageCategories::class)->set('tab', 'confirm')->assertSee('Дриль Bosch X1')
            ->set('excluded.'.$out->id, true)->call('confirmGroup', $this->drills->id)->assertNotified(__('categories_page.confirmed', ['count' => 2]));

        $this->assertSame([true, true, false], [$one->refresh()->category_confirmed, $two->refresh()->category_confirmed, $out->refresh()->category_confirmed]);
        // Demonstration data cannot be confirmed: what a person says about it is their own choice.
        $this->assertSame([['source', 'verified'], ['person', 'verified']], [array_slice($this->history($one)[2], 3), array_slice($this->history($two)[2], 3)]);
        $this->assertCount(1, ProductCategoryVersion::query()->where('state', 'verified')->distinct()->pluck('decision_id'));

        $this->assertTrue($this->review()->revoke($this->actor, $this->workspace, $one->id, 3));
        $this->assertFalse($one->refresh()->category_confirmed);
        $this->assertSame([4, 'set', $this->drills->id, 'source', 'revoked'], $this->history($one)[3]);
    }
}
