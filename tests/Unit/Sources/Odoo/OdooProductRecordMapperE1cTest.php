<?php

namespace Tests\Unit\Sources\Odoo;

use App\Services\Sources\Odoo\OdooProductRecordMapper;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooProductRecordMapperE1cTest extends TestCase
{
    #[Test]
    public function brand_many2one_maps_to_name_and_id_and_false_is_null(): void
    {
        $mapper = app(OdooProductRecordMapper::class);

        $withBrand = $mapper->mapTemplate([
            'id' => 1,
            'name' => 'N',
            'default_code' => 'S',
            'write_date' => '2026-12-01 10:00:00',
            'create_date' => '2026-12-01 09:00:00',
            'barcode' => false,
            'active' => true,
            'categ_id' => [2, 'Cat'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
            'product_brand_id' => [9, 'Anex'],
        ], ['brand' => 'product_brand_id'], [], null);

        $this->assertSame('Anex', $withBrand->significantFields['brand']);
        $this->assertSame('9', $withBrand->significantFields['brand_odoo_id']);
        $this->assertSame('Anex', $withBrand->snapshot['brand']);

        $empty = $mapper->mapTemplate([
            'id' => 2,
            'name' => 'N2',
            'default_code' => 'S2',
            'write_date' => '2026-12-01 10:00:00',
            'create_date' => '2026-12-01 09:00:00',
            'barcode' => false,
            'active' => true,
            'categ_id' => false,
            'weight' => 0,
            'volume' => 0,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
            'product_brand_id' => false,
        ], ['brand' => 'product_brand_id'], [], null);

        $this->assertNull($empty->significantFields['brand']);
        $this->assertNull($empty->significantFields['brand_odoo_id']);
    }

    #[Test]
    public function snapshot_includes_prep_state_and_origin_fields(): void
    {
        $mapper = app(OdooProductRecordMapper::class);

        $input = $mapper->mapTemplate([
            'id' => 207255,
            'name' => 'Odoo name',
            'default_code' => 'TS-AX08-B',
            'write_date' => '2026-12-01 10:00:00',
            'create_date' => '2026-12-01 09:00:00',
            'barcode' => false,
            'active' => true,
            'categ_id' => [1, 'C'],
            'weight' => 1,
            'volume' => 1,
            'uom_id' => [1, 'U'],
            'type' => 'product',
            'list_price' => 1,
            'product_variant_count' => 1,
            'bp_prep_state' => 'prep',
            'bp_origin_supplier_name' => 'Коляска модель AIR-X',
            'bp_origin_supplier_code' => 'TS-AX08-B',
            'bp_origin_barcode' => '2990000100023',
        ], [
            'prep_state' => 'bp_prep_state',
            'origin_supplier_name' => 'bp_origin_supplier_name',
            'origin_supplier_code' => 'bp_origin_supplier_code',
            'origin_barcode' => 'bp_origin_barcode',
        ], [], null);

        $this->assertSame('prep', $input->snapshot['prep_state']);
        $this->assertSame('Коляска модель AIR-X', $input->snapshot['origin_supplier_name']);
        $this->assertSame('TS-AX08-B', $input->snapshot['origin_supplier_code']);
        $this->assertSame('2990000100023', $input->snapshot['origin_barcode']);
    }
}
