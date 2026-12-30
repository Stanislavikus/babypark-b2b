<?php

use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Puts the summary of reviews and the questions with answers into the directory of fields, so a channel can be mapped to them.
 * A new platform gets them from `FieldDefinitionSeeder`; one that was installed before gets the same rows here. Maps nothing.
 */
return new class extends Migration
{
    private const FIELDS = [
        'buyer_summary' => [330, ['en' => 'What Buyers Say', 'uk' => 'Що кажуть покупці', 'ru' => 'Что говорят покупатели']],
        'faq' => [340, ['en' => 'Questions And Answers', 'uk' => 'Питання та відповіді', 'ru' => 'Вопросы и ответы']],
    ];

    public function up(): void
    {
        $system = DB::table('field_definitions')->whereNull('workspace_id')->where('scope', 'system');
        // The neighbour in the card tells whether the directory was filled.
        $isFilled = DB::table('field_bindings')->where('object_type', 'product')
            ->whereIn('field_definition_id', (clone $system)->where('code', 'description')->select('id'))->exists();
        if (! $isFilled) {
            return;
        }
        foreach (self::FIELDS as $code => [$order, $labels]) {
            if ((clone $system)->where('code', $code)->exists()) {
                continue;
            }
            $id = (string) Str::uuid();
            DB::table('field_definitions')->insert([
                'id' => $id, 'workspace_id' => null, 'code' => $code, 'data_type' => 'long_text', 'scope' => 'system',
                'localized_labels' => json_encode($labels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'is_localizable' => false, 'is_multi_value' => false, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Through the model, because saving a field also gives it a place in the basic product type of every shop.
            FieldBinding::withoutWorkspaceScope()->create([
                'workspace_id' => null, 'field_definition_id' => $id, 'object_type' => FieldObjectType::Product,
                'storage_type' => AttributeStorageType::Column, 'storage_path' => 'products.'.$code, 'field_group' => 'descriptions',
                'is_required' => false, 'is_filterable' => false, 'is_sortable' => false,
                'visibility_settings' => ['admin' => true, 'b2b' => false, 'channels' => []],
                'sort_order' => $order, 'status' => AttributeStatus::Active,
            ]);
        }
    }

    /** The rows stay: a channel may be mapped to them already, and the seeder creates the same ones. */
    public function down(): void {}
};
