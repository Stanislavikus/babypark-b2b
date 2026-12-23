# 06-UI_DESIGN_SYSTEM.md

## Purpose

This document defines the user interface rules, design-system boundaries and AI UI decision protocol for the platform.

The platform is an enterprise-grade Product Data Platform under the hood, but it must remain simple enough for a small-business owner, sales manager, purchasing manager, warehouse employee or B2B buyer to operate without formal training.

The design system must prevent the product from becoming:

- an enterprise dashboard that requires training;
- a website builder;
- a theme marketplace;
- a CMS;
- a visually overloaded PIM;
- a technical ERP screen copied into a SaaS product;
- a system where technical architecture leaks into ordinary screens.

The design system must help the user complete practical business tasks:

- import or create products;
- find a product quickly;
- understand price and availability;
- adjust product information where allowed;
- publish a B2B catalogue;
- add products to an order;
- process customer orders;
- understand what requires attention now.

## Core Principle: Zero-Training Business Usability

The internal informal product slogan is:

> Наш enterprise SaaS доступен даже обезьяне!

The professional rule is:

> Zero-Training Business Usability Principle

A non-technical small-business user must be able to operate the platform by recognition, familiar patterns and forgiving reversible actions.

The user is not expected to study the platform.

The user is not expected to understand SaaS architecture.

The user is not expected to understand PIM, EAV, attribute dictionaries, price resolvers, availability resolvers, order status matrices, reservations, TTL, connector mappings or payment webhooks.

The UI must translate those internal concepts into simple business language.

The platform must feel like a calm, professional, well-organized business tool:

- visually familiar like Google Sheets, Gmail, Google Drive, Shopify Admin and clean spreadsheet-like SaaS tables;
- operationally compatible with real B2B trade habits such as SKU lookup, price lists, stock checking, customer-specific prices and order processing;
- visually clean;
- operationally fast;
- predictable;
- low-stress;
- free from decorative marketing noise.

1C / BAS is a business-context reference, not a visual reference.

The platform may support users who previously worked in 1C / BAS, Excel, Google Sheets or paper price lists, but the UI must not copy overloaded ERP screen patterns.

The desired feeling is:

> Calm Professional Simplicity

Not cheap simplicity.

Not playful simplicity.

Not “startup-dribbble” visual noise.

Calm, expensive-feeling, predictable simplicity.

### Critical UI Defaults

The following defaults exist to reduce ambiguity for implementation:

- admin product management starts in `Таблиця` view;
- B2B storefront starts in `Таблиця` view;
- product row neutral click opens drawer on desktop and full-screen panel on mobile;
- B2B ordering must work from table/card without opening product detail;
- quantity field starts empty, not `0`;
- simple checkout / order confirmation happens inside the cart drawer;
- cart success clears the cart and keeps a success summary visible;
- anonymous/public buyers see `Ціна`, not `Ваша ціна` or `Націнка`;
- cost and profitability are role-aware and hidden from buyer UI;
- exact stock must not leak when hidden by availability display policy;
- raw accent colors are never used directly for interactive text/buttons without accessible token processing.

## Relationship to Other Project Documents

This document does not replace the product architecture.

All UI work must remain aligned with:

- `00-WHY.md`;
- `01-PRODUCT_VISION.md`;
- `02-ATTRIBUTE_DICTIONARY.md`;
- `03-DOMAIN_MODEL.md`;
- `04-ARCHITECTURE_PRINCIPLES.md`;
- `05-AI_WORKING_AGREEMENT.md`;
- `CONNECTOR_INTEGRATION_UX_CONTRACT.md` — approved normative connector UX (four layers, merchant entry, capability gating, forbidden vocabulary, acceptance criteria).

UI convenience must never create a duplicate domain model.

UI convenience must never bypass approved domain services.

UI convenience must never expose internal technical concepts to ordinary users.

If a UI requirement needs a new business rule, entity, field, workflow or persistent configuration that is not already approved in the product/domain documents, AI must stop and propose a documentation patch before implementation.

Examples requiring domain documentation review before code:

- availability display policy;
- category-level availability display override;
- customer-facing link versus manufacturer/source link;
- anonymous/public channel price behavior;
- discount-code pricing;
- financial limits, debt or credit-related UI;
- minimum-order or payment-term rules;
- per-order-line customer comments;
- customer/channel-specific pricing behavior not already approved;
- checkout/cart persistence beyond approved cart/order flow;
- generated legal, fiscal, accounting or logistics documents.

## UI Source Priority and Best-Practice Check

AI must not invent UI patterns based on taste.

Before proposing a new UI pattern, AI must check, in this order:

1. Existing approved project UI patterns and components.
2. Existing implementation patterns already used consistently in the product.
3. Project architecture documents.
4. Official accessibility and usability sources where applicable.
5. Established SaaS, B2B, ecommerce, spreadsheet and productivity-tool best practices.
6. Real-world operational simplicity for non-technical small-business users.

Authoritative UI sources may include, when relevant:

- WCAG 2.2 for accessibility;
- W3C cognitive accessibility guidance for clear content, layout and reduced cognitive load;
- ecommerce product-list and product-page UX research for storefront and product-card patterns;
- official framework/component documentation for the actual UI stack;
- local legal, fiscal, ГОСТ, ДСТУ or regulatory sources only when the UI generates legal, fiscal, accounting, logistics or officially regulated documents.

ГОСТ, ДСТУ or local fiscal standards must not be applied blindly to ordinary SaaS screens.

They apply only when the target country, market, document type, connector or legal process actually requires them.

### Implementation Bias for Cursor / AI Coding Agents

Design rules must be implemented as simple, explicit defaults first.

When this document allows future flexibility, AI must not implement the future option unless the current task explicitly requires it.

Cursor / AI coding agents should prefer:

- existing components over new components;
- one clear default behavior over multiple optional branches;
- role-aware visibility over duplicated screens;
- small reversible interactions over modal-heavy flows;
- server-side validation for pricing, availability, quantity and order rules;
- comments in code only where they prevent architectural misunderstanding.

If a rule is ambiguous during implementation, AI must choose the simplest approved behavior and flag the ambiguity instead of inventing a new product concept.

## AI UI Decision Protocol

Before generating UI layouts, components or frontend code for a non-trivial task, AI must provide a short UI alignment check.

### PRE-UI DESIGN CHECK

```md
* **UI Area:** [Admin / B2B Storefront / Product Table / Product Detail / Import / Orders / Settings / Mobile / Other]
* **User Goal:** [What the user needs to finish]
* **Approved Pattern / Component:** [Existing pattern/component used; if new, explain why]
* **Architecture Touchpoints:** [Product / Pricing / Availability / Orders / Payments / Connectors / B2B Channel / None]
* **Hidden Complexity:** [What technical/domain details stay hidden from the user]
* **Mobile / Accessibility Impact:** [How it works on mobile and with keyboard/touch/contrast]
* **Stop & Amend Required:** [Yes/No; if yes, name the doc patch needed]
```

AI must stop before code if:

- the UI needs a domain concept not approved in `01` or `03`;
- the UI creates duplicate product, price, availability, order or customer data;
- exact hidden stock would leak into the client-side UI;
- customer-facing screens would expose internal cost, seller profitability, reservation, TTL or resolver terminology;
- a new component is proposed without checking existing components;
- a legal/fiscal/logistics document is involved and the applicable official source was not checked.

## Internationalization and Localization Rules

The UI must be international-ready from the beginning.

The platform may initially serve Ukrainian/Russian-speaking business workflows, but the product must not be architecturally locked to Ukraine-only labels, formats or assumptions.

Rules:

- English must be supportable as a primary product language.
- Ukrainian and Russian may be supported as localized UI languages.
- UI labels must not be hardcoded in application logic.
- Currency, dates, numbers and phone formats must follow workspace locale and currency settings.
- Country-specific legal and document requirements must not pollute the global UI.
- Connector-specific terms, such as 1C / BAS contractor terminology, must stay inside connector mapping screens.
- Ordinary UI must use `Customer`, not `Contractor`, unless a connector explicitly exposes that external term.
- Local fiscal, legal, ГОСТ or ДСТУ rules apply only when the selected country, connector, document type or legal workflow requires them.

Examples:

- Price fields use numeric input and workspace currency formatting.
- Phone fields use locale-aware formatting; no Ukrainian-only mask is global.
- Date fields use localized display format but stable internal storage.
- Tax/legal fields are shown only when relevant to country, connector or document type.

## Product Areas Covered

This design system covers:

- Admin workspace UI;
- B2B buyer catalogue UI;
- navigation;
- dashboard and operational checklist;
- product tables;
- product cards;
- product detail pages;
- product image handling;
- pricing display;
- availability display;
- quantity selection;
- cart preview, cart drawer and order success loop;
- external links and share actions;
- bulk actions;
- source-of-truth fields;
- connector mapping UI;
- mobile behavior;
- terminology, validation, errors and notifications.

## Navigation Rules

Primary navigation should stay short, business-oriented and familiar.

The user must not feel that they are entering an enterprise module tree.

Recommended MVP navigation:

- `Панель управління`;
- `Товари`;
- `Замовлення`;
- `Клієнти`;
- `B2B Каталог`;
- `Налаштування`.

`B2B Каталог` is the customer-facing catalogue/channel setup area. It is not the main internal product list; that belongs to `Товари`.

If the product later supports several catalogue/channel types, the label may become `Мій каталог` or a localized channel-specific label, but MVP must avoid ambiguous plain `Каталог` where it can be confused with the product table.

### Customers Navigation

`Клієнти` means the list of buyers and their business relationship with the workspace.

This area may include:

- customer list;
- customer contact details;
- customer orders;
- customer-specific prices where approved;
- customer group assignment;
- B2B access status.

It must not become a full CRM in MVP.

### Import / Export Navigation

`Імпорт / Експорт` should not be a default top-level navigation item in MVP.

Import is usually an action inside `Товари`, an onboarding step or a connector/mapping workflow.

Export is usually an action in the `Товари` table toolbar, the table overflow menu or selected-row bulk actions.

Export must not become a default top-level navigation item in MVP.

The user thinks:

```text
I need to add products.
```

not:

```text
I need to enter the import module.
```

### Prices in Navigation

The Pricing domain exists architecturally.

However, `Ціни` should not be a top-level menu item for simple MVP workspaces by default.

For simple workspaces, prices are managed inside:

- products;
- customers;
- customer groups;
- B2B catalogue settings where needed.

A top-level `Ціни` section may appear only when advanced pricing is enabled for the workspace, such as:

- multiple price lists;
- customer group pricing;
- customer-specific prices;
- channel-specific prices;
- approved advanced B2B pricing rules.

The UI must hide advanced pricing structure until the business actually needs it.

## Dashboard and Operational Checklist

`Панель управління` must be operational, not decorative.

The MVP dashboard must not be a graph-heavy analytics page by default.

The dashboard should answer:

```text
What needs my attention now?
```

Not:

```text
Look at these SaaS charts.
```

The MVP dashboard should show at most four high-priority attention blocks.

The first visible screen, without scrolling on normal desktop, should prioritize:

1. New orders requiring action.
2. Active/published products blocking sales because of missing price or missing required data.
3. Published products with stock problems that block ordering.
4. Setup/import/catalog publication actions if the workspace is not ready.

Do not show ordinary operational details as dashboard alerts unless they block sales.

Examples of non-dashboard details:

- products with expected stock when no action is required;
- normal stock fluctuations;
- decorative analytics;
- long trend charts;
- vanity KPIs.

### New Workspace State

A new workspace must not open into a confusing empty table without direction.

First-use state should show:

- `Імпортувати товари`;
- `Додати товар вручну`;
- `Налаштувати каталог`;
- a short setup checklist that can be skipped and resumed.

The checklist must be action-based, not educational.

Good:

```text
1. Add or import products
2. Check prices
3. Publish catalogue
4. Share link with customers
```

Bad:

```text
Watch this 12-minute platform overview.
```

Video tips must not be part of primary task completion.

They may exist in Help / learning resources and as secondary optional links.

## Contextual page help — Інструкція (proposal, 2026-12-23)

**Goal.** A first-time operator can complete the task on any page using the help on that page, without coaching. This is a platform requirement for existing and future pages. This proposal does not claim that runtime support or content exists.

- Provide one consistent, keyboard-accessible `Інструкція` entry in the shared header, including mobile. Resolve the current page, active tab, modal or wizard step and the user's role and language. Distinguish list, create, edit and read-only views. Keep help reachable inside a modal.
- Open a side panel (full screen on small displays) without submitting, navigating away or losing edits, filters, selection or scroll. Return focus to the trigger on close. Never execute business actions from a demonstration.
- Start with the purpose, prerequisites and shortest numbered path to success. Explain every visible action, icon and menu item, its consequences, disabled states, required and optional fields, formats, units and realistic synthetic examples. Include how to verify the result, correct a mistake, handle exceptions and know when to escalate.
- Use annotated screenshots with equivalent text. Offer short captioned video by task, with a transcript, where motion helps. No autoplay or mandatory viewing. Use only role-appropriate examples. Access to articles and media must respect tenant and permission boundaries even on direct access.
- Plan coverage now. **Only author, capture and publish instructions after both workflow and design receive owner approval.** Until publication, show an honest pending state with an available support path. Never expose drafts or a misleading generic tutorial. Review affected material when actions, fields, permissions or layout change. Withdraw obsolete guidance until revalidated.
- Acceptance includes a coverage inventory by page, state and role, desktop and mobile checks, preservation of unsaved input, and a first-time operator completing the task and recovering from a common error using only the published guidance.

Implementation requires a separate integration-first evaluation and approval. No storage model, vendor, or new permissions are selected here.

## Table-First Operational Workspace

The primary operational UI pattern is table-first.

This applies especially to:

- product management;
- B2B buyer ordering;
- customer lists;
- order lists;
- import previews;
- field mapping.

The default user is not looking for a decorative dashboard.

The default user wants to find, compare, edit, add, order and process items quickly.

The table-first pattern is inspired by the familiarity of spreadsheets, email lists and clean SaaS admin tables.

It must not copy overloaded ERP table design.

Tables must support:

- search;
- filters;
- sorting;
- column visibility;
- saved or remembered user preferences where appropriate;
- bulk actions;
- stable loading states;
- keyboard-friendly workflows where useful.

## View Modes: `Таблиця` and `Картки`

The MVP supports two user-facing product view modes:

- `Таблиця`;
- `Картки`.

`Таблиця` is the default admin product management mode.

`Таблиця` is also the system default B2B storefront mode because B2B buyers often think in SKU, quantity, price and order totals.

A B2B channel may later configure a different default storefront view if the workspace business model clearly benefits from visual browsing.

`Картки` is a secondary visual browsing mode.

`List` is not a separate user-facing MVP mode.

On mobile or narrow screens, the table may collapse into compact row cards automatically. This is responsive behavior, not a third product mode.

Switching between `Таблиця` and `Картки` must preserve:

- search;
- filters;
- sorting;
- selected quantities;
- cart state;
- current user context.

The view switcher should be a compact segmented control or icon control with clear active state.

## Data List Search & Filter Pattern

Data list search and filter toolbar is a core UI pattern for read-only and
mutable list screens alike.

### Implementation by Data Source

- **Eloquent-backed lists** use the standard `Filament\Tables\Table` toolbar
  (search, filters, column controls) and must not reinvent a parallel toolbar
  system.
- **Non-Eloquent read models** (CSV arrays, Markdown governance records,
  registry projections) use the shared presentation shell at
  `resources/views/components/filament/data-list-toolbar.blade.php`.
- Do **not** copy or depend on `resources/views/vendor/filament-tables/`.
- Do **not** add data/runtime dependencies solely to support the toolbar
  component.
- Do **not** create a one-off local toolbar design on each page.

### Universal Search and Filter Interaction

**Canonical project reference:** the current `Матриця полів` (`FieldMatrix`) toolbar is the proven visual/interaction reference for data-list header composition: visible search aligned with the list grid, then labelled filter/action controls with count badges in the same toolbar surface. Eloquent-backed pages must achieve the same grammar through native `Filament\Tables\Table` controls rather than copying the non-Eloquent component or creating a one-off toolbar.

Recommended layout:

Left / main area:

- search input (visible by default).

Right / action area:

- filter trigger (only when the page has structured row filters);
- comparison / column actions where relevant;
- view toggle, export, or overflow actions where relevant.

Rules:

- search remains visible; it is not hidden inside the filters dropdown;
- the filter trigger shows an active-count badge **only when count > 0**;
- active filters render as removable indicators with accessible remove
  controls and a **«Очистити все»** action when at least one row filter is
  active;
- comparison columns / channel comparison controls stay separate from row
  filters;
- pages without structured row filters must not render an empty **«Фільтри»**
  button.

The toolbar should remain accessible while scrolling long lists where
technically feasible.

Sticky toolbar/header behavior must stay compact and must not consume
excessive vertical space, especially on mobile.

### Mobile Toolbar Behavior

Filament Table header toolbar є базовим референсом: search, filters
trigger, column controls і page-specific actions належать до одного
горизонтального toolbar-рядка без `flex-wrap`.

Для shared Data List toolbar використовується детермінований responsive
контракт:

- на `md` (768px) і ширше search та окремі controls показуються в одному
  рядку;
- нижче `md` search лишається видимим (`min-w-0 flex-1`), а всі secondary
  controls об'єднуються в одну доступну overflow-кнопку (`shrink-0`) у
  тому самому рядку;
- overflow panel показує controls вертикально;
- не розміщувати filter/action triggers окремими рядками під search;
- у головному toolbar header-row не використовувати `flex-col`,
  `flex-wrap` або інший breakpoint замість стандартного `md`;
- `flex-col` усередині вертикального overflow panel і `flex-wrap` у
  removable active-filter indicators під toolbar дозволені;
- не використовувати runtime width detection або локальний
  нестандартний breakpoint для toolbar mode switch.

Filament core підтверджує one-row toolbar baseline, але не надає
автоматичного hamburger-collapse. Mobile overflow є затвердженим
project-level responsive extension, реалізованим публічними Filament
Blade components і стандартним Tailwind `md` breakpoint.

Content-scope switchers that navigate between genuinely different page
sections or workflows may use tabs. They must not be used merely to work
around toolbar layout.

### Required Scope Filters

A page-scope selector may use the standard structured-filter trigger when
it narrows one existing list and does not navigate to a different page,
workflow or data model.

Governance document type is the approved reference:

- DEC/GAP is rendered through the shared filter trigger, not through
  tabs or a page-specific action;
- exactly one document type is always selected;
- the current type is shown below the toolbar using the same visual
  language as active-filter indicators;
- because the selector has no neutral state, its indicator is not
  removable and the page does not show “Clear all” for this selector;
- desktop and mobile reuse one filter-panel content instance and one
  Livewire state value.

Tabs remain appropriate when the user switches between genuinely
different page sections or workflows. They must not be used merely to
work around toolbar layout.

### Toolbar Action Labels

At `md` and wider, primary or potentially ambiguous data-list toolbar
actions use an icon plus a persistent visible text label when space is
available. Approved examples include Filters, Compare channels, Columns,
Export and View mode.

Icon-only controls are allowed only for compact supplementary actions
whose icon is widely understood, or where the approved responsive layout
requires compactness. Every icon-only control must still have an
accessible label and, on hover-capable devices, a tooltip.

Below `md`, the shared Data List toolbar keeps search visible and moves
secondary controls into the approved single overflow trigger. Inside the
overflow panel, actions and sections use visible text labels.

Do not rely on hover-only tooltips to communicate the meaning of an
ambiguous primary toolbar action.

### Action Emphasis and Color

Action color communicates consequence and priority, not decoration.

For dense admin screens, drawers and filter panels:

- default utility/navigation actions are neutral/gray;
- use at most one emphasized/accent action when the user is committing the
  primary business task, such as Save, Create, Upload or Publish;
- reversible view-state actions such as Apply filters, Reset filters, Close and
  Open full card do not use warning/danger colors merely to distinguish buttons;
- destructive red/danger styling is reserved for genuinely destructive,
  irreversible or difficult-to-reverse operations;
- do not mix accent, danger and neutral buttons in one footer when the actions are
  routine utilities.

This keeps content visually dominant and prevents "button rainbow" noise. Existing
screens migrate when materially touched.

### Modal Submit Action Labels

A modal submit button must name the business action being completed.

Prefer action-specific labels such as `Завантажити`, `Зберегти`, `Додати`,
`Замінити`, `Видалити` or `Застосувати`. Do not expose a generic framework
label such as `Відправити` / `Submit` when the user is not meaningfully sending
a message or form to another party.

Existing unrelated modal actions are not mass-renamed in an arbitrary feature PR.
When a screen is materially touched, review its submit wording and align it with
this rule.

### Choosing a Selection Control

- Single choice from a compact list: Select or Radio, according to
  available space and whether options should remain visible.
- Small bounded multi-select whose options should be reviewed together:
  CheckboxList.
- Large or dynamic multi-select where showing every option is impractical:
  searchable multi-select.
- Boolean yes/no: Checkbox or Toggle depending on context.
- Do not use checkboxes for a single-choice filter.
- Do not use a searchable tag/chip select for a small fixed multi-select
  when an always-visible CheckboxList is clearer and more stable.

A checkbox is not selected merely because a filter has more than two
possible values. Checkboxes represent independent multiple selection.
When exactly one value may be active, use Select, Radio or an approved
segmented single-choice control.

### Filter and Selection Count Semantics

- The `Filters` trigger badge counts active filter dimensions, not every
  selected value inside those dimensions.
- A multi-select section inside the panel may show its own local count
  of selected values.
- A dedicated bounded-selection action such as `Compare channels` or
  `Columns` shows the number of selected items on its own trigger.
- **Toolbar count-badge placement standard:** use the Filament button badge
  primitive, but keep the compact badge **inside the trigger after the label**.
  The badge must not intersect the button outline or hang outside the control;
  normal right padding remains visible after the badge. This applies to
  `Filters`, `Columns`, comparison selectors and equivalent bounded toolbar
  actions.
- Shared Eloquent and non-Eloquent toolbar controls use the shared
  `bp-toolbar-count-trigger` presentation so the badge stays in the same
  approved in-button trailing position across the product.
- Existing screens are not mass-rewritten merely for this visual rule;
  shared components adopt it centrally, and standalone legacy screens align
  when next materially touched.
- Do not combine row-filter count and comparison/column count into one
  badge.
- A required scope filter with no neutral state counts as one active
  dimension; its visible indicator is non-removable.

Example:

```text
Фільтри [2]
```

means two active filter dimensions, not the sum of all checkbox values.

```text
Порівняти канали [4]
```

means four selected channels.

### Filter Panel Presentation

The project default for structured Data List filter/action panels is a
right-side slide-over (drawer / modal side sheet), not a page-specific
floating dropdown.

This is a project-level default built from established side-sheet
patterns and public Filament APIs. It is not presented as the only
internationally valid filter pattern.

Implementation remains data-source aware:

- Eloquent-backed lists continue to use native `Filament\Tables\Table`
  filters. When the page is migrated to this presentation, use
  `FiltersLayout::Modal` and customize the public filter trigger action
  with `slideOver()`.
- Non-Eloquent read models continue to use the shared
  `resources/views/components/filament/data-list-toolbar.blade.php`
  slide-over panel.
- Do not replace a native Eloquent table with the custom non-Eloquent
  toolbar merely to obtain the same visual presentation.

The slide-over preserves list context, uses the available screen height,
avoids fragile trigger-positioned overlays, and behaves consistently on
desktop and mobile.

Avoid repeating the exact same phrase as both the toolbar trigger and
the first section heading inside the opened panel. Use a shorter
instructional heading or omit it only when the control remains
unambiguously labelled and accessible.

### Migration Sequencing for Existing Pages

This standard applies to all current and future admin data lists, but
existing pages are not mass-rewritten in unrelated PRs.

When a page is next materially changed, its task must:

1. read this section;
2. preserve native Filament Tables for Eloquent-backed data;
3. align trigger labels, badge semantics, selection controls, active
   indicators and panel presentation;
4. include visual regression evidence.

A divergent existing page is not a precedent for new work.

### Product Table Toolbar Specialization

Product table toolbar follows the universal contract above and adds
product-specific rules below.

Recommended product layout:

Left / main area:

- search input.

Right / action area:

- filters;
- columns;
- view toggle;
- export / overflow actions where relevant;
- cart summary where relevant.

#### Product Search Rules

Product search must be simple and broad enough for real work.

Primary product search should cover:

- product name / `Назва`;
- SKU / `Артикул`;
- GTIN / EAN;
- brand / `Бренд`.

Brand must also remain available as a structured filter.

Brand search should match products from that brand and must not create unpredictable search behavior across unrelated fields.

The search input must support barcode scanner input that behaves like fast keyboard text entry.

A warehouse or sales user should be able to scan a barcode into the search field and find the product without special scanner setup.

Search must not require the user to select a search mode.

#### Product Filter Rules

Filters should expose structured business dimensions.

Initial useful filters:

- category;
- brand;
- status;
- availability;
- publication state where relevant.

Do not overload the default filter panel.

Advanced filters may exist but should be secondary.

#### Column Visibility Rules

Tables must support approved column visibility controls.

Column visibility must not become a custom table builder.

Allowed:

- show/hide approved columns;
- remember user preference;
- saved professional views later.

If saved views require server-side persistence, they need approved user/workspace preference storage before implementation.

URL-only filter presets may be implemented without creating a new domain model if they do not persist new business entities.

Forbidden:

- arbitrary SQL-like table customization;
- user-created technical columns that bypass the Attribute Dictionary;
- exposing hidden technical fields directly.

#### Session and Preference Persistence

Search, filters, sorting, pagination and current view mode should be preserved during the active browser session and represented in URL/query state where useful.

Refreshing the page should not unnecessarily reset the user's current table context when the state can be safely restored.

Cross-session persistence of table preferences is allowed only through approved user/workspace preference storage.

Column visibility may be remembered when the product already has an approved preference mechanism. If not, keep safe defaults and avoid creating a new persistence model without a documentation patch.


## Admin Product Table Pattern

Admin product management is table-first by default.

The table must help staff answer:

- what product is this;
- what is the selling price;
- is it available;
- is it active;
- what brand/category group does it belong to;
- does commercial performance need attention.

### Default Admin Columns

Default admin table design must balance compactness with real trade work.

Do not reduce the default view to an abstract UX rule if it removes trade-critical fields such as article/SKU or brand.

Desktop defaults may be denser than mobile defaults, but they must remain readable without horizontal panic.

Default admin product table columns:

- `Фото`;
- `Назва`;
- `Артикул`;
- `Бренд`;
- `Ціна`;
- `Наявність`;
- `Статус`;
- `Рентабельність`, only if the user role is allowed to see commercial performance data.

`Бренд` is part of the default admin table because brand sorting and filtering are operationally useful in trade workflows.

`Рентабельність` is useful for owners and commercial managers, but it is sensitive.

It must be role-aware and hideable.

For staff-safe, support, demo or shared-screen views, cost and profitability fields must be hidden by default.

A future `Safe View` / `Demo View` may exist as a saved view pattern, but MVP implementation must not require a separate demo-mode subsystem.

### Optional Admin Columns

Optional/toggleable columns may include:

- GTIN / EAN;
- category;
- RRP / `РРЦ`;
- `Вхідна ціна`;
- customer-facing product link;
- manufacturer/source link;
- sync/source status;
- additional approved product fields.

`Вхідна ціна`, `Рентабельність` and other sensitive commercial fields must not be forced into staff views that should not expose cost or profitability.

### Admin Commercial Metric

Admin-facing commercial performance label:

```text
Рентабельність
```

`Рентабельність` is seller-side commercial performance based on selling price and cost.

The exact calculation must come from the approved Pricing / Commercial Metrics domain logic, not from UI code.

The UI must show a tooltip in business language.

Example tooltip:

```text
Різниця між ціною продажу та вхідною ціною. У відсотках показує частку цієї різниці від ціни продажу.
```

The UI must not use `Маржа` as the default final label.

### Admin Table Behavior

Admin product table must support:

- sort by name, SKU, brand, price, availability and status where feasible;
- filter by category, brand, status and availability;
- column visibility;
- photo lightbox;
- product row drawer;
- full product page for deeper editing.

## B2B Buyer Table Pattern

B2B buyer catalogue table shares the visual language of the admin table, but it must use a different visibility policy.

The buyer must never see:

- cost price;
- seller profitability;
- internal source status;
- sync status;
- reservation/TTL terminology;
- internal manufacturer/source links unless explicitly approved as customer-facing links.

### Default B2B Columns

Default B2B buyer table must stay compact, but it may include trade-critical fields that generic ecommerce tables often hide.

For B2B purchasing, article/SKU and brand are operational fields, not decorative metadata.

Default B2B buyer table columns:

- `Фото`;
- `Артикул`;
- `Бренд`;
- `Товар` / `Назва`;
- `Наявність`;
- `Ціна` block;
- `Націнка`, only for identified buyers or approved customer/channel pricing context;
- `Кількість / Додати`.

The price block should group related values rather than forcing too many separate columns.

For an identified buyer:

- primary price: `Ваша ціна`;
- comparison price: `Ціна` or `РРЦ`, only when meaningful and different.

For anonymous/public buyers:

- label: `Ціна`;
- no `Ваша ціна` unless a customer/channel context exists;
- no `Націнка` by default.

### Buyer Commercial Metric

Buyer-facing commercial opportunity label:

```text
Націнка
```

`Націнка` helps the B2B buyer understand potential resale opportunity or difference between their buying price and a meaningful comparison price.

The exact calculation must come from approved Pricing / Commercial Metrics domain logic.

The UI must show a tooltip in business language.

Example tooltip:

```text
Орієнтовна різниця між вашою ціною закупівлі та ціною продажу / РРЦ.
```

The buyer-facing UI must not use `Маржа`.

### B2B Table Behavior

The B2B buyer table must support fast multi-line ordering.

A buyer must be able to add products to an order without opening product detail pages.

The table must support:

- search;
- filters;
- optional columns;
- quantity input directly in row;
- cart summary;
- row drawer for quick detail;
- product detail page for deeper information.

## Product Image and Lightbox Pattern

Product thumbnails may appear in admin and B2B tables.

Clicking the image is a separate action zone.

Image click must not trigger row navigation.

Thumbnail behavior:

- hover or focus shows discoverability cue such as zoom cursor/icon;
- click opens lightbox;
- lightbox does not change table position, filters, search or scroll state;
- closing lightbox returns to the same context.

The lightbox must support both light and dark theme tokens.

The lightbox must not use hardcoded white/dark backgrounds that break theme consistency.

If there are no images, show a neutral placeholder without click behavior.

No-image placeholder: a muted gray square with a simple product icon. Do not use text, brand marks, initials or broken-image icons as the placeholder.

### Product image size and format convention

**Resolved.**

Compiled from cross-referencing Shopify/Amazon/major platform image guidelines:
- Original upload/storage: up to 2048×2048px (source for all derived sizes).
- Thumbnail (tables, cart): ~150-300px.
- Catalog/card view: ~600-800px.
- Zoom/lightbox: ~1600-2048px.
- Delivery format: `.webp` where the browser supports it, JPEG fallback otherwise. Alt text is
  mandatory on every product image (accessibility + SEO).

**Scope note:** this convention applies to the platform's own product UI/storefront delivery
only. Connector/export jobs (e.g. sending images to a marketplace or Google Shopping feed) may
need to transform images to channel-specific requirements later (different platforms have their
own size/format rules) — that is a separate connector/channel-mapping concern (GAP-006), not
something this convention dictates. Do not treat `.webp` delivery as a marketplace-export
requirement.

This decision is closed and must not be reopened without a documentation-level decision.

## Record Action Column Alignment and Priority Sort

Record-action columns use the same left/start alignment as ordinary textual table headers and
row content unless a specific directional layout requires otherwise. Do not right-align `Дія`
merely because it is the last column.

An action column itself is not arbitrary sortable data. However, when the visible action set is a
deterministic projection of an underlying row state and sorting materially helps remediation, the
action header may expose a **priority sort**. That sort must delegate to the real sortable state
(for example `needs linking` / `is_linked`), not to button labels or DOM order. The first sort
direction should put rows requiring merchant attention first when that is the stated workflow.

When an action header is sortable, it must use the **same Filament header-sort visual grammar**
as ordinary sortable columns: the same `fi-ta-header-cell-sort-btn` control, the same spacing,
and exactly **one** sort chevron. Inactive uses the standard downward chevron; active uses up/down
only to reflect the current direction. Do not introduce a two-arrow icon or a one-off sort symbol
inside the same table.

## Row Action Zones

Rows may contain multiple independent action zones.

The UI must avoid accidental actions.

Required action-zone rules:

- clicking the neutral row area opens the row context drawer on desktop;
- clicking the neutral row area opens a full-screen panel on mobile;
- clicking product image opens lightbox;
- clicking external link opens a new tab;
- clicking quantity input edits quantity;
- clicking action button performs that action;
- none of these child actions may accidentally trigger row navigation.

## Context Drawer and Deep Link Rules

Context drawer is the preferred pattern for quick review and focused editing without losing table context.

This is a general entity-list pattern, not a Product-only pattern. When an entity
has both a list and a deeper full page, ordinary row/card inspection should
prefer the context drawer unless the task itself is inherently full-page.

On desktop:

- neutral row click opens side drawer;
- drawer should not fully replace the table;
- the table context should remain visible where possible.

On mobile:

- neutral row click opens full-screen panel.

Opening a drawer should update browser history/deep link where useful.

Browser Back should close the drawer before leaving the list.

Closing the drawer must preserve:

- search;
- filters;
- sorting;
- column settings;
- scroll position;
- cart state.

When a deeper page exists, the drawer should expose an explicit
`Відкрити повну картку` / localized equivalent rather than forcing navigation
for ordinary inspection.

The full-card action opens in a **new browser tab**. The list/drawer stays available
in the original tab so the merchant can compare or work in the full card and then
close it without losing list context. This applies to Product, Asset and future
entity drawers unless a documented workflow explicitly requires same-tab
navigation.

[Resolved 2026-10-09] Asset and Brand full cards that are intentionally opened in a new browser tab
from a list/drawer must expose a neutral page-level `Закрити` / localized equivalent.
The close action attempts to close that tab; if the browser does not allow scripted
closing (for example, a tab opened manually or with a modifier gesture), it falls
back to the corresponding resource list in the same tab. Pending unsaved edits must
remain protected by the page's unsaved-changes guard. Form-level `Зберегти` /
`Скасувати` remain scoped to the edit itself and must not be repurposed as page
navigation. This rule is scoped to Asset and Brand full cards; Product and future
full-card close behavior requires its own explicit decision before implementation.

[Resolved 2026-10-09] Asset Original replacement initially used a native Filament
Action modal to remove the custom page-level dirty-state race found during production
smoke. That modal flow is superseded by the 2026-10-10 production UX decision below;
its underlying invariant remains: Asset replacement must use Filament-owned form
lifecycle, never a parallel hand-built page dirty-state machine.

[Resolved 2026-10-10] Asset and Brand full-card authoring use the same native Filament
EditRecord interaction pattern where the actor has mutation permission: current image
and merchant-relevant metadata are visible in the full card, editable image controls
are present without an extra Replace modal, form-level `Зберегти` / `Скасувати` remain
at the bottom, and neutral page-level `Закрити` remains in the header. Asset replacement
continues to mutate the same canonical MediaAsset identity through
`MediaAssetLifecycleService`; it must not offer `Обрати з Assets`, because rebinding or
merging one Asset identity into another is not replacement. Brand may still select an
existing Asset because `brands.logo_media_asset_id` is an association, not Asset
identity mutation. No new Asset metadata column is introduced by this UX alignment.


[Resolved 2026-10-11 — Owner visual rejection of deployed #292]
The separate oversized FilePond upload rectangle and a picker button below it
do **not** satisfy the approved media mock merely because both are descendants
of a dashed border. The single dashed zone must include a centered image-plus
icon, a bold drag/drop heading, a short subtitle, a **side-by-side upload/Assets
actions row**, and the format hint. FilePond remains the native uploader with
compact visual presentation. ModalTableSelect remains the native picker and uses
the shared Media library cards, but card columns must fit the **modal container**
(two across on desktop, one on narrow screens) without a horizontal scrollbar.
Real isolated Chromium screenshots of both surfaces are required for owner
visual signoff before merge; geometry/functional green alone is insufficient.
See `docs/reviews/BRAND_MEDIA_APPROVED_LAYOUT_CORRECTION_2026_10_11.md`.

[Resolved 2026-10-11 — Brand Media visual acceptance correction after PR #291]
The owner-provided approved composition is a **single dashed control region** within
`Медіа` with native upload/drop and `Обрати з медіатеки` *inside that same region*,
not a standalone button below an independent FilePond rectangle or an extra filename
summary next to the button. The picker itself must use the same existing Media
library **card grid** as `/admin/media-assets`, with image, filename, dimensions,
usage and source badges. It is selection-only (no `Завантажити` header action);
Brand authoring remains responsible for new upload. Share the card presentation
implementation, rather than rebuilding a look-alike. Product media remains a
separate capability. See `docs/reviews/BRAND_MEDIA_APPROVED_LAYOUT_CORRECTION_2026_10_11.md`.


[Resolved 2026-10-12 — Approved Media three-source visual contract]
The owner explicitly approved the exact screenshot `image(20261012-192742).png`
(2026-10-12 19:28 UTC). The full desktop Media section consists of one roomy
centered dashed drop area containing image-plus icon, bold heading, subtitle,
ONE horizontal row of three same-style functional icon controls (Upload,
Media library, URL), and a centered formats/limits hint. The text
`Єдина медіатека` in the mock was explanatory and MUST NOT be implemented.
Adaptive layouts preserve the design hierarchy and permit a vertical action
stack only when the *container* itself is narrow. Brand Create/Edit must span
the available Filament form grid (native `columnSpanFull()` on the parent
Section), not act like a mobile pane at 1440px. Browser success alone does not
establish a visual PASS; compare against the owner-approved image and examine
selected-file state. Every button must perform its advertised operation.
Exact acceptance contract: `docs/reviews/APPROVED_MEDIA_UI_VISUAL_CONTRACT_2026_10_12.md`.

[Resolved 2026-10-11 — Brand Media single surface / owner correction] Brand Create/Edit
must expose one titled `Медіа` block with the current logo, native local
FileUpload drop zone, and `Обрати з медіатеки` action that opens the existing
media-library picker **from that same block**, not as an unrelated field lower
on the card. The one-logo Brand association still uses `BrandManager`; `MediaAsset`
Original identity, SHA-256 and lifecycle are unchanged. `Медіа` means a card's
media section, `Медіатека` means the reusable image library. Merchant labels and
messages on these Brand/Media surfaces are localized in UK/RU/EN without renaming
technical APIs, models or `/admin/media-assets`. This is an explicit merchant UX
correction superseding the separate picker placement of PR #290; see
`docs/reviews/BRAND_MEDIA_UNIFIED_AUTHORING_2026_10_11.md`.

[Resolved 2026-10-10] Opening a full card from an Asset or Brand inspection drawer opens
the full card in a new browser tab and closes that drawer using Filament's native action
close behavior. The original list state remains in place. Successful mutations use the
standard transient success notification. Business conflicts that leave state unchanged
use a merchant-readable transient warning notification; field/file validation errors
remain inline. Notification placement is not globally changed for this resource-level
campaign.

[Resolved 2026-10-10 — production feedback amendment] The generic transient-warning rule
above remains the platform default, but Asset replacement conflicts are a local exception:
the merchant's attention is anchored to the replacement field, so a business conflict that
leaves the Asset unchanged is rendered as a native Filament warning Callout directly beside
the replacement control. Do not globally reposition the panel notification container and do
not add a blocking modal merely to surface this warning. File validation errors remain inline.
Successful saves continue to use the standard transient success notification. The Asset
EditRecord save enables a page-local database transaction so same-identity replacement and
`internal_note` persistence form one Save boundary; this must not enable transactions panel-wide.

[Resolved 2026-10-10 — production feedback amendment] MediaAsset may store nullable
`internal_note` merchant-team metadata, shown as `Коментар` in the editable Asset full card.
It is internal platform metadata only: it is not identity, deduplication input, provenance,
channel/export data or connector truth. Same-identity replacement preserves the field. Brand
full cards show canonical logo-Asset metadata consistently with the Asset card, including
storage source, technical state and added timestamp. Reusing one canonical Asset as the logo
of multiple Brands is intentional and must remain allowed; Brand points to MediaAsset identity
rather than owning a private copy.

For Filament resource lists, quick inspection must be an explicit modal action,
not inferred resource navigation. Use a dedicated non-routing action name such as
`inspect`, force modal behavior, bind the neutral row to that action, and keep
`recordUrl(null)`. The same explicit drawer action must back any visible
`Деталі` control so row click and Details cannot diverge into different
navigation behavior.

### Shared Media Preview Frame

Image-bearing admin surfaces use a stable preview frame instead of sizing only
the raw `<img>`.

The frame owns:

- a **1:1 square** default geometry for ordinary single-image previews;
- square geometry must remain responsive when a drawer/grid column is narrower:
  derive height from width via `aspect-ratio: 1 / 1`, not an independent fixed
  height that can leave a vertical rectangle after width is constrained;
- bounded size appropriate to the context;
- neutral background/border;
- centered content;
- `object-fit: contain`;
- identical geometry for placeholder and real media;
- no crop solely to make an image fill the frame.

Non-square frames require an explicit approved context such as a gallery hero,
lightbox or channel-specific composition preview. Brand logos do not get a special
rectangular exception merely because the source logo is wide; the wide logo is
contained inside the same square preview frame.

This applies to reusable Assets, Brand logos, Product/Variant media previews and
future media pickers when those surfaces are materially touched.

The frame is a presentation rule only. It must not resize, recompress or mutate
the canonical Original merely to fit UI geometry.

### Admin Product Drawer Content

Admin product drawer is for quick review and safe focused edits only.

It must not become a full product editor.

Admin product drawer should show quick operational data only:

- product image;
- name;
- SKU / article number;
- brand;
- selling price;
- availability;
- status;
- customer-facing link if present;
- manufacturer/source link if present and allowed;
- quick actions;
- link to full product page.

Sensitive fields such as cost price and profitability may appear only if the user role is allowed.

Full editing, long descriptions, technical characteristics, documents, channel readiness, history and complex field groups belong to the full product page.

The drawer should fit mostly within one compact screen before scrolling. If the user needs to manage many fields, use the full product page.

### B2B Product Drawer Content

B2B product drawer is for quick buying review and ordering.

It must not become a marketing product page or admin editor.

B2B product drawer should show quick buying data:

- product image;
- name;
- SKU / article number;
- brand;
- availability;
- primary price;
- comparison price if meaningful;
- quantity selector;
- action button;
- link to full product detail.

It must not expose admin-only data.

## Quantity Selector Pattern

B2B buyer table and product cards must include quantity selection directly in the ordering flow.

The buyer must be able to enter quantity without opening a product page.

The quantity selector is a separate action zone and must not trigger row navigation.

Recommended pattern:

- compact numeric input;
- optional `+` / `−` buttons where useful;
- empty field by default, not `0`;
- auto-select content on focus;
- numeric input only;
- server-side validation always required.

Keyboard behavior:

- `Enter` adds the current quantity to cart and moves focus to the next row quantity field where feasible;
- `Esc` clears the current quantity input;
- tab order must remain predictable.

Mobile behavior:

- frequent controls such as `+`, `−`, quantity input and primary action should target approximately 44×44 px/pt hit area where layout allows;
- controls must remain easy to tap with a thumb.

Business rules:

- `min_order_quantity` must be respected when approved in the domain model;
- `order_step` must be respected when approved in the domain model;
- manual input must be validated server-side;
- if exact stock is hidden by availability display policy, the input must not expose real stock through `max`, hidden attributes or client-side payloads;
- if the requested quantity requires confirmation, show business-language warning.

Good warning:

```text
Ця кількість потребує підтвердження менеджером.
```

Bad warning:

```text
You exceeded stock_display_threshold.
```

When quantity is changed to `0` in the cart drawer, remove the line and show a toast with Undo.

Do not show a modal confirmation for reversible cart quantity changes.

## B2B Action Buttons

B2B actions must describe what happens in business language.

Default action labels:

- in stock: `Додати`;
- expected / future arrival: `Замовити` with visible availability badge `Очікується`, or compact label `Замовити (очікується)` where space requires;
- unknown/request-only: `Додати в заявку`, only if the request/inquiry flow is implemented;
- unavailable without request flow: no primary action or muted `Наявність уточнюється` status.

Avoid using `Передзамовити` as the default MVP label unless usability testing or a specific market confirms that buyers understand it as ordering under future supply/backorder, not as consumer-style preorder for a new product.

Forbidden default labels:

- `Купити` in B2B table;
- `Бронювати` as default wording;
- labels exposing reservation/TTL/stock-locking internals.

`Додати в заявку` must not be shown if it leads nowhere.

If inquiry flow is not implemented, the UI must not pretend that it is.

## Cart Toolbar, Cart Drawer and Order Success Pattern

B2B table toolbar should support persistent cart summary.

Toolbar cart summary contains:

- cart icon;
- item count badge over the icon;
- current order total to the right of the icon.

In B2B, order total is often more important than item count.

Clicking the cart summary opens dropdown preview.

Dropdown preview should show:

- first few cart lines;
- product thumbnail;
- product name / SKU;
- quantity;
- line total;
- order total;
- `Переглянути кошик`;
- `Оформити`.

`Переглянути кошик` opens cart drawer without leaving the catalogue.

Cart drawer supports:

- viewing product thumbnails;
- changing quantity;
- removing items;
- viewing line totals;
- viewing order total;
- proceeding to checkout / order confirmation.

### Checkout / Order Confirmation Flow

For simple B2B orders, checkout / order confirmation happens inside the cart drawer so the buyer does not lose catalogue context.

The confirmation step should show the customer, order lines, quantities, line totals and order total.

A full checkout page is required only when the order flow collects additional information such as delivery address, payment terms, legal document data, complex order comments or multi-step approval.

If those extra fields are not approved in the domain model, the UI must not invent them inside the drawer.

Line-item customer comment is supported only after `OrderItem comment` is approved in the domain model.

After successful order submission:

- cart is cleared;
- success summary remains visible;
- order number is shown;
- order total is shown;
- view/download order document or PDF may be shown where available;
- `Продовжити закупівлю` returns to catalogue without losing search/filter context;
- `Перейти до замовлень` opens order history/details.

Future “repeat this order” behavior is a separate feature and must not be implied by the success state unless implemented.

## Admin Order Processing Pattern

Admin order handling must be simple, action-based and aligned with the approved order status model.

The order list is table-first by default.

Admin order drawer is for quick review and common actions without losing list context.

Order drawer should show:

- order number;
- customer;
- order date/time;
- current order status;
- payment status where approved;
- order total;
- key order lines summary;
- customer contact/action shortcut where available;
- approved next actions.

Common action buttons may include localized business labels such as:

- `Підтвердити`;
- `Прийняти в роботу`;
- `Скасувати`;
- `Позначити як оплачено`, only where manual payment-status change is approved.

Order status must not be edited through arbitrary technical dropdowns.

Available actions must come from the approved order status workflow / `WorkspaceOrderStatusMatrix` logic.

If an action is not available for the current order state, show it as disabled with a short tooltip or inline explanation. Do not silently hide primary actions when the user reasonably expects them.

Payment status and order status must not be confused. Payment-related actions update payment state only where the payment domain allows it.

Complex order editing, full line details, history, documents and integration errors belong to the full order page.

Mobile order processing must keep the next primary action reachable for a manager using a phone.

## Product Card / Card View Pattern

Card view is a secondary visual browsing mode.

It must not replace the table-first operational workspace.

A product card must help the user visually recognize the product, understand the relevant price, see availability and add the product to an order.

Product cards must not attempt to reproduce all table columns.

### Buyer Product Card

Required elements:

- product image;
- brand;
- product name;
- SKU / article number where useful;
- availability badge;
- primary price: `Ваша ціна` for identified buyers or `Ціна` for public buyers;
- one secondary comparison price: `Ціна` or `РРЦ`, only when meaningful and different;
- quantity selector;
- action button.

Allowed action labels:

- `Додати`;
- `Замовити` with availability badge `Очікується`;
- `Замовити (очікується)` for compact cards/buttons where the badge cannot be shown clearly;
- `Додати в заявку`, only when supported.

Not shown by default:

- GTIN / EAN;
- long technical attributes;
- external links;
- `Націнка` for anonymous/public buyers;
- internal system state.

### Admin Product Card

Required elements:

- product image;
- brand;
- product name;
- SKU / article number;
- primary operational price: `Ціна`;
- secondary operational price: `Вхідна ціна`, only for roles allowed to see cost;
- availability badge;
- status.

Admin product cards are for visual recognition and quick review.

Commercial analysis, profitability sorting, GTIN/EAN checks, URLs and full operational data belong to table view or product detail page.

### Responsive Card Behavior

Desktop card view may use a standard visual product card layout with image on top.

On mobile or narrow screens, cards may collapse into a compact horizontal layout with image on the left and product information on the right.

Switching between table and card view must preserve search, filters, sorting, quantities and cart state.

## Product Detail Page Pattern

Product detail page exists for deeper understanding.

It must not be required for routine B2B ordering.

A buyer must be able to order common items directly from table/card view.

Product detail page should use familiar ecommerce structure without becoming a retail marketing page.

### Buyer Product Detail Header

Recommended header:

- image/gallery;
- product name;
- SKU / GTIN where useful;
- availability;
- primary price;
- one comparison price if meaningful;
- quantity selector;
- action button.

### Product Detail Sections

Sections:

- `Опис`;
- `Технічні характеристики`;
- `Гарантія`;
- `Інструкція / Документи`;
- `Посилання`.

Show a section only if content exists.

On desktop, tabs or sections may be used if they remain clear.

On mobile, collapsible sections are preferred over dense horizontal tabs.

Technical characteristics must come from approved product fields / Attribute Dictionary, not from duplicated product-detail-only structures.

Documents and instructions must use approved media/document storage or approved external links.

## Pricing Display Rules

Pricing display must be role-aware and context-aware.

### Public / Anonymous Buyer

Default label:

```text
Ціна
```

Do not show `Ваша ціна` unless the buyer is identified or the session has approved customer/channel pricing context.

Do not show `Націнка` by default.

### Identified B2B Buyer

Primary label:

```text
Ваша ціна
```

Comparison price may be shown as:

- `Ціна`;
- `РРЦ`.

Show only meaningful differences.

Do not show duplicate prices.

### Buyer Metric

`Націнка` is default-visible for identified B2B buyers when there is a meaningful comparison price and the channel allows it.

It is hidden for anonymous/public buyers by default.

`Націнка` may support currency / percentage toggle.

It must not expose seller cost.

### Admin Metric

`Рентабельність` may be shown for authorized admin roles.

`Рентабельність` may support currency / percentage toggle.

Exact calculation belongs to approved Pricing / Commercial Metrics domain logic.

UI must not implement financial formulas independently.

### Missing Price Display

When a product has no applicable price, table cells should show a muted dash:

```text
—
```

In detail views or validation messages, use clear business wording:

```text
Ціна не вказана
```

Admin/operator screens may also show a compact `Без ціни` status where missing price blocks catalogue publication or ordering.

Buyer-facing screens must not allow normal ordering of a product without an applicable price unless an approved request/inquiry flow exists.

Do not show technical null/empty-state terms such as `price = null`, `missing resolver value` or `no price list item`.

## Availability Display Policy

Availability display must communicate business meaning without exposing internal availability architecture.

Forbidden customer-facing terms:

- `InventoryReservation`;
- `AvailabilityResolver`;
- `TTL`;
- `reserved row`;
- `stock_display_threshold`;
- `net stock formula`.

### Availability Labels

Customer-facing examples:

- `У наявності: >10 шт`;
- `У наявності: 6 шт`;
- `Очікується 07.06`;
- `Дата постачання уточнюється`;
- `Наявність уточнюється`;
- `Немає в наявності`;
- `Ця кількість потребує підтвердження менеджером`.

Near dates may use human-friendly labels:

- `Сьогодні`;
- `Завтра`;
- weekday name for near dates where useful;
- calendar date for farther dates.

If expected date is missing, do not show an empty field or technical error.

Use business wording such as:

```text
Дата постачання уточнюється
```

### Availability Colors

Availability status colors must be semantic and consistent:

- green / success: available now;
- amber / warning: low quantity or action may need confirmation;
- blue / info: expected / preorder / future arrival;
- gray / muted: unavailable or no active action;
- red / danger: actual error, failed action, destructive warning or critical blocking issue only.

Do not use red for ordinary out-of-stock states by default.

Color must never be the only signal.

Every colored availability state must also include text.

### Exact Stock Visibility

If exact stock is hidden by availability display policy, exact quantity must not be exposed through:

- labels;
- HTML attributes;
- input `max`;
- hidden fields;
- client-side payloads;
- API responses used by client-facing UI;
- validation messages.

If exact stock is hidden, server-side validation must still protect the order flow.

## Theme, Branding and Appearance Rules

Admin UI must support:

- Light;
- Dark;
- System.

System mode should be the default.

All design tokens must work in both light and dark mode.

### Workspace / B2B Channel Appearance

MVP workspace or B2B channel appearance settings may include:

- logo;
- company name;
- accent color;
- contact information;
- business hours;
- default storefront view;
- customer-facing column visibility;
- external product links on/off;
- availability display mode.

Forbidden in MVP:

- custom CSS;
- arbitrary font picker;
- theme marketplace;
- page builder;
- custom HTML blocks;
- drag-and-drop storefront layout builder.

### Accent Color Tokens

Do not apply raw user-selected hex color directly to text, buttons or focus states without contrast processing.

The accent color system should generate at least:

- `accent.raw` — original selected color, decorative use only;
- `accent.accessible` — adjusted color that passes required contrast for buttons/links;
- `accent.onAccent` — readable foreground color on accent background;
- `accent.softBackground` — low-opacity highlight/background token.

Primary actions, links and focus states must use accessible tokens.

## External Links and Share Pattern

Admin may support multiple product-related links:

- customer-facing product link;
- manufacturer/source link.

B2B buyer may see only customer-facing links enabled by the merchant/channel settings.

Client-facing external link label:

```text
Посилання
```

External link behavior:

- optional/toggleable column in B2B table;
- appears on product detail if enabled;
- opens in new tab;
- shows external-link icon where useful;
- does not trigger row navigation.

### Share Pattern

Mobile share should use native OS share sheet where available.

Desktop share should copy link to clipboard and show a toast.

Optional messenger shortcuts may exist for relevant markets:

- Telegram;
- Viber;
- WhatsApp.

Do not place technical URL protocols in this design-system document.

## Bulk Actions Pattern

Bulk actions are required for table-first workflows.

They appear only after selecting one or more rows.

Desktop behavior:

- selected-row BulkActionBar replaces the normal table toolbar at the top.

Mobile behavior:

- selected-row actions appear as a sticky bottom action bar.
- it must not overlap bottom navigation or B2B cart summary.

Bulk action bar must show the count of selected items.

Allowed examples:

- change status;
- assign category;
- show/hide in catalogue;
- export selected;
- update selected safe field;
- remove selected from catalogue.

Bulk actions must not expose technical operations.

### Select All Pattern

First selection selects visible rows on the current page.

If more records match the current filter, show a clear option:

```text
Вибрати всі 1 234 товари за поточним фільтром
```

Do not silently select all filtered items without explicit user confirmation.

## Source-of-Truth Field Rules

Some fields may be controlled by external systems such as 1C / BAS, ERP or supplier sync.

Read-only fields must explain where they are managed.

Good labels:

```text
Поле керується з 1С
Змінити в 1С
Дані оновлюються через інтеграцію
```

Bad labels:

```text
sync_locked
source_of_truth = external
disabled by connector
```

The UI must not allow ordinary editing of externally controlled fields unless the domain/connector rules explicitly allow it.

If an override is allowed, it must be clearly marked as an override and must not silently break sync behavior.

## Integration / Provider Identity Mark Standard

Compact operational headers may show the external provider identity (for example Magento,
Shopify, Google or Amazon), but branding must never dominate the work surface.

- Use the official provider mark when a stable official asset is available; do not fabricate
  letter tiles as a substitute once the real mark is known.
- In a compact operational header, the provider mark renders inside a **28 × 28 px** box and
  must remain visually smaller than the outer height of the standard small utility button
  (`size=sm`). The utility-button box, not its text glyph height, is the size reference.
- Always constrain raster/SVG assets explicitly by rendered width and height; never rely on the
  source image's intrinsic dimensions or on a newly introduced Tailwind utility being present in
  a previously compiled theme.
- Keep the provider name as adjacent text; the mark is an identity cue, not the page title.
- Larger brand artwork is reserved for onboarding/marketing/empty-state contexts that explicitly
  need it, not table-first operational workspaces.

## Connector Mapping UI Pattern

Connector mapping UI must be spreadsheet-like and understandable.

The user must not see internal terms such as:

- `FieldMapping`;
- `AttributeDefinition`;
- `EAV`;
- `target_attribute_definition_id`.

User-facing columns:

- `Колонка з файлу`;
- `Поле товару`;
- `Приклад`;
- `Статус`;
- `Дія`.

Example:

```text
"Артикул"   → Артикул   ANX-123   Знайдено
"Цена"      → Ціна      1299      Підтвердити
"Цвет"      → Колір     Чорний    Перевірити
```

Rules:

- auto-match first;
- user confirms uncertain matches;
- low-confidence mapping must not import silently;
- new product fields go through the approved Attribute Dictionary anti-duplication flow;
- advanced mapping stays secondary.

Detailed import/mapping flows should be described in a future dedicated import-flow document. This design-system document defines only the approved UI pattern and boundaries.

## Connector Integration UX (Resolved — 2026-08-10)

**Normative authority:** `docs/CONNECTOR_INTEGRATION_UX_CONTRACT.md` (approved 2026-08-10). This section summarizes presentation and interaction rules; the contract is the full reference.

### Four UX layers

| Layer | Audience | Merchant entry |
|---|---|---|
| **A — Щоденна робота** | Workspace merchant users when authorized by workspace permissions | Integration Overview: status, last sync, attention count, one primary action |
| **B — Налаштування даних** | Workspace merchant users when authorized by workspace permissions | Sync directions, schedule, mapping, per-domain control questions, available-fields reference |
| **C — Діагностика** | Platform support/operator only — separate identity from workspace merchant memberships | Discovery runs, snapshot identifiers, technical summaries, redacted diagnostics |
| **D — Каталог конекторів** | Platform operator / developer | `ConnectorDefinition`, schema sources, endpoints, auth profiles |

**Layer is a visibility ceiling, not an authorization grant.** Layers A/B are reachable only by workspace merchant users whose membership has the required workspace-scoped atomic permissions (see `03-DOMAIN_MODEL.md` → **Workspace access model and authorization (Resolved — Task 4C-1c-2a)**). Business-owned role/access profile names (Admin, Director, Merchandiser, …) do **not** authorize anything by themselves. **026B repository status (post-B-2):** connector authorization and safe presentation are capability/workspace-permission based via `ConnectorAuthorization` / `WorkspaceAuthorization` and `ConnectorAccountCapabilityPresentation` — not fixed `User.role` or job-title semantics. Repository B-2 authorization uses workspace/capability permission semantics; reference-environment production EXECUTE cutover completed on **2026-08-14** and is no longer pending. Transitional authorization outside the cut-over domains remains tracked separately under **GAP-027**.

**Layer C:** requires a distinct platform-support identity. If that model does not exist yet, Layer C is unavailable to **all** workspace merchant role/access profiles — it does not fall back to workspace Admin or any other business-owned role name. Layer C never lifts secret-redaction, credential-encryption, or workspace-isolation rules.

### Merchant entry: `Інтеграції`

`Інтеграції` is the workspace/merchant surface for connecting and managing external systems. It answers conceptually: *is this external system connected?* It is not the merchant surface for catalog work and must not become the technical sync builder.

Sync configuration, mapping, preview, results, and remediation belong to merchant sync/data-management surfaces, even while navigation/IA remains transitional. Normative sync domain model: `docs/03-DOMAIN_MODEL.md` → Sync Domain Rebaseline. Normative connector UX detail: `docs/CONNECTOR_INTEGRATION_UX_CONTRACT.md`.

`Інтеграції` replaces `Платформи та джерела` as the merchant connector entry point. A workspace may have **0, 1, or N** `ConnectorAccount` rows per platform (unique on `(workspace_id, connector_definition_id, active_name_uniqueness_key)` — see `03-DOMAIN_MODEL.md`). Platform identity is not equivalent to one connection.

**Navigation (interim):** `Інтеграції` is a standalone top-level merchant navigation item (ungrouped). Filament renders ungrouped items before navigation groups; this top-of-sidebar placement is an intentional interim use of standard Filament navigation behavior, not the final navigation IA. `Каталог і синхронізація` must not currently be represented as an established navigation group merely because it appears in the future roadmap.

The landing page shows **one card per eligible platform** (never one card per account): platform display name, connection status, one honest status line, and one action — never `ConnectorDefinition` internals (`code`, `source_kind`, `endpoint_path`, `verification_status`, …). Adaptive destinations: 0 accounts → `Підключити` into setup; 1 account → `Відкрити` straight into that account's Overview; N > 1 → that platform's own connection list. Full page rules: `docs/CONNECTOR_INTEGRATSII_PAGE_UX_CONTRACT.md`.

### Merchant sync journey (normative — Sync UX / Domain Rebaseline)

Preserve this coherent end-to-end merchant journey. Merchant UX must remain
radically simpler than internal connector/runtime architecture:

```text
connection
  → choose data/domain + enabled semantic operations
  → selection
  → mapping
  → preview
  → first manual live run
  → optional schedule
  → results / current problems
```

Rules:

- Connection verification belongs to connection onboarding (`Інтеграції`).
- Data/domain + enabled semantic operations (import and/or export) are merchant
  sync-configuration concerns. Two operation checkboxes must **not** be
  translated into two hidden SyncConfiguration records.
- `external_context` (e.g. Magento website/store view) is a recognized domain
  concept; whether MVP exposes one implicit/default context or merchant-
  configurable contexts is an open Product Owner choice — do not decide it in
  UI docs prematurely.
- Mapping is **concept-first**: merchant chooses which internal product/domain
  concepts matter; platform prefills high-confidence mappings from
  platform-global canonical knowledge where available; validates against live
  account discovery; may suggest additional discovered matches; merchant
  resolves only mappings that matter and remain uncertain/unresolved. Do not
  design mapping around “map every discovered external field.”
- Canonical registry is sparse platform knowledge; live discovery is account
  reality. Neither should be exposed to a non-technical merchant as raw
  connector schema internals.
- Preview language must remain distinct from completed synchronization.
  Preview never implies an external write occurred. Whether preview runs appear
  in merchant history is a Product Owner choice.
- First consequential sync is a manual live run after a successful preview;
  scheduling defaults off until the merchant enables it after that first
  successful manual live path.
- Results/problems use merchant-friendly business language. Transport
  operations, HTTP attempts, connector-native responses, discovery internals,
  and technical batches belong to support/operator diagnostics (Layer C), not
  the merchant's primary sync history model.
- No raw technical connector vocabulary in daily merchant surfaces
  (contract §13).

### Capability-driven surfaces

Surfaces whose availability genuinely depends on connector/runtime support gate on `ConnectorCapability::supports()` for the connected profile (`ConnectionCheck`, `SchemaDiscovery`, `AccountSetup` today). No parallel UI-only connector-capability flags. Merchant connectability on `Інтеграції` requires an enabled profile advertising `AccountSetup` for that definition code — `ConnectorDefinitionStatus::Active` alone is not enough.

`ConnectorCapability` expresses real connector-specific/runtime support boundaries. Platform-owned sync UX/orchestration concerns — including sync execution workflow, Preview, scheduling, mapping UI, issue aggregation, bulk resolution, and sync-run history — do **not** become connector capabilities merely because they are optional or not yet implemented. Those concerns follow the Sync Domain / platform contracts (`03-DOMAIN_MODEL.md`) and their own implementation passes. A new `ConnectorCapability` case is required only when availability or semantics genuinely vary by connector/runtime support.

`ConnectorDefinition.direction` is coarse platform metadata only — not runtime sync capability truth.

### Connection / setup journey (when implemented)

Connection onboarding remains human-friendly: ask only human-facing connection inputs, then verify the connection. Sync configuration steps (data/domain + enabled semantic operations, selection, mapping, preview) belong to merchant sync/data-management surfaces and must not collapse into credential setup. Scheduling defaults off until the merchant enables it and a previewed first manual live run has succeeded.

### Layer A — Integration Overview

Answers: *is everything okay right now?* Shows last sync, next scheduled run (when scheduling exists), sync summary counts, categorized issue summary, and **Синхронізувати зараз**. Consequential sync failures (price/stock misrepresentation risk) stay visible on this screen — progressive disclosure must not hide them. Overview may surface sync health, but must not become the technical sync builder.

### Layer B — synchronization setup, mapping, issues, history

- **Synchronization setup:** data/domain + independently enabled semantic operations, selection, schedule, and (only if bidirectional ships) per-domain control questions in plain language (e.g. "Де ви хочете керувати цінами?") — no global silent ownership default; no merchant-facing "ownership" / "source of truth" wording. Ownership default remains an open Product Owner question.
- **Product Workbench / channel workspace (Resolved 2026-09-21; visual amendment 2026-09-22):** one Master Products catalogue remains editable truth, while a connected channel exposes distinct row universes. For Magento, `Огляд` opens on the current successful Remote Catalogue snapshot and `Публікація` shows local selected/linked Master Products. Correspondence stays visible through `Зв'язок`, filters/system views and governed row actions inside `Огляд`, not a permanent third top-level tab in first scope. Remote rows remain read-only provider observation and never become Master Products merely by appearing in `Огляд`. Publication rows keep correspondence, data state, readiness, problems, provider state and run result semantically separate. Projection V2 supplies the useful remote columns before implementation freezes their display. Normative detail: `PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md` + `reviews/PRODUCT_WORKBENCH_STRUCTURAL_CONTRACT_2026_09_21.md` + `reviews/PRODUCT_WORKBENCH_VISUAL_UX_CONTRACT_2026_09_22.md`.
- **Mapping:** concept-first matrix with internal catalog/domain concepts as the primary rows; platform suggestions + discovery validation; not “map every external field.” Shipped on `ManageSyncFieldMappings` (Task 4C-1c-2b, PR #139). Select-field **Option Mapping** remediation shipped on nested `ManageSyncFieldOptionMappings` (Stage 2B) — uses existing `view_sync_mappings` / `manage_sync_mappings` permissions only; read from persisted connector snapshot metadata (zero HTTP on read); confirm/replace validate externally outside locked DB transaction; Preview findings remain historical after remediation; stale/orphan option-mapping cleanup is narrow and does **not** fix Product/Variant select value integrity.
- **Available fields / Field Browser:** architecture retained (`ViewConnectorSchemaSnapshot`, `ConnectorSchemaFieldPresenter`); reachable only as a supporting action from mapping (e.g. `Переглянути всі доступні поля Magento`), never a top-level nav destination. PR #139 introduced compliant Layer-B title/copy on the Mapping supporting path; legacy/diagnostic reachability outside that path may still use snapshot-oriented copy (`connectors.ui.snapshot.*`).
- **Issues:** summary on Overview; full filterable list with bulk actions when a category exceeds the implementation threshold. Historical run outcomes and current unresolved problems are distinct concepts (see Sync Domain Rebaseline).
- **History:** sync-run history in business language — distinct from Layer C discovery diagnostics. Preview runs must not automatically appear as completed synchronizations.

### Merchant error vocabulary (Layer A/B)

Every surfaced error maps to exactly one category before reaching merchants: **Потрібно виправити товар**, **Потрібно зіставити значення**, **Потрібно перевірити підключення**, **Тимчасова проблема**. Raw backend codes, HTTP status codes, and technical identifiers never render in Layer A/B.

### Forbidden merchant-facing vocabulary (Layer A/B)

Never render in merchant UI text: `schema source` / `джерело схеми`, `snapshot` / `знімок`, `canonical hash`, `discovery run`, raw `acquisition_mode` / `schema_scope` labels, `endpoint path`, `auth profile`, raw error-code strings. Internal code and Layer C/D surfaces may keep domain terms.

### Merchant copy rules

States follow: **what happened → how many affected → what to do next.** Nullable booleans render three states (`так` / `ні` / `невідомо`). All merchant copy through `lang/{en,uk,ru}.json`.

### Connector UI acceptance criteria (presentation)

Before merge, connector UI must satisfy contract §15: connector-capability gating tests where availability is genuinely connector-dependent; separate vocabulary (§13) and layer-specific sensitive-data (§12) canary tests; layer-boundary authorization tests; categorized errors; bulk actions or documented exception; no silent consequential defaults; non-skippable first dry-run; tri-state nullable fields. Platform-owned optional sync sections are not forced through `ConnectorCapability` solely because they are optional.

### Existing-vs-future UX boundary

Normative sync domain shape and merchant journey are settled (Sync Domain Rebaseline in `03-DOMAIN_MODEL.md`). Stage 1 Preview Engine is **shipped** — persisted zero-mutation Preview computation/runtime (`run_sync_preview`, admission, persisted Preview runs). Do not treat Preview computation/runtime as future work. Stage 2-0 merchant Preview authorization/remediation contract is **Done (docs contract)**. **Stage 2A is Done** — Stage 2A-1 (setup authority) and Stage 2A-2 (merchant Preview work surface, remediation presentation, Needs-attention worklist, canonical ProductVariant SKU identity, no bulk remediation). **Stage 2B is Done** — Option Mapping remediation UI on `ManageSyncFieldOptionMappings` (existing `view_sync_mappings` / `manage_sync_mappings` permissions only; snapshot-metadata read with zero HTTP; connector validation outside locked DB transaction on confirm/replace; historical Preview findings after remediation; narrow stale/orphan cleanup only). **Stage 3-0** Live Safety, Identity & First-Live contract is **Done (docs contract)** — no Live runtime yet. The connector UX contract still defines required behavior **when implemented** for: consequential Live sync execution (Stage 3A–3E), scheduling, ownership persistence (if bidirectional ships), issue aggregation, bulk resolution, and sync-run history. Remaining work is implementation/UI migration, not another open architecture research pass, unless current repository truth contradicts an approved invariant.

### Merchant Preview interaction rules (Resolved — Stage 2-0)

Normative detail: `docs/03-DOMAIN_MODEL.md` → Merchant Preview Authorization &
Remediation Contract; `docs/CONNECTOR_INTEGRATION_UX_CONTRACT.md` §16.

Summary rules for Stage 2A UI — prevent divergence from the contract:

- **Needs attention first** — surface blocked/attention Product outcomes before decorative sync summary.
- **Aggregate configuration root causes** — identical setup/mapping causes are one merchant task with an affected Product count and optional drill-down; preserve per-item historical evidence underneath. Never repeat the same Mapping action once per Product when one configuration change resolves the cause for all affected Products.
- **Causal destination** — route each issue to its real owner (Mapping, Option Mapping, Product, Variant, Pricing, connector Setup); never use a Product editor as a generic escape hatch for Pricing or identity.
- **Exact field context** where evidence permits — use Product Field taxonomy (*Варіант → Характеристики → Колір*), not Preview-specific field labels.
- **Honest action state** — `NO_EDIT_SURFACE` remains the explicit actionability state when no safe edit surface exists; show *[Виправити]* only when an authorized editor exists, and otherwise use honest non-actionable copy rather than a fake Fix.
- **Explicit rerun** — when configuration drift makes a historical finding's fix unsafe: *Налаштування змінилися після цієї перевірки. Запустіть перевірку ще раз.*
- **No technical connector vocabulary** — never expose `attribute_set_id`, snapshot/discovery internals, or raw finding codes in Layer A/B.
- **Setup-required vs product-blocked** — pre-admission setup: *Потрібно завершити налаштування перед перевіркою*; without setup permission: *У вас немає доступу до цієї настройки* — not *Товар заблокований*.
- **Three outcome buckets** — ready / warning / blocked. Zero warnings may be correct today; do not design UI assuming warnings are always present.

### Merchant First-Live interaction rules (Resolved — Stage 3-0)

Normative detail: `docs/03-DOMAIN_MODEL.md` → **Live Safety, Identity & First-Live
Contract (Resolved — Stage 3-0)**; `docs/CONNECTOR_INTEGRATION_UX_CONTRACT.md` §17.

**Current status [Resolved — 2026-09-19]:** the bounded Stage 3E real-target
certification and truthful support flip are complete for standard moduleless
Magento V1. Products / Export / Live is **true**; Products / Import / Live remains
**false**; Product CREATE remains unsupported. Historical Stage 3D-2 shipped the
merchant Live UI/read model while support was false and kept consequential action
non-actionable until that completed Stage 3E flip.

Summary rules for first-Live UI on `ManageAdobeProductsExportPreview`:

- **Smallest surface** — first Live admission lives on the existing Adobe Products
  Export Preview page; do not turn `Інтеграції` into an execution console.
- **All gates required** — merchant consequential Live admission/exposure requires
  fresh `run_sync_live` **and** relevant Completed current-revision Preview **and**
  current configuration/account readiness **and**
  `ConnectorSyncOperationSupport(Products, Export, Live) === true`. Permission and
  Preview prerequisite alone are insufficient.
- **Authority ≠ availability** — `run_sync_live` is authority, not connector Live
  support. Preview is trust/readiness prerequisite, not executable Live support.
- **Historical Stage 3D boundary** — Stage 3D was allowed to implement the Live
  UI/read model while support was **false**, but consequential action remained
  non-actionable; current exposure still never bypasses
  `ConnectorSyncOperationSupport`.
- **Separate authority** — `run_sync_preview` never implies `run_sync_live`.
- **Magento V1 is link/update-only** — consequential V1 Live mutates only already-existing, trusted-linked Magento Products; never imply that a missing remote Product will be created. Future CREATE is a separate capability/version decision.
- **Target context** — before confirmation, show the merchant-facing Magento account plus configured store/store-view context in approved vocabulary; an account-scoped link must never look global.
- **Honest confirmation** — merchant copy must state this is a real external **update** of linked Products and Product data/identity will be re-checked immediately before write. Preview summary is guidance, not a frozen Live payload.
- **Scope counts** — confirmation shows currently eligible linked updates plus blocked/identity-review counts; do not invent CREATE intent/counts for V1.
- **Blocked Products** — explain that Products still not ready during the fresh Live check will not be changed externally. If the remote Product does not exist, explain that V1 cannot create it.
- **Running state** — honest queued/running; optional processed Product count from
  persisted outcomes; no fake percentage progress bar.
- **Completed vocabulary** — *Синхронізовано* / *Не передано* / *Частково
  синхронізовано* / *Не вдалося підтвердити*; `AMBIGUOUS` warns not to repeat
  transfer until verified.
- **No connector internals** — never expose `ExternalRecordLink`, idempotency,
  reconciliation, transport attempts, HTTP codes, Adobe entity IDs, or raw payloads
  in Layer A/B.
- **No selective retry** — no "retry failed only" action in Stage 3 V1.

### Per-item Live linking (Resolved — Stage 3E docs contract)

Normative detail: `docs/03-DOMAIN_MODEL.md` → **Stage 3E Stop-and-Amend — Magento
ownership and entity-bound Safe Sync runtime contract**; `docs/CONNECTOR_INTEGRATION_UX_CONTRACT.md`
§18.

Linking is **per-item Live readiness/remediation** on the existing Adobe Products
Export Preview / Live work surface — **not** `SyncLiveMerchantSetupBarrier`, not a
Preview finding, and not a Preview HTTP lookup. Preview readiness does **not**
imply Live applicability.

The merchant default experience is one **ordered attention journey**, not a Preview
table followed by a second equally prominent Entity Trust task table. Presentation
may compose Setup / Product data / Variant / Identity / Runtime rows into one ordered
worklist, but source enums, persistence, authorization, and remediation stay in their
own domains.

Progressive-disclosure rules:

- **historical pre-truth-flip rule:** while Adobe Products/Export/Live support was
  **false**, Entity Trust preparation did not appear as required next work competing
  with Preview blockers on the default merchant surface; internal/certification
  access could remain;
- with current truthful Export Live support, surface only actionable identity
  exceptions by default (`initial_link_required`, `reconfirmation_required`,
  `relink_review_required`); hide `already_confirmed` / `no_action` from the primary
  task list;
- configuration/data remediation comes first in the causal journey; identity review
  cannot make a Preview-blocked Product ready;
- if no safe existing Magento Product can be confirmed, tell the merchant that V1
  updates existing linked Products only and cannot create the missing Product.

Magento V1 page composition should therefore read as one causal flow: Preview totals
→ aggregated setup blockers → item-specific Product/Variant/Pricing problems →
actionable identity exceptions (only when Live support is truthful/relevant) → Live
update action/result. Do not render the historical Preview table and Entity Trust
table as two equally prominent merchant task queues. V1 action headings use update
semantics (*Оновлення товарів у Magento*), not generic transfer wording that implies
CREATE support.

Summary rules for unlinked or trust-insufficient Products in the Live surface:

- **Existing Live outcome** — use `SyncLiveOutcome::NotApplied` with a
  distinguishable merchant-safe linking reason; do **not** add a fifth Live outcome
  or a run-level setup-barrier case for linking.
- **Worklist placement** — after truthful Live enablement, actionable unlinked/trust-insufficient Products appear in the ordered merchant attention worklist with contextual link/reconfirmation action when the actor is authorized; already-confirmed/no-action Products stay out of the primary task list.
- **No Preview mutation** — Preview remains safe/read-only; do not route linking
  through Preview remediation or existence lookup.
- **Configurable parent hint is its own reason** — if initial-link/relink needs an existing parent SKU hint and the merchant has not supplied it, show a dedicated identity-input message/action. Never present that state as generic account/configuration staleness.
- **Informed confirmation** — before link confirmation the merchant sees a concise
  controlled-field comparison (platform value vs current Magento value) for fields
  the connector will own/update; action label concept: *Пов’язати з цим товаром
  Magento* with clear explanation that subsequent synchronization may update those
  fields. A bare checkbox alone is insufficient.
- **Dual authority** — link confirmation requires fresh `manage_sync_configurations`
  **and** fresh `run_sync_live` for the current Workspace; revocation of either
  before confirmation must fail closed. Do **not** create a new permission in
  Stage 3E.
- **Forbidden merchant exposure** — never show `ExternalRecordLink`, Magento
  `entity_id`, discriminator, ownership policy, reconciliation, or HTTP evidence in
  Layer A/B.
- **Link-first ≠ Live-ready** — merchant-confirmed link establishes ENTITY TRUST
  but does **not** by itself authorize consequential Live. The 2026-09-19 support
  flip followed real-target certification of the actual standard shipping WRITE
  implementation. For the standard moduleless path, fresh trusted `entity_id`
  equality is required before the SKU-addressed PUT and again during post-write
  reconciliation; a mismatch is ambiguous, never successful. The bounded residual
  race is documented in `03-DOMAIN_MODEL.md` → **Standard moduleless post-trust
  identity verification [Resolved — 2026-09-20]**. First-party entity-bound Safe
  Sync remains optional Enhanced Safety, not a mandatory product prerequisite.
- **Account readiness** — `ConnectorSyncOperationSupport` (static capability) and
  `ConnectorLiveRuntimeReadiness` (fresh account prerequisite) are separate; cached
  handshake is presentation-only; do not persist handshake evidence on
  `SyncRunItem`.

### Known implementation mismatch (not architectural regression)

Current shipped UI has **not** been fully migrated to this contract:

- `Платформи та джерела` and `Модель даних і коннектори` admin surfaces still exist for platform-operator work (Layer D) and pre-contract merchant paths.
- Layer B mapping UI and Mapping → Available Fields supporting reference are shipped (Task 4C-1c-2b, PR #139) with workspace-scoped Mapping authorization and Layer-B merchant copy on that supporting path.
- GAP-025A cutover: merchant `ConnectorAccount` Overview uses **Доступні поля** Layer A/B vocabulary; relation managers removed from merchant Overview; Available Fields route requires Mapping permission; only Mapping → Available Fields remains as merchant entry.
- ConnectionChecks / DiscoveryRuns relation managers and backend runtime remain for future Layer C — not shown on merchant Overview by design (conservative projection until platform-support identity exists).
- The `Інтеграції` landing surface exists as the merchant entry (`/admin/integrations`) per `docs/CONNECTOR_INTEGRATSII_PAGE_UX_CONTRACT.md`. Remaining GAP-025 work covers Layer C gating when platform-support identity exists.

Tracked as **known UX migration work** in `docs/IMPLEMENTATION_GAPS.md` (GAP-025). GAP-025A closed the merchant Connector Account Overview / Available Fields cutover for ordinary workspace merchants. Remaining GAP-025 work is Layer C gating when platform-support identity exists.

### Workspace access / Roles UI sequencing (Resolved — GAP-026-0, 2026-08-13)

**026A (foundation):** no merchant-facing Access/Roles screen is required. Foundation
tables, backfill, and authorization services are not yet authoritative merchant-
operable state.

**026B (cutover):** introduces the merchant-facing Access surface when role/membership
changes begin affecting production authorization.

Merchant terminology (Ukrainian examples):

- `Доступ`
- `Користувачі`
- `Ролі` / `Профілі доступу`

Never expose Spatie, pivot tables, team resolver, or RBAC internals to merchants.

**026B Access / Roles scope (Resolved — GAP-026B-0, 2026-08-13)**

Normative detail: `docs/03-DOMAIN_MODEL.md` → **Workspace RBAC authority cutover
(Resolved — GAP-026B-0, 2026-08-13)**.

**Supported in 026B (existing `WorkspaceUser` memberships only)**

Users:

- list existing members;
- show active/inactive membership state;
- show assigned roles/profiles;
- assign/remove role assignments;
- deactivate/reactivate membership.

Roles:

- list roles;
- create merchant custom role;
- rename role;
- edit the canonical seven-permission bundle;
- show assignment count;
- delete unused role when integrity rules pass.

All Access/Roles mutations require `manage_workspace_access` and route through
`WorkspaceAccessMutationCoordinator`. Read access to the Access management surface in
the first 026B slice also requires `manage_workspace_access` — no separate
`view_workspace_access` permission.

**Explicitly not in 026B**

- invite / add user;
- attach existing `User` to workspace;
- create new `WorkspaceUser` membership;
- membership hard-delete;
- multi-workspace onboarding;
- direct per-user permission overrides, deny, or mute.

The Access screen must **not** expose a functional Add/Invite user action. Near that
expected affordance, show concise informational copy equivalent to:

> Adding new users will be available in the next access-management stage. For now,
> access can be managed for existing company users.

Do not expose GAP numbers in merchant copy. New membership onboarding is owned by
**GAP-027**.

Detailed layout/workflows beyond this scope ship with GAP-026B implementation.

### Shipped Task 4B implementation (pre-contract — historical reference)

The following describes what was built before this contract; it is **not** the target merchant UX. Retained for implementation history and Layer C/D operator context.

**Operational Connection Pattern (Task 4B-0 through 4B-2b):**

Overview/list reads **current projection** on the account row. History is a
separate tab/section with search/filter when volume warrants it.

1. Connection list — platform, account name, status, last check/discovery, attention, primary action.
2. Connection settings — credentials, **Перевірити з'єднання**, **Зберегти**; 401 → replace credentials; 403 → update scopes.
3. Connection check result — cause-specific copy, one next step; **401** → replace credentials; **403** → update scopes.
4. Discovery overview — run status, field count, snapshot link (Layer C vocabulary; merchant migration required).
5. Discovery field list — Data List Search & Filter Pattern.
6. Activity history — connection checks and discovery runs.

Explicit states: `Не перевірено`, `Підключено`, `Потребує уваги`, `Тимчасово недоступно`, `Вимкнено`.

**Connector runtime state presentation (Resolved):** five-state account projection; active checks show `Очікує перевірки` / `Перевірка виконується` separately; no queue/job terminology in merchant text.

Fixture-backed prototype: `docs/prototypes/task-4b0-connector-account/`.

## Data Model & Connectors (admin section, Task 4A scope — Layer D)

Three screens under **"Модель даних і коннектори"** (platform operator / Layer D — **not** the merchant `Інтеграції` entry):

1. **Матриця полів** — read-only. Rows: canonical fields. Columns: up to 6
   channel/version comparison columns at a time, each identified by
   `(channel, channel_schema_version)`, not
   by channel alone (see the Registry-channels-vs-ConnectorDefinitions
   distinction in 03-DOMAIN_MODEL.md — columns are derived from Registry
   channel values actually present in `mappings.csv`/
   `channel_decisions.csv`, enriched by ConnectorDefinition metadata only
   when codes match). If a channel has exactly one schema version present
   in the Registry, it is auto-selected; if more than one exists, the
   administrator must choose explicitly — never resolved by lexicographic
   "latest" sorting.

   Cell logic, evaluated per selected `(channel, channel_schema_version)`:
   - no mapping and no channel_decision row for this field → **Not assessed**
   - only mapping row(s) exist → the actual Registry `mapping_type` value
     (`direct` / `renamed` / `transformed` / `connector_only` — shown
     verbatim, never invented UI labels)
   - only channel_decision row(s) exist → `deferred` / `account_specific` /
     `unsupported` / `not_applicable`, shown verbatim
   - mapping and channel_decision both exist, but in different,
     non-overlapping applicability contexts → **Mixed** (this is a valid,
     non-conflicting state; the validator only hard-fails on *overlapping*
     contexts, per the Registry contract in section 2)
   - a single applicability context has both a mapping and a decision row
     → this cannot occur if the Registry validator is passing; if it is
     ever observed in the UI, that is a data-integrity alarm, not a
     rendering choice

   Multiple applicability contexts within one cell are shown as badges or
   a summary count, never silently collapsed into one label. Click opens a
   drawer listing every context separately, with its own
   mapping/applicability/transformation/sources/DEC/GAP detail. No
   Approve/Reject actions here.

2. **Платформи та джерела** — Layer D only. CRUD for `connector_definitions` +
   `connector_schema_sources` for platform operators. Workspace merchant roles
   must not use this as their connector entry — merchants use `Інтеграції`
   (contract §3). An operator can add a platform (as `draft`, promoted to
   `active` when ready), add multiple sources per platform (each with its own
   `schema_scope`, `source_kind`, `acquisition_mode`), edit URLs/versions, and
   mark verification status. No "Run discovery" action here — that is Task 4B.

3. **Governance** — read-only. DEC/GAP required document-type filter using
   the shared Data List toolbar; list and detail via
   `CanonicalGovernanceReader` (strict heading contract), and evidence
   sources from `canonical_product_field_sources.csv`.

Editing/decision workflows belong to Task 4C's merchant sync mapping surface
(concept-first FieldMapping confirmation), not to the Field Matrix.
`Інтеграції` remains connection management and must not become the technical
sync builder; exact sync navigation/IA may remain transitional.

## Empty States and Onboarding Rules

Empty states must help the user take the next action.

They must not become educational pages.

Good empty state:

```text
Товарів ще немає
[Імпортувати з Excel]
[Додати товар вручну]
```

Rules:

- one primary action;
- one secondary action where useful;
- short explanation;
- no large video embed in primary workflow;
- no long documentation blocks;
- no forced onboarding wizard.

Guided setup may exist if it is:

- short;
- skippable;
- resumable;
- action-based;
- focused on reaching first value.

## Toast and Notification Rules

Toast notifications are for short, non-blocking feedback.

Use toast for:

- saved;
- copied;
- added to cart;
- removed from cart with Undo;
- order submitted;
- reversible action confirmation.

Desktop position:

- top-right.

Mobile position:

- bottom-center, but not covering primary action buttons.

Duration:

- info/success: 3–4 seconds;
- Undo/action toast: 5–6 seconds or until dismissed if feasible;
- error: long enough to read and act, with a clear recovery path.

Do not use modal confirmations for reversible actions.

Use confirmation dialogs only for:

- destructive actions;
- legally significant actions;
- irreversible operations;
- actions affecting many records.

Error toast must say what failed and what the user can do next.

Bad:

```text
Error 500
```

Good:

```text
Не вдалося зберегти зміни. Перевірте підключення та спробуйте ще раз.
```

## Form Validation Rules

Validation must prevent mistakes without punishing the user while typing.

Rules:

- show formatting hints before or during input only when helpful;
- show field-level error on blur after the user has interacted with the field;
- run full validation on submit;
- avoid aggressive real-time errors while the user is still typing;
- errors must say what to fix.

Examples:

- price: numeric input, decimal separator handling, currency formatting after blur;
- phone: locale-aware mask or formatting, not hardcoded globally;
- date: localized display format, stable internal value;
- URL: validate structure on blur;
- required field: validate on submit and after first field interaction.

Validation must be localized.

Validation must not expose technical database or domain terms.

## Loading and Refresh States

Tables with large datasets must use stable loading states.

Rules:

- use skeleton rows or stable placeholders;
- avoid full-page flashing when filtering/searching;
- preserve previous results while refreshing where possible;
- show clear loading state for slow filters/imports;
- avoid layout jumps;
- keep toolbar usable where safe.

For product/order tables with hundreds or thousands of records, pagination or stable virtualized table behavior must be preferred over uncontrolled infinite scroll.

## Mobile Rules

Mobile UI must be usable, not merely responsive.

Breakpoint guidance:

- at approximately `<= 768px`, product tables may collapse into compact row cards;
- prefer framework-native breakpoints aligned to this range; do not mix unrelated breakpoints across components;
- exact implementation may follow the chosen UI framework, but behavior must remain consistent across product/order/customer tables.

Mobile compact row card should show:

- image;
- product name;
- SKU / article number;
- primary price;
- availability;
- quantity;
- primary action.

If B2B buyer mobile UI has multiple primary areas, it should use thumb-friendly bottom navigation for core buyer actions.

Typical B2B buyer bottom navigation items:

- `Товари`;
- `Кошик` or cart summary access;
- `Замовлення`;
- `B2B Каталог` / account context where relevant.

If a sticky cart summary and bottom navigation both exist, the cart summary must sit above the bottom navigation and must not overlap it.

Admin mobile UI may use collapsed sidebar or bottom navigation depending on complexity, but core actions must remain reachable without hunting.

Do not optimize complex import mapping, advanced pricing configuration or analytics as primary mobile workflows in MVP.

They may be accessible, but the main mobile value is:

- viewing orders;
- adding products to order;
- changing simple quantity/status where allowed;
- checking product price/availability;
- contacting customer;
- continuing B2B purchase.

## Accessibility and Cognitive Simplicity Rules

The interface must support users under pressure.

Rules:

- prefer clear words over clever wording;
- prefer recognition over recall;
- keep primary actions visible;
- avoid hidden primary actions in nested menus;
- avoid excessive warnings;
- do not rely only on color;
- keep focus states visible;
- support keyboard operation for tables and forms where practical;
- use sufficient contrast for text and controls.

High-frequency touch targets should be comfortably tappable, especially on mobile.

## Error, Help and Microcopy Rules

The UI must speak business language.

Bad:

```text
AvailabilityResolver exception
```

Good:

```text
Цю кількість потрібно підтвердити менеджером.
```

Bad:

```text
Tenant isolation violation
```

Good:

```text
Дію не виконано. Дані належать іншій компанії або сесії.
```

Bad:

```text
Foreign key constraint failed
```

Good:

```text
Це поле не можна видалити, бо воно використовується в товарах.
```

Help must be:

- short;
- contextual;
- dismissible;
- not required to complete routine tasks.

### Progressive technical detail (shared pattern)

When a feature has technical detail that may be useful for a developer or support person, the UI follows one shared progressive-disclosure pattern:

- **Human-facing surface first:** headline → plain explanation → next action.
- **Technical details collapsed by default:** expandable/collapsible disclosure; never required to understand the human-facing state.
- **Copyable handoff packet when intended to be shared:** when the technical block is explicitly meant to be sent to a developer/support person, provide a single Copy action for a canonical shareable packet. The UI may later add a secondary Send action when an approved delivery channel exists.
- The copy action copies **only the caller-prepared safe text**. The UI primitive does not query domains or assemble sensitive data.

## Forbidden UI Patterns

The following patterns are forbidden unless explicitly approved by future design/architecture review:

- website builder behavior in B2B catalogue;
- theme marketplace;
- custom CSS per workspace in MVP;
- arbitrary font picker in MVP;
- technical terms in ordinary UI;
- customer-facing cost price or seller profitability;
- reservation / TTL / resolver terminology in merchant or buyer UI;
- modal-on-modal stacking;
- hidden primary actions;
- split buttons for primary B2B actions;
- infinite scroll without pagination or stable position recovery for product/order tables;
- hamburger menu as the only primary navigation for B2B buyer mobile UI;
- AI-generated suggestion UI in primary product/category flows in MVP, including sparkle/wand/magic indicators;
- permanent visual alarm noise;
- red warnings for ordinary non-critical states;
- AI-invented components when approved components exist;
- duplicate B2B product model for UI convenience;
- raw accent color directly applied to text/buttons without contrast validation.

## UI Review Checklist

Before approving UI implementation, check:

1. Does it use approved patterns?
2. Does it preserve architecture boundaries?
3. Does it avoid duplicate product/price/availability/order data?
4. Does it hide internal technical complexity?
5. Does it use business language?
6. Does it keep the main user flow table-first where appropriate?
7. Does it avoid unnecessary dashboards or charts?
8. Does it support search/filter/columns for large lists?
9. Does it avoid leaking exact hidden stock?
10. Does it keep cost/profitability role-aware?
11. Does it work on mobile as a real workflow, not just a squeezed desktop page?
12. Does it use accessible contrast and target sizes?
13. Does it avoid relying only on color?
14. Does it preserve user context when opening drawers, carts or product detail?
15. Does it support reversible actions with Undo where appropriate?
16. Does it avoid destructive confirmations for routine reversible actions?
17. Does it use localized formats and labels?
18. Does it stop for domain documentation patches when needed?

## Final Principle

The UI must make the platform feel obvious.

The architecture may be enterprise-grade.

The user must not feel that enterprise complexity.

The product should feel like a calm, clean operational workspace for selling products:

- search;
- filter;
- check price;
- check availability;
- add quantity;
- process order;
- continue work.

Anything that makes the user stop and ask “what is this system concept?” should be hidden, renamed or removed from the ordinary UI.

The best interface is not the one that shows how powerful the architecture is.

The best interface is the one that lets a small business sell without learning the architecture.


[Resolved 2026-10-10 — Media final production polish] Asset and Brand edit cards do not
show a generic top-right success toast after an ordinary successful save. Validation and
business failures remain visible at the relevant control. Any lifecycle-required post-save
instruction (for example, Product-used Asset replacement requiring Preview re-verification)
must remain visible as a local inline Callout rather than being discarded with the generic
success toast. `Закрити` confirmation is based on semantic unsaved fields/uploads, not a raw
serialized FileUpload hash, so browser normalization of empty upload state (`null` vs empty
array) cannot produce a false dirty warning after Save.

[Resolved 2026-10-10 — Media final production polish] Full Asset and Brand edit cards keep
`Поточне зображення` as a heading above the media row. The image and primary file metadata
(`Файл / Розмір / Мегапікселі / Вага / Формат`) start on the same visual row. Secondary
technical Asset metadata (`Зберігання / Технічний стан / Додано`) is placed below the merchant
text field instead of being mixed into the primary image metadata. Brand merchant-facing
`short_description` is labelled `Короткий опис бренду`; Asset `Коментар` remains internal team
metadata and is not the same semantic field.


[Resolved 2026-10-10 — Media production-smoke follow-up] Full-card close confirmation must
produce exactly one application confirmation. When the merchant confirms discarding semantic
unsaved changes, the Filament action is unmounted before browser navigation/window close so
Filament's mounted-action `beforeunload` guard cannot produce a second browser-native prompt.
The ordinary Filament unsaved-data guard remains enabled for genuine browser/tab exits.

[Resolved 2026-10-10 — Media production-smoke follow-up] Same-identity Asset replacement and
Brand logo changes must become visually current in the still-open edit card immediately after
Save; schema-bound Eloquent record instances are synchronized instead of swapping in a second
model instance that leaves read-only ImageEntry/TextEntry components stale. Brand edit remains
on the full card after Save. During an unsaved Brand logo upload, `Поточне зображення` continues
to show the persisted logo; the FileUpload itself represents the pending replacement.

[Resolved 2026-10-10 — Media production-smoke follow-up, security amendment] Full cards opened
from Asset/Brand inspection drawers keep isolated browser `_blank` behavior and must not restore
`window.opener` / `rel=opener`. On explicit `Закрити`, the full-card tab publishes a namespaced
same-origin `localStorage` refresh signal and then closes. Only the matching Asset or Brand listing
installs a `storage` listener for its own fixed key and reloads itself when that signal arrives;
unrelated same-origin admin pages do not listen and therefore are not reloaded. Directly opened
cards retain the existing fresh-list fallback when browser tab close is unavailable. Do not
generalize the refresh channel to external or user-controlled keys/URLs.

[Resolved 2026-10-10 — Media production-smoke follow-up] Asset `Видалити` is a secondary
destructive action, not a peer of navigation `Закрити`. On the editable Asset full card, keep
`Закрити` alone in the header and place the existing guarded `Видалити` action in the form footer,
visually separated to the far end from `Зберегти / Скасувати`. Existing lifecycle guards and the
danger confirmation remain unchanged. Replacement business conflicts remain warning/amber, not
error/red; the heading is visually stronger than its explanatory text.


[Resolved 2026-10-13 — Brand Media pending replacement] The owner approved keeping all three source buttons visible after selection. A successful new local, library or URL choice replaces only the pending choice; cancellation and errors preserve it. FilePond retains native single-file replacement and full-area drop; chosen library/URL Original has a native ImageEntry candidate preview, with the persisted Brand logo unchanged in Current Image until Save. X on pending upload cancels it without implicitly removing the already-saved logo. Buttons use matching 46px height, 12px corners, font and border, with equal stacked widths. Selected preview has balanced top/side insets and image contain. No new media writer or storage identity.
