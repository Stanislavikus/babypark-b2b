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
}
