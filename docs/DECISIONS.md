# Product decisions

What the owner has decided about the platform, in one list. Every record has a permanent number and links to the full text.

- **Status of a decision:** `approved` is binding; `proposed` is a useful idea nobody has approved yet; `deferred` is approved
  for later; `superseded` was replaced and stays here with a link to the replacement.
- Whether the thing is **built** is a different question. The answer is the State column of [CAPABILITIES.md](CAPABILITIES.md)
  and the note "Not built" here.
- An approved decision stays in force even when its detailed text is missing in `docs/`: that is a documentation gap to close.
- A better solution than an approved one is welcome. Propose it openly as a replacement; after the owner's approval add a new
  record and mark the old one `superseded` in the same pull request. Records are never deleted and numbers are never reused.
- A new record takes the next number after the highest one, in whichever section it belongs. A proposal of a model or a developer is
  `proposed` until the owner approves it in words.
- Decisions about single product fields are in [CANONICAL_PRODUCT_FIELD_REGISTRY.md](CANONICAL_PRODUCT_FIELD_REGISTRY.md)
  (`DEC-…`), known gaps in [IMPLEMENTATION_GAPS.md](IMPLEMENTATION_GAPS.md) (`GAP-…`). They are not repeated here.
- This repository is public: no internal conversations, prices, suppliers' data, personal data or server addresses.

`tests/Unit/CapabilityRegistryTest.php` checks numbers, statuses, dates and links.

## Principles

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-001 | The platform is universal: shops of any trade, country and language. The first client is a test example, its specifics are settings and data | approved | 2026-12-23 | Nothing is built in advance without a present task | | [text](04-ARCHITECTURE_PRINCIPLES.md#universality-of-the-platform-resolved-2026-12-23) |
| ADR-002 | Automation first: a person sets up connections, category mapping and the SEO level once, then sees products ready for publishing and rare clear exceptions. Answers are reused | approved | 2026-12-24 | Manual modes only as optional advanced settings. How far AI decides without a person: ADR-024 | | here |
| ADR-003 | Reuse before building: first what the platform has, then what its components have, then the practice of leading platforms | approved | 2026-12-14 | A documented decision may be improved, by an open replacement | | [text](04-ARCHITECTURE_PRINCIPLES.md#universality-of-the-platform-resolved-2026-12-23) |
| ADR-004 | The platform stays the base; Akeneo and other PIM systems are a reference for screens, not a replacement | approved | 2026-12-13 | | | here |
| ADR-005 | A function that is not ready is shown inactive with «Незабаром», not hidden and not clickable | approved | 2026-12-15 | | CAT-001 | here |
| ADR-098 | The goal is the best functions of the leading platforms together with a fully automatic mode. A better solution inside approved limits is made without asking; the owner is asked only about objections and real choices. Reports are short: the result, what is needed from the owner, a link | approved | 2026-12-24 | Merging products, writing to outside systems, paid requests and merging code still need their own permission | | here |

## Catalogue and product data

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-010 | One field matrix and the existing field and option mappings serve every source, channel and process | approved | 2026-09-22 | No second list of fields for names, SEO or groups | CAT-005, CH-006 | [mapping](CONNECTOR_INTEGRATION_UX_CONTRACT.md#7-mapping--layer-b) |
| ADR-011 | A mapping may be scoped to a Magento attribute set: one platform field, for example colour, with its own Magento attribute and list of values in each set | approved | 2026-12-11 | A shop-wide mapping stays the default. Today a person confirms every row of a set; accepting exact matches by a rule: ADR-026 | CH-006 | here |
| ADR-012 | Texts are kept per language, with one primary language. Languages of the first shop: uk, ru, en, de | approved | 2026-12-13 | Writing other languages to Magento store views only after certification and a separate approval | CAT-006 | [text](03-DOMAIN_MODEL.md#multilingual-product-content-resolved--2026-12-13) |
| ADR-013 | Values corrected by a person are protected from machines, in every language separately | approved | 2026-12-23 | The name process must add this check itself before it writes | CAT-006, AI-003 | [text](03-DOMAIN_MODEL.md#multilingual-product-content-resolved--2026-12-13) |
| ADR-014 | What the product is gets recognised once in the platform; categories, attribute sets, characteristics, names, groups and descriptions read the same result | approved | 2026-12-19 | Today the result is computed on the fly and not stored. Not built: storing it, using it for categories and attributes | AI-003, CAT-003 | [parsing result](AI_AND_SEO.md#product-names-process) |
| ADR-015 | Completeness is a percent with a ceiling: while required data is missing it is at most 69, required data complete gives 70, recommended data adds up to 100 | approved | 2026-12-10 | Weights are versioned settings. In the table of a channel a value the channel itself requires counts as required data too | CAT-004 | here |
| ADR-016 | Numeric characteristics get a unit and a meaning as a property of the platform field | approved | 2026-12-19 | Not built | CAT-005 | [gap](IMPLEMENTATION_GAPS.md#gap-023--explicit-measurement-valueunit-storage-is-unresolved) |
| ADR-017 | A file import creates drafts in the catalogue | approved | 2026-12-13 | Nothing is published by an import | CAT-011 | here |
| ADR-018 | Products with different SKUs are never linked automatically; a likely match is only shown | approved | 2026-12-14 | A separate "SKU in the channel" field is a later idea | CH-003, CH-008 | here |
| ADR-019 | Photos are copied to the platform's own storage; channels take them from there. An original goes to a cheap archive after an improved version is accepted, with a setting not to keep originals | approved | 2026-12-14 | Not built: archive and setting. No mass download before the storage is configured | CAT-010 | here |
| ADR-020 | Separate cards of one model are proposed as a group of variants (preview) | approved | 2026-12-24 | Stage 1 changes no product, source or channel | CAT-003 | [text](03-DOMAIN_MODEL.md#variant-groups-rules-and-preview-resolved-for-stage-1--2026-12-24) |
| ADR-021 | Physical merging and splitting of variants | proposed | 2026-12-24 | Forbidden until the owner approves a scheme of merging and splitting. Open: splitting without losing fresh data, history and resending per source card, weight and size per variant, declared choices of already published products | CAT-003 | [limits](03-DOMAIN_MODEL.md#variant-groups-rules-and-preview-resolved-for-stage-1--2026-12-24) |
| ADR-022 | A brand is a confirmed trade mark or empty; a value of a source may be marked "not a brand". Brands are matched once and remembered | approved | 2026-12-22 | Brands are never created silently | CAT-008, SRC-005 | [brand](reviews/MASTER_BRAND_ENTITY_2026_10_07.md) |

## Automatic preparation

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-023 | Automatic assignment of categories adds to the manual one and never overwrites it. Only a confirmed source-to-channel link without contradictions is assigned by itself; an analogy is a suggestion with a reason | approved | 2026-12-12 | Search by meaning is prepared in the architecture only. Paid AI is an option, off by default | CH-004 | here |
| ADR-024 | Mass preparation of products runs by itself, with one place for exceptions on the existing page of the channel. A manual start stays as a bulk action and in the product card, for repeated processing | approved | 2026-12-24 | Built: the place for exceptions. Not built: preparation that runs by itself. No second table of products. A rule may accept a decision without a person only after the owner has agreed the results of a pilot; until then ADR-025 holds | CH-001, AI-005 | here |
| ADR-025 | AI proposes types, categories, mappings and values; a person or a domain rule accepts | approved | 2026-09-15 | AI never links products to a channel, accepts its own mapping, overwrites product data or writes outside silently | AI-005 | [contract §16](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#16-ai-governance-compatibility) |
| ADR-026 | A single exact match of a field or value without contradictions is accepted by a rule, with the reason and an undo; a person sees only the doubtful ones | proposed | 2026-12-24 | Waits for the owner. A refusal of a person has to be remembered | CH-006 | here |
| ADR-093 | Proposed changes are checked in the existing table of the channel: photo, SKU, value now, proposed value, reason and consequences. A person accepts all, a part, corrects or rejects. Two rows stand above the table: the state of the products, and the problems with their number of products and a colour: red stops the transfer, yellow makes the card worse. There is one card per kind of problem, never one per attribute, value or field. A problem chosen there filters the same table and shows the value now and the proposed one, or names for each product the empty fields; the list can be narrowed to one field. There are no tabs for views and no separate queue of questions | approved | 2026-12-24 | Built: category and attribute set, without AI. Not built: proposals for characteristics, texts and photos; a remembered rejection, today a person chooses another value. Only values that exist in the channel are proposed | CH-001, AI-005 | here |
| ADR-094 | A decision about a product is remembered: unchanged data never brings the same question back. A general rule for new products is a separate choice, switched off beforehand, shown with its exact conditions and matching products | approved | 2026-12-24 | Built for category and attribute set. Not built: a remembered rejection, rules for values. A correction in one card concerns that card only. Data about safety never gets such a rule | CH-004, CH-006, AI-005 | here |
| ADR-095 | Empty fields of a new product may be filled by a rule the owner switched on, after a check of the source, of the exact model and of the allowed value. A filled value that contradicts is shown for comparison and never replaced silently | approved | 2026-12-24 | Not built. Confidence of a model, or two models reading one text, is no proof. No second paid model where a check in code is enough. Data about the safety of a child is confirmed by a person | AI-005, CAT-005 | here |
| ADR-096 | Whether new products enter a channel by themselves is a setting of each channel: all, by category, by brand, by conditions, or by hand only | approved | 2026-12-24 | Conditions are category with its subcategories and brand. Only products created after the rule was switched on; a product taken out by hand does not return; a check starts, a transfer never does. It is a rule of the owner, so AI still links nothing to a channel | CH-002 | here |
| ADR-097 | Targets: at least 95% of products ready without a person, at most 10 questions and 5 errors per 1,000 products. The first 100 products find system errors only; a wider sample and measured costs of every operation come before automatic work | approved | 2026-12-24 | Not built. Estimated costs of AI are not used as prices | AI-001, AI-005 | here |

## Sources and the exchange with Odoo

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-030 | Any system can be a source. Categories of the platform are the categories of the B2B channel. In each channel a person picks a source, then maps its categories to those of the channel | approved | 2026-12-16 | Amends ADR-031 where it said that the platform tree leads all channels | SRC-001, SRC-004, CAT-007, SYS-005 | here |
| ADR-031 | Every channel has its own category map, confirmed by a person; dangerous changes are previewed; archive instead of delete | approved | 2026-12-13 | | CAT-007, CH-004 | [architecture](reviews/CATEGORY_CLASSIFICATION_ARCHITECTURE_2026_10_07.md) |
| ADR-032 | Odoo is read on a schedule with a regular full check; changes made in Odoo later do not overwrite prepared data | approved | 2026-12-16 | No incoming web hook at the start (a technical choice, may be added later). The key of a link is the record of the source, not the SKU | SRC-001, SRC-002 | here |
| ADR-033 | New products of Odoo wait in a queue; automatic intake is a setting of the source, off by default | approved | 2026-12-16 | Unclear brand, category or identity goes to a person | SRC-002 | here |
| ADR-034 | Purchase prices, costs and suppliers' prices are never read by the platform | approved | 2026-12-16 | Only fields of an allow list are requested | SRC-002 | here |
| ADR-035 | The approved Ukrainian name is made in the platform and returned to the working name of the Odoo card | approved | 2026-12-21 | Only an approved name, by an explicit action. Other languages and SEO texts are not sent. Do not design the transport again. Odoo writes the first name of a card in preparation itself; a later one is offered to an employee for confirmation. Not built: the platform does not send the later name yet | SRC-003 | [text](03-DOMAIN_MODEL.md#approved-product-name-is-returned-to-odoo-resolved--2026-12-21-confirmed-2026-12-23) |
| ADR-036 | Original supplier names, articles, barcodes and purchase offers are kept unchanged; every name is composed from the original | approved | 2026-12-23 | A product without an original keeps its first name before a composed one is written | SRC-001, AI-003 | [text](03-DOMAIN_MODEL.md#approved-product-name-is-returned-to-odoo-resolved--2026-12-21-confirmed-2026-12-23) |
| ADR-037 | Magento categories of a product are shown in Odoo as reference text | approved | 2026-12-21 | Never the category of Odoo itself and never read back | SRC-003 | here |
| ADR-038 | Separate cards of Odoo are exchanged card by card, also when Magento shows them as variants of one product | approved | 2026-12-21 | Holds until a scheme for ADR-021 is approved | SRC-003, CAT-003 | [text](03-DOMAIN_MODEL.md#approved-product-name-is-returned-to-odoo-resolved--2026-12-21-confirmed-2026-12-23) |

## Magento and other channels

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-040 | One table for the daily work with products of a channel | approved | 2026-09-21 | Extend it; do not build a second one. A remote-only row and a local product are not mixed in one list | CH-001 | [contract §4](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#4-merchant-information-architecture) |
| ADR-041 | Data completeness, readiness for a channel and concrete problems are three different things, shown separately | approved | 2026-09-22 | No single mega-status | CH-001, CAT-004 | [contract §4](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#view-aware-channel-worklists-resolved--2026-09-21-amended-2026-09-22) |
| ADR-042 | One common cause is one question with the number of affected products | approved | 2026-09-15 | No second database of problems | CH-001, CH-007 | [contract §5](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#5-root-cause-first-remediation-stays-above-product-detail) |
| ADR-043 | The menu «Канали» has one entry per channel; the common list of products stays light, details of a channel are on its page | approved | 2026-12-13 | | SYS-005, CAT-001, CH-001 | here |
| ADR-044 | Categories, sets and attributes of Magento are read, not created, in the current version | approved | 2026-12-12 | A protection of this version, not a principle of the product. The Magento structure is maintained in a separate project | CH-005 | here |
| ADR-045 | Products are updated through a confirmed link and created when they are proven missing | approved | 2026-09-25 | Protections: proof that the SKU is missing, one request, no repeat after an unclear answer, no adoption by SKU | CH-007, CH-008 | [support truth](03-DOMAIN_MODEL.md#live-support-truth) |
| ADR-046 | Odoo owns price, stock and "on sale" of its products. The platform creates the Magento card switched off and with a technical price, then never sends them | approved | 2026-12-21 | Who writes a field is a setting, because other shops may want the platform to send prices | CH-007, SRC-002 | here |
| ADR-047 | A product deleted in Magento gets its own state and two explicit actions: send again and unlink | approved | 2026-12-18 | Never recreated by itself; an unavailable Magento is not a deletion. The text E13b still says "Proposed" | CH-007, CH-008 | [E13b](03-DOMAIN_MODEL.md#e13b-explicit-send-again-after-remote-deletion-proposed-2026-12-22-amends-e13a) |
| ADR-048 | Content settings per channel: what is prepared and how, with images and texts per channel | approved | 2026-12-24 | Not built. Approved for the choice of operations; images per channel are not designed | CH-001, AI-002 | here |
| ADR-049 | Every content setting is inherited on its own: platform, shop, channel, category, brand, product. The nearest to the product wins, only differences are stored, and the card shows the result and where it comes from | approved | 2026-12-24 | Not built. States: inherit, on, off. Values corrected by a person are protected separately (ADR-013) | AI-002 | here |

## Names, SEO and AI

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-050 | Names have their own rules per language and product type, from any field of the matrix; other languages are composed, not translated from a ready name | approved | 2026-12-23 | Preview only: writing names into products needs a separate approval and waits for the structure of groups | AI-003 | [names](AI_AND_SEO.md#product-names-process) |
| ADR-051 | A common card has no choices of the buyer in its name; the name of a variant has them | approved | 2026-12-23 | Only a declared choice counts, a mere difference does not | AI-003, CAT-002 | [names](AI_AND_SEO.md#product-names-process) |
| ADR-052 | SEO texts follow their own rules per language | approved | 2026-12-22 | Not built | AI-002 | [AI and SEO](AI_AND_SEO.md#module-registry) |
| ADR-053 | The languages of SEO texts are chosen with checkboxes, for one product and for a list | approved | 2026-12-23 | Not built. Set once in settings; a choice per product is an exception. Which texts and checks to run: ADR-059 | AI-002 | here |
| ADR-054 | The depth of SEO texts is chosen by category and by brand | approved | 2026-12-24 | Not built. The depth is a named set of operations (ADR-059); the order is in ADR-049 | AI-002, CAT-008 | here |
| ADR-055 | The proven algorithms of the earlier SEO scripts are reused step by step after the audit; research and sources are kept | approved | 2026-12-22 | No blind copy, no complete rewrite, no separate server without approval | AI-004 | [keywords](AI_AND_SEO.md#keywords-process-demonstration-data) |
| ADR-056 | A setting of an AI process can be seen, tried on a product, compared and returned to an earlier version; the platform sets the standard and a shop changes only its own | approved | 2026-12-22 | The protection against invented facts and the spending limit cannot be switched off | AI-002 | [AI and SEO](AI_AND_SEO.md#keywords-process-demonstration-data) |
| ADR-057 | Keys, owners, use and limits of AI are separated for the platform and each shop | approved | 2026-12-23 | Paid requests need the owner's permission. Own keys of shops exist in the structure only | AI-001 | [text](AI_AND_SEO.md#whose-key-who-uses-it-whose-budget-resolved-2026-12-23) |
| ADR-058 | Technical SEO of the shop site is a separate Magento project | approved | 2026-12-22 | The platform does not depend on extensions of the site | | [AI and SEO](AI_AND_SEO.md#module-registry) |
| ADR-059 | Single SEO operations are switched on with checkboxes. Named sets of them are created, copied, renamed and assigned to many brands or categories at once, with the number of products shown first | approved | 2026-12-24 | Not built. A set stores differences only; number and names of sets and operations are not fixed in code. Saving settings never starts paid processing of existing products | AI-002, CAT-008 | here |
| ADR-099 | Completeness of data and completeness for SEO are two values side by side; neither changes the other | approved | 2026-12-25 | Built: both values in the table of a channel; SEO checks title, meta description and length of the description. Not built: use of keywords (waits for real keyword data), a third sign for customer reviews: proposed as a count with an average, read from the store, outside any percent; the owner has not decided | CAT-004, CH-001, AI-002 | here |
| ADR-100 | Reviews from the internet are collected once per model and kept with their source. They feed three things: a summary “what buyers say”, questions for the FAQ, and themes for descriptions. The shop's own reviews stay separate: outside reviews are never added to its rating, its search markup or its product feed | approved | 2026-12-25 | Not built: the summary, the FAQ, the themes. The search is a trial. The summary appears from 5 reviews and shows quotes and sources of every statement. Complaints are kept, a missing rating stays missing, names of reviewers are not stored. No paid review extension of the store is bought for this | AI-006, AI-002 | [text](AI_AND_SEO.md#reviews-and-questions-of-buyers) |
| ADR-101 | Questions for the FAQ are taken from real searches and discussions, also of other countries (Germany first) and translated. Answers come only from confirmed data of the product; without such data the question is not published and shows which characteristic the card lacks | approved | 2026-12-25 | Not built: answers and publishing. At most 5 questions per product at the start is a setting still to be confirmed after the trial | AI-006, AI-002, CH-001 | [text](AI_AND_SEO.md#reviews-and-questions-of-buyers) |

## Replaced decisions

| ID | Decision | Status | Date | Limits, and what is not decided | Capabilities | Full text |
|---|---|---|---|---|---|---|
| ADR-090 | Magento V1 only updates linked products and creates nothing | superseded | 2026-09-14 | Replaced by ADR-045 | CH-007 | here |
| ADR-091 | SEO names go to a separate field of Odoo and the approved name of Odoo stays | superseded | 2026-12-16 | Replaced by ADR-035 | SRC-003 | here |
| ADR-092 | The platform takes the first price from Odoo and sends it when it creates the card | superseded | 2026-12-16 | Replaced by ADR-046 | CH-007 | here |
