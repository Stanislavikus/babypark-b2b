<?php

namespace Tests\Unit\Sources\Odoo;

use App\Services\Sources\Odoo\OdooReadScope;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Odoo\StrictOdooDomain;
use Tests\TestCase;

final class OdooReadScopeTest extends TestCase
{
    private function prepScope(): OdooReadScope
    {
        return OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['only_with_prep_state' => true],
        ], ['prep_state' => 'bp_prep_state']);
    }

    #[Test]
    public function only_with_prep_state_adds_domain_clauses_for_templates_and_variants(): void
    {
        $scope = $this->prepScope();

        $templateDomain = $scope->mergeWithPaginationDomain([], false);
        $this->assertSame([['bp_prep_state', '!=', false]], $templateDomain);

        $variantDomain = $scope->mergeWithPaginationDomain([], true);
        $this->assertSame([['product_tmpl_id.bp_prep_state', '!=', false]], $variantDomain);

        StrictOdooDomain::assertValid($templateDomain);
        StrictOdooDomain::assertValid($variantDomain);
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
        $this->assertSame([['id', 'in', [10, 20]]], $templateDomain);

        $variantDomain = $scope->mergeWithPaginationDomain([], true);
        $this->assertSame([['product_tmpl_id', 'in', [10, 20]]], $variantDomain);

        $tooMany = array_map(intval(...), range(1, 1001));
        $this->expectException(\InvalidArgumentException::class);
        OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['odoo_ids' => $tooMany],
        ], []);
    }

    #[Test]
    public function prep_and_ids_merge_as_prefix_and(): void
    {
        $scope = OdooReadScope::fromDataSourceSettings([
            'read_scope' => [
                'only_with_prep_state' => true,
                'odoo_ids' => [10, 20],
            ],
        ], ['prep_state' => 'bp_prep_state']);

        $domain = $scope->mergeWithPaginationDomain([], false);
        $this->assertSame(['&', ['bp_prep_state', '!=', false], ['id', 'in', [10, 20]]], $domain);
        StrictOdooDomain::assertValid($domain);
    }

    #[Test]
    public function prep_merges_with_write_date_pagination(): void
    {
        $scope = $this->prepScope();
        $pagination = [['write_date', '>=', '2026-01-01 00:00:00']];

        $domain = $scope->mergeWithPaginationDomain($pagination, false);
        $this->assertSame(
            ['&', ['bp_prep_state', '!=', false], ['write_date', '>=', '2026-01-01 00:00:00']],
            $domain,
        );
        StrictOdooDomain::assertValid($domain);
    }

    #[Test]
    public function prep_merges_with_keyset_pagination(): void
    {
        $scope = $this->prepScope();
        $keyset = [
            '|',
            ['write_date', '>', '2026-12-10 10:00:00'],
            '&',
            ['write_date', '=', '2026-12-10 10:00:00'],
            ['id', '>', 5],
        ];

        $domain = $scope->mergeWithPaginationDomain($keyset, false);
        $this->assertSame(
            ['&', ['bp_prep_state', '!=', false], '|', ['write_date', '>', '2026-12-10 10:00:00'], '&', ['write_date', '=', '2026-12-10 10:00:00'], ['id', '>', 5]],
            $domain,
        );
        StrictOdooDomain::assertValid($domain);
    }

    #[Test]
    public function prep_ids_and_keyset_merge_as_nested_prefix_and(): void
    {
        $scope = OdooReadScope::fromDataSourceSettings([
            'read_scope' => [
                'only_with_prep_state' => true,
                'odoo_ids' => [10, 20],
            ],
        ], ['prep_state' => 'bp_prep_state']);

        $keyset = [
            '|',
            ['write_date', '>', '2026-12-10 10:00:00'],
            '&',
            ['write_date', '=', '2026-12-10 10:00:00'],
            ['id', '>', 5],
        ];

        $domain = $scope->mergeWithPaginationDomain($keyset, false);
        $this->assertSame(
            ['&', '&', ['bp_prep_state', '!=', false], ['id', 'in', [10, 20]], '|', ['write_date', '>', '2026-12-10 10:00:00'], '&', ['write_date', '=', '2026-12-10 10:00:00'], ['id', '>', 5]],
            $domain,
        );
        StrictOdooDomain::assertValid($domain);
    }

    #[Test]
    public function reconcile_listing_domain_with_prep_and_id_cursor(): void
    {
        $scope = $this->prepScope();
        $domain = $scope->buildReconcileListingDomain(5, false);
        $this->assertSame(['&', ['bp_prep_state', '!=', false], ['id', '>', 5]], $domain);
        StrictOdooDomain::assertValid($domain);
    }

    #[Test]
    public function unknown_read_scope_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['custom_domain' => ['id', '=', 1]],
        ], []);
    }

    #[Test]
    public function has_restrictions_is_true_for_prep_or_odoo_ids_only(): void
    {
        $prep = OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['only_with_prep_state' => true],
        ], ['prep_state' => 'bp_prep_state']);

        $ids = OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['odoo_ids' => [1]],
        ], []);

        $capOnly = OdooReadScope::fromDataSourceSettings([
            'read_scope' => ['max_templates' => 10],
        ], []);

        $this->assertTrue($prep->hasRestrictions());
        $this->assertTrue($ids->hasRestrictions());
        $this->assertFalse($capOnly->hasRestrictions());
    }

    #[Test]
    public function legacy_bare_leaf_domain_is_invalid_on_strict_stub(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StrictOdooDomain::assertValid(['bp_prep_state', '!=', false]);
    }
}
