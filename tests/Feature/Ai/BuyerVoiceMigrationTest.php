<?php

namespace Tests\Feature\Ai;

use App\Enums\BuyerVoiceSearch;
use App\Enums\BuyerVoiceState;
use App\Enums\BuyerVoiceStatus;
use App\Enums\FieldObjectType;
use App\Models\Brand;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceInsight;
use App\Models\BuyerVoiceLookup;
use App\Models\BuyerVoiceQuestions;
use App\Models\BuyerVoiceRecord;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceAnalyst;
use App\Services\Ai\BuyerVoice\BuyerVoiceCollector;
use App\Services\Ai\BuyerVoice\BuyerVoicePlan;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
use App\Services\Ai\BuyerVoice\BuyerVoiceReport;
use App\Services\Ai\BuyerVoice\ReviewSettings;
use App\Services\Ai\BuyerVoice\SavedReviews;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Support\Workspace\WorkspaceContext;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @param  list<string>  $names  cards with the short model «Air-Z»
     * @param  list<string>  $titles  what the reviews were bought by
     * @param  int|null  $owner  place of the card the reviews belong to, null when nobody knows
     */
    #[Test]
    #[DataProvider('savedReviews')]
    public function paid_reviews_go_only_to_the_model_their_title_proves(array $names, array $titles, ?int $owner): void
    {
        foreach ([$names, array_reverse($names, true)] as $order) {
            Artisan::call('migrate:fresh');
            app(WorkspaceContext::class)->reset();
            $this->seed(FieldDefinitionSeeder::class);
            $workspace = Workspace::query()->where('is_default', true)->sole();
            $of = static fn (string $model) => $model::withoutWorkspaceScope()->where('workspace_id', $workspace->id);
            $products = [];
            foreach ($order as $place => $name) {
                $products[$place] = $this->askedBefore($workspace, $name);
            }
            foreach ($titles as $place => $title) {
                $lookup = BuyerVoiceLookup::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'model_key' => 'anex|air z', 'brand' => 'Anex', 'model' => 'Air-Z', 'country' => ['UA', 'PL', 'DE'][$place],
                    'search_by' => BuyerVoiceSearch::Name, 'state' => BuyerVoiceState::Done, 'found_id' => 'g-'.crc32($title), 'found_title' => $title]);
                BuyerVoiceRecord::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'buyer_voice_lookup_id' => $lookup->id, 'text' => 'Відгук '.$place, 'fingerprint' => hash('sha256', $title)]);
            }
            BuyerVoiceInsight::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'model_key' => 'anex|air z', 'themes' => [], 'version' => BuyerVoiceAnalyst::VERSION, 'reviews' => 9]);
            BuyerVoiceDecision::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'process' => ReviewSettings::PROCESS, 'model_key' => 'anex|air z', 'subject' => 'statement', 'is_shown' => false]);

            $migration = require database_path('migrations/2026_12_29_210000_tell_models_of_reviews_apart.php');
            $state = [];
            foreach ([1, 2] as $run) {
                $migration->up();
                $state[] = array_map(static fn (string $model): array => $of($model)->orderBy('id')->get()->makeHidden('updated_at')->toArray(), [BuyerVoiceLookup::class, BuyerVoiceInsight::class, BuyerVoiceDecision::class, BuyerVoiceQuestions::class]);
            }
            $this->assertSame($state[0], $state[1], 'The second run changes nothing.');

            $collector = app(BuyerVoiceCollector::class);
            $keys = $collector->models($workspace, PHP_INT_MAX, array_values($products))['products'];
            foreach ($products as $place => $id) {
                $row = $of(BuyerVoiceQuestions::class)->where('product_id', $id)->sole();
                $isOwner = $owner !== null && $keys[$id] === $keys[$products[$owner]];
                $this->assertSame($keys[$id], $row->model_key);
                $this->assertSame($isOwner ? count($titles) : 0, $collector->lookups($workspace, [$row->model_key => true])->count(), $names[$place]);
                $this->assertSame($isOwner, $collector->reviews($workspace, $row->model_key)->isNotEmpty());
                foreach ([BuyerVoiceInsight::class, BuyerVoiceDecision::class] as $model) {
                    $this->assertSame($isOwner ? 1 : 0, $of($model)->where('model_key', $row->model_key)->count());
                }
                $this->assertSame($isOwner, $row->items !== null);
                $this->assertSame('Моє питання?', $row->edits['own'][0]['question']['uk'], 'What a person has written stays with the card.');
                $this->assertSame($isOwner ? 'similar-or-ready' : 'not_found', BuyerVoiceReport::of($workspace, $id)->emptyReason() ?? 'similar-or-ready');
                $this->assertSame($isOwner ? 1 : 0, BuyerVoicePlan::of($workspace, [$id])->collected);
            }
            $this->assertCount($owner === null ? 0 : 1, app(BuyerVoiceReader::class)->summaries($workspace, ReviewSettings::inForce($workspace)), 'Nothing set aside is offered.');
            $this->assertSame([count($titles), 1, 1], [$of(BuyerVoiceRecord::class)->count(), $of(BuyerVoiceInsight::class)->count(), $of(BuyerVoiceDecision::class)->count()], 'Nothing paid for is lost.');

            if ($owner === null) {
                $id = $products[0];
                $saved = app(SavedReviews::class);
                $this->assertNull($saved->settle($workspace, onlyAside: true)[0]['owner']);
                $this->assertFalse($saved->confirm($workspace, 'anex|air z', $id));
                $this->assertTrue($saved->confirm($workspace, '?anex|air z', $id));
                $row = $of(BuyerVoiceQuestions::class)->where('product_id', $id)->sole();
                $this->assertSame([count($titles), 1], [$collector->lookups($workspace, [$row->model_key => true])->count(), $of(BuyerVoiceInsight::class)->where('model_key', $row->model_key)->count()]);
                $this->assertSame(['Питання з відгуків?', 'old', false], [$row->items[0]['question']['uk'], $row->facts_hash, isset($row->edits['aside'])]);
                $this->assertFalse($saved->confirm($workspace, '?anex|air z', $id), 'Once.');
                $saved->settle($workspace);
                $this->assertCount(count($titles), $collector->lookups($workspace, [$row->model_key => true]), 'What a person has said is not taken back by a rule.');
            }
        }
    }

    /** @return iterable<string, array{list<string>, list<string>, ?int}> */
    public static function savedReviews(): iterable
    {
        yield 'bought for the longer one' => [['Anex Air-Z', 'Anex Air-Z Plus'], ['Anex Air-Z Plus'], 1];
        yield 'bought for the shorter one' => [['Anex Air-Z', 'Anex Air-Z Plus'], ['Anex Air-Z'], 0];
        yield 'bought for neither' => [['Anex Air-Z', 'Anex Air-Z Plus'], ['Anex Air-Z Adventure'], null];
        yield 'bought for both' => [['Anex Air-Z', 'Anex Air-Z Plus'], ['Anex Air-Z', 'Anex Air-Z Plus'], null];
        yield 'one card, reviews of the shorter one' => [['Anex Air-Z Plus'], ['Anex Air-Z'], null];
        yield 'one card, reviews of the longer one' => [['Anex Air-Z'], ['Anex Air-Z Plus'], null];
        yield 'one card and its own title' => [['Anex Air-Z Plus'], ['Anex Air-Z Plus'], 0];
        yield 'two colours that the data of the cards does not name' => [['Anex Air-Z Black', 'Anex Air-Z White'], ['Anex Air-Z'], null];
        yield 'goods of two kinds' => [['Коляска Anex Air-Z', 'Люлька Anex Air-Z'], ['Anex Air-Z'], null];
        yield 'goods of two kinds and a title that says which' => [['Коляска Anex Air-Z', 'Люлька Anex Air-Z'], ['Люлька Anex Air-Z'], 1];
        yield 'three versions' => [['Anex Air-Z', 'Anex Air-Z Plus', 'Anex Air-Z Pro Max'], ['Anex Air-Z Pro Max'], 2];
    }

    private function askedBefore(Workspace $workspace, string $name): int
    {
        $brand = Brand::withoutWorkspaceScope()->firstOrCreate(['workspace_id' => $workspace->id, 'name' => 'Anex']);
        $product = Product::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'brand_id' => $brand->id, 'name' => $name]);
        $binding = FieldBinding::query()->where('object_type', FieldObjectType::Product)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', 'model'))->sole();
        app(GovernedDynamicFieldValueWriter::class)->set($workspace->id, FieldObjectType::Product, $product->id, $binding->id, 'Air-Z');
        BuyerVoiceQuestions::withoutWorkspaceScope()->create(['workspace_id' => $workspace->id, 'product_id' => $product->id, 'model_key' => 'anex|air z', 'facts_hash' => 'old',
            'items' => [['id' => 'question:1', 'question' => ['uk' => 'Питання з відгуків?'], 'codes' => [], 'is_measure' => false, 'missing' => 'Вага', 'source' => 'fact', 'statements' => [], 'names' => [], 'is_safety' => false, 'topic' => null]],
            'edits' => ['own' => [['key' => 'own-1', 'question' => ['uk' => 'Моє питання?'], 'answer' => ['uk' => 'Так.']]]]]);

        return $product->id;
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
