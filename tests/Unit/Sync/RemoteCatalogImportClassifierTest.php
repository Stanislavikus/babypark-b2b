<?php

namespace Tests\Unit\Sync;

use App\Enums\ProductLifecycleStatus;
use App\Enums\RemoteCatalog\RemoteCatalogImportDisposition;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportClassifier;
use App\Services\RemoteCatalog\Import\RemoteCatalogImportSkuIndex;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportLine;
use App\Support\RemoteCatalog\Import\RemoteCatalogImportSkuMatch;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RemoteCatalogImportClassifierTest extends TestCase
{
    private RemoteCatalogImportClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = app(RemoteCatalogImportClassifier::class);
    }

    #[Test]
    public function classifies_linked_creatable_exists_ambiguous_unsupported_and_empty_sku(): void
    {
        $index = $this->fakeIndex([
            'SKU-1' => [$this->match('1', '10', true, true, ProductLifecycleStatus::Active)],
            'SKU-DUP' => [
                $this->match('2', '20', true, true, ProductLifecycleStatus::Active),
                $this->match('3', '30', true, true, ProductLifecycleStatus::Active),
            ],
            'SKU-ARCH' => [$this->match('4', '40', false, false, ProductLifecycleStatus::Archived)],
            'SKU-DRAFT' => [$this->match('5', '50', true, false, ProductLifecycleStatus::Draft)],
        ]);

        $this->assertSame(RemoteCatalogImportDisposition::Linked, $this->classifier->classify($this->line('SKU-LINK', 'simple'), true, $index));
        $this->assertSame(RemoteCatalogImportDisposition::Unsupported, $this->classifier->classify($this->line('SKU-CFG', 'configurable'), false, $index));
        $this->assertSame(RemoteCatalogImportDisposition::EmptySku, $this->classifier->classify($this->line('   ', 'simple'), false, $index));
        $this->assertSame(RemoteCatalogImportDisposition::Creatable, $this->classifier->classify($this->line('SKU-NEW', 'simple'), false, $index));
        $this->assertSame(RemoteCatalogImportDisposition::ExistsInPlatform, $this->classifier->classify($this->line('SKU-1', 'simple'), false, $index));
        $this->assertSame(RemoteCatalogImportDisposition::Ambiguous, $this->classifier->classify($this->line('SKU-DUP', 'simple'), false, $index));
        $this->assertSame(RemoteCatalogImportDisposition::ArchivedInPlatform, $this->classifier->classify($this->line('SKU-ARCH', 'simple'), false, $index));
        $this->assertSame(RemoteCatalogImportDisposition::DraftInPlatform, $this->classifier->classify($this->line('SKU-DRAFT', 'simple'), false, $index));
    }

    private function line(string $sku, string $type): RemoteCatalogImportLine
    {
        return new RemoteCatalogImportLine($sku, 'Name', $type, null, '99');
    }

    private function match(string $productId, string $variantId, bool $productActive, bool $variantActive, ProductLifecycleStatus $lifecycle): RemoteCatalogImportSkuMatch
    {
        return new RemoteCatalogImportSkuMatch($productId, $variantId, $productActive, $variantActive, $lifecycle, 'X');
    }

    /** @param array<string, list<RemoteCatalogImportSkuMatch>> $bySku */
    private function fakeIndex(array $bySku): RemoteCatalogImportSkuIndex
    {
        $normalized = [];
        foreach ($bySku as $sku => $matches) {
            foreach ($matches as $match) {
                $normalized[mb_strtolower($sku)][] = new RemoteCatalogImportSkuMatch(
                    $match->productId,
                    $match->variantId,
                    $match->productActive,
                    $match->variantActive,
                    $match->lifecycleStatus,
                    $sku,
                );
            }
        }

        $reflection = new \ReflectionClass(RemoteCatalogImportSkuIndex::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('matchesByLookupKey');
        $property->setAccessible(true);
        $property->setValue($instance, $normalized);

        return $instance;
    }
}
