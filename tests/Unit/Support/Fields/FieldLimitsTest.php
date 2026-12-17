<?php

namespace Tests\Unit\Support\Fields;

use App\Support\Fields\FieldLimits;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FieldLimitsTest extends TestCase
{
    #[Test]
    public function limits_match_f1_specification_table(): void
    {
        $this->assertSame(70, FieldLimits::soft(FieldLimits::CODE_NAME));
        $this->assertSame(255, FieldLimits::hard(FieldLimits::CODE_NAME));

        $this->assertSame(64, FieldLimits::soft(FieldLimits::CODE_SKU));
        $this->assertSame(255, FieldLimits::hard(FieldLimits::CODE_SKU));

        $this->assertNull(FieldLimits::soft(FieldLimits::CODE_BARCODE_EAN));
        $this->assertSame(14, FieldLimits::hard(FieldLimits::CODE_BARCODE_EAN));

        $this->assertNull(FieldLimits::soft(FieldLimits::CODE_DESCRIPTION));
        $this->assertNull(FieldLimits::hard(FieldLimits::CODE_DESCRIPTION));

        $this->assertSame(60, FieldLimits::soft(FieldLimits::CODE_META_TITLE));
        $this->assertSame(70, FieldLimits::hard(FieldLimits::CODE_META_TITLE));

        $this->assertSame(160, FieldLimits::soft(FieldLimits::CODE_META_DESCRIPTION));
        $this->assertSame(255, FieldLimits::hard(FieldLimits::CODE_META_DESCRIPTION));

        $this->assertSame(255, FieldLimits::hard(FieldLimits::CODE_LIBRARY_TEXT));
        $this->assertSame(65_535, FieldLimits::hard(FieldLimits::CODE_LIBRARY_LONG_TEXT));

        $this->assertSame(255, FieldLimits::hard(FieldLimits::CODE_MERCHANT_TYPE));
        $this->assertSame(255, FieldLimits::hard(FieldLimits::CODE_PACKAGE_TYPE));
    }
}
