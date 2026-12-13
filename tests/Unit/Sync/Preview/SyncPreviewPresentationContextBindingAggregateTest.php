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
}
