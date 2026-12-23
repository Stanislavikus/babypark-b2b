# AI and SEO: what lives where

One place for a developer to see every AI and SEO part of the product, where it runs and where it is configured.

## Module registry

| Part | Runs in | Configured in | State (2026-12-23) |
|---|---|---|---|
| Platform connections (AI models, DataForSEO, Serper), limits, usage | Platform | «Налаштування» → «ШІ та SEO» | Built (SEO-1a, SEO-1b stage 1) |
| Common process screen, keyword selection, settings versions | Platform | «ШІ та SEO» → «Процеси» → «Ключові слова» | Built on demonstration data (SEO-1b stage 2) |
| Descriptions, quality checks, their human acceptance | Platform | «ШІ та SEO» | Later stages |
| Meta title and meta description as product fields and their transfer | Platform → channel | Field mapping | Not built: no field definitions, no transfer |
| Paid keyword and demand requests | Platform | «ШІ та SEO» | Later, needs the owner's separate permission |
| XML and HTML sitemaps, canonical, hreflang, rich snippets, redirects | Magento | Separate Magento project | Out of scope of the platform |

There is no separate developer tab. Settings are in the section above and this table is the registry.

Technical storefront SEO, Amasty included, is a separate Magento project. The platform does not depend on it.

## AI core

- Entry point: `App\Services\Ai\AiGateway::run()`. Nothing else sends a paid request.
- `App\Services\Ai\Sdk` is the only namespace that imports `Laravel\Ai`, so the SDK can be replaced in one place.
- The core knows nothing about clients, sources, channels or industries. A test enforces both rules.
- Keys are stored encrypted once, in the connection of their owner, and are never copied to a workspace or read from `.env`.
- The estimate is saved as a `reserved` ledger row under a lock before the request, then replaced by the real cost.
  A request without an answer keeps its estimate, because the provider may still bill it. Do not call the gateway inside
  a database transaction: the reservation must be committed first.
- A model without a price does not run. `config/ai_gateway.php` holds price hints only; the price in force is in the database.
- The ledger stores tokens, cost and a request hash, never the texts.
- `php artisan ai:ledger-reconcile` closes reservations left by a dead worker. It is not scheduled yet.

## Whose key, who uses it, whose budget [Resolved, 2026-12-23]

| Question | Where the answer is |
|---|---|
| Who owns the connection and pays the provider | `ai_connections.workspace_id`: empty = platform, filled = that workspace. `owner_key` is the generated not-null form for foreign keys |
| Which workspace used it | `ai_usage_ledger.workspace_id`, always a workspace |
| Whose key paid | `ai_usage_ledger.connection_owner_key` |

- A workspace may use platform connections and its own. A connection of another workspace is refused by the gateway, by the
  composite foreign keys and by a MySQL check on the ledger.
- Every call names its workspace explicitly (`AiCall::$workspaceId`).
- Limits on platform keys, all of them all-time, checked together before a request:
  1. the platform switch and its total (`ai_platform_settings`), across all workspaces;
  2. the limit the platform gives the workspace (`ai_workspace_settings.platform_limit_usd`); empty = no access;
  3. the workspace's own switch and optional own limit (`budget_total_usd`).
- Own connections of workspaces exist only in the structure: no form and no billing yet. They would require the own limit
  and would not count against the platform.
- Only the platform owner (`users.is_platform_owner`) manages connections, models, prices and platform limits, and sees
  amounts per workspace, never products or texts. A person with `manage_connector_accounts` manages the switch and own limit
  of the workspace and sees its usage.
- DataForSEO is checked with its free account request, which also returns the balance. Serper has no free check, so its key
  is saved as not checked instead of being called working.

## Keywords process (demonstration data)

Rules choose the phrases; no AI and no request is involved. The page is the common screen of later processes: settings on
the left, the result on a product on the right, a check with a reason for every phrase, versions.

- **Settings, not code.** Dictionaries, languages, country, limits and exceptions are `KeywordSettings`. The built-in
  standard names no client, brand or category. Order: built-in, platform version, workspace version. A version stores only
  the differences, so a workspace receives later changes of the standard for everything it has not changed itself.
- **Versions** (`ai_process_versions`): one draft and one version in force per level, enforced by a unique index. An
  archived version can be put in force again.
- **Demand has five states:** a number, zero, no data, not checked, error. Only a number or a zero can remove a phrase.
  A phrase missing in the answer is "not checked". Rejected phrases never come back because too few are left.
- **No brand or model is not a reason to remove a phrase.** For a product with a model, a general phrase goes to "other
  page" (category, brand, another variant). For a product without one, phrases with its type are its own.
- **The same main phrase on two pages is a warning,** not a ban.
- **A description is never blocked by demand:** without a suitable phrase the product name is used.
- `SearchVolumeResponse` reads the DataForSEO Google Ads search volume answer. `DemandRequestPlan` merges phrases of
  several products of one workspace, drops repeats and answers that are still fresh for the same source, country and
  language, and splits the rest by 1000. Nothing sends these requests yet, and answers are not stored yet.
- Demonstration products and invented numbers are in `resources/ai/demo/keywords.json`.
