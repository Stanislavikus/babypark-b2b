<?php

namespace Tests\Feature\Classification;

use App\Models\Category;
use App\Models\CategoryNodeVersion;
use App\Models\Product;
use App\Models\ProductCategoryVersion;
use App\Models\User;
use App\Services\Catalog\CategoryBulkAssignmentService;
use App\Services\Catalog\CategoryDeleteImpactService;
use App\Services\Catalog\CategoryTreeMutationService;
use App\Services\Catalog\Classification\CatalogueHistory;
use App\Services\Catalog\Classification\CategoryDecision;
use App\Services\Catalog\Classification\CategoryRules;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Ai\AiTestCase;

/** A tool shop on purpose: nothing here may depend on the trade of the first client. */
final class CategoryHistoryTest extends AiTestCase
{
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($this->actor);
    }

    private function tree(): CategoryTreeMutationService
    {
        return app(CategoryTreeMutationService::class);
    }

    private function treeVersion(): int
    {
        return app(CatalogueHistory::class)->catalogue((string) $this->workspace->id)->tree_version;
    }

    private function product(?Category $category): Product
    {
        $product = new Product(['workspace_id' => $this->workspace->id, 'sku' => Str::random(8), 'name' => 'Дриль', 'category_id' => $category?->id, 'is_active' => true]);
        $product->decideCategory(CategoryDecision::fromSource('import'))->save();

        return $product;
    }

    private function archive(Category $category, ?Category $to): void
    {
        $this->tree()->deleteSingle($this->actor, $this->workspace, $category, $to?->id, app(CategoryDeleteImpactService::class)->impact($this->workspace, $category));
    }

    #[Test]
    public function one_action_is_one_version_of_the_tree_and_the_order_is_none(): void
    {
        $tools = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Інструменти']);
        $drills = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Дрилі', 'parent_id' => $tools->id]);
        $saws = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Пилки', 'parent_id' => $tools->id]);
        $this->assertSame(3, $this->treeVersion());

        $node = static fn (Category $category, int $order, array $children = []): array => ['id' => $category->id, 'children' => $children,
            'original_parent_id' => $category->fresh()->parent_id, 'original_sort_order' => $category->fresh()->sort_order];
        $this->tree()->saveTree($this->actor, $this->workspace, [$node($tools, 0, [$node($saws, 0), $node($drills, 1)])]);
        $this->assertSame(3, $this->treeVersion());

        $this->tree()->saveTree($this->actor, $this->workspace, [$node($tools, 0), $node($saws, 1), $node($drills, 2)]);
        $this->assertSame(4, $this->treeVersion());

        $this->tree()->update($this->actor, $this->workspace, $drills, ['name' => 'Дрилі та шурупокрути']);
        $history = app(CatalogueHistory::class);
        $this->assertSame(['Дрилі', $tools->public_id], [$history->treeAt((string) $this->workspace->id, 3)[$drills->id]->name, $history->treeAt((string) $this->workspace->id, 3)[$drills->id]->parent_public_id]);
        $this->assertSame(['Дрилі та шурупокрути', null], [$history->treeAt((string) $this->workspace->id, 5)[$drills->id]->name, $history->treeAt((string) $this->workspace->id, 5)[$drills->id]->parent_public_id]);
        $this->assertSame($this->actor->id, CategoryNodeVersion::query()->where('tree_version', 5)->sole()->actor_id);
    }

    #[Test]
    public function a_deleted_category_goes_to_the_archive_with_its_id_and_its_products_keep_their_history(): void
    {
        $drills = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Дрилі']);
        $saws = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Пилки']);
        [$moved, $left] = [$this->product($drills), $this->product($saws)];

        $this->archive($drills, $saws);
        $this->archive($saws, null);

        $namesake = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Дрилі']);
        $this->assertNotSame($drills->public_id, $namesake->public_id);
        $tree = app(CatalogueHistory::class)->treeAt((string) $this->workspace->id, $this->treeVersion());
        $this->assertSame([$drills->public_id => false, $saws->public_id => false, $namesake->public_id => true], $tree->pluck('is_active', 'public_id')->all());

        $facts = ProductCategoryVersion::query()->whereIn('product_id', [$moved->id, $left->id])->orderBy('id')->get()
            ->map(static fn (ProductCategoryVersion $version): array => [$version->product_id, $version->version, $version->operation, $version->category_id, $version->source->value, $version->state->value])->all();
        $this->assertSame([
            [$moved->id, 1, 'set', $drills->id, 'source', 'unverified'],
            [$left->id, 1, 'set', $saws->id, 'source', 'unverified'],
            [$moved->id, 2, 'set', $saws->id, 'person', 'unverified'],
            [$moved->id, 3, 'unassign', null, 'person', 'not_applicable'],
            [$left->id, 2, 'unassign', null, 'person', 'not_applicable'],
        ], $facts);
        $this->assertSame($drills->public_id, ProductCategoryVersion::query()->where('product_id', $moved->id)->where('version', 1)->sole()->category_public_id);
    }

    #[Test]
    public function every_way_of_saving_writes_a_version_and_a_failure_takes_both_back(): void
    {
        $drills = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Дрилі']);
        $saws = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Пилки']);
        $product = $this->product(null);
        $this->assertSame(0, $product->refresh()->category_version);

        $product->forceFill(['category_id' => $drills->id])->saveQuietly();
        app(CategoryBulkAssignmentService::class)->apply((string) $this->workspace->id, [$product->id], $saws->id, false, $this->actor);
        $product->refresh()->update(['category_id' => null]);

        $this->assertSame([['set', 'unknown', 'unverified'], ['set', 'person', 'verified'], ['lost', 'unknown', 'unverified']], ProductCategoryVersion::query()->where('product_id', $product->id)->orderBy('version')->get()
            ->map(static fn (ProductCategoryVersion $version): array => [$version->operation, $version->source->value, $version->state->value])->all());

        try {
            DB::transaction(function () use ($product, $drills): void {
                $product->decideCategory(CategoryDecision::byPerson($this->actor, 'card'))->update(['category_id' => $drills->id]);
                throw new LogicException('later step');
            });
        } catch (LogicException) {
        }
        $this->assertSame([null, 3, 3], [$product->refresh()->category_id, $product->category_version, ProductCategoryVersion::query()->where('product_id', $product->id)->count()]);
        $this->assertThrows(static fn () => ProductCategoryVersion::query()->latest('id')->first()->update(['cause' => 'x']), LogicException::class);
    }

    #[Test]
    public function a_person_is_known_outside_only_by_an_opaque_reference(): void
    {
        $product = $this->product($this->tree()->create($this->actor, $this->workspace, ['name' => 'Дрилі']));
        $product->decideCategory(CategoryDecision::byPerson($this->actor, 'card'))->save();

        $version = ProductCategoryVersion::query()->latest('id')->first();
        $this->assertTrue(Str::isUuid($version->actor_ref));
        $this->assertSame($this->actor->id, $version->decided_by);
    }

    #[Test]
    public function a_rule_keeps_its_id_and_gets_a_version_only_when_its_ground_changes(): void
    {
        $rules = app(CategoryRules::class);
        $read = fn (array $basis): array => array_values((array) $rules->current((string) $this->workspace->id, 'type:saw', $basis));
        [$first, $same, $second, $back] = [$read(['category' => 1]), $read(['category' => 1]), $read(['category' => 2]), $read(['category' => 1])];

        $this->assertSame($first, $same);
        $this->assertSame([1, 2, 3], [$first[1], $second[1], $back[1]]);
        $this->assertCount(1, array_unique([$first[0], $second[0], $back[0]]));
    }

    #[Test]
    public function the_category_of_a_product_is_written_only_through_the_model(): void
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = (string) file_get_contents($file->getPathname());
            // A query builder writes past the history: Product::…->update(['category_id' …]) or DB::table('products')->…->update([… category_id …]).
            if (preg_match('/(?:Product::(?:query|withoutWorkspaceScope)\(\)|table\(\'products\'\))(?:(?!;).)*->(?:update|upsert|insert)\(\[?[^;]*category_(?:id|confirmed|version)/s', $code)) {
                $found[] = $file->getFilename();
            }
        }
        $this->assertSame([], $found);
    }
}
