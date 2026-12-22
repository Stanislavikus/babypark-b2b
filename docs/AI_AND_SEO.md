# AI and SEO: what lives where

One place for a developer to see every AI and SEO part of the product, where it runs and where it is configured.

## Module registry

| Part | Runs in | Configured in | State (2026-12-22) |
|---|---|---|---|
| AI connections, models, budget, usage | Platform | «Налаштування» → «ШІ та SEO» | SEO-1a, this branch |
| AI configurations, proposals and their human acceptance | Platform | «ШІ та SEO» | SEO-1b, next |
| Meta title and meta description as product fields and their transfer | Platform → channel | Field mapping | Not built: no field definitions, no transfer |
| Keywords and search volumes | Platform | «ШІ та SEO» | Later |
| XML and HTML sitemaps, canonical, hreflang, rich snippets, redirects | Magento | Amasty SEO Toolkit | Not installed; the purchased edition must be confirmed |

There is no separate developer tab. Settings are in the section above and this table is the registry.

Rule for the storefront suite: product texts belong to the platform, so templates that overwrite filled metadata stay off.
Only one SEO suite is installed, because two suites compete for the same canonical tags and URL rewrites.

## AI core

- Entry point: `App\Services\Ai\AiGateway::run()`. Nothing else sends a paid request.
- `App\Services\Ai\Sdk` is the only namespace that imports `Laravel\Ai`, so the SDK can be replaced in one place.
- The core knows nothing about clients, sources, channels or industries. A test enforces both rules.
- Keys are stored encrypted per workspace, only after the provider accepts them. They are never read from `.env`.
- Permission: the existing `manage_connector_accounts`. Provider keys are credentials of an external service.
- One all-time budget per workspace is shared by all connections. The estimate is saved as a `reserved` ledger row under
  a lock before the request, then replaced by the real cost. A request without an answer keeps its estimate, because the
  provider may still bill it. Do not call the gateway inside a database transaction: the reservation must be committed first.
- A model without a price does not run. `config/ai_gateway.php` holds price hints only; the price in force is in the database.
- The ledger stores tokens, cost and a request hash, never the texts.
- `php artisan ai:ledger-reconcile` closes reservations left by a dead worker. It is not scheduled yet.
