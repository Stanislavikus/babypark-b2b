# BabyPark SEO — Algorithm Decision Ledger (working draft)

**Status:** DRAFT / OPEN. No proposed choice below is a new `[Resolved]` decision.
**Started:** 2026-12-05; **base:** `1034bd840fab0b800b01b5b836fa090cd24cb566` (`develop`, PR #311 merged).
**Capability:** preserve, rationalize and adapt the existing Python SEO engine to Master Product; do not rebuild by default.
**Scope of this PR:** architecture conversations, evidence and decision records only. No SEO server/source mutation, production deployment, paid external calls or database/schema changes.

## Evidence hierarchy

1. Git `docs/Project_Documentation_Map.md` + `docs/05-AI_WORKING_AGREEMENT.md` + existing `[Resolved]` and relevant Domain/Attribute/Media contracts.
2. Verified source and tests in current Git and on legacy host `/var/www/app/seo_ai_generator` (separate legacy source, not a Git repo).
3. Composer's *read-only* local inventory in `docs/audits/seo-legacy-inventory-20261205/` on the owner's Windows machine; four reports were read on 2026-12-05. They are **not yet committed** and were created against an older local `develop` SHA. Treat proposed schema/API as hypotheses.
4. Owner business decisions recorded below, then independent Sonnet/Composer/Grok studies with reproducible evidence.

**Legacy preservation:** `/root/seo-preservation-20261009.tar.gz`, verified SHA-256 `26f79c8c00f5d58f1213961d82c129ec9d481ec2bf8aaecaa292eefd25979089`. Do not delete historical code from live server.

## Owner direction, not yet implementation contract

- Reuse the accumulated SEO work, prompts, algorithms, languages and existing output fields where justified; avoid redesign from scratch.
- Decouple SEO generation from Google Sheets. The Sheets source/queue/approval/log interface is replaced by the appropriate SaaS surfaces; an optional legacy adapter is possible, not a core dependency.
- Walk through each algorithm with the owner, one decision at a time, before cleanup, further comparative research or implementation.
- Preserve any dropped feature and the reason in a reversible ledger; deleting a feature is a business decision, not a side effect of deduplicating files.
- Review OpenAI/Serper/DataForSEO and AWS image upscaling approaches independently, then compare free/commercially usable integrations Research-First.

## Current legacy map (verified through Composer inventory, pending code-level cross-check per algorithm)

| Area | Existing source of evidence | Known issue / uncertainty | Status |
|---|---|---|---|
| Job/orchestration | `scripts/seo_generator.py`, `utils/content_workflows.py` | Google Sheets is both control plane and writer; overlapping flows | DISCOVERY |
| Provider research | `utils/keyword_pipeline.py`, `utils/dataforseo_*.py`, `utils/serper_*.py` | Actual method value, cost, fallback and consistency not measured | OPEN |
| Keywords | `utils/keyword_normalizer.py`, `static_data/constants/keywords_config.py` | 10 buckets and 5 depth modes may be overcoupled | OPEN |
| Title composition | `utils/brand_model_parser.py`, title generation and translation paths | Brand/entity/word order needs explicit seller policy | OPEN |
| Content | `utils/seo_prompt_templates.py`, `utils/generation_rules.py`, `utils/seo_format_checker.py` | Universal structure vs category-specific blocks/prompts | OPEN |
| Technical specs | `utils/technical_specifications_extractor.py`, `static_data/tech_specs/`, brand domain registry | Manufacturer reliability, verified-source model and hallucination guard | OPEN |
| FAQ & review research | `utils/faq_manager.py`, `utils/dataforseo_shopping_reviews.py` | Missing `write_reviews` in active Sheets adapter; `faq_full_list`/`faq_full` mismatch | OPEN |
| Image operations | legacy adjacent Drive/AWS implementation; current SaaS Media | ESRGAN cost/quality and vision/ALT work are separate capabilities | OPEN |
| Localization | legacy UA/RU/EN/DE; SaaS Attribute Dictionary | `name`/`description` scalar; `meta_*` binding/localization not frozen; `short_description` dynamic/localizable | BLOCKED FOR FIELD APPLY |
| Sheets status/approval | `static_data/constants/google_sheets_config.py`, `utils/google_sheets.py` | Move job statuses, granular approval and regeneration to SaaS operations | OPEN |

## Business algorithm decisions (one at a time)

Each decision MUST record: **goal → verified current behavior (+source/line) → alternatives → owner choice → reasons/tradeoffs → Sonnet independent challenge → acceptance scenario → affected existing module/field → explicit follow-up**. The state progresses `OPEN → RESEARCHING → PROPOSED → OWNER_ACCEPTED → [Resolved in Git]` only with evidence and relevant owner approval.

### SEO-ALG-01 — Providers and keyword evidence

Open questions: Which calls to DataForSEO (GADS, clickstream, ranked/competitor, content, shopping reviews) and Serper (autocomplete, SERP, shopping, PAA) are actually valuable? Which are alternatives, backups, complementary signals? How should country/language settings, quality thresholds, source provenance, caching, errors, cost limits and fallback operate?
Research needed: source-to-output trace, code/coverage audit, representative fixture results, pricing/API/official OSS verification. No real paid calls without an explicit bounded approval.
**Decision: OPEN.**

### SEO-ALG-02 — Generation modes and keyword selection [FIRST OWNER QUESTION]

Existing *reported* five presets: `Мінімум (GPT)`; `Базовий попит (GADS)`; `Попит + Поведінка (GADS + Shopping)`; `Попит + Поведінка + Конкуренція`; `Повна генерація`.
Existing *reported* ten keyword buckets: `primary_keywords`, `variant_keywords`, `commercial_keywords`, `lsi_keywords`, `lsi_keywords_content`, `from_competitors`, `faq_questions`, `reviews_snippets`, `tech_specs`, `clickstream_data`.
Business alternatives: **A** keep five fixed modes; **B** simple presets with optional advanced per-source/per-feature switches; **C** only granular switches, no presets.
Need distinguish **data-provider selection** from **keyword classification**, **content output selection**, **research budget**, and **publication/approval**. Do not equate any current mode to a guarantee of SEO quality.
**Decision: OPEN; ask owner first.**

### SEO-ALG-03 — Product title policy

Separately define admin Product name, SEO H1/title, `meta_title`, marketplace/channel overrides, brand/model/category/entity placement, template ordering, punctuation, token removals and language. Preserve existing legacy title options until verified. No automatic overwrite of identity-bearing `Product.name`.
**Decision: OPEN.**

### SEO-ALG-04 — Universal description structure vs category prompts

Check what is genuinely universal (HTML structure, SEO checks, optional sections, evidence gates) and what is category-specific (prompt, features, claims, order of blocks). Distinguish rules from model instructions; reuse validated blocks but do not assume one prompt fits all categories.
**Decision: OPEN.**

### SEO-ALG-05 — Technical characteristics acquisition and verification

Audit brand-domain registry, official manufacturer pages, sitemap/site search, competitor pages, parsers, category taxonomy, post-normalizer and GPT validation. Require source URL, model/variant match, confidence/provenance, units and contradictory evidence handling; uncertain specs must not be silently presented as verified.
Research whether an existing extraction library and a structured model-assisted process can replace unreliable custom scraping, without destroying universal normalization rules.
**Decision: OPEN.**

### SEO-ALG-06 — FAQ / reviews provenance

Decide FAQ data vs generated copy, per-category templates, PAA, hallucination checks, and whether review summaries are needed at all. Never present AI-inferred review text as authenticated customer reviews; no product table field until governance approves. Legacy review writer missing, FAQ mapping mismatch need confirmed regression fixes only if feature retained.
**Decision: OPEN.**

### SEO-ALG-07 — Image enhancement

Map existing AWS-hosted ESRGAN/Real-ESRGAN and Drive scripts; verify what actually runs. Compare quality (real photos, artifacts), infrastructure/cost and commercial licensing with current OSS alternatives before replacing anything. Keep image upscaling separate from image semantic description.
**Decision: OPEN.**

### SEO-ALG-08 — Image recognition / ALT

Decide supported vision model(s), multilingual ALT, factual subject and viewpoint identification, uncertainty fallback, cost and media-provenance. Do not guess left/right or product identity when the image does not establish it. Reuse existing first-class Master Media contract.
**Decision: OPEN.**

### SEO-ALG-09 — Localization & fields / Google Sheets decoupling

Preserve per-locale generated `title`, `keywords`, `description`, `short_description`, `meta_title`, `meta_description`, `faq_full`, `tech_specs_full`, reviews, image URL/ALT, statuses/approval/logs as **distinct semantics**. Exact Google Sheets matrix is inventory evidence, not an authorization to add DB fields.
Owner/architectural GAP: SaaS `name` and `description` are currently scalar/not-localizable; `meta_title`/`meta_description` have scalar columns but lack settled governed localization/bindings; `short_description` and `technical_characteristics` use seeded localizable dynamic fields. Preserve existing Frozen decisions until a documented extension is approved.
**Decision: OPEN; no new schema or auto-apply.**

### SEO-ALG-10 — Generation workflow and SaaS UX

Decide input context, reviewable draft, per-field accept/reject, partial reruns, statuses, error/retry/cost visibility and execution configuration; seller should not deal with spreadsheets or backend operation jargon. Do not invent `seo_generation_*` DB entities or a REST endpoint because they were sketched in Composer's proposal. Inspect existing job/runtime and governed writers first.
**Decision: OPEN.**

### SEO-ALG-11 — Hosting, licensing and operational isolation

Evaluate legacy Python worker existing 1 GiB DO machine, lightweight sidecar/worker or approved platform integration against resource isolation, maintainability, costs, secrets and tenant safety. Do not merge `babypark-integration` repo into SaaS or move 2.2 GiB venv/458 MiB model cache into Git.
**Decision: OPEN.**

## Research and delivery sequencing

1. Owner and Lead choose the **next single algorithmic question** and mark a decision candidate, not `[Resolved]`.
2. Lead checks actual code/test behavior and existing Git contracts; independent **Sonnet** study attacks assumptions and suggests lower-cost/library-first options with `PASS/PARTIAL/FAIL` for functionality, license, activity, updates and integration.
3. Lead synthesizes and returns one concrete owner decision with explicit preservation/deprecation impact. Opus/Grok only for hard-to-reverse decisions or justified blind review; Composer/Codex execute after scope freezes.
4. Commit new `[Resolved]` in docs only after owner approval, with evidence, invariant and regression criteria; then one bounded implementation campaign, tests, independent review, explicit merge/deploy GO.

## Source preservation and cleanup safeguards

- No deletion on legacy server during this decision campaign; immutable 2026-10-09 preservation tarball must remain intact.
- Local Composer reports (`SEO_LEGACY_INVENTORY.md`, `SEO_SHEETS_TO_SAAS_FIELD_MATRIX.csv`, `SEO_CLEANUP_CANDIDATES.md`, `SEO_INTEGRATION_CONTRACT_PROPOSAL.md`) are currently on owner's PC under `docs/audits/seo-legacy-inventory-20261205/`, not yet part of this Git branch; validate and normalize their UTF-16LE-no-BOM encoding before possible Git inclusion.
- For every retired module: preserve hash/source copy, callers, reason, regression evidence and reversible record. Never delete merely due to a filename like `-до-`.
- All prompts, category rules, keyword dictionaries and accepted behavior must have an explicit keep/adapt/retire verdict before implementation.

## Independent study evidence (not decisions)

- [Grok triage — 2026-12-06](research/GROK_INDEPENDENT_STUDY_TRIAGE_2026-12-06.md): beneficial ideas, verified anchors, corrections to unproven vendor assumptions, and questions for independent Sonnet research. No \`[Resolved]\` and no authorization to implement. Add Sonnet triage to this index only after independent evidence review.
- [Owner direction + research workstreams — 2026-12-06](research/OWNER_DIRECTION_AND_RESEARCH_WORKSTREAMS_2026-12-06.md): owner preferences on platform-paid APIs, credits, permissions, optional capped auto-run, no Sheets; added image enhancement, image naming/ALT, model-assisted technical specs, Magento field transport, category prompts, locales and portable legacy cleanup. This is a research input, not implementation GO.
- [Sonnet independent study triage — 2026-12-06](research/SONNET_INDEPENDENT_STUDY_TRIAGE_2026-12-06.md): verified useful findings, contested assumptions (preset-only first, omitted rules, cross-locale scalar writes, provider licensing), and evidence dependencies. No `[Resolved]` or code permission.
- [Separate research chat briefs — 2026-12-06](research/INDEPENDENT_RESEARCH_CHAT_TASKS_2026-12-06.md): seven self-contained source-first research assignments (R1–R7) with standard evidence/READ-ONLY handoff to Sonnet Lead; independent workers do not mutate the ledger.
- [R1 access and security triage — 2026-12-06](research/R1_ACCESS_SECURITY_TRIAGE_2026-12-06.md): active legacy host confirmed, reported secret exposure and paid test hazards, four failing scheduled Google Drive triggers, sanitized rehearsal-copy prerequisites. NO secret values or remediation GO.
- [R1/NAME-01 independent technical review — 2026-12-06](research/R1_NAME01_INDEPENDENT_REVIEW_2026-12-06.md): conditional naming semantics vs ERP source authority, Magento name/URL distinction, urgent credential rotation recommendation, sanitized rehearsal gates and metadata-only Sheets validation. AMEND / no `[Resolved]`.

## Decision log

| Date | Decision ID | Owner answer / evidence | Status |
|---|---|---|---|
| 2026-12-05 | SEO-ALG-02 | Owner prefers transparent capabilities + reusable profiles (B+), including bulk/category assignment; no final role or run-approval decisions yet | PROPOSED / OPEN |
| 2026-12-06 | SEO-ALG-01/02/09/10/11 | Grok independent study triaged; Sonnet challenge pending, no implementation approval | RESEARCHING |
| 2026-12-06 | SEO-ALG-01…11 | Owner gave additional business preferences and scope (Media/ALT/specifications/Magento/hosting); assigned independent research streams; language-to-field apply remains unresolved | OWNER DIRECTION / OPEN |

