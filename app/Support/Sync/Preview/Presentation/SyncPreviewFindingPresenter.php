<?php

namespace App\Support\Sync\Preview\Presentation;

use App\Enums\SyncPreviewFindingCode;
use App\Enums\SyncPreviewRemediationActionability;
use App\Enums\SyncPreviewRemediationArea;
use App\Models\FieldBinding;

final class SyncPreviewFindingPresenter
{
    private const REQUIRED_EXTERNAL_CONCEPTS = [
        'name' => 'sync_preview.required_concepts.name',
        'sku' => 'sync_preview.required_concepts.sku',
        'status' => 'sync_preview.required_concepts.status',
    ];

    public function __construct(
        private readonly SyncPreviewFieldContextPresenter $fieldContextPresenter,
        private readonly SyncPreviewFindingReferenceResolver $referenceResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $finding
     */
    public function present(
        array $finding,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        $reference = $this->referenceResolver->resolve($finding);
        $code = $reference->code;

        if ($code === null) {
            return new SyncPreviewFindingPresentation(
                summary: __('sync_preview.findings.generic'),
                fieldContext: null,
                variantContext: null,
                destinations: [],
            );
        }

        $binding = $context->binding($reference->fieldBindingId);
        $variant = $reference->showsVariantContext ? $context->variant($reference->variantId) : null;
        $fieldContext = $this->fieldContextPresenter->present($binding);
        $variantContext = $reference->showsVariantContext
            ? $this->fieldContextPresenter->presentVariantContext(
                $variant,
                $code === SyncPreviewFindingCode::MissingSku,
            )
            : null;

        return match ($code) {
            SyncPreviewFindingCode::MissingRequiredFieldMapping => $this->presentMissingRequiredFieldMapping(
                is_string($finding['subject'] ?? null) ? $finding['subject'] : null,
                $context,
            ),
            SyncPreviewFindingCode::MissingCategoryMapping,
            SyncPreviewFindingCode::InvalidCategoryMapping => $this->presentCategoryMappingFinding(
                $code,
                $context,
                $productId,
            ),
            SyncPreviewFindingCode::MissingMappedProductValue,
            SyncPreviewFindingCode::MissingName => $this->presentProductDataFinding($code, $fieldContext, $variantContext, $context, $productId),
            SyncPreviewFindingCode::MissingMappedVariantValue,
            SyncPreviewFindingCode::MissingSku,
            SyncPreviewFindingCode::DuplicateConfigurableCombination,
            SyncPreviewFindingCode::NoSellableVariant,
            SyncPreviewFindingCode::ConfigurableVariantsIncomplete => $this->presentVariantDataFinding($code, $fieldContext, $variantContext, $context, $productId),
            SyncPreviewFindingCode::MissingOptionMapping,
            SyncPreviewFindingCode::ExternalOptionMissingOrStale => $this->presentOptionMappingFinding(
                $code,
                $reference,
                $fieldContext,
                $variantContext,
                $context,
                $productId,
            ),
            SyncPreviewFindingCode::AttributeSetUnconfigured,
            SyncPreviewFindingCode::AttributeSetInvalid => $this->presentConnectorSetupFinding($code, $fieldContext, $variantContext, $context),
            SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet => $this->presentMappedFieldAbsentFromSelectedSet(
                $binding,
                $fieldContext,
                $variantContext,
                $reference->fieldBindingId,
                $context,
            ),
            SyncPreviewFindingCode::RoutingFieldMappingNotSupported,
            SyncPreviewFindingCode::InvalidConfigurableAttribute,
            SyncPreviewFindingCode::EffectiveMappingExternalKeyConflict => $this->presentFieldMappingFinding(
                $code,
                $fieldContext,
                $variantContext,
                $reference->fieldBindingId,
                $context,
                fieldMappingActionUrl: $context->fieldMappingSearchUrl($reference->externalFieldKey),
            ),
            SyncPreviewFindingCode::NoConfigurableDimension => $this->presentFieldMappingFinding(
                $code,
                $fieldContext,
                $variantContext,
                $reference->fieldBindingId,
                $context,
            ),
            SyncPreviewFindingCode::PriceUnavailable,
            SyncPreviewFindingCode::PriceConfigurationError => $this->presentPricingFinding($code, $fieldContext, $variantContext, $context, $productId),
            SyncPreviewFindingCode::AdobeWeightUnitMismatch => $this->presentConnectorSetupFinding($code, $fieldContext, $variantContext, $context),
            SyncPreviewFindingCode::AdobeCreateRequiredAttributesMissing,
            SyncPreviewFindingCode::AdobeCreateAttributeOptionInvalid,
            SyncPreviewFindingCode::AdobeCreateAttributeSetUnavailable,
            SyncPreviewFindingCode::AdobeCreateAttributeMetadataIncomplete => $this->presentAdobeCreateAttributeFinding(
                $code,
                $finding,
                $context,
                $productId,
            ),
            SyncPreviewFindingCode::DefaultSetRequiresStrollerColor => $this->presentDefaultSetRequiresStrollerColor(
                $finding,
                $context,
                $productId,
            ),
            SyncPreviewFindingCode::MalformedImageCollection,
            SyncPreviewFindingCode::MalformedImageDeclaration => $this->presentImageStructureFinding($code),
        };
    }

    /**
     * @param  array<string, mixed>  $finding
     */
    /**
     * @param  array<string, mixed>  $finding
     */
    private function presentDefaultSetRequiresStrollerColor(
        array $finding,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        $setName = is_string($finding['context']['attribute_set_name'] ?? null)
            ? trim($finding['context']['attribute_set_name'])
            : '';

        $summary = $this->isDefaultMagentoAttributeSetName($setName)
            ? __('sync.preview.findings.default_set_requires_stroller_color_change_set')
            : __('sync.preview.findings.default_set_requires_stroller_color', [
                'set' => $setName !== '' ? $setName : __('sync.preview.findings.unknown_attribute_set'),
            ]);

        return new SyncPreviewFindingPresentation(
            summary: $summary,
            fieldContext: null,
            variantContext: null,
            destinations: [
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function isDefaultMagentoAttributeSetName(string $attributeSetName): bool
    {
        return mb_strtolower(trim($attributeSetName)) === 'default';
    }

    private function presentAdobeCreateAttributeFinding(
        SyncPreviewFindingCode $code,
        array $finding,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        $labels = is_string($finding['context']['attribute_labels'] ?? null)
            ? $finding['context']['attribute_labels']
            : null;

        $summary = $labels !== null && $labels !== ''
            ? __('sync.preview.findings.'.$code->value.'_with_labels', ['labels' => $labels])
            : __($code->messageKey());

        return new SyncPreviewFindingPresentation(
            summary: $summary,
            fieldContext: null,
            variantContext: null,
            destinations: [
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function presentImageStructureFinding(SyncPreviewFindingCode $code): SyncPreviewFindingPresentation
    {
        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: null,
            variantContext: null,
            destinations: [],
        );
    }

    private function presentMissingRequiredFieldMapping(
        ?string $subject,
        SyncPreviewPresentationContext $context,
    ): SyncPreviewFindingPresentation {
        $conceptKey = $subject !== null ? (self::REQUIRED_EXTERNAL_CONCEPTS[$subject] ?? null) : null;
        $summary = $conceptKey !== null
            ? __('sync_preview.findings.missing_required_field_mapping_for', ['concept' => __($conceptKey)])
            : __('sync_preview.findings.missing_required_field_mapping');

        $historicalSubject = $subject;
        $currentHasMapping = false;

        if ($historicalSubject !== null) {
            foreach ($context->currentMappingsByBindingId as $mapping) {
                if ($mapping['external_field_key'] === $historicalSubject) {
                    $currentHasMapping = true;
                    break;
                }
            }
        }

        $actionability = $currentHasMapping
            ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
            : $this->fieldMappingActionability($context, null);

        return new SyncPreviewFindingPresentation(
            summary: $summary,
            fieldContext: null,
            variantContext: null,
            destinations: [
                $this->fieldMappingDestination($context, $actionability),
            ],
        );
    }

    private function presentFieldMappingFinding(
        SyncPreviewFindingCode $code,
        ?string $fieldContext,
        ?string $variantContext,
        ?string $bindingId,
        SyncPreviewPresentationContext $context,
        ?string $fieldMappingActionUrl = null,
    ): SyncPreviewFindingPresentation {
        if ($code === SyncPreviewFindingCode::NoConfigurableDimension) {
            $actionability = $context->mappingSetChanged()
                ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
                : $this->fieldMappingActionability($context, $bindingId);
        } else {
            $actionability = ($bindingId !== null && $context->fieldMappingChanged($bindingId))
                ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
                : $this->fieldMappingActionability($context, $bindingId);
        }

        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                $this->fieldMappingDestination($context, $actionability, $fieldMappingActionUrl),
            ],
        );
    }

    private function presentMappedFieldAbsentFromSelectedSet(
        ?FieldBinding $binding,
        ?string $fieldContext,
        ?string $variantContext,
        ?string $bindingId,
        SyncPreviewPresentationContext $context,
    ): SyncPreviewFindingPresentation {
        $mappingActionability = ($bindingId !== null && $context->fieldMappingChanged($bindingId))
            ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
            : $this->fieldMappingActionability($context, $bindingId);

        $setupActionability = $context->connectorSetupChanged()
            ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
            : ($context->canManageSetup
                ? SyncPreviewRemediationActionability::ActionAvailable
                : SyncPreviewRemediationActionability::PermissionRequired);

        return new SyncPreviewFindingPresentation(
            summary: __(SyncPreviewFindingCode::MappedFieldAbsentFromSelectedSet->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                $this->fieldMappingDestination($context, $mappingActionability),
                $this->connectorSetupDestination($context, $setupActionability),
            ],
        );
    }

    private function presentCategoryMappingFinding(
        SyncPreviewFindingCode $code,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        $actionability = $context->connectorSetupChanged()
            ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
            : ($context->canManageMappings
                ? SyncPreviewRemediationActionability::ActionAvailable
                : SyncPreviewRemediationActionability::PermissionRequired);

        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: null,
            variantContext: null,
            destinations: [
                new SyncPreviewRemediationDestinationPresentation(
                    area: SyncPreviewRemediationArea::CategoryMapping,
                    actionability: $actionability,
                    label: __('sync_preview.remediation.category_mapping'),
                    actionLabel: $actionability === SyncPreviewRemediationActionability::ActionAvailable
                        ? __('magento_structure.actions.open_structure')
                        : null,
                    actionUrl: $actionability === SyncPreviewRemediationActionability::ActionAvailable
                        ? $context->magentoStructureUrl()
                        : null,
                    statusMessage: $this->statusMessageFor($actionability),
                ),
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function presentProductDataFinding(
        SyncPreviewFindingCode $code,
        ?string $fieldContext,
        ?string $variantContext,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                $this->noEditSurfaceDestination(SyncPreviewRemediationArea::ProductData),
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function presentVariantDataFinding(
        SyncPreviewFindingCode $code,
        ?string $fieldContext,
        ?string $variantContext,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                $this->noEditSurfaceDestination(SyncPreviewRemediationArea::VariantData),
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function presentOptionMappingFinding(
        SyncPreviewFindingCode $code,
        SyncPreviewFindingReference $reference,
        ?string $fieldContext,
        ?string $variantContext,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        $bindingId = $reference->fieldBindingId;
        $actionability = SyncPreviewRemediationActionability::NoEditSurface;

        if ($bindingId !== null) {
            $stale = match ($code) {
                SyncPreviewFindingCode::MissingOptionMapping => $reference->internalOptionKey !== null
                    && $context->optionMappingChanged($bindingId, $reference->internalOptionKey),
                SyncPreviewFindingCode::ExternalOptionMissingOrStale => $context->externalOptionTargetChanged(
                    $bindingId,
                    $reference->externalFieldKey,
                    $reference->externalOptionValue,
                    $context->currentAttributeSetId,
                ),
            };

            if ($stale || $context->fieldMappingChanged($bindingId)) {
                $actionability = SyncPreviewRemediationActionability::CurrentConfigurationChanged;
            } else {
                $actionability = $this->optionMappingActionability($context, $bindingId);
            }
        }

        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                new SyncPreviewRemediationDestinationPresentation(
                    area: SyncPreviewRemediationArea::OptionMapping,
                    actionability: $actionability,
                    label: __('sync_preview.remediation.option_mapping'),
                    actionLabel: match ($actionability) {
                        SyncPreviewRemediationActionability::ActionAvailable => __('sync_preview.actions.configure_option_mapping'),
                        SyncPreviewRemediationActionability::ViewOnly => __('sync_preview.actions.view_option_mapping'),
                        default => null,
                    },
                    actionUrl: in_array($actionability, [
                        SyncPreviewRemediationActionability::ActionAvailable,
                        SyncPreviewRemediationActionability::ViewOnly,
                    ], true)
                        ? $context->optionMappingUrl($bindingId)
                        : null,
                    statusMessage: $this->statusMessageFor($actionability),
                ),
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function presentConnectorSetupFinding(
        SyncPreviewFindingCode $code,
        ?string $fieldContext,
        ?string $variantContext,
        SyncPreviewPresentationContext $context,
    ): SyncPreviewFindingPresentation {
        $actionability = $context->connectorSetupChanged()
            ? SyncPreviewRemediationActionability::CurrentConfigurationChanged
            : ($context->canManageSetup
                ? SyncPreviewRemediationActionability::ActionAvailable
                : SyncPreviewRemediationActionability::PermissionRequired);

        if ($code === SyncPreviewFindingCode::AttributeSetUnconfigured && $context->canManageMappings) {
            $destinations = [
                $this->connectorSetupDestination($context, $actionability),
            ];

            if (! $context->connectorSetupChanged()) {
                $destinations[] = new SyncPreviewRemediationDestinationPresentation(
                    area: SyncPreviewRemediationArea::CategoryMapping,
                    actionability: SyncPreviewRemediationActionability::ActionAvailable,
                    label: __('magento_structure.title'),
                    actionLabel: __('magento_structure.actions.open_structure'),
                    actionUrl: $context->magentoStructureUrl(),
                    statusMessage: null,
                );
            }

            return new SyncPreviewFindingPresentation(
                summary: __($code->messageKey()),
                fieldContext: $fieldContext,
                variantContext: $variantContext,
                destinations: $destinations,
            );
        }

        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                $this->connectorSetupDestination($context, $actionability),
            ],
        );
    }

    private function presentPricingFinding(
        SyncPreviewFindingCode $code,
        ?string $fieldContext,
        ?string $variantContext,
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewFindingPresentation {
        return new SyncPreviewFindingPresentation(
            summary: __($code->messageKey()),
            fieldContext: $fieldContext,
            variantContext: $variantContext,
            destinations: [
                $this->noEditSurfaceDestination(SyncPreviewRemediationArea::Pricing),
                $this->productContextDestination($context, $productId),
            ],
        );
    }

    private function fieldMappingActionability(
        SyncPreviewPresentationContext $context,
        ?string $bindingId,
    ): SyncPreviewRemediationActionability {
        if ($bindingId !== null && $context->fieldMappingChanged($bindingId)) {
            return SyncPreviewRemediationActionability::CurrentConfigurationChanged;
        }

        if ($context->canManageMappings) {
            return SyncPreviewRemediationActionability::ActionAvailable;
        }

        if ($context->canViewMappings) {
            return SyncPreviewRemediationActionability::ViewOnly;
        }

        return SyncPreviewRemediationActionability::PermissionRequired;
    }

    private function optionMappingActionability(
        SyncPreviewPresentationContext $context,
        ?string $bindingId,
    ): SyncPreviewRemediationActionability {
        if ($bindingId === null || $context->optionMappingUrl($bindingId) === null) {
            return SyncPreviewRemediationActionability::NoEditSurface;
        }

        if ($context->canManageMappings) {
            return SyncPreviewRemediationActionability::ActionAvailable;
        }

        if ($context->canViewMappings) {
            return SyncPreviewRemediationActionability::ViewOnly;
        }

        return SyncPreviewRemediationActionability::PermissionRequired;
    }

    private function fieldMappingDestination(
        SyncPreviewPresentationContext $context,
        SyncPreviewRemediationActionability $actionability,
        ?string $actionUrlOverride = null,
    ): SyncPreviewRemediationDestinationPresentation {
        return new SyncPreviewRemediationDestinationPresentation(
            area: SyncPreviewRemediationArea::FieldMapping,
            actionability: $actionability,
            label: __('sync_preview.remediation.field_mapping'),
            actionLabel: match ($actionability) {
                SyncPreviewRemediationActionability::ActionAvailable => __('sync_preview.actions.configure_mapping'),
                SyncPreviewRemediationActionability::ViewOnly => __('sync_preview.actions.view_mapping'),
                default => null,
            },
            actionUrl: in_array($actionability, [
                SyncPreviewRemediationActionability::ActionAvailable,
                SyncPreviewRemediationActionability::ViewOnly,
            ], true)
                ? ($actionUrlOverride ?? $context->fieldMappingUrl())
                : null,
            statusMessage: $this->statusMessageFor($actionability),
        );
    }

    private function connectorSetupDestination(
        SyncPreviewPresentationContext $context,
        SyncPreviewRemediationActionability $actionability,
    ): SyncPreviewRemediationDestinationPresentation {
        return new SyncPreviewRemediationDestinationPresentation(
            area: SyncPreviewRemediationArea::ConnectorSetup,
            actionability: $actionability,
            label: __('sync_preview.remediation.connector_setup'),
            actionLabel: $actionability === SyncPreviewRemediationActionability::ActionAvailable
                ? __('sync_preview.actions.configure_adobe')
                : null,
            actionUrl: $actionability === SyncPreviewRemediationActionability::ActionAvailable
                ? $context->connectorSetupUrl()
                : null,
            statusMessage: $this->statusMessageFor($actionability),
        );
    }

    private function noEditSurfaceDestination(SyncPreviewRemediationArea $area): SyncPreviewRemediationDestinationPresentation
    {
        return new SyncPreviewRemediationDestinationPresentation(
            area: $area,
            actionability: SyncPreviewRemediationActionability::NoEditSurface,
            label: __('sync_preview.remediation.'.$area->value),
            actionLabel: null,
            actionUrl: null,
            statusMessage: __('sync_preview.status.no_edit_surface'),
        );
    }

    private function productContextDestination(
        SyncPreviewPresentationContext $context,
        string $productId,
    ): SyncPreviewRemediationDestinationPresentation {
        return new SyncPreviewRemediationDestinationPresentation(
            area: SyncPreviewRemediationArea::ProductData,
            actionability: SyncPreviewRemediationActionability::ViewOnly,
            label: __('sync_preview.remediation.product_context'),
            actionLabel: __('sync_preview.actions.open_product'),
            actionUrl: $context->productViewUrl($productId),
            statusMessage: null,
        );
    }

    private function statusMessageFor(SyncPreviewRemediationActionability $actionability): ?string
    {
        return match ($actionability) {
            SyncPreviewRemediationActionability::PermissionRequired => __('sync_preview.status.permission_required'),
            SyncPreviewRemediationActionability::NoEditSurface => __('sync_preview.status.no_edit_surface'),
            SyncPreviewRemediationActionability::CurrentConfigurationChanged => __('sync_preview.status.configuration_changed'),
            default => null,
        };
    }
}
