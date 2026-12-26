<?php

namespace Tests\Unit\Sync\Preview;

use App\Models\FieldBinding;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Sync\FieldMappingScopeIndex;
use App\Support\Sync\Preview\Presentation\SyncPreviewPresentationContext;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncPreviewPresentationContextBindingAggregateTest extends TestCase
{
    private const BINDING_ID = '11111111-1111-4111-8111-111111111111';

    #[Test]
    public function composite_mapping_index_distinguishes_global_and_scoped_rows(): void
    {
        $globalKey = FieldMappingScopeIndex::key(self::BINDING_ID, null);
        $scopedKey = FieldMappingScopeIndex::key(self::BINDING_ID, 9);

        $this->assertNotSame($globalKey, $scopedKey);
        $this->assertSame(self::BINDING_ID.'|', $globalKey);
        $this->assertSame(self::BINDING_ID.'|9', $scopedKey);
    }

    #[Test]
    public function field_mapping_changed_detects_scoped_only_row_change(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->mappingPayload('key_a'),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->mappingPayload('key_b'),
            ],
        );

        $this->assertTrue($context->fieldMappingChanged(self::BINDING_ID));
        $this->assertTrue($context->fieldMappingChanged(self::BINDING_ID, 9));
    }

    #[Test]
    public function field_mapping_unchanged_when_scoped_rows_match(): void
    {
        $payload = $this->mappingPayload('same_key');
        $context = $this->makeContext(
            historical: [FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $payload],
            current: [FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $payload],
        );

        $this->assertFalse($context->fieldMappingChanged(self::BINDING_ID));
    }

    #[Test]
    public function field_mapping_changed_when_only_scoped_row_differs_among_global_and_scoped(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, null) => $this->mappingPayload('global_key'),
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->mappingPayload('set_key_a'),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, null) => $this->mappingPayload('global_key'),
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->mappingPayload('set_key_b'),
            ],
        );

        $this->assertTrue($context->fieldMappingChanged(self::BINDING_ID));
    }

    #[Test]
    public function option_mapping_changed_when_scoped_option_values_differ(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->mappingPayload('color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '1'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->mappingPayload('color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '2'],
                ]),
            ],
        );

        $this->assertTrue($context->optionMappingChanged(self::BINDING_ID));
    }

    #[Test]
    public function external_option_target_unchanged_when_same_external_value_differs_by_scope(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->scopedMappingPayload(9, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '1'],
                ]),
                FieldMappingScopeIndex::key(self::BINDING_ID, 10) => $this->scopedMappingPayload(10, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '2'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->scopedMappingPayload(9, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '1'],
                ]),
                FieldMappingScopeIndex::key(self::BINDING_ID, 10) => $this->scopedMappingPayload(10, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '2'],
                ]),
            ],
        );

        $this->assertFalse($context->externalOptionTargetChanged(self::BINDING_ID, 'blue', '1', 9));
        $this->assertFalse($context->externalOptionTargetChanged(self::BINDING_ID, 'blue', '2', 10));
    }

    #[Test]
    public function external_option_target_changed_only_in_requested_scope(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->scopedMappingPayload(9, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '1'],
                ]),
                FieldMappingScopeIndex::key(self::BINDING_ID, 10) => $this->scopedMappingPayload(10, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '2'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 9) => $this->scopedMappingPayload(9, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '1'],
                ]),
                FieldMappingScopeIndex::key(self::BINDING_ID, 10) => $this->scopedMappingPayload(10, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '3'],
                ]),
            ],
        );

        $this->assertFalse($context->externalOptionTargetChanged(self::BINDING_ID, 'blue', '2', 9));
        $this->assertTrue($context->externalOptionTargetChanged(self::BINDING_ID, 'blue', '2', 10));
    }

    #[Test]
    public function external_option_target_changed_when_scoped_row_missing_in_current_configuration(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 10) => $this->scopedMappingPayload(10, 'blue', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '2'],
                ]),
            ],
            current: [],
        );

        $this->assertTrue($context->externalOptionTargetChanged(self::BINDING_ID, 'blue', '2', 10));
    }

    #[Test]
    public function external_option_target_changed_for_product_set_when_effective_global_option_mapping_changed(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, null) => $this->mappingPayload('color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '93'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, null) => $this->mappingPayload('color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '94'],
                ]),
            ],
        );

        $this->assertTrue($context->externalOptionTargetChanged(self::BINDING_ID, 'color', '93', 7));
    }

    #[Test]
    public function external_option_target_changed_for_scoped_row_when_product_set_scope_matches(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 7) => $this->scopedMappingPayload(7, 'color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '93'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 7) => $this->scopedMappingPayload(7, 'color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '94'],
                ]),
            ],
        );

        $this->assertTrue($context->externalOptionTargetChanged(self::BINDING_ID, 'color', '93', 7));
    }

    #[Test]
    public function external_option_target_unchanged_for_other_attribute_set_scope(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 8) => $this->scopedMappingPayload(8, 'color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '93'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, 8) => $this->scopedMappingPayload(8, 'color', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '94'],
                ]),
            ],
        );

        $this->assertFalse($context->externalOptionTargetChanged(self::BINDING_ID, 'color', '93', 7));
    }

    #[Test]
    public function external_option_target_changed_when_global_field_mapping_changed_for_product_set_scope(): void
    {
        $context = $this->makeContext(
            historical: [
                FieldMappingScopeIndex::key(self::BINDING_ID, null) => $this->mappingPayload('color_old', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '93'],
                ]),
            ],
            current: [
                FieldMappingScopeIndex::key(self::BINDING_ID, null) => $this->mappingPayload('color_new', [
                    ['internal_option_key' => 'blue', 'external_option_value' => '93'],
                ]),
            ],
        );

        $this->assertTrue($context->externalOptionTargetChanged(self::BINDING_ID, 'color_old', '93', 7));
    }

    #[Test]
    public function external_option_target_unchanged_for_global_mapping_without_scopes(): void
    {
        $payload = $this->mappingPayload('sku', [
            ['internal_option_key' => 'blue', 'external_option_value' => 'Default'],
        ]);
        $context = $this->makeContext(
            historical: [FieldMappingScopeIndex::key(self::BINDING_ID, null) => $payload],
            current: [FieldMappingScopeIndex::key(self::BINDING_ID, null) => $payload],
        );

        $this->assertFalse($context->externalOptionTargetChanged(self::BINDING_ID, 'sku', 'Default'));
    }

    /**
     * @param  array<string, array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array<string, string>>}>  $historical
     * @param  array<string, array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array<string, string>>}>  $current
     */
    private function makeContext(array $historical, array $current): SyncPreviewPresentationContext
    {
        $user = new User;
        $user->id = 1;
        $workspace = new Workspace;
        $workspace->id = 1;

        return new SyncPreviewPresentationContext(
            actor: $user,
            workspace: $workspace,
            accountId: 'account-id',
            configuration: new SyncConfiguration(['id' => 'configuration-id']),
            configurationSnapshot: [],
            bindingsById: [
                self::BINDING_ID => new FieldBinding(['id' => self::BINDING_ID]),
            ],
            historicalMappingsByBindingId: $historical,
            currentMappingsByBindingId: $current,
            variantsById: [],
            canManageSetup: true,
            canViewMappings: true,
            canManageMappings: true,
            historicalAttributeSetId: null,
            currentAttributeSetId: null,
        );
    }

    /**
     * @param  list<array{internal_option_key: string, external_option_value: string}>  $optionMappings
     * @return array{external_field_key: string, attribute_set_scope: ?int, option_mappings: list<array{internal_option_key: string, external_option_value: string}>}
     */
    private function mappingPayload(string $externalKey, array $optionMappings = []): array
    {
        return [
            'external_field_key' => $externalKey,
            'attribute_set_scope' => null,
            'option_mappings' => $optionMappings,
        ];
    }

    /**
     * @param  list<array{internal_option_key: string, external_option_value: string}>  $optionMappings
     * @return array{external_field_key: string, attribute_set_scope: int, option_mappings: list<array{internal_option_key: string, external_option_value: string}>}
     */
    private function scopedMappingPayload(int $attributeSetScope, string $externalKey, array $optionMappings): array
    {
        return [
            'external_field_key' => $externalKey,
            'attribute_set_scope' => $attributeSetScope,
            'option_mappings' => $optionMappings,
        ];
    }
}
