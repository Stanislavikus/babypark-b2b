<?php

namespace Tests\Unit\Sources\Records;

use App\Services\Sources\Records\SourceRecordHasher;
use App\Services\Sources\Records\SourceRecordInput;
use App\Services\Sources\Records\SourceRecordSnapshotSanitizer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SourceRecordSnapshotSanitizerTest extends TestCase
{
    private SourceRecordSnapshotSanitizer $sanitizer;

    private SourceRecordHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sanitizer = new SourceRecordSnapshotSanitizer;
        $this->hasher = new SourceRecordHasher;
    }

    #[Test]
    public function forbidden_purchase_keys_are_stripped_recursively_case_insensitive(): void
    {
        $payload = [
            'name' => 'Widget',
            'nested' => [
                'STANDARD_PRICE' => 10,
                'Cost' => 5,
                0 => 'keep-list-index',
            ],
            'Supplier_Prices' => ['a' => 1],
        ];

        $sanitized = $this->sanitizer->sanitize($payload);

        $this->assertSame(['name' => 'Widget', 'nested' => [0 => 'keep-list-index']], $sanitized);
        $this->assertFalse($this->sanitizer->containsForbiddenKeys($sanitized));
    }

    #[Test]
    public function source_hash_ignores_forbidden_key_value_changes_after_sanitization(): void
    {
        $base = SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: 'hash-1',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-H',
            barcode: null,
            active: true,
            updatedAt: null,
            significantFields: ['name' => 'Same'],
            snapshot: ['name' => 'Same'],
        );

        $withForbidden = SourceRecordInput::make(
            externalModel: 'product.template',
            externalId: 'hash-1',
            externalUid: null,
            parentExternalId: null,
            sku: 'SKU-H',
            barcode: null,
            active: true,
            updatedAt: null,
            significantFields: [
                'name' => 'Same',
                'margin' => 1,
                'deep' => ['PURCHASE_PRICE' => 99],
            ],
            snapshot: [
                'name' => 'Same',
                'seller_ids' => [1, 2],
            ],
        );

        $this->assertSame($base->significantFields, $withForbidden->significantFields);
        $this->assertSame($base->snapshot, $withForbidden->snapshot);

        $hashBase = $this->hasher->hash($base->significantFields);
        $hashWithForbidden = $this->hasher->hash($withForbidden->significantFields);

        $this->assertSame($hashBase, $hashWithForbidden);
    }
}
