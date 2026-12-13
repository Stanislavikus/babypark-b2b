# BabyPark SEO — Grok study triage (2026-12-06)

**Status:** RESEARCH INPUT / UNRESOLVED. This document records an independently proposed direction, NOT a `[Resolved]` product or architecture decision, implementation authorization, verified runtime test, or signed provider legal clearance.
**Campaign:** SEO-ALG-01/02/09/10/11, Draft PR #312 (`docs/seo-algorithm-design-20261205`).
**Input:** Grok narrative supplied by owner in chat on 2026-12-06; graphical source: local Cursor canvas `C:\Users\Stanislav\.cursor\projects\c-Users-Stanislav-babypark-b2b\canvases\seo-saas-architecture.canvas.tsx` (NOT inspected during this triage). Independently checked: current `develop` Git files, Composer's local legacy inventory and official vendor pages. Only observed facts below count as verified.

## 1. Valuable proposals to preserve, not freeze

1. **Reuse-first foundation (PROPOSED):** preserve Python SEO research/generation engine; decouple Google Sheets control plane/writer; evaluate existing official SDKs/integrations before custom work. This matches the established ledger, but does NOT prove that no alternative platform passes requirements.
2. **Capabilities are not ten independent toggles (SUPPORTED BY CONFIG, runtime verification pending):** existing ten keyword *buckets* may share upstream calls, fallbacks and prerequisites. `static_data/constants/keywords_config.py` and `content_config.py` (local Composer inventory) map GADS to `primary_keywords` with Serper autocomplete fallback, Serper autocomplete also to variants, Serper Shopping to commercial, ranked keywords + content to LSI, DataForSEO keywords-for-site to competitors, Serper FAQs to FAQ, and shopping reviews to review signals. Build a capability/dependency/source inventory before choosing switch semantics. Avoid redundant provider calls. The claim that `filter_all_keyword_groups_by_clickstream` filters existing keyword sets is GROK-REPORTED and needs source-line verification.
3. **Separate profile assignment from billable execution (STRONG PROPOSAL):** rules/bulk selection may assign a default profile to 1,000 products without triggering provider calls; deliberate approval of a *bounded batch quote* or preauthorized workspace spending policy starts paid execution. Record exact budget, cost accounting, stop/retry/idempotency and authorization semantics before shipping.
4. **Profiles + transparent catalogue (STRONG PROPOSAL):** reusable shared profiles with 5 historical modes as *candidates*, a readable inventory of all capabilities and included/excluded dependencies. Proposal from Grok: seller can only disable optional paid steps in the current run, cannot silently enlarge workspace-defined spending. This is ONE permission UX candidate, not owner approval; compare with B+ custom per-run controls and optional personal profiles.
5. **Status and provenance (STRONG PROPOSAL):** distinguish data absent vs provider unavailable vs source result outdated vs capability disabled vs code path broken; show last verified status, source trace, errors and actual monetary charge. Avoid falsely advertising a code-present feature as operational.
6. **Master Card integration (SUPPORTED ANCHOR):** `app/Filament/Resources/ProductResource.php` in current `develop` has the existing `SEO та пошук` placeholder around lines 548-591, with disabled `meta_title` and nonfunctional SEO actions. Use it as the final per-product selection/result/approval surface; avoid a separate competing product editor. Existing `docs/reviews/MASTER_PRODUCT_WORKSPACE_IMPLEMENTATION_CONTRACT_2026_09_30.md` governs AI proposals, source authority, Save != Publish; never silently overwrite identity-bearing Product name.
7. **Bulk first (SUPPORTED ANCHOR + NEW GAP):** current `ProductResource.php` supports category/brand/status/etc filters and tag/channel bulk actions (around lines 1018-1145). Reuse these interaction patterns for future profile assignment by selected products / category / brand / missing SEO output / new products, and optional post-import handoff. Current Product File Import route is preview-only (not a proven create-products workflow); do not promise fully automatic SEO at import finalization without verifying future real-import contract.
8. **Separate internal research artifacts from catalog product fields (STRONG PROPOSAL):** keyword research, FAQ, third-party review summaries and provenance can remain reviewable run evidence pending explicit owner/Attribute Dictionary storage decisions. Generated content uses governed per-field proposal/acceptance rather than overwriting Product fields. Current localization and `meta_*` application remain unresolved in SEO-ALG-09.
9. **Reuse data and do not duplicate calls (STRONG PROPOSAL):** cache/reuse source evidence where permitted; let 'rewrite text only' consume prior research instead of necessarily re-purchasing GADS/Serper. Require retention rules, locale/country/product-context matching, source timestamps, and explicit refreshing.
10. **Protect downstream product facts (STRONG PROPOSAL):** only source-verified specifications should be represented as facts; review snippets must not masquerade as real customer reviews.

## 2. Source-supported limitations / corrections to Grok

| Grok conclusion | Lead assessment (2026-12-06) | Evidence / next verification |
|---|---|---|
| Five old modes define exact feature activation and relative costs | **PARTIAL / NOT FROZEN** | Composer's inventory lists five modes, but active `utils/generation_rules.py` not included in local copy; FAQ/review thresholds conflict between reported files. Need exact runtime mode→calls→outputs trace before designing. No fixed cost per mode without accounting for calls/cache/tokens. |
| Ten buckets should not be ten independent paid toggles | **SUPPORTED AS UX CAUTION**, not a ban on feature visibility | Local `static_data_constants_keywords_config.py`, legacy inventory; shared sources + fallbacks. Users should still see every capability with dependencies and selectable options where meaningful. |
| The FAQ/review/tech specs output pipeline has defects | **SUPPORTED BY LEGACY INVENTORY, untested end-to-end** | Composer inventory: `faq_full_list` vs `faq_full`, `GoogleSheetsHandler.write_reviews` absent, tech specs not written by shared writer. Confirm source, reproduce before calling feature broken in new SaaS integration. |
| Only existing `manage_products` permission suffices | **UNDECIDED** | Existing RBAC contracts require workspace explicit authorization; budget/profile-management authority must be decided, not inferred from product edit ability. |
| All commercial SEO services are unsuitable | **NOT PROVEN** | Standard Semrush API is internal-use; vendor separately offers **API Partner Program** specifically for client-facing SaaS, with custom license/pricing. Surfer documents API v2 editor/outline/AI; Frase Scale lists 100 articles/month but has API and Enterprise terms. Compare actual fit and SaaS licensing rather than dismissing by public tier. |
| DataForSEO raw data may not be resold but processed research may be shown to paying SaaS users | **CONFIRMED IN VENDOR FAQ WITH CONDITIONS; use-case review remains open** | Vendor FAQ dated 2026-11-05 expressly permits processed analytics/dashboards/scores for own paying users, prohibits untransformed datasets/raw API redistribution without separate agreement; upstream search-engine terms and AI processing remain constraints. Determine if proposed keyword preview/export would constitute raw redistribution. |
| DataForSEO pricing as quoted | **ENDPOINT-DEPENDENT, sample verified** | Google Ads Standard `/keywords_data/google_ads/*` **$0.06/task** (up to 1,000 input keywords for matching endpoint; Live $0.09/task); Bulk Clickstream **$0.012/task + $0.00012/item**, other clickstream endpoints priced differently. This is *not* total end-to-end price per generated product. |
| Serper pricing as quoted | **SAMPLE VERIFIED, not a budget** | Serper Starter shows **$50 for 50,000 credits**, 6-month validity. Account plan, endpoint consumption and real usage still need exact costing. |
| AirOps SaaS embedding freely allowed | **LIKELY FAIL under standard terms, enterprise carve-out unknown** | Current AirOps Customer Terms: internal business purposes, non-sublicensable license; get explicit enterprise offer if shortlisted. |
| User's imported products get assigned profiles automatically | **FUTURE DESIGN, not current working path** | Current Product Import PoC is preview-only. Need separate real-product creation/identity and idempotent post-import workflow; existing catalog bulk is the shorter near-term UX. |
| 'Clickstream is just filtering' and `IF_VERIFIED` specifications are guaranteed | **SOURCE-UNVERIFIED** | Grok describes legacy functions but precise active code, edge cases and execution traces were not inspected here. Capture exact source references and fixtures. |

Official sources checked 2026-12-06:
- DataForSEO legal/paid-client/raw-data distinction: https://dataforseo.com/help-center/quick-answers-to-frequently-asked-legal-questions
- DataForSEO Google Ads pricing: https://dataforseo.com/pricing/keywords-data/google-ads
- DataForSEO clickstream pricing: https://dataforseo.com/pricing/keywords-data/clickstream-api-pricing
- DataForSEO task constraints: https://docs.dataforseo.com/v3/keywords_data/google_ads/search_volume/task_post/
- Serper pricing: https://serper.dev/
- Semrush API vs. Partner Program: https://www.semrush.com/kb/1665-api-vs-api-partner-program
- Semrush standard API terms: https://www.semrush.com/company/legal/terms-of-service/
- AirOps terms (updated 2025-10-01): https://www.airops.com/terms
- Frase pricing/API availability: https://www.frase.io/pricing
- Surfer v2 API: https://docs.surferseo.com/en/articles/5700335-surfer-api-introduction

## 3. Questions for independent Sonnet challenge (DO NOT PRE-APPROVE)

1. Does a **shared-profile + transparent capability catalogue + optional per-run exclusions** truly beat B+ granular selection for both ordinary sellers and power users? Prove with scenarios: one SKU, 50 selected, 1,000 new, mixed-category batch.
2. Verify active `generation_rules.py` and provider graph line by line; distinguish **source operations**, **keyword buckets**, **content outputs**, **pricing controls**. Map each of five presets accurately and mark broken/disabled code paths.
3. Can a commercial, OSS or official integration materially reduce maintenance and meet **multi-tenant, client-facing licensing, 1,000 product bulk, cost control, per-field review, Master Product authority**? Recheck Semrush Partner, Surfer API, Frase Enterprise/API, AirOps enterprise and relevant OSS with PASS/PARTIAL/FAIL: functionality, license, activity, updates, integration.
4. Propose **bulk assignment without paid execution**, clear priority/overrides (e.g. category inheritance / missing SEO / brand / newly created), forecast-before-execution, effective max cost, and pause/resume/idempotency for 1,000 products.
5. Specify minimum change to existing Master Product SEO section; distinguish selection, stored research, AI draft, governed field acceptance, locale handling and published channel copy.
6. Define provider health/monitoring with test method that does not incur unexpected charges. Cost calculation must be *per execution path and endpoint*; consider cached data, repeated run, failed calls, monthly volume.
7. Propose permissions for **view available capabilities**, **use a profile**, **edit shared profile**, **authorize spend**, **approve generated content** without assuming that `manage_products` grants financial authority.
8. Evidence-based priority: first 1-3 safe campaigns and blockers; no migrations or speculative new tables until owner approves architecture.

## 4. Decision and implementation gates

**Current verdict: NO OWNER-APPROVED ARCHITECTURE YET.** Keep SEO-ALG-01/02/09/10/11 OPEN. After Sonnet:
1. Compare both independent proposals and primary source verification in the same decision matrix (KEEP / ADAPT / REPLACE / DEFER; with evidence).
2. Present owner options and minimal product decisions: profile editing rights, execution approval/spend controls, bulk rule timing, artifact storage/retention, supported locales/fields, provider legal terms.
3. Only after owner decisions: document `[Resolved]` in Git on the approved campaign; prepare goal-first implementation plan with acceptance evidence, existing components/OSS, risk, executor, review, rollback and separately authorized merge/deploy.
4. Do NOT conflate product-profile configuration with workspace RBAC access profiles; these are distinct semantics. No production changes/paid calls in research.
