<?php

namespace Tests\Unit\Sources\Odoo;

use App\Services\Sources\Odoo\OdooFieldAllowlist;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooFieldAllowlistTest extends TestCase
{
    #[Test]
    public function forbidden_field_names_are_rejected(): void
    {
        $allowlist = new OdooFieldAllowlist;

        $this->expectException(\InvalidArgumentException::class);
        $allowlist->assertFieldsAllowed('product.template', ['standard_price'], []);
    }

    #[Test]
    public function write_methods_outside_allowlist_are_rejected(): void
    {
        $allowlist = new OdooFieldAllowlist;

        $this->expectException(\InvalidArgumentException::class);
        $allowlist->assertMethodAllowed('write');
    }

    #[Test]
    public function origin_supplier_fields_are_exact_allowlist_exceptions(): void
    {
        $allowlist = new OdooFieldAllowlist;

        $this->assertFalse($allowlist->isForbiddenFieldName('bp_origin_supplier_name'));
        $this->assertFalse($allowlist->isForbiddenFieldName('BP_ORIGIN_SUPPLIER_CODE'));
        $this->assertTrue($allowlist->isForbiddenFieldName('bp_origin_supplier_price'));

        $allowlist->assertFieldMapValid([
            'origin_supplier_name' => 'bp_origin_supplier_name',
            'origin_supplier_code' => 'bp_origin_supplier_code',
        ]);
    }
}
