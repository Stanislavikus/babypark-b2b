<?php

namespace Tests\Unit\Sync\Preview;

use App\Support\Sync\FieldMappingScopeIndex;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncPreviewPresentationContextScopeTest extends TestCase
{
    #[Test]
    public function composite_mapping_index_distinguishes_global_and_scoped_rows(): void
    {
        $globalKey = FieldMappingScopeIndex::key('binding-a', null);
        $scopedKey = FieldMappingScopeIndex::key('binding-a', 9);

        $this->assertNotSame($globalKey, $scopedKey);
        $this->assertSame('binding-a|', $globalKey);
        $this->assertSame('binding-a|9', $scopedKey);
    }
}
