# BabyPark SaaS — B2B-SEO owner direction & research workstreams

**Date:** 2026-12-06
**Status:** OWNER DIRECTION CAPTURE + RESEARCH PLAN; **not `[Resolved]`**, not runtime acceptance, not implementation authorization, not authorization for provider spending, deployment or new repository creation.
**Campaign:** SEO-ALG-01…11 and Master Card AI SEO enrichment; parent Draft PR #312 on `docs/seo-algorithm-design-20261205`.
**Source:** Owner messages in the BabyPark SaaS project on 2026-12-06; Sonnet 5.5 independent report (owner-supplied); Grok triage `docs/seo/research/GROK_INDEPENDENT_STUDY_TRIAGE_2026-12-06.md`.
**Source-of-truth reminder:** `docs/Project_Documentation_Map.md`, `docs/05-AI_WORKING_AGREEMENT.md`, relevant frozen docs, current Git/code and real legacy Python source; written owner statements are not retroactive schema/implementation approvals.

## 1. Goal first

**Goal:** A maintainable, clean, independently deployable **B2B-SEO capability** that reuses the accumulated Python SEO engine and ready-made commercially usable components where justified, and surfaces functionality through the existing **Master Product Card** (not a second product editor). It must support one product, filtered/bulk selections of ~1,000 new products, policy-based profile assignment, multilingual generated content, verified structured specifications, SEO/media metadata, optional image enhancement, and safe existing Magento V1 transport with governed approvals and observable costs.

**Current state:**
- `ProductResource.php` in current `develop` has the SEO placeholder; current import is preview-only.
- Frozen Product/Media/Attribute/Connector contracts exist; localization of scalar `name`, `description`, `meta_title`, `meta_description` and AI apply is not resolved.
- Magento V1 Product Export Live is certified only for explicitly supported existing-product fields through stock REST `PUT /V1/products/{sku}`; Product CREATE is unsupported; identity/mapping/store view restrictions remain binding.
- Legacy Python is not in this Git repo, on its own host `/var/www/app/seo_ai_generator`; Composer's four inventory reports are on the owner laptop, not in Git. Neither a 'clean' codebase nor 10 working independent functions is proven.

**Acceptance evidence to plan:** inventory with source/line/test evidence and reversible classification; vetted market matrix; owner-approved fields/locale/permissions/spend rules; 1-product synthetic run and safe bounded 20–50 product pilot; observable costs/failures; 1,000-product dry-run profile assignment and bounded batch run; UA/RU and category scenarios; existing Magento WRITE certification within approved identities/fields; media originals intact; deployment/rollback and DO-vs-Hetzner economic evidence. Do not equate stages with the end Goal.

## 2. Owner's current business preferences (capture, not blanket implementation GO)

| Topic | Owner direction | Important qualification |
|---|---|---|
| Provider billing | Platform-managed API keys for DataForSEO, Serper, OpenAI | No external tenant/public billing before provider usage rights are established for the actual UX, raw/derived outputs and pricing model |
| Merchant-facing pricing | Service credits or included-run allowance; hide vendor wholesale cost | Need a defined credit unit/consumption/remaining balance, predictable exception limits, and cost-based guardrails underneath; do not make a per-query 'wallet resale' assertion before vendor clearance |
| RBAC | Approve the business need to separately authorize paid generation, shared profile/rule management and SEO spending controls | Exact atomic permission names, new grants, workspace policies require frozen RBAC/owner-approved implementation decision; no auto legacy grants |
| Apply generated text before localization | Owner requests clarification | **OPEN**. Current scalar fields do not guarantee UA/RU coexistence. Recommended safety gate: allow per-locale proposals and review, **no multi-locale overwrite into single scalar**; decide actual locale storage/writers with owner before apply |
| OpenAI Batch | Optional economy mode later, not V1 prerequisite | Batch applies only to supported text-model operations and has latency tradeoff; do not silently substitute for data research |
| Auto-run after import/sync | Include as supported future Workspace option, OFF by default, hard caps, explicit authorization | Separate **free profile assignment** from **billable execution**. Real product import does not yet create Products; cannot claim this flow works at runtime |
| Paid pilot | First source inventory/read-only code audit, then bounded paid pilot on owner Workspace | No paid calls without an explicit amount/scope owner GO |
| DataForSEO email | Owner prefers after private internal single-client pilot, not prematurely | Before opening the service to external paying tenants, verify usage/license and seek written clearance where needed |
| Google Sheets | No target Sheets workflow; operate in SaaS only | Preserve historical code and semantics in immutable snapshot; separate optional archival evidence from production path |
| User experience | Full capability catalogue is visible; reusable shared admin profiles; simple merchant controls; existing Master Card is final surface | 10 buckets are not necessarily 10 separate API operations; compare B+ and Sonnet's B+ lite after source graph verification |
| Bulk | Mandatory ability to configure hundreds/1,000 products by category/brand/other proven filters or post-import selection | Rule priority, version, opt-outs, repeat-run identity, cost cap, progress and review first |

## 3. Additional explicit owner requirements to research

1. **Image restoration:** benchmark current Amazon-hosted ESRGAN/Real-ESRGAN against up-to-date OSS/cloud options, validate model/code/weights/commercial licenses, artifacts, GPU/CPU feasibility, quality and total cost. No new 'best' claim without representative images.
2. **All gallery image metadata:** distinguish Original filename, asset identity, merchant label, image title, per-locale descriptive ALT, caption and channel-specific export labels. Current naming pattern is first=product title, subsequent=`1,2,3…`; propose fact-grounded distinct metadata for each visible viewpoint, no blind deduced viewpoints and no renaming Original as a side effect. SEO title need not equal Product.name, H1, filename or ALT.
3. **Technical specifications:** compare maintainability of legacy custom scrapers against current model-assisted structured extraction and OSS libraries, with manufacturer sources, exact product/variant identity, units, confidence/conflicts and a human-governed field writer. No hallucinated facts, no price/stock inference.
4. **Specifications vs prose:** canonical technical facts belong in governed Product/Variant FieldDefinitions; description may include generated readable specs projection *when supported/approved*, but must not become a second independently editable specs database. Evaluate Magento standard attribute sets/options and content block rendering independently.
5. **Magento transport:** reuse certified moduleless Adobe/Magento stock REST mapping, exact Product identity, scope, field/option type compatibility and confirmation of already-certified WRITE fields; READ→PREVIEW→WRITE→READ/restore certification. No custom Magento module. Do not assume newly AI-created Product is eligible for CREATE on Magento V1.
6. **Category prompts:** preserve/refine current baby-products prompts, compare a generic core with versioned category-specific policies/examples/templates, budgeted models; product factual invariants are not prompt-only. Avoid one universal prompt for unrelated technical goods.
7. **Languages:** explicit per-run and bulk locale/market selection in Master Card; target UA/RU first with EN/DE preserved as later capability. Validate actual FieldDefinition bindings, scalar/JSONB localization contracts, store scopes and draft acceptance.
8. **Clean and portable SEO engine:** inventory active imports/dependencies and prompt/config assets on real legacy host before any cleanup; sealed hash manifest + cold backup; classify KEEP/ADAPT/ARCHIVE/DEFER with evidence; create a **clean copy in isolated rehearsal/new versioned location**, not destructive move or new independent repo without owner approval; preserve rollback. Evaluate workload/DO server vs Hetzner ARM/x86/GPU/cloud and managed inference, transfer, storage, network, CPU/RAM, deployment, observability and total cost at pilot and small-growth loads.

## 4. Workstream routing — one independent research question per chat, Lead synthesis only in main chat

Each research chat is **READ-ONLY**, reads current relevant docs and actual available sources, and returns a short report with: Goal; verified evidence (file path+line or official URL+date); 3–5 candidates with PASS/PARTIAL/FAIL separately for functionality, license/commercial SaaS rights, activity, updates and integration; test/pilot design; cost drivers; blockers/GAP; decision proposal; no code or production mutation. Evidence must be linkable and clearly distinguish code-proven from hypothesized.

| ID | Separate research chat | Specific question / expected artifact |
|---|---|---|
| R1 | Legacy Python full inventory + reversible cleaning | **Source/function/caller/dependency/prompt/config/test/paid-call map**; 5 modes→real execution paths; 10 buckets→provider ops; disabled/broken paths; KEEP/ADAPT/ARCHIVE; backup hashes; clean-copy migration plan; no deletion |
| R2 | Image super-resolution | Amazon current ESRGAN vs Real-ESRGAN/SwinIR/other OSS+managed inference; license incl model weights; objective visual/gpu cost comparison; safe Original→derivative MediaAsset pipeline |
| R3 | Vision and image SEO metadata | File names vs source labels/ALT/caption/SEO title, language/store scopes, hero vs gallery vs variant view; vision alternatives; duplicate image handling; data provenance and Magento media label projection |
| R4 | Technical specifications + category prompts | Legacy scraper vs LLM structured extraction + official source verification and OSS tools; normalization into Product/Variant Fields; category prompt templates/versioning; 2–3 product class comparison; avoid false specs |
| R5 | Magento transport / fields | Exact existing certified stock REST path; READ of available attribute sets and options, target store language/label/media scopes; existing Product association/identity; safe mapping, constraints and certification for new fields; moduleless V1 |
| R6 | Hosting economics / worker operations | DigitalOcean vs Hetzner vs managed inference cost and rights under realistic CPU/RAM/network/storage/queue+GPU workloads; sidecar vs worker vs isolation and rollback; capture real resource measurements, no invented forecasts |
| R7 (optional targeted) | SaaS provider licensing and costs | DataForSEO/Serper/OpenAI/Semrush partner market comparison with primary source terms, rate limits, derived vs raw outputs, credits, tenant billing and sample 1/50/1000 product cost ranges; identify legal blockers before public clients |

**Main Sonnet Lead:** owns synthesis of R1–R7, integration-first/UX decision, Master Card surface, profiles/permissions/credits, controlled bulk assignment and budgeted execution, localization governance and all owner decision questions. Research workers must not independently rewrite the master ledger or start implementation.

**Independent GPT review:** challenge source/capability claims, inspect current code/contracts, identify blocking counterexamples, validate price/license citations, tests and PR/CI once implementation starts.

## 5. Research handoff contract

- One named artifact per research chat, with checked exact sources and dates. If inaccessible, mark **BLOCKED_ACCESS**, not `FAIL` or `PASS`.
- Submit result to Sonnet Lead by an explicit link/file; separate ChatGPT/Claude/Cursor chat history does **not** automatically become authoritative or shared.
- Sonnet maintains **one decision register** in PR #312, with fields `ID | choice | evidence | alternatives | owner answer | dependency | status`. Only Sonnet's selected, grounded synthesis enters the master register.
- Before implementation: Resolve critical field/locale/RBAC/provider legal questions and any conflicting frozen decisions in Git with explicit owner approval. Do not merge this docs PR or deploy without separate owner GO.
- For each capability: frozen decision → research-first reuse matrix → one branch/one Draft PR → targeted tests → independent code review → full MySQL + relevant Playwright final gate → separate owner merge/deploy OK. Respect split `babypark-integration` repository boundary; no hidden side implementation.

## 6. Independent verification anchors already checked (2026-12-06)

- `docs/reviews/MASTER_PRODUCT_MEDIA_PERSISTENCE_ALIGNMENT_2026_10_01.md`: first-class Original `MediaAsset`, ProductMedia/VariantMedia, per-Workspace ownership, no duplicate creative renditions; no ALT field frozen by this document.
- `docs/reviews/MASTER_PRODUCT_WORKSPACE_IMPLEMENTATION_CONTRACT_2026_09_30.md`: proposal vs accepted value, governed writes, Save != Publish; SEO and Search Brief slots.
- `docs/reviews/MASTER_PRODUCT_CARD_UX_CONVERGENCE_2026_10_05.md`: one Master Card, AI proposal entry, identity-bearing data and no phantom universal URL.
- `docs/connectors/adobe-commerce/MAGENTO_V1_PRODUCT_FIELD_MATRIX.md`: certified Export Live existing Product update through stock `PUT /V1/products/{sku}` for supported fields; Product CREATE not supported.
- `docs/reviews/MASTER_PRODUCT_FULL_UI_EXERCISE_ALIGNMENT_2026_10_02.md`: SEO/AI visible-but-disconnected until final capability campaign, not blanket permission to implement now.
- Official Adobe image gallery label/store view scope: https://developer.adobe.com/commerce/webapi/rest/tutorials/image/product-image-store-scope
- Current open-source market candidates only for study (not accepted winners): Real-ESRGAN BSD-3 https://github.com/xinntao/Real-ESRGAN ; SwinIR Apache-2 https://github.com/JingyunLiang/SwinIR ; Upscayl AGPL-3 desktop https://github.com/upscayl/upscayl ; ComfyUI GPL-3 https://github.com/Comfy-Org/ComfyUI . **Check model weights and deployment licenses separately.**
- Existing proposals from Grok/Sonnet are research input, not an accepted implementation contract.

## 7. Next decision gate

Sonnet Lead should respond with (a) unified capability inventory and missing access; (b) **shortest safe integration-first plan** supporting one Product and 1,000 Product bulk; (c) phase dependencies and planned evidence; (d) a concise owner decision queue, separated from technical choices; and (e) exact blocker conditions. Do not substitute many phases for the Goal or truncate bulk from V1 without owner approval.
