# docs/README.md

# Project Documentation Map

This folder contains the minimum set of documents required to guide product decisions,
architecture and AI-assisted development.

The goal of documentation is not to replace product development.

The goal is to prevent wrong architectural decisions and make implementation faster,
clearer and more consistent.

The platform must remain enterprise-grade under the hood while staying simple enough
for a non-technical user to operate without special training.

---

## CAPABILITIES.md and DECISIONS.md

Read both first. `CAPABILITIES.md` lists what the platform already has: screens, services, data, state and the decision behind
each. `DECISIONS.md` lists what the owner approved, proposed or replaced, and links to the full texts described below.
They are indexes: details stay in the linked documents.

---

## 00-WHY.md

Explains why the platform exists.

This document defines the core belief:

- businesses should focus on selling products, not adapting product data to different systems;
- product information should be maintained once and reused everywhere;
- even a one-person business should have access to enterprise-grade product management
  without enterprise complexity.

This file should remain high-level and stable.

It should not describe database tables, UI screens or implementation details.

---

## 01-PRODUCT_VISION.md

Explains what the platform is being built to do.

This document defines:

- the first practical value of the platform;
- company workspace;
- native B2B catalogue / sales channel;
- native B2B storefront with grid, list and table views;
- how a business can register, add or import products, share a catalogue link
  and receive orders;
- how a small merchant can move from Excel / Google Sheets to a focused
  customer-facing product storefront without building a separate website;
- category navigation, search, sorting and basic filters as part of the B2B
  catalogue and storefront experience;
- product readiness profiles instead of gamification (B2B Ready, Google Feed Ready,
  SEO Ready, Export Ready, Order Ready);
- smart import with header normalization and guided field mapping;
- quick import mode vs advanced import mode;
- workspace-specific import mapping memory (workspace_import_aliases);
- progressive product onboarding — start with a name, enrich later;
- pricing model including base price, sale price, cost price, margin,
  customer-specific prices, customer group prices and future quantity tiers;
- availability model and soft stock control;
- out-of-stock order policy (allow / allow with warning / block / treat as preorder);
- minimal TTL-based soft reservation engine as an internal architectural safeguard
  during checkout and order submission — hidden from the merchant UI;
- orders with snapshots, order status and payment status as separate fields;
- notification channels for new orders;
- future online payment through hosted payment gateways;
- connector-based growth;
- reference-client validation (pilots validate; they do not define the platform);
- what belongs to the product;
- what does not belong to the product;
- MVP scope and future direction.

**Open decisions still requiring resolution:**

- Catalogue URL model (platform.com/slug vs slug.platform.com vs custom domain);
- Wholesale pricing meaning (price type vs customer group price vs tier vs discount rule).

This is the main product document.

It explains product value, user journey and product boundaries.

It should not define detailed database tables or implementation rules.

---

## 02-ATTRIBUTE_DICTIONARY.md

Defines the controlled system for product fields.

This document exists to prevent the platform from becoming a chaotic collection
of hardcoded columns, import-specific fields, marketplace-specific fields
and one-off customer-specific logic.

This document describes:

- **Product Fields** as the user-facing UI concept;
- **Attribute Dictionary** as the internal architecture concept;
- three attribute levels: system attributes, platform attribute library,
  workspace custom attributes;
- assignment level rules: Product-Level, Variant-Level, Both;
- initial system attribute seed split by assignment level;
- platform attribute library seed (color, size, material, weight, etc.);
- workspace custom attributes scoped strictly to workspace_id;
- field creation from the product card through an anti-duplication mini-wizard;
- import aliases stored as database data, not hardcoded in import scripts;
- ImportHeaderNormalizer service — normalization steps before alias matching;
- smart import matching priority chain: exact code → normalized global alias →
  normalized localized label → saved workspace-specific historic mapping;
- fuzzy suggestion and manual mapping fallback;
- workspace_import_aliases as tenant-isolated memory for confirmed import headers —
  must never pollute global system or library aliases;
- product types / templates (Basic Product as default, hidden from user in MVP);
- product readiness profiles instead of gamification;
- attribute structure definition schema;
- attribute code specifications and generation rules;
- supported data types for MVP and future extension;
- JSONB localization mandate: if is_localizable = true, values stored as JSONB
  translation objects — flat string overwrites are prohibited;
- attribute groups for UI rendering;
- attribute scope: system, platform library, workspace custom;
- channel mapping protection — core tables must never contain
  google_title, rozetka_price or similar channel-specific columns;
- calculated fields (margin_percentage, b2b_readiness_status) must not be stored
  as editable attribute value rows;
- cost_price strictly classified as internal information — excluded from
  customer-facing storefront by default;
- editing permissions and roles — **[Resolved — Field creation governance and role tiers, 2026-12-12]** (`FieldDefinitionGovernance`, `FieldDefinitionMutationService`);
- MVP scope and excluded items.

**Closed decisions:**

- Attribute storage model: hybrid (column-backed core fields + EAV dynamic tables).
- Translation storage: JSONB localization from day one; MVP UI shows primary
  workspace language only; dedicated translation tables are a future migration path.
- Readiness profiles: stored as configuration / seed data, not hardcoded.
- Product type UI: hidden in MVP.
- Category-specific attributes: **[Reopened 2026-12-11]** Magento attribute-set
  scope on FieldMappings (connector layer); product card will show fields for the
  product’s set with AI-suggested values (variant A — three follow-on tasks).
  Master attributes stay workspace-global; see `03-DOMAIN_MODEL.md` → [Resolved —
  Field mapping attribute-set scope, 2026-12-11].

This file must be read before adding any new product field, import column,
connector mapping, export field or B2B-specific product field.

The Attribute Dictionary is the guardrail that prevents product data chaos.

---

## 03-DOMAIN_MODEL.md

Defines the core business entities of the platform.

This document describes:

### Workspace Context

- Workspace (SaaS boundary; user-facing: Company / My Company);
- workspace_id as the technical tenant isolation key;
- workspace isolation rules and application-level scoping requirements.

### Users and Permissions Context

- User;
- WorkspaceUser;
- Role;
- Permission.
- Workspace RBAC physical architecture (Resolved — GAP-026-0): WorkspaceUser-centric
  custom RBAC; explicit `Workspace` authorization; five physical tables; seven atomic
  permissions; anti-lockout on `Workspace` row lock — see `03-DOMAIN_MODEL.md`.
- Workspace RBAC authority cutover (Resolved — GAP-026B-0): narrow Connector/Tax/
  Mapping/Access permission cutover; capability-based connector presentation;
  existing-memberships-only Access; one-time maintenance cutover — see
  `03-DOMAIN_MODEL.md`.

### Product Catalogue Context

- Product (shared product identity and common information);
- ProductVariant (concrete sellable SKU-level unit — 0..N; hidden default in MVP UI);
- ProductType (default: Basic Product, hidden in MVP);
- Category (workspace-owned tree; no global taxonomy in MVP);
- MediaAsset / ProductMedia / VariantMedia (conceptual first-class assets; current runtime is `products.images` JSON);
- Platform Product Capability Baseline (Resolved): heterogeneous catalogues, configurable/variant families, bundle/kit composition as a distinct future capability.

### Attribute Dictionary Context

- AttributeDefinition (schema, validation, behavior profiles);
- Hybrid storage: column-backed core fields + dynamic EAV tables;
- product_attribute_values (product-level dynamic values);
- variant_attribute_values (variant-level dynamic values);
- These two tables must never be merged into a single polymorphic table;
- workspace_import_aliases (tenant-isolated synonym registry for import memory).

### Pricing Context

- PriceList;
- PriceListItem with volume tier support (quantity_min matrix);
- PricingRule (adjustments layered on top of PriceListItem);
- PriceResolver (domain service: resolves final price from variant, customer and quantity).

### Availability Context

- Operational availability cache on ProductVariant
  (available_quantity_cache, availability_status);
- InventoryRecord (transaction ledger for all stock movements);
- InventoryReservation — **resolved as mandatory from MVP** — minimal TTL-based
  soft reservation to prevent overbooking during checkout, order submission
  and payment-awaiting flow; strictly internal, never exposed in merchant UI;
- AvailabilityResolver — net stock formula:
  available_quantity_cache − SUM(pending InventoryReservation.quantity where not expired).

### Customers Context

- Customer (main B2B buyer entity; UI term: Customers / Клиенты);
- CustomerGroup (groups customers for pricing and visibility).

### B2B Channel Context

- B2BChannel (customer-facing catalogue/storefront configuration);
- B2B catalogue as a dynamic projection — not a copied product table;
- B2B storefront display modes: grid, list, table;
- B2B visibility rules.

### Orders Context

- Order (permanent document; parent fulfillment record);
- OrderItem (historical line snapshots — immutable after submission);
- WorkspaceOrderStatusMatrix — JSONB configuration map governing valid
  order_status transitions (allowed_transitions_json) and payment-triggered
  order status changes (payment_triggers_json); seeded for every workspace
  from MVP; no UI editor required in MVP.

### Payments Context

- Payment (payment attempt or transaction reference);
- PaymentGatewayAccount (workspace payment configuration; not required for MVP UI);
- Payment status (unpaid, awaiting_payment, paid, failed, refunded) is strictly
  separate from order status;
- No raw card data stored; hosted payment flows only.

### Connectors and Mappings Context

- ConnectorDefinition (global platform connector type; `direction` is coarse
  platform envelope only);
- ConnectorAccount (workspace-specific connected account);
- SyncConfiguration (account + data_domain + external_context; owns enabled
  semantic operations, selection, schedule state, mappings, revision);
- FieldMapping (direction-neutral semantic correspondence owned by
  SyncConfiguration; first persistence contract resolved — Task 4C-1a, 2026-08-12;
  `field_binding_id` + `external_field_key` minimum slice for `products` domain);
- SyncRun / SyncRunItem (preview/live execution evidence; SyncRunItem =
  business-record outcome; first physical contract resolved — Task 4C-2a);
- ExternalRecordLink (account-scoped internal ↔ external record identity).

Historical note: earlier drafts listed `ImportJob` / `ExportJob` / `SyncJob`
as primary sync entities; superseded by the Sync Domain Rebaseline in
`03-DOMAIN_MODEL.md`.

### Billing Context

- Separate future context; does not affect product, order or payment logic in MVP.

### Domain Services

- ProductCreator, DefaultVariantCreator, AttributeValueWriter, PriceResolver,
  AvailabilityResolver, B2BPublicationChecker, B2BCatalogueProjector,
  B2BStorefrontPresenter, OrderCreator, OrderSnapshotBuilder,
  StockWarningEvaluator, PaymentRequestCreator, PaymentWebhookHandler,
  FieldMappingResolver, ImportHeaderNormalizer.

**Closed decisions:**

- Attribute value storage: separate product_attribute_values and
  variant_attribute_values; polymorphic table strictly forbidden.
- JSONB localization: resolved — all is_localizable = true values stored as JSONB.
- Reservation policy: resolved — InventoryReservation is mandatory from MVP.

**Open decisions still requiring resolution before implementation:**

- Catalogue URL model (must align with 01-PRODUCT_VISION.md open decision);
- Billing scope for MVP.

This file guides database design, Laravel models, service boundaries and domain ownership.

---

## IMPLEMENTATION_GAPS.md

Records known, verified gaps between approved project documentation (00–08) and the actual
state of the codebase on `develop`.

This document describes:

- the authoritative current list of verified implementation gaps between approved
  project documentation and `develop` — see `docs/IMPLEMENTATION_GAPS.md` for every
  open, partially closed, and historically closed gap entry;
- rules for linking temporary workarounds to their GAP entry;
- explicit scope boundaries for Product Fields Foundation, Pricing, Availability,
  Workspace isolation, and Connector work.

Entries here are NOT open product questions. A gap must not be re-litigated as if it were
an open design question.

This file must be read before starting any Foundation implementation task (Product Fields,
Pricing, Availability, Workspace, Connector).

---

## 04-ARCHITECTURE_PRINCIPLES.md

Defines the technical and architectural rules of the platform.

This document explains how the platform must be built through 11 core architectural
mandates and a 22-item Architecture Review Checklist.

### 11 Core Architectural Mandates

1. **SaaS and Workspace Isolation** — workspace_id on every workspace-owned table;
   automated scoping enforced through model scopes, repositories and service layer;
   no manual where('workspace_id', ...) in controllers.

2. **Attribute Dictionary First and Storage Split Rule** — product_attribute_values
   and variant_attribute_values are separate; merging into a single polymorphic
   table is strictly forbidden; JSONB for all is_localizable = true fields.

3. **No Product God Object** — Product, ProductVariant, AttributeDefinition,
   PriceList/PriceListItem, InventoryRecord, B2BChannel, Order/OrderItem,
   Payment and Connector/FieldMapping must remain separate domain concerns.

4. **B2B Storefront Is a Channel, Not a CMS** — no page builder, no blog,
   no theme marketplace, no platform-wide seller discovery.

5. **No Duplicate B2B Product Model** — no b2b_products, storefront_products
   or catalogue_products as editable second sources of truth.

6. **Order and Payment Lifecycle Separation** — order_status and payment_status
   are separate; all order_status transitions validated through
   WorkspaceOrderStatusMatrix; payment webhooks update payment_status first,
   then payment_triggers_json determines order_status change.

7. **Connector Independence** — connectors adapt to the platform; the platform
   core does not adapt to connectors.

8. **Mapping Over Hardcoding** — no hardcoded language string assumptions in
   import/export/matching code; all header matching through normalization,
   AttributeDefinition aliases and FieldMapping.

9. **Configuration Over Custom Code** — no hardcoded workspace-specific or
   client-specific logic; WorkspaceOrderStatusMatrix governs order lifecycle rules.

10. **Reduction of PCI Scope and Payment Liability** — no raw card data;
    hosted payment flows only; webhook signature validation required.

11. **Simple UX Over Visible Enterprise Complexity** — enterprise terms
    (tenant, EAV, aggregate, resolver, TTL reservation, state matrix,
    webhook secret) must never appear in merchant-facing UI.

### Decision-Making Protocol

5-Layer Filter: Project Docs → Primary Source/Standards → Best Practice →
Architecture Match → UI Simplicity Verification.

### Source Priority: Hierarchy of Truth

1. Core project specification files (00–04);
2. Official regulatory, technical and industry standards;
3. Official framework and technology documentation;
4. Established architectural blueprints;
5. Verified real-world SaaS/PIM/e-commerce benchmarks;
6. AI inference and opinion (lowest priority).

### Architecture Review Checklist

22-item checklist covering: tenant isolation, automated scoping, authorization,
attribute dictionary integrity, attribute storage split, JSONB localization,
workspace_import_aliases usage, clean domain separation, variant cardinality rule,
B2B channel projection, order/payment autonomy, WorkspaceOrderStatusMatrix
enforcement, payment webhook routing, InventoryReservation / minimal TTL soft
reservation, net stock calculation through AvailabilityResolver, historical order
immutability, connector encapsulation, no hardcoded clients, payment data safety,
hidden technical complexity, external URL / SSRF safety, connector secret handling.

**The checklist lives only in 04-ARCHITECTURE_PRINCIPLES.md.**
AI agents must read it from the source file — never reconstruct from memory.

This file must be read before implementing any structural change.

It is the main guardrail for engineering decisions.

---

## 05-AI_WORKING_AGREEMENT.md

Defines how AI assistants must work on this project.

Applies to: Cursor Agent, Claude Code, GitHub Copilot Workspace, ChatGPT,
and any future AI-assisted development tool.

This document defines:

### Mandatory Reading Order

For any strategic, architectural, database, domain, security, payment, connector,
import/export, order, pricing, availability or B2B-related task, the AI must read:

1. 00-WHY.md
2. 01-PRODUCT_VISION.md
3. 02-ATTRIBUTE_DICTIONARY.md
4. 03-DOMAIN_MODEL.md
5. 04-ARCHITECTURE_PRINCIPLES.md
6. 05-AI_WORKING_AGREEMENT.md

The AI must not rely on memorized summaries when files are available.

### Two Execution Pathways

**Safe / Immediate Pathway** — for small, local, non-architectural tasks
(typo fixes, CSS/Tailwind adjustments, presentation-only Blade components,
formatting-only documentation cleanup). The AI may proceed without the
PRE-CODE block but must stop immediately if any architectural area is touched.

**Strict Alignment Pathway** — for all tasks involving database migrations,
models, domain services, controllers with business logic, authorization,
workspace scoping, Attribute Dictionary, pricing, availability, reservation,
orders, payments, connectors, imports/exports, B2B channel logic, or any
new field, entity, relation, enum, state, service or workflow.

### PRE-CODE ARCHITECTURAL ALIGNMENT Block

Required for every Strict Alignment Pathway task before any code or migration.
Contains: Task Type, Docs Checked, Affected Domain Contexts,
Primary Sources & Standards, Architecture Checklist Result,
Architecture Risks Identified, Chosen Technical Approach,
Non-Technical Simplicity Check, Stop & Amend Required.

### Architecture Review Checklist Enforcement

The AI must physically open and read the current Architecture Review Checklist
from 04-ARCHITECTURE_PRINCIPLES.md in the current session.
The AI must not reconstruct the checklist from memory.
Non-applicable checklist items must be justified briefly.
The AI must auto-adapt if the checklist in 04 is updated.

### No Hallucination Rule

The AI must clearly distinguish: explicitly defined in docs / inferred from docs /
proposed option / requires human decision / requires external source verification.

Forbidden phrases unless supported by project documents or shown reasoning:
"this is already supported", "the architecture allows this",
"the system should simply", "we can just add", "standard SaaS practice is".

### Stop and Amend Rule

If a task requires a new domain concept, field, table, relation, enum, status,
service boundary, lifecycle, connector behavior, pricing rule, availability rule,
payment rule or user-facing business concept not already in the approved documents,
the AI must stop, propose the exact Markdown patches to the affected files,
and obtain human approval before generating application code.

### Non-Technical Operational Viability Principle

The AI must verify that any proposed feature can be operated by a non-technical
business user without understanding database structures, EAV, multi-tenant
isolation, state matrices, TTL reservation, price resolvers, connector mappings,
payment webhooks, JSONB localization or internal service boundaries.

Preferred user-facing concepts: My Company, Products, Product Fields, Prices,
Availability, Customers, Orders, B2B Catalogue, Payment, Import, Export.

### Key Rules Covered

- No Hallucination Rule;
- Hierarchy of Truth (same 6-level priority as 04);
- Safe / Immediate Pathway vs Strict Alignment Pathway;
- PRE-CODE ARCHITECTURAL ALIGNMENT block;
- Architecture Review Checklist Enforcement (read from 04, never from memory);
- Primary Sources and Standards Check;
- Best Practice Verification;
- Stop and Amend Rule;
- Non-Technical Operational Viability Principle;
- UI Terminology Protection;
- Code Generation Rules;
- Database and Migration Rules;
- Attribute Dictionary Rules;
- Workspace Isolation and Authorization Rules;
- B2B Channel Rules;
- Pricing Rules;
- Availability and Reservation Rules;
- Order and Payment Rules;
- Payment and Security Rules;
- Connector, Import and Export Rules;
- Regional and Compliance Rules;
- Documentation Update Rules;
- Testing Requirements, including the resolved risk-based Test Execution Cadence (focused/regression tests per risk-bearing mechanism; MySQL-specific proof where required; one mandatory broad/full local gate before slice/PR closure; green CI before merge);
- CI and test-speed work guardrails (Resolved): a duration is a measurement only with run id and raw log excerpt; no test is removed, skipped, weakened or made non-required for speed (executed test-ID inventory); a second CI run only when the execution mode changes; required-check names preserved; a forked or spawned test child must never return into the test runner and its exit status is checked; reusable-UI composition rule; documentation (not code) changes are batched while CI has no docs-only path;
- Output Format for Planning Tasks;
- Output Format for Code Tasks;
- Small Task Exception;
- Failure and Uncertainty Protocol;
- Agentic Tool Use Requirements;
- Forbidden Behaviors list.

This file exists because AI must not rely on conversation memory.

Project decisions must live in files, not in chat history.

---

## 06-UI_DESIGN_SYSTEM.md

Defines the user interface rules, design-system boundaries and AI UI decision protocol.

This document translates enterprise-grade internal architecture into a simple,
familiar, zero-training interface for non-technical small-business users.

This document describes:

- Zero-Training Business Usability Principle and critical UI defaults;
- visual reference: Google Sheets, Gmail, Shopify Admin — not ERP screens;
- admin product table defaults, toolbar, column visibility and row action zones;
- B2B buyer table defaults and buyer visibility policy;
- context drawer patterns for both admin and B2B, with exact content specs;
- quantity selector, cart drawer, checkout flow and order success loop;
- admin order processing pattern and approved action buttons;
- product card and product detail page patterns;
- pricing display rules by role (anonymous, identified buyer, admin);
- availability display policy, human-friendly dates and availability color system;
- theme, branding and accent color token system (raw / accessible / onAccent / soft);
- bulk actions pattern including cross-page select-all;
- empty states, onboarding checklist and progressive disclosure rules;
- toast and notification rules with position and duration;
- form validation, loading states and error microcopy;
- mobile rules including breakpoints and B2B buyer bottom navigation;
- accessibility and cognitive simplicity rules;
- source-of-truth field display and connector mapping UI pattern;
- forbidden UI patterns;
- PRE-UI DESIGN CHECK protocol for AI coding agents.

This file must be read before implementing any UI screen, component, table,
drawer, form, cart, order flow or mobile layout.

---

## PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md

Frozen Stop-and-Amend for universal Product-to-destination selection and remote
catalogue projection (2026-09-15).

Read this document before any work that changes:

- which Products belong to a connector/channel;
- Master Products channel badges, filters, or bulk assignment;
- Magento/other channel Product workspaces;
- Preview/Live Product-set selection semantics;
- remote Product/listing catalogue scans or read projections;
- remote-only Product matching/import boundaries;
- connector catalogue pagination at >10k scale;
- SEO/search evidence that may target Products or remote-only records;
- AI/media enrichment architecture that consumes connector/SEO evidence.

Key frozen boundaries: one Master Product catalogue; SyncConfiguration-owned
Product-level `explicit_products` selection; concrete Preview→Live set binding;
ConnectorAccount/target-owned immutable successful Remote Catalogue snapshots;
`ExternalRecordLink` remains identity trust; remote-only records never auto-create
Products (a remote-only Magento Product may become a Master Product **draft** only
through explicit Import from Magento and is linked on creation; never automatically,
never added to channel selection by it; remote media is not imported by it); SEO
evidence is provider-neutral; AI remains proposal/governed-writer
based; remote media remains evidence until explicit import/acceptance.

---

## 07-TECH_STACK.md

Implementation guardrail for Cursor and AI coding agents.

This document does not replace architecture decisions. It tells the agent
which stack and existing patterns must be used when implementing UI.

This document defines:

- application stack: Laravel, Livewire, Alpine.js, Filament, Tailwind CSS;
- two existing Filament panels: `/admin` and `/cabinet`;
- rules for extending Filament vs. creating new components;
- B2B storefront stack (same Laravel / Filament / Livewire / Tailwind in MVP);
- file and code conventions;
- existing shared patterns to prefer and not duplicate;
- styling rules and design token usage;
- data and domain boundaries — UI must call domain services, not redefine them;
- task prompt template for Cursor;
- recommended implementation order: table → drawer → quantity/cart → mobile → polish.

This file must be read alongside `06-UI_DESIGN_SYSTEM.md` before writing any
frontend code, Filament resource, Livewire component or Blade template.

---

## 08-CONNECTOR_SYNC_RUNTIME_ATLAS.md

Current-state implementation index — not normative architecture.

Product/domain normative docs (`00`–`07`, Canonical Registry, UX contracts)
remain authoritative. This Atlas locates current implementation.

Hierarchy:

```text
[Resolved] normative docs
        ↓
actual current code / migrations / tests
        ↓
Atlas as locator/index
```

The Atlas must never override either normative decisions or verified runtime truth.

An implementation owner listed in the Atlas must still be verified in code before
modification. Atlas is same-PR maintained: only touched Connector/Sync seams are
re-verified. Mechanical tests prove owner-path referential integrity only, not
semantic freshness.

---

## 09-CONNECTOR_DELIVERY_PROTOCOL.md

Mandatory delivery and certification protocol for Magento / Adobe Commerce and every
future external connector.

This document exists to prevent connector work from degrading into an arbitrary
field-by-field or GAP-by-GAP sequence.

It defines the connector campaign as:

`authoritative external inventory → classify all fields into clusters → map every field to a platform owner/representation → implement only proven missing seams → real representative READ/WRITE probe per cluster → capture actual errors → fix root causes → rerun → field-by-field certification`

For mutable fields, the default goal is working change propagation in both directions:
external system → platform and platform → external system, wherever the external
platform actually permits those operations.

Every connector task must be selected from a concrete missing capability, failed probe,
or uncertified field/cluster that blocks the final field-complete result. Individual
fields, stages, GAPs, endpoints and architecture foundations are checkpoints, not the
connector goal.

This file is mandatory reading for any connector implementation, connector planning,
connector certification, import/export transport expansion, or real-target validation task.

---

## Connector inventory research baselines

### ADOBE_COMMERCE_V1_INVENTORY_RESEARCH.md / ADOBE_COMMERCE_V1_INVENTORY_REVIEW_SYNTHESIS.md

Frozen Adobe Commerce / Magento Product field + capability research baseline and its
review arbitration. Read these, plus the related `docs/data/adobe_commerce_v1_*.csv`,
when comparing external commerce vocabularies, assigning platform ownership, or
planning Adobe field/capability certification. The research inventory does not replace
the normative Domain Model or the runtime/certification matrix.

### SHOPIFY_V1_INVENTORY_RESEARCH.md

Current Shopify Product / ProductVariant field + capability research baseline. Read it,
plus the related `docs/data/shopify_v1_*.csv`, for Shopify connector research,
cross-platform field-library synthesis, Shopify schema/version review, and future
Shopify READ/WRITE certification. Shopify remains one external ecosystem and does not
define platform core fields. Until its adversarial review/freeze gate is completed,
treat the document's explicit status marker as authoritative.

### Google Merchant / BigCommerce / Amazon synthesis research inputs

For cross-platform Product vocabulary synthesis, also read the current data artifacts:

- `docs/data/google_merchant_products_v1_attribute_inventory.csv` and
  `google_merchant_products_v1_product_input_inventory.csv` — Google Merchant Products v1
  publication vocabulary and wrapper/context evidence;
- `docs/data/bigcommerce_v3_product_capability_inventory.csv` — current BigCommerce OpenAPI
  Product/Variant/Options/Modifiers/Pricing/Inventory capability evidence;
- `docs/data/amazon_product_type_definitions_meta_model_inventory.csv` and
  `amazon_listings_v1_public_ptd_luggage_inventory.csv` — Amazon PTD meta-model and
  representative Product Type schema challenger; not a static import of every Amazon type;
- `docs/data/cross_platform_product_field_synthesis.csv` — semantic comparison/ownership
  working set across project contracts and external ecosystems.

These artifacts are research evidence, not account discovery state and not merchant-confirmed
`FieldMapping` rows. `CANONICAL_PRODUCT_FIELD_REGISTRY.md` v8 remains the governance contract
for what is promoted into canonical platform/domain/channel knowledge.

### proposals/FIVE_PROVIDER_CANONICAL_VNEXT_2026-09-09.md

Lead five-provider synthesis proposal over Adobe Commerce, Google Merchant, BigCommerce,
Amazon and Shopify. Read it with `docs/data/five_provider_canonical_vnext_decisions.csv`
when reviewing the proposed vNext canonical vocabulary, Missing Concept Union, promotion,
owner/binding gates, or merchant-completeness coverage. It is explicitly **non-authoritative**
until adversarial review and documentation approval; it does not supersede the current
Canonical Product Field Registry or authorize runtime/seed changes.

### CANONICAL_VOCABULARY_COVERAGE_LEDGER.md

Gate 1 research contract for the machine-verifiable external-vocabulary coverage ledger.
Read it with the provider shards and provisional provider concept graphs under
`docs/data/canonical-coverage/` when auditing raw-row provenance, dispositions,
provider-local semantic merges, or the disagreement queue. It does not freeze the
cross-platform vocabulary or define runtime/storage behavior.

---

## Reading Order

**For product decisions:**

- 00-WHY.md
- 01-PRODUCT_VISION.md
- 02-ATTRIBUTE_DICTIONARY.md
- 03-DOMAIN_MODEL.md

**For product-field, connector-mapping, seed or import/export decisions:**

- 00-WHY.md
- 01-PRODUCT_VISION.md
- 02-ATTRIBUTE_DICTIONARY.md
- 03-DOMAIN_MODEL.md
- CANONICAL_PRODUCT_FIELD_REGISTRY.md and the related `docs/data/*.csv`
- PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md when the task touches Product/channel membership, remote catalogue projection, Preview/Live selection set, remote-only Products, large-catalogue enumeration, or SEO/AI evidence boundaries
- IMPLEMENTATION_GAPS.md — open gaps affecting the field or mapping in question
- 08-CONNECTOR_SYNC_RUNTIME_ATLAS.md — current-state locator only; verify owners in code
- 09-CONNECTOR_DELIVERY_PROTOCOL.md — mandatory for connector/import/export delivery sequencing and certification
- `docs/connectors/adobe-commerce/MAGENTO_V1_MODULELESS_CONNECTOR_CONTRACT.md` — **[Resolved Product Decision; mandatory pre-read for every Magento/Adobe Commerce task]**; freezes standard Magento V1 as a universal zero-install connector over the stock Adobe/Magento Admin REST API, makes Safe Sync optional Enhanced Safety only, and supersedes conflicting historical Stage 3E prerequisites for the standard V1 path
- `docs/connectors/adobe-commerce/magento_v1_simple_create_certification_2026_09_24.json` — real-target certification for standard moduleless Simple Product CREATE: bounded Product-missing GET → exactly one stock `POST /V1/products` → exact reconciliation GET → `platform_created` ERL with Magento logical `entity_id`; second execution proves zero-repeat CREATE / existing linked path
- `docs/connectors/adobe-commerce/MAGENTO_V1_PRODUCT_FIELD_MATRIX.md` — authoritative
  current-base Magento V1 Product field/capability inventory; cluster summaries are
  classification only, not field certification
- `docs/connectors/adobe-commerce/MAGENTO_V1_CONNECTION_UX_CONTRACT.md` — frozen Magento V1 onboarding / connection truth / credential rotation / permission-remediation / recovery contract; mandatory for Magento connection UI and connection-health runtime work
- `docs/connectors/adobe-commerce/MAGENTO_V1_PENDING_CERTIFICATION_ITEMS.md` — durable queue of Magento V1 surfaces deliberately deferred during certification; mandatory pre-read before resuming Magento field/surface work so pending blockers are not lost or silently reclassified
- `docs/connectors/adobe-commerce/MAGENTO_V1_FIELD_PROGRESS.md` + `magento_v1_stage1_real_target_evidence_2026_09_13.json` — Magento Stage 1 runtime-derived resume index and generated per-field evidence export (106/106 current-target identities). Persisted runtime classification is authoritative; the older 2026-09-12 CSV is historical mutation/certification evidence only and must not become a second editable classification truth
- `docs/connectors/adobe-commerce/MAGENTO_V1_RESEARCH_QUEUE.md` — durable fail-closed queue for Magento provider fields/surfaces/semantics that lack sufficient authoritative evidence; unresolved items must not be promoted to provider-standard/dedicated-owner runtime claims and must remain `review_needed` until evidence is recorded
- `docs/connectors/adobe-commerce/MAGENTO_V1_STAGE2_CUSTOM_ATTRIBUTES_SETS_GROUPS_HANDOFF.md` — Stage 2 handoff for workspace custom-field materialization and Magento attribute set/group research/implementation; consumes Stage 1 runtime classification rather than re-inventorying Product attributes
- `docs/connectors/adobe-commerce/MAGENTO_V1_RECEIVE_R4_DYNAMIC_SELECT_STOP_AND_AMEND_2026_09_13.md` — additive R4 Receive contract for mapped workspace custom Dynamic single-select fields; exact option reverse mapping, CAS Apply, no implicit remote-absent clear; public Import support remains false.
- `docs/connectors/adobe-commerce/magento_v1_receive_r4_dynamic_select_evidence_2026_09_13.json` — R4 code/test closure evidence: exact option reverse resolution, Dynamic CAS, stale-state guards, RemoteAbsent≠Clear, broad Connector/Sync gates; supplemented by the 2026-09-19 real-target certification below.
- `docs/connectors/adobe-commerce/magento_v1_receive_r4_real_target_certification_2026_09_19.json` — P-07 closure evidence for real Magento Dynamic single-select Receive on a Variant-subject Simple target: exact option-ID reverse mapping, real stale-local fail-closed proof, successful Apply, remote/local restore, and fixture cleanup; public Products/Import/Live remains false.
- `docs/connectors/adobe-commerce/MAGENTO_V1_STAGE2_STRUCTURE_RESEARCH_SYNTHESIS.md` — frozen Stage 2 provider-structure contract: stable `attribute_id` lineage, Product Attribute Set applicability, provider-only groups, option identity/localized labels, and the ordered foundation → reconciler → materializer implementation slices
- `docs/connectors/adobe-commerce/magento_v1_stage2_structure_reconciliation_evidence_2026_09_13.json` — live read-only Stage 2 structure proof: two consecutive reconciliations with stable provider identities and counts (106 attributes / 4 Product sets / 42 Product groups / 284 memberships / 1387 options), no Product writes
- `docs/connectors/adobe-commerce/magento_v1_stage2c_materialization_evidence_2026_09_13.json` — live Stage 2-C workspace materialization proof: 18 trusted Variant single-select custom attributes in configured Attribute Set 9 materialized idempotently into 18 workspace definitions/bindings/mappings and 924 option mappings; second run preserved all identities and created no duplicate definitions/bindings
- `docs/connectors/adobe-commerce/MAGENTO_V1_PROVIDER_IDENTITY_EVIDENCE_2026_09_13.md` — authoritative source log used to close Stage 1 real-target provider-identity questions without widening write capability
- `docs/connectors/adobe-commerce/magento_v1_custom_behavior_coverage_2026_09_12.json` — read-only real-catalog evidence for the 21 current-target workspace-custom fields not individually mutated: 16 `select/global` + 5 `money/website`, with live-value presence counts and reusable behavior-class onboarding classification
- `docs/connectors/adobe-commerce/magento_v1_store_scope_inheritance_probe_2026_09_12.json` — P-10 read-only real-target evidence: store topology, scoped-attribute metadata, unavailable authoritative raw-EAV seams, and the deliberate zero-PUT decision pending DB/Admin or target-side diagnostic proof
- `docs/connectors/adobe-commerce/magento_v1_store_scope_inheritance_certification_2026_09_17.json` — P-10 closure evidence: read-only raw-EAV baseline/after/final observation around the existing production moduleless GET→PUT→GET writer, zero new store-1 overrides across all current inherited canaries, verified restore, P-10 resolved for the supported `default` store path
- `ADOBE_COMMERCE_V1_INVENTORY_RESEARCH.md` + review synthesis + related Adobe CSVs —
  frozen cross-platform Adobe research baseline
- `SHOPIFY_V1_INVENTORY_RESEARCH.md` + related Shopify CSVs — frozen Shopify 2026-07 Product/capability research baseline; obey its frozen/not-frozen status marker
- Google Merchant Products v1, BigCommerce OpenAPI, Amazon PTD and `cross_platform_product_field_synthesis.csv` artifacts above — current cross-platform canonical-synthesis evidence
- `docs/prototypes/task-4b0-connector-account/` — Task 4B-0 visual contract
  (when implementing connector operational UI)

**For architecture decisions:**

- 00-WHY.md
- 01-PRODUCT_VISION.md
- 02-ATTRIBUTE_DICTIONARY.md
- 03-DOMAIN_MODEL.md
- 04-ARCHITECTURE_PRINCIPLES.md
- `docs/reviews/PRODUCT_STRUCTURE_UX_AI_GPT54_ARBITRATION_2026_09_13.md` — pre-implementation arbitration of GPT-5.4 ProductType/AttributeGroup/Category/AI-enrichment research; records accepted baseline, concrete corrections, and architecture questions that must remain open for Sonnet before final contract freeze.
- `docs/reviews/PRODUCT_STRUCTURE_UX_AI_FINAL_SYNTHESIS_2026_09_13.md` — final pre-implementation synthesis across repo contracts, GPT-5.4, Sonnet 5 High, primary vendor docs, and Amazon/BigCommerce connector-shape checks; authoritative research conclusion for ProductType/AttributeGroup/Completeness/AI proposal design before adversarial implementation review.
- `docs/reviews/PRODUCT_STRUCTURE_UX_AI_IMPLEMENTATION_CONTRACT_2026_09_13.md` — authoritative Product Structure implementation contract; **Slice A closed 2026-09-13** with real-MySQL gates and real-catalogue clone smoke evidence recorded in the document; next scope is Slice B.
- `docs/reviews/MASTER_PRODUCT_WORKSPACE_IMPLEMENTATION_CONTRACT_2026_09_30.md` — **[Resolved — 2026-09-30]** universal Master Product / publication / media contract. Supersedes earlier Product Workbench assumptions where they conflict with source-neutral Master Product creation; freezes Product Domain v0.4, Catalog Change & Publication v0.3, Media Policy v1 and the implementation sequence.
- `docs/reviews/MASTER_PRODUCT_VARIANTS_IMPLEMENTATION_ALIGNMENT_2026_10_01.md` — implementation alignment for explicit Master Product variant axes and simple→variant promotion. Not a new Product Decision; records the physical representation and invariant checks used to implement the existing resolved Master Product contract.
- `docs/reviews/MASTER_PRODUCT_WORKSPACE_DELIVERY_MATRIX_2026_10_01.md` — delivery-control matrix derived from the Resolved Master Product Workspace contract; tracks contract → runtime → tests → UI → verification so approved functionality cannot disappear between campaigns.
- `docs/reviews/MASTER_PRODUCT_CARD_UX_CONVERGENCE_2026_10_05.md` — **[Resolved — 2026-10-05]** Product Owner-approved Master Product Card convergence contract: one Create/Edit shell, real Draft lifecycle, ProductType/merchant-type semantic boundary, Master-vs-channel classification, Magento-only current overlay, import/enrichment split, readiness UX and governed AI entry point.
- `docs/reviews/CATEGORY_CLASSIFICATION_ARCHITECTURE_2026_10_07.md` — **[Resolved — 2026-10-07]** platform-wide Category/classification amendment: separates Master Classification, Assortment, provider-specific Channel Classification Projection and merchandising; treats current `Product -> 0..1 Category` as v1 storage rather than a permanent invariant; preserves Magento P-01 writer safety; resolves governed single-Category delete semantics and the mandatory legacy NULL-category safety fix that must precede Delete UI.
- `docs/reviews/MASTER_BRAND_ENTITY_2026_10_07.md` — **[Resolved effective on merge with explicit Product Owner `OK merge` — 2026-10-07]** Master Brand normalization contract: Brand is a workspace-owned UUID entity distinct from manufacturer/vendor labels; `products.brand_id` becomes the single Product→Brand authority, legacy Brand strings are deterministically cut over without name heuristics, source-owned Product/Variant assignments remain fail-closed, and channel projection resolves Brand name rather than Brand UUID.
- `docs/reviews/MASTER_OFFER_PRICING_ALIGNMENT_2026_10_04.md` — **[Resolved]** Master Offer pricing alignment: merchant SELL / COMPARE_AT / COST semantics over the existing Pricing Foundation, default PriceList ownership, no RRP conflation, no base-price-cache mirroring, and domain-writer integrity/concurrency boundaries.
- `docs/reviews/MASTER_PRODUCT_MEDIA_PERSISTENCE_ALIGNMENT_2026_10_01.md` — **[Resolved — 2026-10-01]** first-class MediaAsset/ProductMedia/VariantMedia persistence contract and legacy `products.images` cutover plan.
- `docs/reviews/MASTER_ASSETS_V1_CORE_2026_10_08.md` — **[Resolved — 2026-10-08]** merchant-facing Assets Core contract over the frozen MediaAsset domain: shared Original image ingest, bounded 20 MiB / 25 MP admission, Managed/External library, usage read model including Brand logos, preserved Product upload atomicity, and deferred physical delete.
- `docs/reviews/BRAND_ASSETS_UX_CLOSURE_2026_10_08.md` — **[Resolved — 2026-10-08]** Product Owner-approved Brand/Assets UX closure: contain-fit previews, merchant storage/status wording, relational `Використовується в`, Brand upload/select/remove over canonical MediaAsset, and deployment storage-link bootstrap.
- `docs/reviews/ASSETS_INTERACTION_STANDARD_2026_10_08.md` — **[Resolved — 2026-10-08]** Assets interaction closure before lifecycle work: shared stable Media Preview Frame, right-side quick-view drawer with full-page fallback, locally deferred native Filament filter drawer with explicit Apply, richer merchant details, and upload action wording; explicitly excludes physical delete/replace semantics.
- `docs/reviews/MASTER_ASSETS_LIFECYCLE_REPLACE_DELETE_2026_10_09.md` — **[Resolved — Product Owner approved 2026-10-09 — option A]**; research-backed Assets lifecycle contract for same-identity Original replacement, guarded physical delete, post-commit filesystem cleanup and orphan recovery over the frozen MediaAsset authority.
- `docs/reviews/REUSABLE_UI_DELIVERY_ACCELERATION_2026_11_04.md` — **[Resolved — 2026-11-04, Product Owner]** short-change contract for finishing PR #304, fixing the fork-escape defect in the test fixtures that re-runs the CI test suite, making the full MySQL gate cheap by measured levers and, only when triggered, a minimal shared Media-control extraction. Separates verified facts, Lead-read log values and hypotheses; numbers live only in its Measurement Log. Changes no domain contract and does not override the `[Resolved — 2026-10-25]` Media UI reuse decision.
- `docs/reviews/MASTER_VARIANT_MEDIA_AUTHORING_IMPLEMENTATION_CONTRACT_2026_10_03.md` — **[Resolved — 2026-10-03]** Variant Media authoring UX/runtime contract: media-first assignment, axis-value bulk gestures expanded to concrete VariantIDs, explicit primary, locale-aware association uniqueness, and unchanged Magento Product media export.
- `docs/reviews/MASTER_PRODUCT_FULL_UI_EXERCISE_ALIGNMENT_2026_10_02.md` — **[Resolved — 2026-10-02]** Product Owner sequencing: expose and exercise the complete non-SEO Master Product Workspace now; missing runtimes stay visible as «Чекає на підключення»; SEO/AI connects last.
- `docs/reviews/PRODUCT_STRUCTURE_UX_AI_SONNET_CONTRACT_REVIEW_2026_09_13.md` — post-contract Sonnet adversarial review resolution; freezes physical PK/FK type, Customer bootstrap exclusion, `manage_product_structure`, out-of-type sync boundary, Basic Product post-create reconciliation, structure revision semantics, and mandatory MySQL gate without changing the ProductType/AttributeGroup architecture.
- `docs/reviews/PRODUCT_STRUCTURE_UX_AI_GEMINI_CONTRACT_REVIEW_2026_09_13.md` — Gemini 3.1 independent contract review resolution; confirms corrected Slice A contract and records that no additional architectural blocker remained.
- `docs/reviews/PRODUCT_WORKBENCH_CHANNEL_UX_SYNTHESIS_2026_09_21.md` — **DRAFT research input, not [Resolved]**; whole-system Product Workbench / channel / SEO / AI / media / settings synthesis created before the next merchant-UX implementation. Must be consulted for Product Workbench, Magento daily-work UX, View/column/action design, SEO/AI/media work, and settings ownership until superseded by a frozen contract.
- `docs/reviews/PRODUCT_WORKBENCH_SONNET_ARBITRATION_2026_09_21.md` — Lead arbitration of the independent Sonnet 5 High challenge; accepts/rejects findings against frozen repo truth, records the Magento-default-row-universe Stop-and-Amend need, and keeps richer Product lifecycle semantics open.
- `docs/reviews/PRODUCT_WORKBENCH_GPT54_TARGETED_RESEARCH_TASK_2026_09_21.md` — targeted GPT-5.4 repo/architecture research task for the remaining structural questions only: Magento workspace row universe, Product draft/lifecycle semantics, scalable Remote Catalogue Index V2, category/Attribute Set preparation, readiness, saved Views, settings inheritance, and automated price/stock path.
- `docs/reviews/PRODUCT_WORKBENCH_TWO_STRUCTURAL_DECISIONS_2026_09_21.md` — Lead decision study for the two remaining Workbench structural seams: remote-catalogue-first Magento Overview and sparse/default target classification for Magento Category + Attribute Set. Proposed, not yet [Resolved].
- `docs/reviews/PRODUCT_WORKBENCH_DECISION_B_GEMINI_CHALLENGE_TASK_2026_09_21.md` — narrow Gemini 3.1 independent architecture challenge for Decision B only; tests ProductType→Attribute Set default ownership, sparse per-Product overrides, category multiplicity, persistence and Preview/revision integration without redesigning the whole Workbench.
- `docs/reviews/PRODUCT_WORKBENCH_DECISION_B_GEMINI_ARBITRATION_2026_09_21.md` — Lead synthesis of Gemini's Decision-B challenge; accepts sparse defaults/overrides, corrects Product-vs-Variant scope, rejects JSON/stored account revision, reuses observed Adobe Attribute Structure, and separates future CREATE Attribute Set selection from existing-product structural truth.
- `docs/reviews/PRODUCT_WORKBENCH_AB_SONNET_CONFIRMATION_TASK_2026_09_21.md` — final narrow Sonnet 5 High adversarial confirmation task for proposed Decisions A+B before [Resolved] freeze; must challenge only Magento remote-catalogue-first workspace ordering and Category/Attribute-Set defaults+sparse-overrides semantics.
- `docs/reviews/PRODUCT_WORKBENCH_AB_SONNET_FINAL_ARBITRATION_2026_09_21.md` — final Lead arbitration of Sonnet confirmation; records no blockers, accepts two factual corrections (Remote Catalogue projection limits and planner rewiring scope), and declares A+B ready for product-owner approval.
- `docs/reviews/PRODUCT_WORKBENCH_STRUCTURAL_CONTRACT_2026_09_21.md` — **[Resolved — 2026-09-21; A3 amended 2026-09-22]** Product-owner-approved A+B structural contract. Freezes remote `Огляд` vs local `Публікація` row universes, keeps correspondence governed by ExternalRecordLink inside Overview for first UX, and freezes default+sparse Category/Attribute-Set classification, Projection V2 boundary, planner migration boundary, and Preview/Live determinism rules.
- `docs/reviews/PRODUCT_WORKBENCH_LEAD_VISUAL_UX_STUDY_2026_09_21.md` — **DRAFT visual/interaction research input, not [Resolved]**; Lead review of actual Workbench/Remote Catalogue/Product grid code plus current Plytix/Akeneo/ChannelEngine patterns. Defines the proposed merchant shell, per-View columns/actions, migration away from the current button maze, and the shortest UX campaign sequence.
- `docs/reviews/PRODUCT_WORKBENCH_FABLE_PROTOTYPE_TASK_2026_09_21.md` — strict visual-prototype brief for the resolved Workbench semantics; asks for dense-operational and calmer-merchant variants without permitting domain/runtime redesign or fake CREATE/import capabilities.
- `docs/reviews/PRODUCT_WORKBENCH_GROK_VISUAL_ARBITRATION_2026_09_21.md` — Lead review of Grok 4.6 prototype commit `e130676…`; accepts the A+B shell but requires one correction pass for unsupported Publication row execution/bulk controls, invented link similarity evidence, scalable Product selection, drawer ownership, and final A/B hybrid density.
- `docs/reviews/PRODUCT_WORKBENCH_GROK_VISUAL_CORRECTION_TASK_2026_09_21.md` — narrow one-pass Grok correction task that preserves frozen semantics and produces the final hybrid screenshots/source before visual UX freeze.
- `docs/reviews/PRODUCT_WORKBENCH_VISUAL_UX_FINAL_ARBITRATION_2026_09_21.md` — **historical visual arbitration** of corrected Hybrid commit `7df5fce…`; verifies V-01..V-08 were closed, but its three-tab navigation is superseded by the [Resolved — 2026-09-22] visual contract.
- `docs/reviews/PRODUCT_WORKBENCH_VISUAL_UX_CONTRACT_2026_09_22.md` — **[Resolved — 2026-09-22; visual Stop-and-Amend 2026-09-23]** merchant-facing Workbench visual/interaction contract. Supersedes the three-tab prototype target: top-level `Огляд | Публікація`, correspondence inside Overview, native compact SaaS Focus Mode, standard table-filter surface (no permanent second filter rail in first scope), compact one-line header/tab strip, `Стан даних`/readiness/problems separation, AI-ready field foundation, and Master-Product-only creation direction.
- `docs/reviews/PRODUCT_WORKBENCH_REMOTE_CATALOGUE_PROJECTION_V2_REAL_MAGENTO_STUDY_2026_09_22.md` — Lead READ-only real-Magento study proving Product list payload already carries Attribute Set, category links, media/thumbnail evidence and provider attributes without per-Product GET N+1; records observed response-size evidence and recommends a richer bounded Projection V2 before building the target Overview.
- `docs/reviews/PRODUCT_WORKBENCH_CLASSIFICATION_CATALOGUE_REAL_MAGENTO_EVIDENCE_2026_09_24.md` — READ-only real-target evidence for the resolved complete classification-catalogue addendum: 28 Magento Category rows vs only 2 category IDs currently used by 19 Products, 22 active selectable empty Categories, 4 current Attribute Sets with 2 unused, root `is_active` omission, and confirmed standard-REST Attribute→Group placement limitation.
- `docs/reviews/PRODUCT_WORKBENCH_PROJECTION_V2_IMPLEMENTATION_TASK_DRAFT_2026_09_22.md` — draft YELLOW executor task for the next technical dependency: enrich the bounded immutable Remote Catalogue projection with useful Overview fields, preserve response-size safety and no-N+1 behavior, then prove it on the real Magento target.
- `docs/reviews/PRODUCT_WORKBENCH_UX1_IMPLEMENTATION_TASK_DRAFT_2026_09_21.md` — updated draft YELLOW executor task for the post-Projection-V2 Workbench shell: Focus Mode + `Огляд | Публікація`, correspondence inside Overview, Publication on current selection/Preview runtime, with no new persistence or unsupported capabilities.

**For AI-assisted implementation (architecture and domain tasks):**

- 00-WHY.md
- 01-PRODUCT_VISION.md
- 02-ATTRIBUTE_DICTIONARY.md
- 03-DOMAIN_MODEL.md
- CANONICAL_PRODUCT_FIELD_REGISTRY.md and the related `docs/data/*.csv`
- 04-ARCHITECTURE_PRINCIPLES.md
- 05-AI_WORKING_AGREEMENT.md
- 08-CONNECTOR_SYNC_RUNTIME_ATLAS.md when the task touches Connector/Sync seams
  (locator only; verify current owner in code before modification)
- 09-CONNECTOR_DELIVERY_PROTOCOL.md when the task touches connector implementation,
  import/export transport, real-target validation, or connector certification
- `docs/connectors/adobe-commerce/MAGENTO_V1_PRODUCT_FIELD_MATRIX.md` when the task
  touches Magento Product inventory, certification, stock Product reads, or entity-bound
  Safe Sync Product writes
- `docs/connectors/adobe-commerce/MAGENTO_V1_CONNECTION_UX_CONTRACT.md` when the task
  touches Magento onboarding, connection checks, credentials, store scope, permission remediation, connection recovery, or WRITE-readiness presentation
- `ADOBE_COMMERCE_V1_INVENTORY_RESEARCH.md` and `SHOPIFY_V1_INVENTORY_RESEARCH.md`
  when the task touches cross-platform Product field/capability research or either
  connector inventory baseline

**For AI-assisted implementation (UI and frontend tasks):**

- 05-AI_WORKING_AGREEMENT.md
- 06-UI_DESIGN_SYSTEM.md
- 07-TECH_STACK.md
- relevant sections of 03-DOMAIN_MODEL.md where domain data is displayed
- `docs/connectors/adobe-commerce/MAGENTO_V1_CONNECTION_UX_CONTRACT.md` for Magento onboarding / connection / credential / permission / recovery surfaces
- `docs/reviews/REUSABLE_UI_DELIVERY_ACCELERATION_2026_11_04.md` — read before changing the contract of `MediaSourceArea` or of the Brand/Asset/Product Media source controls, or the `bp-brand-media-*` CSS, while the campaign is open. Master Product layout work (#287), confirmed-defect fixes and security fixes are not blocked by it. Remove this bullet when the campaign is closed.

---

## Documentation Rule

Documentation should stay minimal but strict.

The project should not create documents for every small feature.

New documents should be added only when they prevent real architectural confusion
or help implementation stay consistent.

The current core documentation set is intentionally complete but not over-documented:

- why the platform exists;
- what the product should do;
- how product fields are governed;
- what the core domain model is;
- how the architecture must behave;
- how AI assistants must work with the project;
- how the user interface must look and behave;
- which tech stack and patterns to use for implementation;
- where current Connector/Sync implementation actually lives (Atlas locator);
- how connectors are driven from complete field inventory through real error-driven
  validation to field-by-field certification.

Implementation details may later live in code, migrations, issues or feature specs.

Core architectural and UI decisions must live in these documents.

---

## Closed Architectural Decisions

The following decisions are formally closed and must not be reopened.

| Decision | Resolution |
|---|---|
| Attribute value storage model | Separate product_attribute_values and variant_attribute_values; polymorphic table strictly forbidden |
| JSONB localization | All is_localizable = true values stored as JSONB; flat string overwrites prohibited |
| InventoryReservation in MVP | Mandatory — minimal TTL-based soft reservation required from MVP; hidden from merchant UI |
| Reservation behavior | Soft stock control at policy level + internal TTL-based overbooking protection during checkout; merchant sees only stock warnings and order attention flags; WMS excluded from MVP |
| Default variant in MVP | Every simple product gets a hidden default variant for MVP UI simplicity; user never sees variant mechanics unless needed. This is UX hiding, not Magento simplification. Product + 0..N ProductVariants remains the architecture invariant |
| Configurable / variant product family | First-class platform capability, distinct from bundle/kit/composite composition |
| Bundle / kit / composite products | Legitimate future Product composition capability; not equated with variants; not in Magento Product Export V1 |
| Pilot versus SaaS MVP | Reference clients validate the platform; they do not define the platform. Pilot needs may influence connector priority. No named-customer hardcoding |
| Product type UI in MVP | Basic Product type only; type configuration hidden from user in MVP |
| B2B as channel, not CMS | B2B storefront uses shared product data; no b2b_products copy tables |
| B2B storefront MVP depth | MVP includes category navigation, search, sorting, table view, grid/card view, cart and order submission; excludes page builder, CMS, blog, marketplace discovery and advanced customization |
| WorkspaceOrderStatusMatrix | Mandatory from MVP; seeded for every workspace; no UI editor required in MVP |
| Connector independence | Connectors adapt to the platform; platform core does not adapt to connectors |
| No hardcoded client logic | Configuration and WorkspaceOrderStatusMatrix govern all workspace-specific behavior |
| No raw payment data | Hosted payment flows only; platform stores only status and external references |
| Price resolver priority | 6-level resolution order; customer-specific rule → CustomerGroup rule → customer-assigned PriceList → CustomerGroup PriceList → default workspace PriceList → cached variant base price |
| Availability source of truth | available_quantity_cache on ProductVariant is the MVP read path; maintained via InventoryRecord; AvailabilityResolver subtracts active InventoryReservation rows |
| Payment status automation | payment_status updated by payment events; order_status changes only via payment_triggers_json in WorkspaceOrderStatusMatrix; hardcoded triggers forbidden |
| Payment implementation timing | Payment domain is future-ready from the beginning; full payment gateway UI is not required for MVP unless it becomes a commercial priority |
| Product names and Odoo | The approved Ukrainian name returns to the working name of the Odoo card; other locales and meta texts do not; transport E-3a exists — see `03-DOMAIN_MODEL.md` → Approved product name is returned to Odoo (Resolved — 2026-12-21) |
| Company vs Workspace naming | Database: workspaces; code: Workspace; UI: Company / My Company; tenant remains technical-only terminology |
| Workspace RBAC physical model | WorkspaceUser-centric custom RBAC; explicit `Workspace` authorization; DB-enforced same-workspace role assignment; additive workspace roles; anti-lockout serialized on `Workspace` row — see `03-DOMAIN_MODEL.md` → Workspace RBAC physical architecture (Resolved — GAP-026-0) |
| Workspace RBAC authority cutover (GAP-026B-0) | Permission-authoritative Connector/Tax/Mapping/Access scopes; capability-based safe connector presentation; existing-memberships-only Access management; guarded User lifecycle; one-time maintenance cutover; new-membership onboarding deferred to GAP-027 — see `03-DOMAIN_MODEL.md` → Workspace RBAC authority cutover (Resolved — GAP-026B-0) |

---

## AI_AND_SEO.md

Registry of AI and SEO parts: what runs in the platform, what runs in the storefront, where each is configured,
and the rules of the AI core (keys, budget, usage ledger).

---

## Open Decisions Requiring Resolution Before Implementation

The following decisions are not yet formally closed. Resolution is required
before the relevant domain area is implemented.

| Decision | Relevant Files | Status |
|---|---|---|
| Catalogue URL model | 01 | Must be resolved before B2B channel routing is implemented |
| Wholesale pricing meaning | 01 | Must be resolved before PricingRule is implemented |
| Connector scope for MVP | 03 | **Resolved** — Adobe Commerce PaaS/on-prem first (`03-DOMAIN_MODEL.md`, Connector scope (Resolved)) |
| Billing scope for MVP | 03 | Deferred; simple workspace plan flags until resolved |
