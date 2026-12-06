# BabyPark B2B-SEO — R1 / NAME-01 independent technical review (2026-12-06)

**Status:** AMEND / RESEARCH INPUT. No `[Resolved]`, owner choice, code GO, Odoo WRITE, production operation, provider rotation or timer change is implied.
**Input:** Owner-shared Sonnet R1 update, 2026-12-06 19:43, on naming, sanitized rehearsal, credential rotation timing, Google Sheets and timers.
**Independently checked:** current `develop` contract and Magento evidence; current official Adobe Commerce URL redirect documentation and Odoo vendor purchasing documentation. Exact Odoo version/deployment has NOT been verified.

## NAME-01: design promising, automatic Odoo name write NOT approved

Sonnet's option C suggests (1) immutable supplier name, (2) AI-proposed canonical SaaS name confirmed before publication, (3) approved name written back as internal Odoo name. This may match owner preference but requires authority/identity/product-lifecycle resolution.

1. `docs/reviews/MASTER_PRODUCT_WORKSPACE_IMPLEMENTATION_CONTRACT_2026_09_30.md`: lines 38–40 say SKU/GTIN are business identifiers, not system identity, and source references are distinct; lines 59–65 say accepted values vs proposals and ERP-owned fields need explicit source-authority decision. **Do not state “orders and reconciliation are by SKU, not by name” as a complete domain invariant.** Invariant is stable internal Product/Variant identity and confirmed external identity; order snapshots remain governed.
2. `docs/reviews/MASTER_PRODUCT_CARD_UX_CONVERGENCE_2026_10_05.md`: lines 51–54 say actual URL belongs to channel/destination/store/locale, and duplicate Product names are allowed. Product.name ≠ automatically URL key or SEO title/meta.
3. `docs/connectors/adobe-commerce/MAGENTO_V1_PRODUCT_FIELD_MATRIX.md`: lines 84–86 verify name update/restore on an existing remote Magento product; line 31 states Product CREATE unsupported; remote Magento name WRITE does **not** certify Odoo WRITE, name-to-URL automatic recomputation, any store-view update or arbitrary product field.
4. Adobe Commerce official automatic redirect docs, updated 2026-10-08: https://experienceleague.adobe.com/en/docs/commerce-admin/marketing/seo/url-rewrites/url-redirect-product-automatic ; redirect on `url_key` depends on configuration and explicit behavior, should not infer from a name change.
5. Odoo purchasing/vendor docs: https://www.odoo.com/documentation/19.0/applications/inventory_and_mrp/purchase/manage_deals/rfq.html ; vendor-specific product code/related seller information is a supported concept, but owner Odoo version/schema/modules unverified; 3rd-party import examples may not match installed standard behavior.

**Proposed 4-semantics candidate:**
- Supplier-specific raw name/code/source record, exact source and supplier identity, immutable observed evidence (may be per supplier and variant);
- Approved canonical Master Product name (workspace source authority, current revision);
- Locale/store/channel contextual SEO/H1/meta title proposal and accepted publication output (not a second Master identity);
- Separate Odoo internal ERP name with explicit future governed write-back contract/authority/acknowledgment (not part of Magento V1 certification).

**Owner NAME-01 choice should remain OPEN.** Sonnet to propose scenarios for new Product, existing ERP-owned Product, multiple suppliers, two locales, already-indexed Magento URLs, changed brand/model, and missing external identity. No blind write-back, no guessed matching by similar SKU or title.

## Rehearsal copy: recommended conditional GO, NOT free test execution

- On shared rehearsal host, Sonnet reported 2 vCPU, ~3.9 GB physical RAM, ~15 GB free disk; isolated container with `network=none`, 1 CPU, <=1.5GB memory, PIDs and filesystem controls is a **proposed research environment**, not proof safe runtime.
- Copy must be secrets-sanitized **before landing on rehearsal**; preserve original + immutable archive, use derivation hash manifest, exclude credentials/logs, prevent production DB mount/secrets access, run offline synthetic/mocked tests only after independent verification and separate approval.
- Never run unverified legacy pytest: Sonnet reports paid live DataForSEO requests.

## Urgent security dissent

Sonnet reports exposed DataForSEO credential material in tool output and static OpenAI/Google secrets in code; owner statement as relayed by Sonnet suggests rotation “after production implementation.” **That delay is not an acceptable default risk posture.** Recommend prompt credential inventory, rotation/revocation of active credentials with bounded operational change control and a provider billing/access audit; do not place live credentials in rehearsal or shared reports. Existing dependent consumers need a continuity plan; if rotation is deferred, record an explicit owner risk exception and reason, not “safe until implementation.”

## Google Sheets and timers

- Google Sheets: static code+Composer inventory can start R1; actual sheet headers/statuses/workflow semantics may drift, so perform minimally scoped read-only metadata validation where authorized, with no product data or credential export. Not a blocker for static analysis; mark `BLOCKED_ACCESS` if no supported source.
- Timer issue: separate read-only diagnosis already independently corroborated: Google Drive service failed and entrypoint absent, four scheduled units remain. No automatic disable and no silent script repair. An explicit narrowly scoped owner GO can permit backup/dependency checks, disable only four timers, and verify/re-enable rollback.

**Review verdict:** R1 static audit GO; NAME-01 decision OPEN / AMEND; sanitized rehearsal copy conditional GO recommended, no real paid tests; credential rotation requires urgent independent decision; timer disable separate owner authorization.
