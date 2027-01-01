# 02-ATTRIBUTE_DICTIONARY.md


## Attribute Dictionary


### Purpose


The Attribute Dictionary is the controlled system for defining product fields. Its purpose is to prevent the platform from becoming a chaotic collection of hardcoded columns, import-specific fields, marketplace-specific fields and one-off customer-specific logic. 

The platform must allow powerful product data management while keeping the user experience simple enough for a non-technical business owner. The internal architecture may be enterprise-grade. The user experience must remain simple, familiar and understandable without training. 

> **Relationship to Field Foundation (see `03-DOMAIN_MODEL.md`):** the
> underlying registry described in this document (`AttributeDefinition` in this
> document's original text) has been generalized to a cross-object mechanism —
> `FieldDefinition` + `FieldBinding` — so the same governance also covers
> `Customer` fields, not just Product/Variant. This document remains the
> canonical description of the **Product Fields** user experience (System
> Attributes, Platform Library, Workspace Custom, the anti-duplication wizard,
> smart import). Where this document says `AttributeDefinition`, read
> `FieldDefinition`; where it describes "Product-Level" / "Variant-Level" /
> "Both" assignment (see "Assignment Level Rules" below), read this as
> shorthand for a `FieldBinding` with `object_type: product` or
> `object_type: product_variant` — **"Both" now means two separate
> `FieldBinding` rows on the same `FieldDefinition`, not a single `both`
> value** (that enum value is removed — see `03-DOMAIN_MODEL.md`, "Field
> Foundation (cross-object fields)"). This document is not rewritten
> entity-by-entity for that generalization since its subject is specifically
> the Product Fields experience; `03-DOMAIN_MODEL.md` is the source of truth
> for the underlying cross-object schema.

### Naming


The platform uses different names depending on context. In documentation, architecture and code, the concept is called **Attribute Dictionary**. In the user interface, the concept should be called **Product Fields** (Ukrainian/Russian equivalent: **Поля товара**). 

The word *attribute* should generally not be exposed to ordinary users unless necessary. Users from small businesses usually think in terms of spreadsheet columns and product fields, not enterprise PIM attributes. 

### Core Principle


Business product fields must be defined before they are used. A product field must not be created randomly inside product cards, import scripts, marketplace connectors, B2B-specific code, export logic, SEO modules, or customer-specific customizations. 

If a feature needs a product field, it must use the Attribute Dictionary. If the field does not exist, the platform must decide whether to create it as: 

- a system attribute; 

- a platform library attribute; 

- a workspace custom attribute; 

- a channel-specific mapping; 

- a calculated value; 

- configuration instead of a product field. 

### User Experience Principle


The Attribute Dictionary must be powerful inside but almost invisible to the user. The user should experience it as simple, practical actions like adding popular fields, creating custom fields, or relying on automated import recognition and channel readiness checks. 

The base platform must work without AI. AI may later help with mapping, field suggestions, attribute extraction and data enrichment, but AI must remain optional. The user must understand and control every important action. 

### Attribute Levels ****&**** Assignment


The platform has three levels of product fields. Additionally, every attribute must explicitly define its **Assignment Level** to govern how values are stored in the database model (Product level vs. Variant level). 

### Assignment Level Rules

> **Superseded storage mechanism, same product-facing meaning** — see the
> note under Purpose above. "Both" below no longer maps to a single stored
> enum value; it is implemented as two separate `FieldBinding` rows.

- **Product-Level**: The value is global and shared across all variations of the product (e.g., Brand, Description, Category Tree Node). Implemented as a `FieldBinding` with `object_type: product`.

- **Variant-Level**: The value is specific to each distinct variation/SKU (e.g., Size, Color, Price, Stock). Implemented as a `FieldBinding` with `object_type: product_variant`.

- **Both**: The attribute can be defined at the Product level as a default value, but overridden at the Variant level if needed. Implemented as **two** `FieldBinding` rows on the same `FieldDefinition` — one with `object_type: product`, one with `object_type: product_variant` — not a single "both" value.

### Level 1: System Attributes


System attributes are core product fields provided by the platform. They are based on authoritative standards, common commerce requirements and platform architecture. System attributes cannot be deleted by a workspace. 

### Initial System Attributes Seed


The system must explicitly split system attributes by their architectural assignment level:

- **Product-Level Attributes** (Shared across all variants):

- internal_product_id — Internal system-generated unique product identifier (UUID). 

- name — Base product name. 

- brand — Commercial brand name. Not automatically equivalent to the manufacturer. `manufacturer` is a separate Platform Library concept, and provider-side labels (e.g. Shopify `vendor`) are not automatically either one.

- category — Category reference. **Crucial Rule**: This is not a flat text field. It is a system relation mapping the product to the Workspace Category Tree entity. During an explicit **Master file import**, a merchant-supplied category path may create the corresponding workspace Category nodes according to the import contract. Observed Magento/Shopify/provider categories never auto-create or fuzzy-match Master Categories; provider classification remains remote truth until an explicit merchant action grounded in exact identity. See `docs/reviews/CATEGORY_CLASSIFICATION_ARCHITECTURE_2026_10_07.md`.

- description — Detailed product description. 

- status — Product active state (boolean), backed by `products.is_active`. Provider publication/visibility/listing state is a distinct concept and must not be treated as canonical equality. Future richer lifecycle enums remain deferred unless explicitly resolved elsewhere. This has absolutely no operational relation to order_status or payment_status.

- url — Primary absolute customer-facing product page URL. 

- **Variant-Level Attributes** (Specific to each product variant):

- sku — SKU / article number. 

- gtin — GTIN (currently stored as `product_variants.barcode_ean`). No validated GTIN normalization boundary exists yet; generic provider barcodes must not be assumed validated GTINs.

- price — Public / base price in workspace currency. 

- sale_price — Sale or promotional price where applicable. 

- cost_price — Internal business cost price used for margin calculations. *Must never be exposed to customers on the B2B storefront.* 

- availability — Cached available stock quantity used for fast storefront and checkout availability checks.

- image — Main variant image or media reference. 

- condition — Standard product condition enum with a default value of new (supports used, refurbished). 

- unit — Unit of measurement (e.g., pcs, kg, meters). 

### Level 2: Platform Attribute Library


The Platform Attribute Library is a prepared library of common product fields. These fields are not mandatory for every product, but they are useful across many categories, channels and businesses. 

- **Seed Library Attributes**: color, size, material, weight, length, width, height, volume, age_group, gender, country_of_origin, manufacturer, model, compatibility, package_quantity, battery_type. 

- In the UI, when the user clicks *Add field*, the platform searches the Platform Attribute Library first. If the user types *Цвет*, *Колір* or *Color*, the platform should suggest the existing library field instead of creating a duplicate custom field. 

### Level 3: Workspace Custom Attributes


Workspace custom attributes are fields created by a specific company when neither a system attribute nor a platform library attribute fits the business need. 

- **Examples**: cable_length, bowl_attachment_type, paint_resistance, supplier_specific_compatibility. 

- For MVP, workspace custom attributes are global for the workspace. This means that if a company creates *Cable Length*, that field can be used for any product in that company. Category-specific custom fields may be added later. 

- When a custom field is created via the product card mini-wizard, the system must prompt or automatically detect whether it should be assigned at the **Product** or **Variant** level to prevent data structure corruption.

### Adding a Field from the Product Card


Users should be allowed to create or add fields while editing a product through a controlled mini-wizard, not through uncontrolled free-form inputs. 

- User opens a product card and clicks **+ Add field**. 

- User types a field name (e.g., *Цвет*). 

- The platform searches system attributes, library attributes, existing custom attributes, import aliases, and localized names. 

- If a match exists, the platform suggests using the existing field. If no match exists, the platform offers to create a new workspace custom field with a chosen default type and assignment level. 

- Advanced settings (data type validation, localization tabs, channel visibility) can be managed later in the Field Settings dashboard to keep the initial flow fast. 

### Field Creation Governance (Anti-Duplication Wizard)


To prevent the dictionary from turning into a graveyard of duplicate fields (e.g., color_1, color_custom, cvet), the interface enforces a strict mini-wizard when clicking + Add field:

- As the user types, real-time lookups query the dictionary's codes, labels, translations, and global aliases.

- If a match or close synonym is detected (e.g., typing “Колір” when color is available), the wizard blocks blind creation and states: «The field “Color” already exists in the system library. Would you like to activate it for your products instead?»

- A custom field is generated only if the user explicitly rejects the library suggestion.

### Product Types and Templates


In documentation and architecture, they are called **Product Templates** or **Product Types**; in the UI, the preferred term is **Product Type** (Ukrainian/Russian: **Тип товара**). 

- For MVP, product types should be mostly invisible to the user. The default product type should be **Basic Product** (Ukrainian/Russian: **Обычный товар**). 

- Every product uses this default type by default so the user isn't forced to configure complex sets during onboarding. 

### Required Fields ****&**** Readiness Logic


The platform must clearly separate fields required for basic system operations from constraints imposed by specific sales channels. 

### Required for Product Creation


Only **one** field is strictly required to save a product record:

- name

If the user creates an entry with just a name, the system generates internal Product identity and saves it as a draft. SKU and GTIN may remain absent until explicitly supplied or produced by a separately Resolved identity policy. The platform must not guess an external SKU merely to persist a draft. All other metadata can be progressively enriched later.

### Required for B2B Publication


A product is valid for the native customer-facing B2B storefront projection when it satisfies the minimum transaction rules: 

- name must be present. 

- price must be present. 

- availability must be present. 

- status must be active. 

Images and descriptions are highly recommended but do not block publishing by default, as B2B buyers often order using raw lists or article codes. 

### Required for External Channels


Channel requirements (e.g., Google Merchant requiring gtin and brand) must never be mapped as strict database validation rules for saving a core product.

A product that is incomplete for external channels can still be safely saved in the system and published to the native B2B storefront if it satisfies the basic B2B Ready profile. External channel blocks are evaluated downstream inside the export/connector layer, not inside the core catalog API.

### Product Readiness Instead of Gamification


The system rejects decorative completeness percentages (e.g., *Product card completed: 65%*) because they provide zero operational context. Instead, it uses **Product Readiness Profiles**. 

Readiness answers a practical question: **Can this product be safely used for this specific action right now?**

- **B2B Ready**: Checked before publishing to the storefront. If missing: "Cannot publish to B2B: price is missing". 

- **Google Feed Ready**: Checked before marketplace connector sync. If missing: "Cannot export to Google Merchant: GTIN or brand is missing". 

- **SEO Ready**: Evaluation for search engine data extraction. If weak: "SEO content can be improved: description is missing". 

Readiness evaluation must not act as a permanent visual alert or noise on the default product card view. It appears conditionally during user operations (imports, exports, channel activation tabs). 

### Attribute Structure Definition

> **Superseded shape — see note under Purpose above.** The flat "one record
> has all these columns" schema below is the pre-Field-Foundation shape. The
> same metadata now splits across two entities (`03-DOMAIN_MODEL.md`, "Field
> Dictionary Context" is the canonical source):

Conceptually, this metadata is now distributed as:

**`FieldDefinition`** (entity-agnostic — what the field means):
- internal_code (e.g., cost_price, material) — renamed `code`
- ui_label & localized_labels
- data_type
- attribute_level (system, library, custom) — renamed `scope`
- is_localizable (boolean)
- is_multi_value (boolean)
- status (draft, active, deprecated, archived) — *(canonical `FieldDefinition.status` in
  `03-DOMAIN_MODEL.md` is currently `active, archived` only; `draft`/`deprecated`
  are not yet part of the implemented enum — treat `03-DOMAIN_MODEL.md` as the
  source of truth if these lists ever diverge further)*

**`FieldBinding`** (one row per entity type this field applies to — what it's
attached to and how it's stored):
- object_type (product, product_variant, customer, ...) — replaces
  `assignment_level (product, variant, both)`; "both" is two `FieldBinding`
  rows, not one value
- storage_type / storage_path
- field_group — renamed `attribute_group`
- is_required / is_filterable / is_sortable
- visibility_settings (admin card, admin table, B2B storefront, exports)
- sort_order

**`workspace_import_aliases`** (separate table, not a JSON/array column on
the definition):
- Previously described here as `import_aliases (stored as database array/json,
  not hardcoded in code)`. This is superseded — aliases live in the
  tenant-isolated `workspace_import_aliases` table (see "Anti-Duplication and
  Smart Import Layer" in `03-DOMAIN_MODEL.md`), scoped per `field_binding_id`,
  not as an array column on the definition record itself.

### Unit and tolerance of a number

ADR-016, extended on 2026-12-29 and 2026-12-31. A `FieldDefinition` of the type number or decimal has four properties:

- **`unit`**: an id of `App\Support\Fields\MeasureUnits`, the only table of units. Empty means the unit the label names at its end
  («Вага, кг»), when it names exactly one, then the one in the code of the field (`c_width_cm`); the platform's own columns (`width_mm`,
  `net_weight`) have a fixed one. A unit chosen by a person wins; `none` means that a person has decided that there is no unit. Values are
  stored as before, as a bare number in the unit of the field. Choosing a unit converts nothing, so when numbers are already stored a
  person confirms that they are in it, the first time too.
- **`tolerance_percent`**: by how much two proven numbers may differ and still be one value. 0 unless a person sets it.
- **`is_safety`**: the characteristic concerns safety, for example the maximum weight of a child or a voltage. Its tolerance is always 0;
  the model enforces this, not only the form.
- **`other_measures`**: words of what is measured differently, for example «люлька» for the weight of a stroller with its seat. A number
  whose nearest words name one of them (all the words, when it is a phrase like «ширина сидіння») is no value of the field, whoever states it. Empty by default; the words are data of the shop.

Whether a field keeps the lower or the upper end of a range, and whether it is about the folded or the packed thing, is read from its name
(«Мінімальний зріст», «Вік_до», «Ширина у складеному вигляді») and needs no setting.

Read them with `measureUnit()` and `automaticTolerancePercent()`, never from the columns. They are columns and not keys of
`validation_rules`: a number with any validation rule is refused by the writer of values, and a refresh of the structure of a channel
rewrites the rules of a field.

Only a person's doubt is asked about: a field whose label says nothing about its unit and is no count («Кількість коліс»). The screen is
«Поля товару», tabs «Числові», «Без одиниці» and «Безпека»: the list, and beside it the unit, where it comes from, an example of two
sources and, under «Розширені налаштування», the tolerance, safety and the words of other measures. «Матриця полів» is a read-only register and has no units.

**Data, not code.** Factors and names in every language are those of Unicode CLDR, which ICU carries inside PHP (`MeasureConversion` reads
them; nothing is downloaded, PHP needs the full data of ICU). `resources/data/measure_units.php` adds what CLDR does not have: which units a
shop compares, how suppliers write them, and the words by which a label tells what is measured. A new spelling is one word there.

**Doubt gives no unit, never a wrong one.**

- Case is kept: «MHz» is not «mHz», «mA» is not «MA». Another case is accepted only where it carries no meaning («KG», «mhz»). «Mb» is written
  for megabits and for megabytes, so it names nothing.
- A unit must be one of what the label measures: «Вага, см», «Ширина, кг» and «Кількість коліс, кг» have none, also when the code of the field
  or another language names one. `quantities` in the data file say in which measures the words of a label are measured. Two units give none
  («Вага, кг (lbs)»); a letter beside a unit is a size («Висота, см (L)» is centimetres).
- A word with two meanings is settled by the rest of the label: «Вес, г.» is grams, «Возраст, г.» years, «Час роботи, год» hours. «Параметр, г.»
  and «Гарантія, год» name nothing.
- Units of different measures are never converted, nor months to days.

### Where a field comes from, its one card and the unit of a channel

ADR-129. Three facts about a field are different things and are shown apart:

- **who may change it**: `scope` (the platform, its library, the shop);
- **how it appeared**: `created_via` and `created_by_connector_account_id`, read with `FieldDefinition::origin()`. A field created from the
  structure of a channel names that channel, one created by a person says so, and an older field that left no trace says «Невідомо». It is never guessed;
- **where it goes**: the mappings of fields. One field may go to many channels.

The list «Поля товару» shows the last two as the columns «Звідки поле» and «Канали», both can be sorted and filtered.

**One card** (`FieldMeasurePanel`) holds everything a person may change in a field: name, unit, the unit in each channel, tolerance, safety, other
measures, show and order, archive. It is the same component beside the list of fields and over the mapping of a channel. The former
edit page leads to it. Whoever may not change the field sees why; whoever may only map changes only the units of the channels.

It saves only what the person has changed since it was opened, so an older tab never undoes a unit or a mark of safety set by somebody else.
When two people have changed the same value, the second one sees what is saved now and decides. The mapping of a channel follows the same rule
(`OpenForm`) under the same lock, and saves an attribute together with its unit or neither of them.

**Only possible units.** A unit that is known, named by the label or confirmed by a person, allows only units it can be converted to: a field in
centimetres never gets pixels, one in kilograms never g/m². The words of a label («ширина», «вага») only help while no unit is known. To
measure something else, a person first saves «Без одиниці». The form offers only these, and the service and the model refuse the
rest (`MeasureUnits::allowed()`). There is no list of exceptions by category.

**The unit of a channel** is a fact about the attribute of the channel. Only the choice of a person is stored, in `field_mappings.external_unit`.
Without a choice it is the unit the attribute states itself in its label or code now; when it states none, the unit of the field. The card,
the mapping, the check and the transfer all ask `ChannelUnitService`. When the structure of the shop is read again and an attribute states another
unit, mappings without a choice follow it at once, a choice stays, and what was checked with the old unit is checked again.
Then, on the way to the channel only:

- the number is converted by the factors of CLDR: 32 cm goes to an attribute in millimetres as 320. The stored value never changes;
- nothing doubtful is sent. A unit of another measure (`measure_unit_mismatch`), and an attribute with a unit when the unit of the field
  is unknown (`measure_unit_unknown`), stop the product with a clear reason. A plain count needs no unit;
- the conversion is part of the revision of the configuration, so products checked before are checked again. Where nothing is converted, the
  revision stays as it was;
- the attribute `weight` of Magento has the unit of the whole shop, set in Magento itself. A mapping never gives it one, and its number goes only
  from the weight of the product: a value of another field mapped to it stops the product ([GAP-023](IMPLEMENTATION_GAPS.md)).

### Automation of units and tolerances: approved, not built

Approved by the owner on 2026-12-30 (ADR-016). A person works only with exceptions and answers once for a characteristic. None of this holds
up the collection of reviews, and none of it is a second table or screen.

**Where the unit comes from**, the first that answers wins:

1. the decision of a person (built);
2. the unit in the structure of a connected system, when it states one reliably;
3. the code and the name of the characteristic (built, and the platform's own columns);
4. a decision confirmed earlier for the same kind of characteristic;
5. a proposal of AI from the category, the name and examples of values.

The fourth and the fifth are shown as a proposal, and a person confirms it. AI goes through `AiGateway` and needs the owner's permission for
paid requests. Today, when the name tells only what is measured («Ширина шасі»), the likely units are offered as buttons.

**The dictionary** stays one for the whole platform. A shop will be able to add its own spellings, seen by that shop only.

**Conversion and tolerance are two things.** 7 kg and 7000 g are one value. Whether 7 kg and 7.1 kg are, the tolerance says. 7 kg and 70 cm
can never be compared.

**Tolerance is inherited**: platform, shop, group of categories, characteristic; the nearest one set wins, and 0% is the start everywhere.
Later the platform may propose a tolerance from confirmed decisions. A characteristic about safety always needs an exact match, whatever is
inherited; the mark of safety will be proposed automatically.

### Attribute Code Specifications


Every attribute in the dictionary must have an immutable, unique system identifier (internal_code).

**Generation Rules: **System and library codes are hardcoded (e.g., name, brand, color). Workspace custom attributes must automatically generate an English-safe lowercase slug based on the user's initial input (e.g., user types “Длина кабеля” → system generates c_dlina_kabelya or prompts for an English fallback).

Code values must be web-safe, API-friendly, and completely decoupled from any changes made to user-facing UI labels.

### Attribute Data Types


- **MVP Supported**: text, long text, number, decimal, money, boolean, date, select,
  multi-select, image, URL, computed (system-defined read-only fields only — merchants cannot
  create custom computed fields in MVP).

- **Future Extension**: file, JSON, measurement, rich text.

Note: `relation`-backed fields (e.g. `category`, `brand`) are represented through
`storage_type = relation` on a `FieldBinding` (`field_bindings` table — see
`03-DOMAIN_MODEL.md`, "Field Foundation"; previously `attribute_definitions`),
not through a `data_type` value. `relation` is not a `data_type`.

Note: `value_jsonb` in the dynamic value tables (see 03-DOMAIN_MODEL.md) is a storage column for
structured/internal/localized/multi-value payloads. It does not mean merchant-created JSON
attribute fields are supported in MVP. Adding `json` as a user-facing `data_type` requires a
separate documentation-level decision.

### Localization Architectural Rules


### Localizable vs Non-Localizable Split:

**Decision [Resolved — Multilingual product content, 2026-12-13]** (see `03-DOMAIN_MODEL.md` → Domain Decisions → "Multilingual product content"):

- `name`, `description`, `meta_title` / `meta_description` — `is_localizable = true`. Values are JSONB translation objects keyed by content locale (`{"uk": "...", "ru": "...", "en": "...", "de": "..."}`) stored in dedicated JSON columns `products.name_translations`, `products.description_translations`, `products.meta_title_translations`, `products.meta_description_translations` (`storage_type: Column`, `storage_path` = the `*_translations` column). The scalar columns `products.name`, `products.description`, `products.meta_title`, `products.meta_description` are kept as **primary-locale projections** for list display, admin search, sorting and legacy readers only; they are never a value source for channel export, import/export files, API or completeness.
- `short_description` — `is_localizable = true`. Stored via dynamic value storage (`storage_type: Dynamic`, `value_jsonb[locale]`), not as a scalar column. Unchanged.
- User-facing localized content fields that use dynamic storage must be marked `is_localizable = true`.

**Implementation status:** until slice L-1b is merged, runtime still stores `name` / `description` as non-localizable scalar columns and `meta_title` / `meta_description` have no seeded `FieldDefinition` / `FieldBinding`. Slice L-1b flips runtime and the canonical registry rows in the same change.

The items previously listed under "Future multilingual `name` / `description`" (storage migration, fallback locale, API/import/export contract, search/indexing behavior, channel override behavior, migration of existing values) are decided in the Domain Decision referenced above.

Localized field labels (`localized_labels`) describe the attribute name in the UI; they do not make the field value localized.

Custom text attributes can also toggle `is_localizable` per field definition.

- Operational and identity fields assigned at the Variant-Level (sku, gtin, price, sale_price, cost_price, availability) are strictly `is_localizable = false`.

**Content locales vs interface locales:** content locales are a workspace setting (`workspaces.content_primary_locale`, `workspaces.content_locales`; supported set `uk`, `ru`, `en`, `de`, ISO 639-1 codes). The interface locale (`app()->getLocale()`, `lang/*.json`) never selects which content locale is read or written.

**UI constraint (amended 2026-12-13, owner decision):** the main product card is edited in the workspace primary content locale. Other enabled content locales are edited in a dedicated "Переклади" tab of the product card, side by side with the primary-locale text, with missing / outdated indicators. No locale toggles are added to other product card tabs. Dedicated translation tables remain a future migration path only, subject to explicit architecture review (see revisit triggers in the Domain Decision).

### Attribute Groups


For UI rendering layout, attributes are filtered into logical tabs: *Basic information*, *Identifiers*, *Pricing*, *Availability*, *Images and media*, *Descriptions*, *Characteristics*, *B2B*, *SEO*, *Logistics*, *Internal*. Groups serve visualization organization only and must not inject hidden business logic.

#### Customer `field_group` taxonomy

Customer system fields reuse several Product group codes and add two Customer-only groups:

| `field_group` | Purpose | Customer fields | Notes |
|---|---|---|---|
| `basic_information` | Core identity and status | `name`, `is_active`, `short_name` | Reused from Product taxonomy |
| `identifiers` | Legal and external IDs | `edrpou`, `ipn`, `onec_guid` | `edrpou` / `ipn` reused from Product taxonomy. `onec_guid` is a Customer-side legacy 1C identity column, **not** a Product System Attribute (DEC-011). |
| `contacts` | People and communication | `email`, `manager_name`, `manager_phone` | **Customer-only** — not used for Product fields |
| `commercial_terms` | Financial and pricing defaults | `payment_delay_days`, `credit_limit`, `current_debt`, `default_price_list_id` | **Customer-only** — B2B cabinet hides `credit_limit` / `current_debt` |
| `internal` | Staff-only references | `account_manager_id`, `backup_manager_id` | Reused from Product taxonomy |

Product-specific groups (`pricing`, `availability`, `images_media`, `descriptions`, `characteristics`, `b2b`, `seo`, `logistics`) remain Product/Variant-only and must not be assigned to Customer bindings.

### Attribute Scope Definition


- **System Scope: **Read-only structure definitions. Available globally.

- **Platform Library Scope: **Pre-defined structure definitions. Can be activated or deactivated per workspace.

- **Workspace Custom Scope: **Created inside a specific workspace. Isolated completely to that workspace_id.

**Future-Proofing: **The architecture must allow these scopes to later accept category_id or channel_id constraints, but for MVP, all custom scopes are flatly global across the entire workspace.

### Smart Import and Normalization


### Import Header Normalization


The ImportHeaderNormalizer service strips formatting discrepancies before comparing column headers against the dictionary aliases. Normalization steps: 

- Trim leading/trailing whitespaces and strip punctuation. 

- Convert characters to lowercase / casefold form. 

- Collapse repeated or non-breaking spaces into single normal spaces. 

- Normalize Unicode strings. 

### A file fills products that are there [Proposed, 2027-01-01]

ADR-130, CAT-011. Suppliers and manufacturers give characteristics in files. Before, a row with a known article was skipped. A file is a source like a page on the internet: it may be wrong, so what can be read in two ways is never written.

- **Order of sources.** Files of suppliers and manufacturers are the main source. Documents of a manufacturer confirm safety and settle contradictions. The internet is searched for the rest. All of them go through one register (`CharacteristicRegister`), and a person sees only exceptions on one page.
- **Whose product it is** (`ProductImportApplyContext::match`). The barcode, without leading zeros and with a right check digit. An article alone counts only when the articles of the file are ours: a person says so, or the file is our own table for suppliers. A barcode of several products, an article and a barcode of different products, and our article with another barcode stop the row with a reason.
- **What a cell means** (`ProductImportFieldCoercion::read`). A number needs a unit: beside it, in the heading («Вага, г»), or chosen once for the column. A unit of another measure, other words in the cell, a fraction in a field of whole numbers and «1,250 кг» are left out. When nobody knows the unit of the field («Weight»), a number with a unit is left out too, and the report asks to choose the unit in the card of the field. A dash and «n/a» are an empty cell. One unclear cell does not stop the other characteristics of the product.
- **Rows that disagree.** All rows of the file are read first. Two values for one characteristic of one product fill nothing, whatever the order of the rows; equal values in different units are one value. The same for a name that stands twice in one row.
- **What becomes a question.** A value about safety, a value that contradicts something found before (beyond the tolerance of the field, ADR-016) and a zero of a measured field. The question shows the file, the row and the other sources. A search that comes later keeps what the file said.
- **Between the check and the writing.** What the person saw is kept with the file: a product whose article or barcode has changed since and a field whose unit, type, list or mark of safety has changed are left out. The product is locked while it is filled, so two files at once cannot both win.
- **Drafts.** When the file matches at least one product, new products are only counted; a person may ask for drafts. A file with new products only works as before.
- **Packed characteristics** (`PackedColumns`). A column whose cells are pairs («Weight: 5 kg; Width: 60 cm», `color=Red,size=M`, a list with one pair in a line) gives a column for each name when at least 90% of the sampled cells are packed the same way. Columns «name / unit / value», also repeated for every characteristic, are read the same way. The way of finding them is taken from the module SmartImport of [UnoPim](https://github.com/unopim/unopim) (MIT).
- **What to ask for** (`MissingCharacteristicsFile`). One table for a type of goods and a brand: only products that miss something, an empty cell is a question, a dash is a known value, the unit is in the heading.
- **Not built:** loading files by a schedule from an address or a folder, XML and YML.

### Import Aliases Setup


Aliases are checked after normalization. The default seed maps common localized synonyms: 

- name: *Назва, Название, Наименование, Name, Title*

- sku: *Артикул, Код, SKU, Code, Item Code*

- gtin: *EAN, GTIN, Barcode, Штрихкод*

- price: *Цена, Ціна, Price, РРЦ*

- availability: *Остаток, Залишок, Stock, Availability*

The mapping matching engine executes via a strict priority chain: Exact code match $\rightarrow$ Normalized global alias match $\rightarrow$ Normalized localized label match $\rightarrow$ Saved workspace-specific historic mapping source rule. 

### Smart Import Matching: Fuzzy ****&**** Manual Steps


When a file is uploaded, the matching engine runs down the priority chain. If automated matching fails to hit an exact internal code or existing alias, the system triggers the fallback pipeline:

- **Fuzzy Suggestion: **If a column header normalization yields a high confidence score (e.g., «Колор» vs «Color»), the UI displays a suggestion: «We think this column is “Color”. Confirm?»

- **Manual User Mapping: **If confidence is low, the user must manually select the appropriate attribute from a searchable dropdown of the current Workspace Dictionary.

- **Automated Memory: **Once a user manually maps an unknown header or confirms a fuzzy suggestion, the platform automatically saves this exact raw string as a new row in `workspace_import_aliases`, scoped to the resolved `field_binding_id` and this workspace (not an array column on the field definition — see "Attribute Structure Definition" above). Future imports of the same file structure will map automatically.

### Workspace-Specific Aliases


Custom import mappings created by a specific company must live strictly inside a tenant-isolated storage layer (e.g., workspace_import_aliases).

They must never modify or pollute the global Platform Attribute Library configuration data, ensuring that one company’s internal naming conventions or typos do not affect other workspaces on the SaaS platform.

### Channel ****&**** Calculated Fields Governance


### Channel Mappings Protection


To avoid polluting the platform core with dynamic marketplace structures, channel-specific variations must use mapping layers. Core tables must never contain temporary attributes like google_title, rozetka_price, or prom_description. Instead, transformations are handled inside the respective output connector runtime logic. 

### Operational Fields vs Product Attributes


Calculated operational states must not be dumped into the dictionary as user-editable fields. 

- name and cost_price are manageable fields. 

- margin_percentage, stock_warning_status, and b2b_readiness_status are transient or calculated database projections and must declare their specific computing logic transparently. 

### Calculated Fields Implementation Boundary


Calculated properties like margin_percentage (computed from price and cost_price) or b2b_readiness_status must never be stored as standard editable rows inside the attribute_values tables.

They are defined within the dictionary schema as metadata records with a data_type: computed property and a documented calculation formula strategy. The application layer handles them as dynamic runtime properties or read-only database view projections.

### Visibility ****&**** Permissions Governance


- **Cost Price Safety**: cost_price is strictly classified as internal business information. It is excluded from the customer-facing storefront projection layers by default and can never be leaked unless an explicit toggle is turned on in the workspace settings. 

- System attributes can have their values edited by workspace managers, but their structure definition, field codes, and data types cannot be modified or deleted. Deprecation is always preferred over deletion to protect historical log data integrity. 

### Editing Permissions ****&**** Roles


**Definition Permissions: **Only system administrators can modify System and Library attribute structures. Workspace managers can create, archive, or deprecate Workspace Custom attributes, but cannot alter core system fields.

**Value Permissions: **Workspace users with Catalog Editor roles can modify the values of any active attribute inside a product card. Financial attributes like cost_price must be gated behind specific managerial role permissions.

**[Resolved — Field creation governance and role tiers, 2026-12-12]**

Runtime enforcement for field **structure** (create, edit bindings/metadata, archive) is centralized in `App\Support\Fields\FieldDefinitionGovernance`. “System administrators” in this section means users for whom `FieldDefinitionGovernance::isPlatformOwner()` is true: the dedicated `users.is_platform_owner` mark, not a role and not company Admin (**GAP-030**, closed 2026-12-23).

| Role tier | Structure permissions |
|---|---|
| **Platform owner** (`FieldDefinitionGovernance::isPlatformOwner`) | Create and edit **Platform library** fields (`scope = platform_library`, `workspace_id IS NULL`) visible to all workspaces; may also create **Workspace custom** fields in the active workspace. **System** fields (`scope = system`) are never created or edited through admin UI. |
| **Workspace user with `manage_product_structure`** | Create, edit, and archive **Workspace custom** fields (`scope = workspace_custom`, `workspace_id = current workspace`) only. May **view** global/library fields but must not mutate them. |
| **Everyone else** | No field structure changes; may edit **values** on product cards as today. |

**Attribute code prefix rule:** Workspace custom codes **must** use the `c_` prefix (`^c_[a-z0-9_]{2,60}$`). Platform library codes **must not** use `c_` (`^[a-z][a-z0-9_]{1,63}$`). This keeps company fields disjoint from global/library codes even though the database unique index is per `(workspace_uniqueness_key, code)`.

**Duplicate protection (create wizard):** Hard blocks — same code; same normalized title (uk/ru/en); import alias collision in `workspace_import_aliases`; canonical registry code or title; archived field with same code. Soft warning — similar titles (Levenshtein ≤ 2 when length ≥ 5, or substring when length ≥ 4) requires explicit “Це інше поле” confirmation.

**Lifecycle:** Custom and library fields are **archived** (`status = archived`), not deleted from admin UI. Product values are retained.

**Product card visibility:** A dynamic field appears on the product workbench only when it is placed on the product’s **Product Type** (`ProductTypeFieldPlacement`). Creating a field alone does not guarantee card placement unless structure reconciliation or an explicit placement step adds it.

### MVP Scope


### Included in MVP


- Full system attributes seed separated by Product and Variant assignment levels.

- Platform Attribute Library seed with automated search-lookup on product creation.

- Workspace custom attributes stored globally within the workspace.

- Import header normalization engine and automated alias dictionary mapping suggestions.

- Basic Product Type default setup.

- Contextual Readiness checks for B2B storefront publication.

- Cost price visibility masking rules.

### Excluded from MVP


- Category-specific attribute visibility conditions. 

- Custom Product Type creation interfaces and inheritance rules. 

- AI-driven unstructured text attribute parsing workflows. 

- Multi-layered enterprise asset approval workflows. 

## Open Decisions


The following architectural decisions must be finalized before implementation, keeping the system ready for future scales:

- **Attribute storage model:** Status: Resolved. See `03-DOMAIN_MODEL.md → Domain Decisions →
  Attribute storage model`. This item is no longer open; it must not be re-litigated here.

- **Translation storage:**

- **Direction:** Final Domain Model Decision: Localizable attribute values are strictly stored as JSONB translation objects inside the database. If is_localizable = true for an attribute definition, flat string overwrites upon the value record are strictly prohibited. The MVP administration interface will expose and accept only the primary workspace language to minimize onboarding friction. However, the underlying database structure must enforce this JSONB localized layout from day one. Dedicated translation tables are a future migration path only, subject to explicit architecture review before implementation.

- **Applied to Product core content (2026-12-13):** `name`, `description`, `meta_title`, `meta_description` follow this decision via JSON translation columns with primary-locale projections, plus a provenance table that stores no values. See `03-DOMAIN_MODEL.md` → Domain Decisions → "Multilingual product content". This is not the dedicated-translation-table migration path.

- **Readiness profiles configuration:**

- **Direction:** The validation rules for readiness profiles (B2B Ready, Google Ready, etc.) must be stored as configuration or seed data rather than being permanently hardcoded into the platform core. This keeps the validation logic flexible as channel requirements evolve.

- **Product type UI:**

- **Direction:** While the database architecture must support product types and attribute sets from the beginning, the MVP UI will completely hide advanced product type management from ordinary users to keep onboarding friction-free.

- **Category-specific attributes:**

- **Direction (updated 2026-12-11):** Master field definitions remain
  workspace-global. **Connector FieldMappings** may be scoped per Magento
  attribute set so one Master field (e.g. «Колір») maps to different Magento
  attributes per set. The product workbench will show fields for the product’s
  attribute set; AI may propose values per set (follow-on tasks). The shared
  `color` Magento attribute is not filled with full per-category shade lists —
  category shades use `c_*_color` set-scoped mappings; `color` stays reserved for
  short base palettes / optional «Група кольору». See `03-DOMAIN_MODEL.md` →
  [Resolved — Field mapping attribute-set scope, 2026-12-11].

## Final Principle


The Attribute Dictionary must make product data structured without making the product feel complicated to the end-user.

A business owner or manager should be able to start with just one simple product name to get up and running. The platform should then gradually, contextually help the user improve, enrich, map, publish, and reuse that product data across any channel or external system. The underlying architecture must strictly prevent data chaos under the hood while keeping the administration interface clean, familiar, and simple enough for a non-technical user.
