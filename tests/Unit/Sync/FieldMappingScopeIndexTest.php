<?php

namespace Tests\Unit\Sync;

use App\Support\Sync\FieldMappingScopeIndex;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FieldMappingScopeIndexTest extends TestCase
{
    #[Test]
    public function index_key_encodes_binding_and_scope(): void
    {
        $this->assertSame('binding-1|', FieldMappingScopeIndex::key('binding-1', null));
        $this->assertSame('binding-1|9', FieldMappingScopeIndex::key('binding-1', 9));

        $this->assertSame(
            'binding-1|9',
            FieldMappingScopeIndex::keyFromMapping([
                'field_binding_id' => 'binding-1',
                'external_field_key' => 'color',
                'attribute_set_scope' => 9,
            ]),
        );
    }
}
