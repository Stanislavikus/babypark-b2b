<?php

namespace Tests\Unit\Sources\Odoo;

use App\Services\Sources\Odoo\OdooReadScope;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OdooReadScopeTest extends TestCase
{
    #[Test]
    public function only_with_prep_state_adds_domain_clauses_for_templates_and_variants(): void
    {
        $scope = OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['only_with_prep_state' => true],
        ], ['prep_state' => 'bp_prep_state']);

        $templateDomain = $scope->mergeWithPaginationDomain([], false);
        $this->assertSame(['bp_prep_state', '!=', false], $templateDomain);

        $variantDomain = $scope->mergeWithPaginationDomain([], true);
        $this->assertSame(['product_tmpl_id.bp_prep_state', '!=', false], $variantDomain);
    }

    #[Test]
    public function only_with_prep_state_requires_prep_state_in_field_map(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['only_with_prep_state' => true],
        ], []);
    }

    #[Test]
    public function odoo_ids_adds_in_clauses_and_rejects_more_than_1000(): void
    {
        $scope = OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['odoo_ids' => [10, 20]],
        ], []);

        $templateDomain = $scope->mergeWithPaginationDomain([], false);
        $this->assertSame(['id', 'in', [10, 20]], $templateDomain);

        $variantDomain = $scope->mergeWithPaginationDomain([], true);
        $this->assertSame(['product_tmpl_id', 'in', [10, 20]], $variantDomain);

        $tooMany = array_map(intval(...), range(1, 1001));
        $this->expectException(\InvalidArgumentException::class);
        OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['odoo_ids' => $tooMany],
        ], []);
    }

    #[Test]
    public function unknown_read_scope_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['custom_domain' => ['id', '=', 1]],
        ], []);
    }
}
