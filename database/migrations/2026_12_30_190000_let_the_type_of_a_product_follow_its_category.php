<?php

use App\Services\ProductStructure\ProductTypeByCategory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', static function (Blueprint $table): void {
            // "category": set by the platform and follows the category; "manual": chosen by a person and never changed.
            $table->string('product_type_source', 16)->nullable()->after('product_type_id');
            // A person has said that this category is right although the name of the product does not confirm it.
            $table->boolean('category_confirmed')->default(false)->after('category_id');
        });

        Schema::table('brands', static function (Blueprint $table): void {
            // Where products of this brand go when their name states no type of goods.
            $table->foreignId('category_id')->nullable()->after('is_active')->constrained('categories')->nullOnDelete();
        });

        Schema::table('adobe_product_attribute_sets', static function (Blueprint $table): void {
            // The type made from this set: a new name of the set in the store must not make a second type.
            $table->foreignUuid('product_type_id')->nullable()->after('name')->constrained('product_types')->nullOnDelete();
        });

        foreach (DB::table('adobe_product_attribute_sets')->whereNull('missing_since')->get(['id', 'workspace_id', 'name', 'provider_attribute_set_id']) as $set) {
            $type = DB::table('product_types')->where('workspace_id', $set->workspace_id)
                ->where('code', ProductTypeByCategory::codeForSet((string) $set->name, (string) $set->provider_attribute_set_id))->value('id');
            if ($type !== null) {
                DB::table('adobe_product_attribute_sets')->where('id', $set->id)->update(['product_type_id' => $type]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('brands', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('category_id');
        });
        Schema::table('adobe_product_attribute_sets', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('product_type_id');
        });
        Schema::table('products', static function (Blueprint $table): void {
            $table->dropColumn(['product_type_source', 'category_confirmed']);
        });
    }
};
