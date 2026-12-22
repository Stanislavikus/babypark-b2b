<?php

namespace Tests\Unit\Sync\Preview;

use App\Enums\SyncPreviewFindingCode;
use App\Support\Sync\Preview\Presentation\SyncPreviewFindingReferenceResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncPreviewFindingReferenceResolverTest extends TestCase
{
    private SyncPreviewFindingReferenceResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolver = new SyncPreviewFindingReferenceResolver;
    }

    #[Test]
    public function missing_mapped_product_value_uses_subject_as_field_binding_id(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::MissingMappedProductValue->value,
            'subject' => 'binding-123',
        ]);

        $this->assertSame('binding-123', $reference->fieldBindingId);
        $this->assertNull($reference->variantId);
        $this->assertFalse($reference->showsVariantContext);
    }

    #[Test]
    public function missing_option_mapping_uses_subject_binding_and_context_option_key(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::MissingOptionMapping->value,
            'subject' => 'binding-color',
            'context' => ['internal_option_key' => 'red'],
        ]);

        $this->assertSame('binding-color', $reference->fieldBindingId);
        $this->assertSame('red', $reference->internalOptionKey);
        $this->assertFalse($reference->showsVariantContext);
    }

    #[Test]
    public function missing_mapped_variant_value_uses_subject_variant_and_context_binding(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::MissingMappedVariantValue->value,
            'subject' => 'variant-1',
            'context' => ['field_binding_id' => 'binding-size'],
        ]);

        $this->assertSame('variant-1', $reference->variantId);
        $this->assertSame('binding-size', $reference->fieldBindingId);
        $this->assertTrue($reference->showsVariantContext);
    }

    #[Test]
    public function missing_name_does_not_treat_product_subject_as_variant(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::MissingName->value,
            'subject' => 'product-uuid',
        ]);

        $this->assertSame('product-uuid', $reference->productId);
        $this->assertNull($reference->variantId);
        $this->assertFalse($reference->showsVariantContext);
    }

    #[Test]
    public function attribute_set_findings_do_not_identify_variants(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::AttributeSetInvalid->value,
            'subject' => '4',
        ]);

        $this->assertNull($reference->variantId);
        $this->assertFalse($reference->showsVariantContext);
    }

    #[Test]
    public function routing_field_mapping_finding_resolves_mapping_reference(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::RoutingFieldMappingNotSupported->value,
            'subject' => 'url_key',
            'context' => ['field_binding_id' => 'binding-route'],
        ]);

        $this->assertSame(SyncPreviewFindingCode::RoutingFieldMappingNotSupported, $reference->code);
        $this->assertSame('binding-route', $reference->fieldBindingId);
        $this->assertSame('url_key', $reference->externalFieldKey);
        $this->assertFalse($reference->showsVariantContext);
    }

    #[Test]
    public function every_finding_code_resolves_without_exception(): void
    {
        foreach (SyncPreviewFindingCode::cases() as $code) {
            $reference = $this->resolver->resolve($this->minimalFindingForCode($code));

            $this->assertSame($code, $reference->code);
        }
    }

    #[Test]
    public function default_set_requires_stroller_color_uses_subject_as_product_id(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::DefaultSetRequiresStrollerColor->value,
            'subject' => 'product-1',
        ]);

        $this->assertSame(SyncPreviewFindingCode::DefaultSetRequiresStrollerColor, $reference->code);
        $this->assertSame('product-1', $reference->productId);
        $this->assertNull($reference->variantId);
        $this->assertFalse($reference->showsVariantContext);
    }

    #[Test]
    public function effective_mapping_external_key_conflict_uses_subject_and_context_binding(): void
    {
        $reference = $this->resolver->resolve([
            'code' => SyncPreviewFindingCode::EffectiveMappingExternalKeyConflict->value,
            'subject' => 'color',
            'context' => [
                'field_binding_id' => '00000000-0000-4000-8000-000000000099',
                'conflicting_field_binding_id' => '00000000-0000-4000-8000-000000000188',
            ],
        ]);

        $this->assertSame(SyncPreviewFindingCode::EffectiveMappingExternalKeyConflict, $reference->code);
        $this->assertSame('00000000-0000-4000-8000-000000000099', $reference->fieldBindingId);
        $this->assertSame('color', $reference->externalFieldKey);
        $this->assertFalse($reference->showsVariantContext);
    }

    /**
     * @return array<string, mixed>
     */
    private function minimalFindingForCode(SyncPreviewFindingCode $code): array
    {
        return match ($code) {
            SyncPreviewFindingCode::MissingRequiredFieldMapping => [
                'code' => $code->value,
                'subject' => 'name',
            ],
            SyncPreviewFindingCode::MissingMappedProductValue,
            SyncPreviewFindingCode::MissingOptionMapping,
            SyncPreviewFindingCode::ExternalOptionMissingOrStale => [
                'code' => $code->value,
                'subject' => 'binding-subject',
                'context' => [
                    'internal_option_key' => 'red',
                    'external_field_key' => 'magento_color',
                    'external_option_value' => 'Red',
                ],
            ],
            SyncPreviewFindingCode::MissingMappedVariantValue => [
                'code' => $code->value,
                'subject' => 'variant-1',
                'context' => ['field_binding_id' => 'binding-size'],
            ],
            SyncPreviewFindingCode::MissingSku,
            SyncPreviewFindingCode::PriceUnavailable,
            SyncPreviewFindingCode::PriceConfigurationError => [
                'code' => $code->value,
                'subject' => 'variant-1',
            ],
            SyncPreviewFindingCode::AdobeWeightUnitMismatch,
            SyncPreviewFindingCode::MissingName,
            SyncPreviewFindingCode::NoConfigurableDimension,
            SyncPreviewFindingCode::NoSellableVariant,
            SyncPreviewFindingCode::ConfigurableVariantsIncomplete,
            SyncPreviewFindingCode::DuplicateConfigurableCombination => [
                'code' => $code->value,
                'subject' => 'product-1',
            ],
            SyncPreviewFindingCode::MissingCategoryMapping,
            SyncPreviewFindingCode::InvalidCategoryMapping,
            SyncPreviewFindingCode::AttributeSetUnconfigured => [
                'code' => $code->value,
            ],
            SyncPreviewFindingCode::AttributeSetInvalid => [
                'code' => $code->value,
                'subject' => '4',
            ],
            SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet,
            SyncPreviewFindingCode::RoutingFieldMappingNotSupported,
            SyncPreviewFindingCode::InvalidConfigurableAttribute,
            SyncPreviewFindingCode::EffectiveMappingExternalKeyConflict => [
                'code' => $code->value,
                'subject' => 'magento_key',
                'context' => ['field_binding_id' => 'binding-1'],
            ],
            SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing,
            SyncPreviewFindingCode::AdobeCreateAttributeOptionInvalid,
            SyncPreviewFindingCode::AdobeCreateAttributeSetUnavailable,
            SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete,
            SyncPreviewFindingCode::MalformedImageCollection,
            SyncPreviewFindingCode::MalformedImageDeclaration,
            SyncPreviewFindingCode::PriceOwnedBySource,
            SyncPreviewFindingCode::DefaultSetRequiresStrollerColor => [
                'code' => $code->value,
                'subject' => 'product-1',
            ],
        };
    }
}
