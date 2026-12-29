<?php

namespace Tests\Feature\Ai;

use App\Enums\BuyerVoiceStatus;
use App\Models\Brand;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceQuestions;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Questions that were paid for before the rules of a shop existed. */
final class BuyerVoiceMigrationTest extends TestCase
{
    protected function tearDown(): void
    {
        // A change of tables ends the transaction in MySQL, so the rows would stay for the next test.
        Artisan::call('migrate:fresh');

        parent::tearDown();
    }

    #[Test]
    public function collected_questions_stay_and_only_their_answers_are_made_again(): void
    {
        Artisan::call('migrate:fresh');
        $migration = require database_path('migrations/2026_12_28_140000_add_rules_and_decisions_to_buyer_voice.php');
        $migration->down();
        $workspace = Workspace::query()->where('is_default', true)->sole();
        $product = Product::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'name' => 'Кавоварка']);
        DB::table('buyer_voice_questions')->insert([
            'id' => (string) Str::uuid(), 'workspace_id' => $workspace->id, 'product_id' => $product->id, 'model_key' => 'x|1', 'facts_hash' => 'old', 'created_at' => now(), 'updated_at' => now(),
            'items' => json_encode([
                ['question' => ['uk' => 'Скільки важить?'], 'answer' => ['uk' => 'Вага: 5.'], 'facts' => ['Вага'], 'missing' => '', 'is_safety' => false],
                ['question' => ['uk' => 'Чи гріється?'], 'answer' => [], 'facts' => [], 'missing' => 'Температура корпусу', 'is_safety' => true],
            ]),
        ]);

        $migration->up();

        $this->assertNull(DB::table('buyer_voice_questions')->value('facts_hash'), 'The next start asks for the answers.');
        $items = app(BuyerVoiceReader::class)->question($workspace, $product->id)->items;
        $this->assertSame(['Скільки важить?', 'Чи гріється?'], array_map(static fn (array $item): string => $item['question']['uk'], $items));
        $this->assertSame(['Вага', 'Температура корпусу'], array_column($items, 'missing'));
        $this->assertSame([BuyerVoiceStatus::Missing, BuyerVoiceStatus::Missing], array_column($items, 'status'));
        $this->assertCount(2, array_unique(array_column($items, 'key')));
    }

    #[Test]
    public function paid_reviews_stay_with_their_product_and_are_not_shared_by_different_goods(): void
    {
        Artisan::call('migrate:fresh');
        $workspace = Workspace::query()->where('is_default', true)->sole();
        $brand = Brand::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'name' => 'Makita']);
        $ask = static function (string $name, string $key) use ($workspace, $brand): int {
            $product = Product::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'brand_id' => $brand->id, 'name' => $name]);
            BuyerVoiceQuestions::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'product_id' => $product->id, 'model_key' => $key]);

            return $product->id;
        };
        $key = static fn (int $product): ?string => BuyerVoiceQuestions::withoutWorkspaceScope()->where('product_id', $product)->value('model_key');
        $alone = $ask('Дриль Makita DHP 486', 'makita|dhp 486');
        $drill = $ask('Дриль Makita HR 2470', 'makita|hr 2470');
        $cover = $ask('Чохол Makita HR 2470', 'makita|hr 2470');
        $plain = $ask('Makita DGA 504', 'makita|dga 504');
        foreach (['makita|dhp 486', 'makita|hr 2470', 'makita|dga 504'] as $model) {
            BuyerVoiceInsight::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'model_key' => $model, 'themes' => []]);
        }

        $migration = require database_path('migrations/2026_12_29_210000_tell_models_of_reviews_apart.php');
        $migration->up();
        $migration->up();

        $analysed = static fn (int $product): bool => BuyerVoiceInsight::withoutWorkspaceScope()->where('model_key', $key($product))->exists();
        $this->assertSame([true, true, false, false], [$analysed($alone), $analysed($plain), $analysed($drill), $analysed($cover)]);
        $this->assertNotSame($key($drill), $key($cover));
        $this->assertSame('makita|dga 504', $key($plain));
    }

    #[Test]
    public function an_installed_platform_gets_the_same_fields_as_a_new_one(): void
    {
        $migration = require database_path('migrations/2026_12_29_190000_register_buyer_texts_as_fields.php');
        Artisan::call('migrate:fresh');
        $this->assertSame(0, DB::table('field_definitions')->whereIn('code', ['buyer_summary', 'faq'])->count(), 'An empty directory is left to the seeder.');
        $this->seed(FieldDefinitionSeeder::class);
        $ids = DB::table('field_definitions')->whereIn('code', ['buyer_summary', 'faq'])->pluck('id');
        $places = static fn () => DB::table('product_type_field_placements')->whereIn('field_binding_id', DB::table('field_bindings')->whereIn('storage_path', ['products.buyer_summary', 'products.faq'])->select('id'));
        $before = $places()->count();
        $this->assertGreaterThan(0, $before);
        $places()->delete();
        DB::table('field_bindings')->whereIn('field_definition_id', $ids)->delete();
        DB::table('field_definitions')->whereIn('id', $ids)->delete();

        $migration->up();
        $migration->up();
        $this->assertSame(['products.buyer_summary', 'products.faq'], DB::table('field_bindings')->join('field_definitions', 'field_definitions.id', '=', 'field_bindings.field_definition_id')
            ->whereIn('code', ['buyer_summary', 'faq'])->orderBy('code')->pluck('storage_path')->all());
        $this->assertSame($before, $places()->count());
        $this->assertSame(0, DB::table('field_mappings')->count(), 'A channel gets nothing until a person maps the field.');

        $this->seed(FieldDefinitionSeeder::class);
        $this->assertSame(2, DB::table('field_definitions')->whereIn('code', ['buyer_summary', 'faq'])->count(), 'The seeder finds its own rows and no difference.');
    }
}
