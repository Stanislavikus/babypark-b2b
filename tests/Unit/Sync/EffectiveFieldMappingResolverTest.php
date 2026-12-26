<?php

namespace Tests\Unit\Sync;

use App\Support\Sync\EffectiveFieldMappingResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EffectiveFieldMappingResolverTest extends TestCase
{
    #[Test]
    public function set_scoped_row_overrides_global_for_same_binding(): void
    {
        $mappings = [
            [
                'field_binding_id' => 'binding-a',
                'external_field_key' => 'global_color',
                'attribute_set_scope' => null,
            ],
            [
                'field_binding_id' => 'binding-a',
                'external_field_key' => 'set_color',
                'attribute_set_scope' => 9,
            ],
        ];

        $effective = EffectiveFieldMappingResolver::forAttributeSet($mappings, 9);

        $this->assertCount(1, $effective);
        $this->assertSame('set_color', $effective[0]['external_field_key']);
    }

    #[Test]
    public function unknown_set_uses_only_global_rows(): void
    {
        $mappings = [
            [
                'field_binding_id' => 'binding-a',
                'external_field_key' => 'global_color',
                'attribute_set_scope' => null,
            ],
            [
                'field_binding_id' => 'binding-b',
                'external_field_key' => 'set_only',
                'attribute_set_scope' => 4,
            ],
        ];

        $effective = EffectiveFieldMappingResolver::forAttributeSet($mappings, null);

        $this->assertCount(1, $effective);
        $this->assertSame('global_color', $effective[0]['external_field_key']);
    }
}
