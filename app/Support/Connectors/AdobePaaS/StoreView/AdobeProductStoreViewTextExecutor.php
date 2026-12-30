<?php

namespace App\Support\Connectors\AdobePaaS\StoreView;

use App\Enums\LocalizedProductField;
use App\Enums\SyncLiveOutcome;
use App\Models\ExternalRecordLink;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Services\Localization\ChannelTexts;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContext;
use App\Support\Connectors\AdobePaaS\AdobePaaSRequestContextFactory;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionConfiguration;
use App\Support\Connectors\AdobePaaS\AdobeProductExportExecutionMetadata;
use App\Support\Connectors\AdobePaaS\AdobeProductExportLiveRunContext;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductExternalRecordLinkGuard;
use App\Support\Connectors\AdobePaaS\Command\AdobeProductRemoteStateClient;
use App\Support\Connectors\AdobePaaS\Product\AdobeProductDocument;
use App\Support\Connectors\AdobePaaS\Product\AdobeProductDocumentReader;
use App\Support\Connectors\AdobePaaS\Product\AdobeProductDocumentReadException;
use App\Support\Connectors\AdobePaaS\Semantic\AdobeProductExportSemanticResult;
use App\Support\Sync\EffectiveFieldMappingResolver;
use App\Support\Sync\Live\SyncLiveConsequentialWriteGate;
use App\Support\Sync\Live\SyncLiveFinding;
use App\Support\Sync\Live\SyncLiveProductExecutionResult;
use App\Support\Sync\Preview\ProductExecutionAggregate;

/**
 * Writes the texts of a product in the language of each chosen store view, after the product itself is known to be in Magento
 * (docs/03-DOMAIN_MODEL.md, E12, "Magento localized content contexts").
 *
 * Only texts that really exist in that language are sent: no text of another language, and an empty one is left as it is.
 */
final class AdobeProductStoreViewTextExecutor
{
    public function __construct(
        private readonly AdobePaaSRequestContextFactory $contextFactory,
        private readonly AdobeProductExternalRecordLinkGuard $linkGuard,
        private readonly AdobeProductDocumentReader $documentReader,
        private readonly AdobeProductRemoteStateClient $remoteStateClient,
        private readonly ChannelTexts $channelTexts,
    ) {}

    /** @param array<string, mixed> $snapshot */
    public function executeAfterProduct(
        ProductExecutionAggregate $aggregate,
        array $snapshot,
        AdobeProductExportSemanticResult $semanticResult,
        SyncLiveProductExecutionResult $currentResult,
        bool $primaryStepApplied,
        AdobeProductExportLiveRunContext $runContext,
        SyncLiveConsequentialWriteGate $writeGate,
    ): SyncLiveProductExecutionResult {
        $configuration = $snapshot['connector_execution_configuration'] ?? [];
        $locales = AdobeProductExportExecutionConfiguration::storeViewLocalesFrom(is_array($configuration) ? $configuration : []);

        if ($locales === [] || ! $primaryStepApplied) {
            return $currentResult;
        }

        $texts = $this->textsByLocale(
            $aggregate,
            $snapshot['field_mappings'] ?? [],
            $runContext->metadata->forSemanticResult($semanticResult),
            $runContext->workspaceId,
            $runContext->connectorAccountId,
        );
        $main = $this->contextFactory->create($runContext->workspaceId, $runContext->connectorAccountId);
        $findings = [];
        $failed = false;
        $link = null;

        foreach ($locales as $storeCode => $locale) {
            $desired = $texts[$locale] ?? [];

            if ($desired === [] || $storeCode === $main->storeCode) {
                continue;
            }

            $link ??= $this->trustedLink($aggregate, $semanticResult, $runContext);
            $reason = $link === null
                ? 'store_view_trusted_link_required'
                : $this->write(
                    new AdobePaaSRequestContext($main->baseUrl, $storeCode, $main->credentials),
                    trim((string) $link->external_identifier),
                    trim((string) $link->external_record_discriminator),
                    $desired,
                    $writeGate,
                );
            $applied = in_array($reason, ['store_view_texts_already_match', 'store_view_texts_verified'], true);
            $failed = $failed || ! $applied;
            $findings[] = new SyncLiveFinding(
                code: $applied ? 'store_view_texts_applied' : 'store_view_texts_not_applied',
                subject: $storeCode,
                context: ['reason_code' => $reason, 'locale' => $locale, 'attributes' => array_keys($desired)],
            );
        }

        return new SyncLiveProductExecutionResult(
            outcome: $failed && $currentResult->outcome === SyncLiveOutcome::Synchronized ? SyncLiveOutcome::Partial : $currentResult->outcome,
            findings: [...$currentResult->findings, ...$findings],
        );
    }

    /** @param array<string, string> $desired by attribute code */
    private function write(
        AdobePaaSRequestContext $context,
        string $sku,
        string $entityId,
        array $desired,
        SyncLiveConsequentialWriteGate $writeGate,
    ): string {
        $before = $this->read($context, $sku, $entityId);

        if ($before === null) {
            return 'store_view_pre_read_failed';
        }

        $changed = array_filter($desired, fn (string $text, string $code): bool => ! $this->matches($before, $code, $text), ARRAY_FILTER_USE_BOTH);

        if ($changed === []) {
            return 'store_view_texts_already_match';
        }

        if (! $writeGate->permitsConsequentialWrite() || ! $writeGate->permitsProductExecution()) {
            return 'store_view_write_gate_closed';
        }

        [$answer] = $this->remoteStateClient->putStoreViewTexts($context, $sku, $changed);
        // A refusal has a cause a person can remove, usually a required attribute that is empty in Magento.
        $unverified = $answer !== null && $answer->statusCode >= 400 && $answer->statusCode < 500
            ? 'store_view_write_rejected'
            : 'store_view_write_unverified';

        // The answer of a write is not proof, whatever it says: only the product read back is.
        $after = $this->read($context, $sku, $entityId);

        if ($after === null) {
            return $unverified;
        }

        foreach ($changed as $code => $text) {
            if (! $this->matches($after, $code, $text)) {
                return $unverified;
            }
        }

        return 'store_view_texts_verified';
    }

    private function read(AdobePaaSRequestContext $context, string $sku, string $entityId): ?AdobeProductDocument
    {
        try {
            $document = $this->documentReader->readWithContext($context, $sku);
        } catch (AdobeProductDocumentReadException) {
            return null;
        }

        return $document->sku === $sku && (string) $document->logicalEntityId === $entityId ? $document : null;
    }

    private function matches(AdobeProductDocument $document, string $code, string $text): bool
    {
        $value = $document->externalValue($code)['value'];

        return is_string($value) && str_replace("\r\n", "\n", $value) === str_replace("\r\n", "\n", $text);
    }

    /**
     * @param  list<array<string, mixed>>  $fieldMappings
     * @return array<string, array<string, string>> texts by attribute code, by language
     */
    private function textsByLocale(
        ProductExecutionAggregate $aggregate,
        array $fieldMappings,
        AdobeProductExportExecutionMetadata $metadata,
        string $workspaceId,
        string $connectorAccountId,
    ): array {
        $codes = [];

        foreach (EffectiveFieldMappingResolver::forAttributeSet($fieldMappings, $metadata->selectedAttributeSetId) as $mapping) {
            $code = (string) ($mapping['external_field_key'] ?? '');

            // An attribute with one value for the whole Magento would be overwritten for every language.
            if ($metadata->attributeByCode($code)?->scope === 'store') {
                $codes[(string) $mapping['field_binding_id']] = $code;
            }
        }

        $product = Product::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->find($aggregate->productId);

        if ($codes === [] || $product === null) {
            return [];
        }

        $this->channelTexts->lay($workspaceId, $connectorAccountId, [$product]);
        $texts = [];

        foreach (FieldBinding::withoutWorkspaceScope()->whereIn('id', array_keys($codes))->get() as $binding) {
            $path = (string) $binding->storage_path;
            $field = str_starts_with($path, 'products.') ? LocalizedProductField::tryFrom(substr($path, strlen('products.'))) : null;

            if ($field === null) {
                continue;
            }

            foreach ($product->getAttribute($field->translationsColumn()) as $locale => $text) {
                if (is_string($text) && trim($text) !== '') {
                    $texts[$locale][$codes[(string) $binding->id]] = $text;
                }
            }
        }

        return $texts;
    }

    private function trustedLink(
        ProductExecutionAggregate $aggregate,
        AdobeProductExportSemanticResult $semanticResult,
        AdobeProductExportLiveRunContext $runContext,
    ): ?ExternalRecordLink {
        foreach ($semanticResult->operations as $operation) {
            $lookup = match ($operation->operation) {
                'configurable_parent' => $this->linkGuard->resolveTrustedParentLinkBySubject(
                    $runContext->workspaceId,
                    $runContext->connectorAccountId,
                    (int) $aggregate->productId,
                ),
                'simple_product' => $this->linkGuard->resolveTrustedVariantLinkBySubject(
                    $runContext->workspaceId,
                    $runContext->connectorAccountId,
                    (string) ($operation->context['variant_id'] ?? ''),
                ),
                default => null,
            };

            if ($lookup !== null) {
                return $lookup->isTrusted() ? $lookup->link : null;
            }
        }

        return null;
    }
}
