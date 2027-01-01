<?php

namespace Tests\Support;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\SourceRecord;
use App\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Odoo source with verified, enabled write-back and separate reader / writer accounts.
 * Key values are test strings only (never real credentials).
 */
trait CreatesOdooWriteReadyFixtures
{
    use InteractsWithOdooTestFixtures;

    /**
     * @param  list<int>  $odooIds
     * @param  array<string, mixed>  $settingsOverrides
     * @return array{source: DataSource, reader: ConnectorAccount, writer: ConnectorAccount}
     */
    protected function createOdooWriteReadySource(
        array $odooIds,
        string $readerKey = 'test-key-not-real-reader-1',
        string $writerKey = 'test-key-not-real-writer-1',
        array $settingsOverrides = [],
    ): array {
        $source = $this->odooSource(array_merge([
            'reading_verified' => true,
            'writing_verified' => true,
            'write_enabled' => true,
            'write_scope' => ['odoo_ids' => $odooIds],
        ], $settingsOverrides));

        $reader = $this->connectorAccountFor($source);
        $reader->credentials = ['api_key' => $readerKey];
        $reader->settings = ['odoo_db' => 'test_db'];
        $reader->save();

        $writer = ConnectorAccount::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'connector_definition_id' => $reader->connector_definition_id,
            'name' => 'writer',
            'auth_profile' => 'api_key',
            'base_url' => 'https://odoo.example.com',
            'is_enabled' => true,
            'credentials' => ['api_key' => $writerKey],
            'settings' => ['role' => 'writer', 'odoo_db' => 'test_db'],
        ]);

        $settings = is_array($source->settings) ? $source->settings : [];
        $settings['write_connector_account_id'] = (string) $writer->id;
        $source->settings = $settings;
        $source->save();

        return ['source' => $source->fresh(), 'reader' => $reader->fresh(), 'writer' => $writer->fresh()];
    }

    protected function linkProductToOdooTemplate(
        DataSource $source,
        Product $product,
        int $odooId,
        string $odooName = 'Стара назва Odoo',
    ): SourceRecord {
        return SourceRecord::withoutWorkspaceScope()->create([
            'workspace_id' => $source->workspace_id,
            'data_source_id' => $source->id,
            'external_model' => 'product.template',
            'external_id' => (string) $odooId,
            'product_id' => $product->id,
            'source_snapshot' => ['name' => $odooName, 'prep_state' => 'prep'],
            'source_hash' => hash('sha256', 'baseline-'.$odooId),
        ]);
    }

    protected function createPlainProduct(Workspace $workspace, string $sku, string $name = 'Нова назва SaaS'): Product
    {
        return Product::withoutWorkspaceScope()->create([
            'workspace_id' => $workspace->id,
            'onec_guid' => (string) Str::uuid(),
            'sku' => $sku,
            'name' => $name,
            'is_active' => true,
        ]);
    }
}
