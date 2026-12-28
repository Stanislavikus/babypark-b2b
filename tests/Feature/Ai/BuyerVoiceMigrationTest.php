<?php

namespace Tests\Feature\Ai;

use App\Enums\BuyerVoiceStatus;
use App\Models\Product;
use App\Models\Workspace;
use App\Services\Ai\BuyerVoice\BuyerVoiceReader;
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
}
