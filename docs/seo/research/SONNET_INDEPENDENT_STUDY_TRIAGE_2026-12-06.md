# BabyPark SEO — Sonnet 5.5 independent study triage (2026-12-06)

**Status:** RESEARCH INPUT / UNRESOLVED. Not a `[Resolved]` product/architecture decision or implementation GO. 
**Source:** Owner-provided full 721-line Sonnet report, “BabyPark SaaS — SEO-генерация: независимое исследование рынка и UX Master Product Card”, dated 2026-12-06, plus external artifact https://claude.ai/artifact/BqZ9eCtrxX8puWW9hmJgYp (artifact text user-supplied; link not independently opened here).
**Context:** Sonnet reported inability to read real legacy Python and local Composer inventory. Git facts checked independently against `develop` on 2026-12-06. Market findings retain Sonnet-provided primary links and require fresh licensing checks prior to external SaaS release. This triage does not re-open previously frozen Master Media/Connector decisions.

## 1. Strong proposals / useful findings to retain

1. **B+ lite, Reuse-first as candidate:** Python handles paid data research, keyword normalization, grounded specifications, content prompts/checkers; Laravel/Filament owns selection, profiles, bulk queue, spend caps and reviewable AI proposals. A marketplace product cannot be rejected wholesale merely because its public plan lacks embedding; compare partner/enterprise terms and OSS first.
2. **Existing entry point:** `app/Filament/Resources/ProductResource.php` contains `SEO та пошук` placeholder around 548–591; `meta_title` and `meta_description` are disabled. Reuse section for one Product; preserve Master Card stable shell and AI proposals.
3. **Bulk selection reuse:** `ProductResource.php` already has category, brand, status, tags and channel filters plus `BulkActionGroup` near lines 1018–1145. Use existing Filament bulk mechanics for 1,000-product selected/filter-matched operations with bounded run; rule-based assignment and import handoff are future runtime capabilities, but owner explicitly requests that they be designed in initial integration architecture, not forgotten.
4. **Profiles:** start with reported five legacy generation-depth modes as *candidate examples*, then permit platform/Workspace configurable shared profiles and bounded per-run edits; ten keyword groups are not ten independent provider calls. No proof that five presets are sufficiently comprehensive or correct until active code audited.
5. **Explicit cost gate:** profile assignment free, billable execution separate, forecast-before-run, actual charged cost, run+per-product+Workspace hard caps, repeat only missing tasks. Owner approved platform-managed provider keys and merchant-facing credits/allowance as direction, but not a specific resale billing model or provider terms.
6. **Idempotency/retry warning:** current `config/queue.php` database retry_after reported as 90s; paid SEO tasks might run longer, leading to retries/duplicate provider charges unless task lifecycle/reconciliation is designed. This is a risk **only if** new SEO work uses such queue without proper timeout, idempotency and provider-task reconciliation; not a current observed incident. Laravel `Bus::batch`, middleware and Filament bulk are candidates, verify available API/current version.
7. **Monitoring:** passive provider health plus last known successful execution, distinguish error/auth/quota/network from an empty successful dataset, include status staleness. Candidate `spatie/laravel-health`, verify Filament 5 integration/licensing/upgrade.
8. **Category and locale governance:** prohibit silent `Product.name` changes, maintain accepted data vs proposals; keep SEO output locale-specific and separate from Magento store-view output. Do not write multi-locale content into scalar master fields or infer that unimplemented AIProposalRun already exists in runtime.
9. **Legacy defects to reproduce:** `faq_full_list` vs `faq_full`, absent active Sheets `write_reviews`, tech specs may not pass generic writer. These are legacy inventory reports, not a fully reproduced end-to-end defect against SaaS.
10. **Deployment topology:** Sonnet proposed HTTP sidecar T2 to separate Python from Laravel DB, but on-host CLI T1 and external worker T3 remain candidates. Compare security, throughput, resources, economics, fail-closed idempotency and simple official deployment before freezing.

## 2. Open contradictions / corrections required before implementation

| Finding / proposal | Lead assessment | What must be proven |
|---|---|---|
| Five historical presets read-only for V1; profile builder only after bulk | **CHALLENGE: not an owner-frozen scope reduction** | Owner wants full capability catalogue, reusable configurable profiles and rules for ~1,000 new Products. Define whether preset-only interim has observable delivery value without postponing requested Goal. |
| Bulk “A now → rules B later → import C when real import exists” | **PARTIAL** | Read-only import is a real blocker for auto-handoff, but bulk policy/rule model should be designed from day one; explicit MVP acceptance for 1,000 new Products cannot be silently deferred. |
| Mass acceptance only into empty fields, replacement per item | **PROPOSED** | Compatible with safe authority, but determine per-field policies, review by exception, source authority, locale, revisional CAS and 1,000-product productivity. Do not assume one uniform rule for every field. |
| `description/meta_*` scalar default-language write before localization | **BLOCKED BY UNRESOLVED SEO-ALG-09** | Need owner-approved per-locale binding and compatibility with frozen Attribute Dictionary. Source language may not be stored in a scalar alongside UA/RU. Preview-first is safe default. |
| “1 GiB Python host insufficient” | **NOT PROVEN** | Need actual pipeline memory/CPU/concurrent load measurements, isolated capacity experiments, cloud/managed cost. No blanket server move without data. |
| “All commercial platforms fail” | **OVERSTATED** | Semrush Partner/Enterprise, possible APIs and usage rights, alternative maintained OSS candidates; all criteria separately PASS/PARTIAL/FAIL with source links. |
| “Cloud vendor bill in merchant credits” | **OPEN LEGAL/PRICING DESIGN** | Credits should represent generated service allowance or another approved product construct, not necessarily third-party raw per-query resale; provider legal/tariff terms and cash reconciliation. |
| “Provider health from passive evidence alone” | **PARTIAL** | No recent success could mean stale rather than down; distinguish unknown/stale from confirmed unavailable. |
| DataForSEO client-facing keyword lists | **LEGAL GAP BEFORE EXTERNAL TENANTS** | Vendor source/terms plus use case for raw vs derived keyword presentation, exports and per-query resale. Owner wishes formal letter after private owner-only pilot, not after broad customer rollout. |
| Magento attribute transport works for all specs | **FALSE WITHOUT CERTIFICATION** | Current Magento V1 Public support: only existing supported Product Export Live; Product CREATE unsupported; exact remote target field options and scopes require existing mapping and WRITE certification. |
| GUI “SEO module integrated” now | **CONFLICTS WITH FROZEN SEQUENCING** | `docs/reviews/MASTER_PRODUCT_FULL_UI_EXERCISE_ALIGNMENT_2026_10_02.md` deliberately deferred SEO/AI code; new explicit owner launch after documentation decisions required. |

## 3. Specific Sonnet study elements worth keeping

- **Master Card UX:** existing SEO section shows selected profile, included functions, estimated credits/spend and status, read-only current fields, reviewed AI proposal before approved Product writer, history. Mobile/UA/RU should be part of acceptance.
- **Bulk UX:** filters→predict eligible and skipped Products→assign profile→preview estimated cost/free checks→separately authorize bounded execution→progress/retry/cancel→review proposals safely, not 1,000 arbitrary API calls or 1,000 manual card operations.
- **Permissions to decide:** viewing research, changing shared profile, approving paid run, managing budgets, applying approved Product changes; workspace-scoped RBAC only, new grants explicit, no role-name-based shortcuts.
- **Data retention:** preserve product/variant identity, source URL, model, input hash, locale, effective profile version, provider responses/raw allowed evidence, cost accounting and stale-result invalidation, without hidden cross-Workspace caches.
- **Economy:** OpenAI Batch as optional later text-step optimization (provider data research not discounted); vendor rates/eligibility verified before pricing merchant credits.
- **Image/technical-spec/hosting expansion** was requested after Sonnet's initial report; Sonnet should now integrate separate evidence tracks R2/R3/R4/R5/R6 defined in `OWNER_DIRECTION_AND_RESEARCH_WORKSTREAMS_2026-12-06.md`.

## 4. Source files and external references

- User-provided Sonnet report, 721 lines, attached in conversation 2026-12-06, derived from https://claude.ai/artifact/BqZ9eCtrxX8puWW9hmJgYp .
- Current source: `docs/Project_Documentation_Map.md`; `docs/05-AI_WORKING_AGREEMENT.md`; `docs/reviews/MASTER_PRODUCT_WORKSPACE_IMPLEMENTATION_CONTRACT_2026_09_30.md`; `docs/reviews/MASTER_PRODUCT_CARD_UX_CONVERGENCE_2026_10_05.md`; `docs/reviews/MASTER_PRODUCT_MEDIA_PERSISTENCE_ALIGNMENT_2026_10_01.md`; `docs/connectors/adobe-commerce/MAGENTO_V1_PRODUCT_FIELD_MATRIX.md`.
- Other studies: [Grok triage](GROK_INDEPENDENT_STUDY_TRIAGE_2026-12-06.md), [owner direction](OWNER_DIRECTION_AND_RESEARCH_WORKSTREAMS_2026-12-06.md).
- Official Laravel queues and batches (check current 13.x docs): https://laravel.com/docs/13.x/queues
- Official Filament bulk: https://filamentphp.com/docs/5.x/tables/actions
- Adobe Magento REST stock Product update and media label: https://developer.adobe.com/commerce/webapi/rest/ and https://developer.adobe.com/commerce/webapi/rest/tutorials/image/product-image-store-scope

## 5. Final disposition

**NO IMPLEMENTATION GO.** Sonnet remains architectural Lead; other research chats must provide explicit saved evidence to the Lead, then a single reconciled recommendation for Product Owner, then `[Resolved]` documentation only after approval. GPT does independent failure-oriented technical review, not another parallel architecture competing for hidden approval.
