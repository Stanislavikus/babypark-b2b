# Master Brand Entity — 2026-10-07

> **STATUS: [Resolved — effective on merge with explicit Product Owner `OK merge`] — 2026-10-07**
>
> Base: `origin/develop @ 405738c1401ce7a450cda190218e3276a04f8636`.
>
> This decision implements the Brand normalization work explicitly deferred by
> `MASTER_PRODUCT_CARD_UX_CONVERGENCE_2026_10_05.md`.

## Goal

Replace free-text Product Brand with one workspace-owned Master Brand entity without
creating dual authority, without conflating Brand with manufacturer/provider vendor
labels, and without weakening source-owned Product rules.

## Research-first / integration-first gate

No drop-in free Brand module was found that fits BabyPark's Laravel/Filament domain
without importing a second e-commerce backend.

| Candidate | Functionality | License | Activity | Upgrade | Integration | Tenant isolation | Verdict |
|---|---|---|---|---|---|---|---|
| Existing BabyPark `TagManager` + Filament native relation actions | PARTIAL | PASS | PASS | PASS | PASS | PASS | ADAPT pattern |
| Lunar `lunarphp/filament` 2.0 alpha | PASS for ready Brand form/table, FAIL as isolated Brand dependency | PASS — MIT | PASS | PARTIAL — alpha | FAIL — requires PHP ^8.4 + `lunarphp/core` commerce domain | PARTIAL | REJECT as dependency; REFERENCE only |
| TomatoPHP `filament-ecommerce` | PASS as full commerce suite, FAIL as isolated Brand module | PASS — MIT | PASS | PARTIAL | FAIL — owns Products/Orders/CMS/settings and adds broad dependencies | PARTIAL | REJECT as dependency; REFERENCE only |
| Generic Filament/Laravel Brand package search | FAIL — no mature isolated Brand module found | UNKNOWN/PASS varies | FAIL/PARTIAL | UNKNOWN | FAIL | UNKNOWN | REJECT |

The shortest safe path is therefore a native Brand aggregate built from existing
BabyPark workspace/model/Filament patterns. No new production dependency is authorized.

## Resolved semantic boundary

- **Brand** is the commercial Master brand.
- **Manufacturer** remains a separate Platform Library concept.
- Shopify `vendor`, Magento `manufacturer`, marketplace party labels and similar
  provider fields are not automatically Brand.
- Similar names never establish provider identity/mapping.

## Cardinality and authority

- Workspace owns many Brands.
- Product owns `0..1 Brand`.
- `products.brand_id` is the only persisted Product→Brand authority after migration.
- The legacy `products.brand` string column is removed after deterministic backfill.
- No writable compatibility mirror is retained.

The canonical `brand` field remains text-semantic to channels/readers, but its storage
becomes `Relation / products.brand_id`; projection resolves the related Brand name.

## Brand v1 fields

- `id` UUID;
- `workspace_id`;
- `name`;
- optional `logo_media_asset_id` referencing an existing same-workspace Original image `MediaAsset`;
- optional `short_description`;
- `is_active`;
- timestamps.

Brand v1 does not create a second media subsystem. The Brand page may select an existing Original image as its logo; upload/edit/rendition/background-removal workflows remain owned by the existing Media capability. Banner, SEO and landing-page media remain out of scope.

## Identity / names

Brand identity is the internal UUID only. `name` is a merchant-visible label and is never used
as identity or as proof that two Brands are the same. Lunar's current Brand model provides an
independent reference for the same separation: Product stores `brand_id`, while Brand `name` is
not a unique identity key.

No fuzzy or normalized merge is authorized:

- no lowercase/case folding as identity;
- no edit distance;
- no aliases;
- no transliteration;
- no provider-name matching.

For merchant usability, creating a second Brand with the **exact same label** in one workspace is rejected by the governed writer. Brand creation is serialized by the existing workspace row lock, so concurrent creates cannot both pass the exact-label check. This is a duplicate guard, not identity: UUID remains the only identity, while case/accent variants remain separate UUID Brands.

Migration materializes one Brand per **exact legacy label** in a workspace. Distinct case/accent
labels remain distinct Brand IDs unless a merchant later performs an explicit governed merge.
Leading/trailing whitespace is treated as ambiguous legacy data and migration fails closed rather
than silently trimming it.

Production audit on the resolved base found 54 Products with non-empty Brand, 6 exact workspace
labels and 0 whitespace anomalies, so current production data is eligible for deterministic backfill.

## Migration contract

Migration order is governed:

1. preflight legacy Brand labels and field bindings;
2. create `brands`;
3. add nullable `products.brand_id`;
4. materialize one Brand per exact admitted legacy label;
5. backfill Product `brand_id`;
6. verify no non-empty legacy Brand remains unbound;
7. add the tenant-safe Product→Brand FK;
8. update the canonical system Brand FieldBinding from
   `Column/products.brand` to `Relation/products.brand_id`;
9. drop legacy `products.brand`.

If any extra/custom FieldBinding still references `products.brand`, migration stops
instead of dropping a column that another binding claims to own.

Rollback reconstructs the legacy Brand string from the current related Brand name before
dropping `brand_id` / `brands`.

## Source-owned Products

Existing source authority remains unchanged:

- a Product/Variant carrying 1C ownership cannot change Product→Brand assignment through
  Master UI;
- Brand management must not become a bypass around this rule;
- in v1, renaming a Brand referenced by any source-owned Product fails closed.

Deactivating a Brand does not rewrite source-owned Product data and does not remove
existing Product assignments.

A later explicit authority decision may introduce source-label ↔ Master-Brand mapping.
This v1 does not guess it.

## Active / inactive semantics

`is_active` controls availability for new Master assignments and inline creation/search.
New Product assignment rechecks the Brand as active under transaction lock order
`Workspace -> Brand` before Product insert; concurrent deactivation therefore wins or the
assignment wins, but no Product can be newly attached after the Brand has become inactive.

Deactivation:

- does not deactivate Products;
- does not clear existing Product assignments;
- does not hide Products from B2B by itself;
- does not issue provider writes;
- existing Products continue to display the Brand name.

## Product UX

Master Product card:

- replace free-text Brand with a searchable Brand select;
- active workspace Brands are selectable;
- inline Brand creation is available using the existing Filament
  `createOptionForm/createOptionUsing` pattern;
- source-owned Product Brand assignment stays disabled;
- create-page Brand selection works before the Product itself is persisted.

Brand management page:

- standard Filament resource/list/create/edit;
- name, short description, active state;
- optional reference to an existing same-workspace Original image as logo;
- Product count;
- activate/deactivate;
- no Brand-specific upload/rendition workflow, SEO or provider mapping in this slice.

Physical populated-Brand deletion/reassignment is deferred to a separate lifecycle
capability. This slice must not silently cascade Product assignments.

## Read / filter / export cutover

After migration no production consumer may read `products.brand`.

Consumers must project Brand through the relation, including:

- Product admin tables/infolists;
- B2B catalogue search/filter/sort;
- Sync Preview/Live worklist search;
- Preview identity presentation;
- completeness/readiness;
- channel field projection.

Brand filters use Brand UUIDs as their state/URL values and render Brand names only as labels.
No filter or assignment path uses Brand name as identity.

## Provider projection

The canonical field `brand` remains a text value for outbound field mapping. Relation
storage resolves to Brand `name`, never Brand UUID.

No provider Brand mapping/identity table is created in this campaign.

## Architecture invariants

> **BrandHasSingleMasterAuthority** — Product Brand authority is `brand_id`; no independently editable legacy string remains.

> **BrandIsNotManufacturerOrVendor** — provider party/manufacturer labels never become Brand without explicit governed mapping.

> **SourceOwnedBrandAssignmentIsReadOnly** — Brand entity normalization does not weaken 1C Product authority.

> **BrandRelationIsWorkspaceIsolated** — cross-workspace Product→Brand links are impossible at database and service boundaries.
>
> **NewBrandAssignmentRequiresActiveBrand** — new Product→Brand assignment is authorized only while the exact same-workspace Brand is active, rechecked under the governed transaction lock.

## Amendment 2026-12-22 — explicit Brand correspondence [Proposed, effective on merge with owner OK]

This implements the «later explicit authority decision» named above. Brand identity stays the
UUID, and equal names are only a suggestion that the merchant confirms.

- **Source → Brand.** `source_brand_mappings` stores one merchant-confirmed pair per data
  source: external brand id (for Odoo `brand_odoo_id`) → `brand_id`. A new Brand is created
  only when the merchant chooses it. A confirmed pair sets the Brand of new cards and fills
  linked Products without a Brand. It never replaces a Brand that is set, never changes a
  1C-owned Product and never assigns an inactive Brand.
- **Brand → channel.** The merchant maps the `brand` field to a channel field by hand, for
  example Magento `manufacturer`. No channel field is treated as Brand by its name.
  For a text field the Brand name is sent. For a Magento `select` the existing field option
  mapping is used, with the Brand UUID as `internal_option_key`; a Brand without a mapped option gives
  `missing_option_mapping`, and its name is never sent as an option value.
- The connector does not add attributes to attribute sets. It adds a missing option only by the
  explicit action below.

## Amendment 2026-12-22 (2) — add missing Brands to Magento [Proposed, effective on merge with owner OK]

Akeneo and Sales Layer connectors add unknown values to a Magento list during the transfer.
Here the merchant confirms them first, because an added value is visible to the whole store.

- «Додати відсутні бренди» on the option page of a field mapped to Brand lists active Brands that
  have neither a mapping nor an equal name in Magento. Brands with Products that are not archived are preselected
  (drafts are transferred too),
  up to 25 per request. Transfers never add options.
- Permissions are those of E13a (remote Magento actions) plus `manage_sync_mappings`.
- Under the account operation lock the current options are read first, both Admin and store view
  labels. One option with the same name is mapped and nothing is written; several are left to the merchant.
- Each write is recorded in `channel_option_creations` before it is sent. The result is decided
  only by reading the options again, never by the write answer, so a lost answer cannot produce a
  duplicate. No answer, no access, throttling or a server error stops further writes.
- Magento may finish a request after a timeout or a server error. If the value is not visible yet, the
  result stays unknown and the same name is not sent again for 15 minutes; the next attempt reads the list first.
- A confirmed option is mapped in every attribute set of the same configuration that maps this
  field to Brand. A pair chosen by the merchant is never replaced, also when it
  is chosen while this action runs.
- Existing options are never renamed, reordered or deleted. Only Brand is in scope; other list
  fields need their own decision.

## Amendment 2026-12-22 (3) — source values that are not brands [Proposed, effective on merge with owner OK]

Source catalogues keep service notes («Снято») and common words («Комбинезон») in the brand field.
Google Merchant Center gives the same rule: send a brand only when it is known, otherwise leave it empty.

- For each source brand the merchant can choose «Не бренд». It is stored in `source_brand_mappings`
  as a row without `brand_id`. Such a value is never suggested, never created by «Create all missing» and
  never given to a Product, so it cannot reach a channel.
- The decision belongs to the name it was made for. If the source renames that record, the value is
  shown as undecided again.
- Products that already have a Brand are not changed. The platform has no word list: the merchant decides.

## Amendment 2026-12-27 — country, official site, trusted addresses and their search

Approved by the owner on 2026-12-27 (ADR-110). It adds to «Brand v1 fields»; identity, ownership and assignment stay as they are.

- **Fields.** `country_code` (ISO 3166-1, where the brand comes from, not where goods are made) and `website_url` (the address for buyers).
- **Trusted addresses.** `brand_sources` keeps the addresses of the manufacturer: a host, optionally one section of it, the language,
  why it was proposed, the state and who decided. `BrandSourceRegistry::confirms()` is the only answer to «is this page from the
  manufacturer»: the same host or its subdomain, a section by whole parts of the path, the most exact address decides. Only
  `confirmed` counts. `rejected` is kept, so the address is not proposed again. Shops and distributors carry the name of a brand
  too, so the name in an address is no proof.
- **Accepting the site** decides only this address. Sites it links to stay proposals until a person decides (ADR-111).
- **Search.** `BrandLookupService` asks up to two models of different providers through the AI gateway, giving the name and a few products, and
  opens the sites through the protected transport. «Certain» means: both named one site (after redirects) and one country, and the
  opened site names the brand in its domain or title. A brand whose country and site are filled is searched for logos without a paid request.
  When no site fits the products, the country is proposed only if both models name it: one model alone may speak of a namesake.
- **Decisions of people.** Found data waits in `brand_lookups` and changes no brand. Filled fields are not proposed.
  A proposal is written only by its own button; saving other fields of the card does not accept or refuse it.
- **Logo.** Only pictures the site presents as its logo are offered, at most three, and always chosen by a person. The file enters
  the media library only when it is chosen.
- **SVG** is accepted wherever an original image is. It is turned into a PNG up to 1000 px by `rsvg-convert` and the SVG
  is not stored; files with entities are refused. This replaces the rule «SVG not admitted» of `MASTER_ASSETS_V1_CORE_2026_10_08.md`.
  A server without `rsvg-convert` refuses SVG with the earlier message.

### Sites by category

Approved by the owner on 2026-12-27 (ADR-111).

- **Whose categories.** Only `Category` of the platform. Categories of a store or a supplier are not used here.
- **Which address serves a product.** `BrandSiteRules`: the address of its category, then that of the nearest category above, then
  the common one. `BrandSourceRegistry::confirms()` and `sites()` take the category of the product.
- **Two separate choices.** `takes_facts`: characteristics may be taken from the address. `for_buyers`: the address is the site of
  products of these categories. The common site for buyers is `brands.website_url`. One category has at most one address for buyers.
- **Check against the products.** The text of the opened page is compared with names of products of the brand in that category. The
  result is shown beside the proposal; without a match the brand does not enter the mass acceptance.
- **Mass acceptance** covers brands where both models agree and the site fits the products. It has an undo for 60 minutes, which leaves
  out brands changed since.
- **Channels.** The fields `brand_country`, `brand_website` and `brand_product_website` are read-only product fields calculated from
  the brand. They are mapped like any other field; nothing is sent until a merchant maps them. A country is sent through the
  mapping of values. In Magento the site of a product fits a text attribute of the product, whatever module shows it.
