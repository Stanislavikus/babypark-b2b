<?php

namespace Tests\Unit;

use App\Services\ProductImport\ProductImportFieldCoercion;
use PHPUnit\Framework\TestCase;

class ProductImportFieldCoercionTest extends TestCase
{
    public function test_storage_unit_compatibility_for_width_and_weight(): void
    {
        $this->assertTrue(ProductImportFieldCoercion::isUnitPresetCompatible('width_mm', 'none'));
        $this->assertTrue(ProductImportFieldCoercion::isUnitPresetCompatible('width_mm', 'cm_to_mm'));
        $this->assertFalse(ProductImportFieldCoercion::isUnitPresetCompatible('width_mm', 'mm_to_cm'));
        $this->assertTrue(ProductImportFieldCoercion::isUnitPresetCompatible('net_weight', 'g_to_kg'));
    }

    public function test_factors_come_from_the_table_of_units(): void
    {
        $this->assertSame([0.001, 'kg'], ProductImportFieldCoercion::conversion('g_to_kg'));
        $this->assertSame([10.0, 'mm'], ProductImportFieldCoercion::conversion('cm_to_mm'));
        $this->assertSame([0.000001, 'm3'], ProductImportFieldCoercion::conversion('cm3_to_m3'));
        $this->assertSame([1.0, ''], ProductImportFieldCoercion::conversion('none'));
    }

    public function test_boolean_parsing_accepts_common_literals(): void
    {
        foreach (['true', '1', 'Yes', '+'] as $value) {
            [$ok, $bool] = ProductImportFieldCoercion::parseBoolean($value);
            $this->assertTrue($ok);
            $this->assertTrue($bool);
        }

        foreach (['false', '0', '-'] as $value) {
            [$ok, $bool] = ProductImportFieldCoercion::parseBoolean($value);
            $this->assertTrue($ok);
            $this->assertFalse($bool);
        }

        [$ok, $bool] = ProductImportFieldCoercion::parseBoolean("\u{0442}\u{0430}\u{043a}");
        $this->assertTrue($ok);
        $this->assertTrue($bool);

        [$ok, $bool] = ProductImportFieldCoercion::parseBoolean("\u{043d}\u{0456}");
        $this->assertTrue($ok);
        $this->assertFalse($bool);

        [$ok] = ProductImportFieldCoercion::parseBoolean('maybe');
        $this->assertFalse($ok);

        [$ok, $bool] = ProductImportFieldCoercion::parseBoolean('');
        $this->assertFalse($ok);
        $this->assertNull($bool);
    }
}
