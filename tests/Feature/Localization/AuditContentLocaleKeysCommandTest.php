<?php

namespace Tests\Feature\Localization;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\AttributeStatus;
use App\Enums\AttributeStorageType;
use App\Enums\FieldObjectType;
use App\Models\FieldBinding;
use App\Models\FieldDefinition;
use App\Models\Product;
use App\Models\ProductFieldValue;
use App\Models\ProductVariant;
use App\Models\VariantFieldValue;
use App\Models\Workspace;
use Database\Seeders\WorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesLocalizedProductFixtures;
use Tests\TestCase;

class AuditContentLocaleKeysCommandTest extends TestCase
{
    use CreatesLocalizedProductFixtures;
    use RefreshDatabase;

    private Workspace $workspace;

    private FieldBinding $productBinding;

    private FieldBinding $variantBinding;

    private FieldBinding $plainBinding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkspaceSeeder::class);
        $this->workspace = Workspace::query()->where('is_default', true)->sole();
        $this->productBinding = $this->binding('audit_copy', FieldObjectType::Product, localizable: true);
        $this->variantBinding = $this->binding('audit_variant_copy', FieldObjectType::ProductVariant, localizable: true);
        $this->plainBinding = $this->binding('audit_plain', FieldObjectType::Product, localizable: false);
    }

    private function binding(string $code, FieldObjectType $objectType, bool $localizable): FieldBinding
    {
        $definition = FieldDefinition::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'code' => $code.'_'.Str::lower(Str::random(5)),
            'data_type' => AttributeDataType::Text,
            'scope' => AttributeScope::WorkspaceCustom,
            'localized_labels' => ['uk' => $code],
            'is_localizable' => $localizable,
            'is_multi_value' => false,
            'status' => AttributeStatus::Active,
        ]);

        return FieldBinding::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'field_definition_id' => $definition->id,
            'object_type' => $objectType,
            'storage_type' => AttributeStorageType::Dynamic,
            'field_group' => 'characteristics',
            'is_required' => false,
            'is_filterable' => false,
            'is_sortable' => false,
            'visibility_settings' => ['admin' => true, 'b2b' => true, 'channels' => []],
            'sort_order' => 100,
            'status' => AttributeStatus::Active,
        ]);
    }

    /** @param array<string, mixed> $map */
    private function productValue(array $map, ?FieldBinding $binding = null): ProductFieldValue
    {
        $product = $this->localizedProduct($this->workspace);

        return ProductFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'field_binding_id' => ($binding ?? $this->productBinding)->id,
            'value_jsonb' => $map,
        ]);
    }

    /** @param array<string, mixed> $map */
    private function variantValue(array $map): VariantFieldValue
    {
        $product = $this->localizedProduct($this->workspace);
        $variant = ProductVariant::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'product_id' => $product->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => 'AUD-'.Str::random(6),
            'is_active' => true,
        ]);

        return VariantFieldValue::withoutWorkspaceScope()->create([
            'workspace_id' => $this->workspace->id,
            'variant_id' => $variant->id,
            'field_binding_id' => $this->variantBinding->id,
            'value_jsonb' => $map,
        ]);
    }

    private function audit(array $options = []): string
    {
        $exit = Artisan::call('content:audit-locale-keys', $options);
        $output = Artisan::output();
        $this->lastExit = $exit;

        return $output;
    }

    private int $lastExit = 0;

    /** @return array<string, mixed> key-sorted: the database decides the key order of a JSON object */
    private function map(ProductFieldValue|VariantFieldValue $row): array
    {
        $map = (array) $row->fresh()->value_jsonb;
        ksort($map, SORT_STRING);

        return $map;
    }

    private function dump(): string
    {
        return json_encode([
            DB::table('product_field_values')->orderBy('id')->get()->toArray(),
            DB::table('variant_field_values')->orderBy('id')->get()->toArray(),
        ]);
    }

    #[Test]
    public function the_report_lists_distinct_keys_with_counts_and_flags_keys_outside_the_supported_list(): void
    {
        $this->productValue(['uk' => 'a', 'ru' => 'b']);
        $this->productValue(['uk' => 'c']);
        $this->productValue(['en' => 'x']);
        $this->productValue(['ua' => 'y', 'uk' => 'z']);
        $this->variantValue(['uk' => 'v', 'uk_UA' => 'w']);
        $this->productValue(['whatever' => 'not localizable'], $this->plainBinding);

        $output = $this->audit();

        $this->assertSame(0, $this->lastExit);
        $this->assertMatchesRegularExpression('/\|\s*en\s*\|\s*1\s*\|\s*0\s*\|\s*1\s*\|\s*yes\s*\|/', $output);
        $this->assertMatchesRegularExpression('/\|\s*ru\s*\|\s*1\s*\|\s*0\s*\|\s*1\s*\|\s*yes\s*\|/', $output);
        $this->assertMatchesRegularExpression('/\|\s*uk\s*\|\s*3\s*\|\s*1\s*\|\s*4\s*\|\s*yes\s*\|/', $output);
        $this->assertMatchesRegularExpression('/\|\s*ua\s*\|\s*1\s*\|\s*0\s*\|\s*1\s*\|\s*NO/', $output);
        $this->assertMatchesRegularExpression('/\|\s*uk_UA\s*\|\s*0\s*\|\s*1\s*\|\s*1\s*\|\s*NO/', $output);
        $this->assertStringNotContainsString('whatever', $output, 'Non-localizable values are not part of the audit.');
        $this->assertStringContainsString('Value rows scanned: 5', $output);
        $this->assertStringContainsString('Report only: nothing was changed', $output);
    }

    #[Test]
    public function the_report_never_changes_data_and_never_guesses(): void
    {
        $this->productValue(['en' => 'x']);
        $this->productValue(['ua' => 'y']);
        $before = $this->dump();

        $this->audit();
        $this->audit(['--dry-run' => true]);

        $this->assertSame($before, $this->dump());
    }

    #[Test]
    public function apply_map_moves_a_key_into_an_empty_target_and_reports_conflicts(): void
    {
        $onlyEn = $this->productValue(['en' => 'Only English']);
        $emptyUk = $this->productValue(['en' => 'English', 'uk' => '']);
        $conflict = $this->productValue(['en' => 'English', 'uk' => 'Ukrainian']);
        $variant = $this->variantValue(['en' => 'Variant English']);
        $untouched = $this->productValue(['uk' => 'Already fine', 'ru' => 'Рус']);

        $output = $this->audit(['--apply-map' => 'en:uk']);

        $this->assertSameMap(['uk' => 'Only English'], $this->map($onlyEn));
        $this->assertSameMap(['uk' => 'English'], $this->map($emptyUk));
        $this->assertSameMap(['en' => 'English', 'uk' => 'Ukrainian'], $this->map($conflict), 'A conflicting row is left exactly as it was.');
        $this->assertSameMap(['uk' => 'Variant English'], $this->map($variant));
        $this->assertSameMap(['uk' => 'Already fine', 'ru' => 'Рус'], $this->map($untouched));
        $this->assertStringContainsString('1 conflict(s)', $output);
        $this->assertStringContainsString((string) $conflict->id, $output);
        $this->assertMatchesRegularExpression('/\|\s*en:uk\s*\|\s*3\s*\|/', $output);
    }

    #[Test]
    public function apply_map_is_idempotent(): void
    {
        $this->productValue(['en' => 'English']);
        $this->productValue(['en' => 'English', 'uk' => 'Ukrainian']);

        $this->audit(['--apply-map' => 'en:uk']);
        $afterFirst = $this->dump();
        $output = $this->audit(['--apply-map' => 'en:uk']);

        $this->assertSame($afterFirst, $this->dump());
        $this->assertMatchesRegularExpression('/\|\s*en:uk\s*\|\s*0\s*\|/', $output);
    }

    #[Test]
    public function dry_run_reports_what_would_move_and_writes_nothing(): void
    {
        $row = $this->productValue(['en' => 'English']);
        $this->productValue(['en' => 'English', 'uk' => 'Ukrainian']);
        $before = $this->dump();

        $output = $this->audit(['--apply-map' => 'en:uk', '--dry-run' => true]);

        $this->assertSame($before, $this->dump());
        $this->assertSameMap(['en' => 'English'], $this->map($row));
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertMatchesRegularExpression('/\|\s*en:uk\s*\|\s*1\s*\|/', $output);
        $this->assertStringContainsString('1 conflict(s)', $output);
    }

    #[Test]
    public function keys_outside_the_list_and_several_pairs_can_be_moved_in_one_run(): void
    {
        $ua = $this->productValue(['ua' => 'Українською']);
        $ukUa = $this->variantValue(['uk_UA' => 'З локалі']);
        $other = $this->productValue(['en' => 'Stays']);

        $this->audit(['--apply-map' => 'ua:uk,uk_UA:uk']);

        $this->assertSameMap(['uk' => 'Українською'], $this->map($ua));
        $this->assertSameMap(['uk' => 'З локалі'], $this->map($ukUa));
        $this->assertSameMap(['en' => 'Stays'], $this->map($other), 'Only the keys named in the map are touched.');
    }

    #[Test]
    public function an_invalid_map_is_refused_before_anything_is_changed(): void
    {
        $row = $this->productValue(['en' => 'English']);
        $before = $this->dump();

        foreach (['en:xx', 'en:en', 'en', 'en:uk,en:ru', ':uk', 'en:uk:ru'] as $map) {
            $this->audit(['--apply-map' => $map]);
            $this->assertSame(1, $this->lastExit, $map);
            $this->assertSame($before, $this->dump(), $map);
        }

        $this->assertSameMap(['en' => 'English'], $this->map($row));
    }

    #[Test]
    public function an_empty_database_reports_cleanly(): void
    {
        $output = $this->audit();

        $this->assertSame(0, $this->lastExit);
        $this->assertStringContainsString('No localizable dynamic values with locale keys found.', $output);
    }

    #[Test]
    public function the_command_touches_no_product_text_or_provenance(): void
    {
        $this->productValue(['en' => 'English']);
        $products = DB::table('products')->orderBy('id')->get()->toArray();
        $provenance = DB::table('product_localized_value_provenance')->orderBy('id')->get()->toArray();

        $this->audit(['--apply-map' => 'en:uk']);

        $this->assertEquals($products, DB::table('products')->orderBy('id')->get()->toArray());
        $this->assertEquals($provenance, DB::table('product_localized_value_provenance')->orderBy('id')->get()->toArray());
        $this->assertGreaterThan(0, Product::withoutWorkspaceScope()->count());
    }
}
