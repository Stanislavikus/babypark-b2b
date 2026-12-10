<?php

namespace App\Support\Connectors\AdobePaaS\Command;

use App\Models\Product;
use App\Models\ProductVariant;

final class AdobeProductRemoteDeleteSubjectResolver
{
    public function __construct(
        private readonly AdobeProductExternalRecordLinkGuard $linkGuard,
    ) {}

    public function resolve(
        string $workspaceId,
        string $connectorAccountId,
        Product $product,
    ): AdobeProductRemoteDeleteSubjectResolution {
        $parentLookup = $this->linkGuard->resolveTrustedParentLinkBySubject(
            $workspaceId,
            $connectorAccountId,
            (int) $product->id,
        );

        if ($parentLookup->isAmbiguous()) {
            return AdobeProductRemoteDeleteSubjectResolution::ambiguous('ambiguous_parent_identity_links');
        }

        if ($parentLookup->isTrusted() && $parentLookup->link !== null) {
            $sku = trim((string) $parentLookup->link->external_identifier);

            if ($sku === '') {
                return AdobeProductRemoteDeleteSubjectResolution::notResolvable('trusted_link_sku_missing');
            }

            return AdobeProductRemoteDeleteSubjectResolution::resolved(new AdobeProductRemoteDeleteSubject(
                link: $parentLookup->link,
                sku: $sku,
                isConfigurableParent: true,
                isConfigurableChild: false,
            ));
        }

        $variants = ProductVariant::withoutWorkspaceScope()
            ->where('workspace_id', $workspaceId)
            ->where('product_id', $product->id)
            ->orderBy('id')
            ->get();

        $trustedVariantLinks = [];

        foreach ($variants as $variant) {
            $lookup = $this->linkGuard->resolveTrustedVariantLinkBySubject(
                $workspaceId,
                $connectorAccountId,
                (string) $variant->id,
            );

            if ($lookup->isAmbiguous()) {
                return AdobeProductRemoteDeleteSubjectResolution::ambiguous('ambiguous_variant_identity_links');
            }

            if ($lookup->isTrusted() && $lookup->link !== null) {
                $trustedVariantLinks[] = $lookup->link;
            }
        }

        if ($trustedVariantLinks === []) {
            return AdobeProductRemoteDeleteSubjectResolution::notResolvable('trusted_link_required');
        }

        if (count($trustedVariantLinks) > 1) {
            return AdobeProductRemoteDeleteSubjectResolution::ambiguous('multiple_trusted_variant_links');
        }

        $link = $trustedVariantLinks[0];
        $sku = trim((string) $link->external_identifier);

        if ($sku === '') {
            return AdobeProductRemoteDeleteSubjectResolution::notResolvable('trusted_link_sku_missing');
        }

        $isConfigurableChild = $variants->count() > 1;

        return AdobeProductRemoteDeleteSubjectResolution::resolved(new AdobeProductRemoteDeleteSubject(
            link: $link,
            sku: $sku,
            isConfigurableParent: false,
            isConfigurableChild: $isConfigurableChild,
        ));
    }
}
