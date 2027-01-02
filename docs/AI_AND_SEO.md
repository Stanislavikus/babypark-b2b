# AI and SEO: what lives where

One place for a developer to see every AI and SEO part of the product, where it runs and where it is configured.

## Module registry

| Part | Runs in | Configured in | State (2026-12-23) |
|---|---|---|---|
| Platform connections (AI models, DataForSEO, Serper), limits, usage | Platform | «Налаштування» → «ШІ та SEO» | Built (SEO-1a, SEO-1b stage 1) |
| Common process screen, keyword selection, settings versions | Platform | «ШІ та SEO» → «Процеси» → «Ключові слова» | Built on demonstration data (SEO-1b stage 2) |
| Product names by rules from any product field, dictionaries of the shop, parsing of supplier names | Platform | «ШІ та SEO» → «Процеси» → «Назва товару» | Built as a preview: no product is changed |
| Descriptions, meta titles and meta descriptions written from characteristics | Platform | Console command, no screen yet | Built (`ProductTextWriter`), tried on test products: paid requests need the owner's permission |
| Meta title and meta description as product fields and their transfer | Platform → channel | Field mapping | Stored in the product card with translations and limits. Fields are in the matrix and suggested for Magento; a person confirms the mapping once. The language of the main shop is transferred; other store views get their language once it is chosen in the settings of the channel (ADR-107, not certified yet) |
| Reviews of buyers: search, analysis, questions and answers | Platform | Card and list of products | Works for staff: products and channels are not changed |
| Paid keyword and demand requests | Platform | «ШІ та SEO» | Later, needs the owner's separate permission |
| XML and HTML sitemaps, canonical, hreflang, rich snippets, redirects | Magento | Separate Magento project | Out of scope of the platform |

There is no separate developer tab. Settings are in the section above and this table is the registry.

Technical storefront SEO, Amasty included, is a separate Magento project. The platform does not depend on it.

## AI core

- Entry point: `App\Services\Ai\AiGateway`: `run()` for models, `data()` for search data services. Nothing else sends a paid
  request. Reading an answer the service has already prepared is free and goes through `DataTransport::result()`.
- Prices of data requests are in `config/ai_gateway.php` (`data_requests`). A `DataCall` may also carry a limit for all
  spending on one kind of work, checked under the same lock.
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

## Product names process

A name is composed from product fields by a rule. No AI and no request is involved. The screen reads products and changes none.

- **Order per language and type** (`NameSettings`): a common rule for all types, a type may have its own. Standard: Ukrainian
  and Russian type, brand, model, colour, details; German brand, type, model; English brand, model, type. Same versions
  and levels as the keywords process (`ProcessSettings`, `ProcessVersions`, `ProcessPage`).
- **Parts of a name** (`AiNameBlock`): type, brand, model, colour, details, words of the supplier, and any product or variant
  field of the matrix (`field:<code>`), fields that the shop created itself included. A part has a separator and a text
  before and after it per language, may be required for a type, and is left out when the product has no value. Offered fields
  are active text, number and choice fields that buyers may see (`NameCatalog::fields()`): costs and service fields never.
- **Group and variants.** Only a declared choice of the buyer (`ProductVariantAxis`) tells variants apart: it is left out of
  the common name and added to the names of variants. A difference between values is not a choice: weights that differ, or a
  country filled in one variant only, stay out of both names and are reported (`field_differs`). A variant without a value
  of a declared choice has no name (`no_field`); a choice the rule has no part for is a warning (`choice_outside_rule`).
  A product with nothing to choose has one name with everything the rule asks for.
- **Original text.** `NameProduct::original()` is the supplier name kept with the source record
  (`source_snapshot.origin_supplier_name`). The current name of a source is not used: it can be a name the platform sent
  there. Without a supplier name the current product name is read, but never one with provenance `ai_accepted`: a composed
  name is not taken apart again (`no_source`). No second field for the original is added.
- **Dictionary.** The built-in standard holds common colours only. Types belong to a workspace. A row has a system id, a
  name shown to buyers per language and, apart from it, supplier spellings (`also`) by which it is recognised. A type may
  have no model (`without_model`) and carries a gender per language, so a colour agrees with it («коляска, чорна»). A `note`
  marks a disputed translation: products of the type wait until a person clears it. A note that quotes the word of some languages
  holds the names in these languages only. Brand and model are never translated.
- **Words of the shop** (`values`) are recognised in the language of the original and have one of three treatments:
  translate (patterns, materials, descriptive words), keep as written (brands, collections, maker's colours) or service note
  (removed from the name and shown as removed). There is no rule "Latin letters are not translated". A word may name the field
  it belongs to, so the same value read from the field is not repeated. **Units** (`units`) work the same way; common ones are
  built in, a shop adds its own.
- **Unrecognised words** stay in the name of the original language and are listed on the dictionary tab. Other languages are
  not composed until the word is translated (`words_untranslated`): a characteristic is never lost silently, whether or not
  names repeat. AI may later classify only this remainder, after a separately approved paid test.
- **Equal names** of different products are a warning with the reason, not an error. Only the languages in which they are equal wait, like a name too long in one language. Names are not required to be unique, and
  no SKU or id is added to tell products apart.
- **One parsing result.** `NameParser` returns `NameFacts` (type, model, colour, measures, values, removed notes, rest).
  Filling of fields, characteristics and descriptions must read this result, not parse the supplier name again.
- **Type of a product** is a dictionary word at the start of the name; Latin words may stand before a Cyrillic type. The
  Magento attribute set is too coarse for this and is not used as a guess. For a name that states no type, «Revit», the type a
  person has chosen for the card answers, else the titles of pages already read on confirmed addresses of the manufacturer about exactly
  this product, and only when all of them mean one row of the dictionary (`type_from_card`). Neither a category nor a shop page is such an answer.
- **Colour has two meanings.** The supplier colour is taken exactly as written («Petrol Blue», «SHEA»). The filter colour
  is a separate dictionary value (`base` of a shade). An unknown Latin name keeps its spelling in all languages and does not hold
  the name (`color_kept`, since 2027-01-01); a code without a readable word («BL») waits for a check (`color_unknown`). The colour field is only compared with the name, unless the shop marks it as reliable (`trust_color_field`);
  a value found only in the field never enters a name. Colours of several variants stay out of the common name.
- **Where a model ends and a colour begins** (`SiblingModels`, ADR-134). «Cruiserfix 3 Ruby Red» has no sign between them, so
  other products of the same brand and type decide: one model in several colours ends before the colour; the model of the card itself
  decides first. A shorter model of another card and the same two words after different models prove nothing: «Pixel 8 Pro Black» next
  to «Pixel 8» and «Pixel 9 Pro Black» is no «Pixel 8» in the colour «Pro Black». A shade like «Ruby Red» is told apart once it is in
  the colours dictionary. Without proof the words stay together as the supplier wrote them, in the name only: this model is not written
  into the field. The compared products are all those of the brand (at most 1,000 newest of each) and those without a brand, never the
  chosen ones only, so a name is the same alone and in a list. The brand may be known from the name only. `NameCatalog::composer()` is
  the one way to get this for a screen, a preparation and the grouping.
- **Only known numbers are dropped:** a code is removed when it equals the SKU, supplier code or barcode of the product.
  Everything else («3D», «2») is shown as words outside the rule.
- **Never invented** (`AiNameProblem`): without a required field or a translation, or with a contradiction, there is no name.
  A brand of the shop or a model read from the supplier name is shown for a person to check, never dropped silently.
- **Languages** (tab «Переклади»). The original is taken apart once; every name is composed on its own from the same facts,
  not translated from another name. `NameResult::action()` decides per language: create, update, replace, same, keep
  (corrected by hand), blocked. The choice of languages is one for a single product and for the list; `AiNameScope` says
  which names are wanted.
- **Language of a text** (`NameLanguage`) is told by letters, then by dictionary words, and is "unknown" when the text is
  the same in several languages. It is only a check against the declared language and moves no text.
- `NameCatalog` reads the shop's own products, at most 500 newest at once. Examples are in `resources/ai/demo/names.json`.

### Filling of new products (switched off)

`ProductPreparationService` runs after every reading of a source, after an import from a file and after an import from a catalogue of a
shop, and fills drafts created after the shop switched it on (`prepare_since` of the names settings). It uses the version in force,
never a draft. A product of a file has no source record: its first name is the original and stays in `product_preparations` as the value before.
A name imported from the shop itself is kept, only the other empty data is filled.

- **Category:** a row of the types dictionary names a category of the shop. It is filled only when it is empty.
- **Brand:** an active brand of the shop found in the supplier name, only when it is empty.
- **Name:** every language that can be composed, when the only remarks about it say where a part came from (`brand_from_name`,
  `model_from_name`, `type_from_card`, `color_unconfirmed`, `color_field_differs`, `color_kept`). Any other remark leaves the name to a person. A
  remark about some languages (a missing translation, a disputed one) does not hold the others. A commercial name in quotes
  and words that stand in the model of the card are no remark.
- **Characteristics:** the model, the colour and every word of the values dictionary that has a field, only when the field is empty
  and the name in the language of the original passed the same check as above. A colour of a choice list is the filter colour of the shade; the platform list has
  the basic colours. A value missing in a list is left out, two values for one text are left to a person. A field of variants is
  filled only when the product has one variant. The attribute set of a channel needs nothing here: it follows from the category (CH-004).
- `product_preparations` keeps the values before and after. A field in it is never filled again, also after an undo.
- A name the source gave is stored as `import`; only a name typed by a person at the intake is `manual`.
- `php artisan products:prepare {ids}` shows what would be filled, `--apply=<user>` writes, `--undo=<user>` takes it back.

### Measurement of names and groups, 2027-01-01

The same products and the same answers before and after ADR-134, no AI and no request. The answers were made by a model, not by staff.
Set A: 108 products of a source on which the dictionary was tuned. Set B: 274 car seats of the same source on which nothing was tuned
before; the rules of ADR-134 were written after looking at it. Set C: 73 names of phones, headphones, shoes, tools, cosmetics
and furniture, composed from models on sale, labelled before the run; two rules were corrected after it.

| | A before | A after | B before | B after | C before | C after |
|---|---|---|---|---|---|---|
| Ukrainian name without a person | 45 (42%) | 71 (66%) | 160 (58%) | 172 (63%) | 61 (84%) | 67 (92%) |
| of them a part of the colour left in the model | 0 | 0 | 34 | 6 | 19 | 1 |
| Products in right groups | 15 of 28 | 24 of 28 | 139 of 256 | 242 of 256 | 20 of 61 | 60 of 61 |
| Groups of the rule, mixed | 0 of 7 | 0 of 7 | 0 of 26 | 0 of 23 | 0 of 8 | 0 of 8 |
| Questions by the same beginning, mixed | | 0 of 3 | | 2 of 25 | | 1 of 17 |

Repeated on 2027-01-02 after an independent review, with the stricter border of a model and a colour: all numbers of names are the same,
in set B 21 groups of the rule instead of 23 and 27 questions instead of 25, still no mixed group and 2 mixed questions; in set C 7 groups and 18
questions. Three defects are gone: a longer model cut to a shorter one, names that depended on the chosen products (186 products alone, by
twenty and together: no difference), and a remark about one language that held the others. Of the 20 names of set A without a type of goods, 10 would be
ready if the type were known (81 of 108, 75%). No page of a manufacturer is stored for them yet, so today this source adds nothing.

The norms of ADR-097 (95% without a person, 5 errors per 1,000) are not reached. What holds the rest: names without a type of
goods, clothes whose translation is disputed in general, words and shades missing in the dictionary.

### Before names of other products are written (not built, needs the owner's separate approval)

- The write repeats the check under a row lock: the original text, the settings version and the value of the language must
  be the ones the person saw. A stale proposal is refused, so it never overwrites the change of another person.
- `ProductLocalizedValueWriter` itself does not protect manual values; the name process must, per language.
- A name in the primary language becomes `products.name`, which the manual action "send to the source" transfers.
  That is intended, for approved names only: `docs/03-DOMAIN_MODEL.md`, "Approved product name is returned to Odoo".
- A product without a supplier name keeps its first name before a composed one is written, so it can be composed again.

### Owner decisions, 2026-12-23

- The look of «Назви товарів» is the standard for process pages: rule on the left, result on a product on the right, tabs,
  versions, plain states with a reason. The block constructor with rules per language and type is approved.
- English of the first shop is British (`en-GB` terms: pushchair, nappies). It is the content of that shop's dictionary, so
  another shop can use American terms without a change of code.
- A name is built from any field, not from blocks made for one trade. Descriptive words are translated, brands, models,
  official collections and maker's colours are kept; which is which is decided by the shop's dictionary, not by the alphabet.
- `shops_of_other_trades_need_only_settings` (laptop, table, cream) is the acceptance test of this process and must stay.
- Names per market (DE, AT, CH) are a later extension of the language level and are not built now.
- Every page gets one contextual «Інструкція». Its text for these pages is written after the whole workflow is approved.

## Product texts process

`App\Services\Ai\Texts\ProductTextWriter` writes the description, meta title and meta description of a product.

- One paid request covers all missing texts in all languages of the shop. The model gets names, brand, category and filled
  characteristics, nothing else. It writes in each language, it does not translate.
- Only empty fields are ordered and written; a text of a person is never replaced, also when it appears during the request.
- Checked here, not by the model: every number must stand in the given data, no word in the letters of another language except names, the brand once in a title, length limits, no foreign markup (the platform
  builds the HTML). A text that fails is left out with a reason.
- Fewer than 3 characteristics: only the meta title is ordered, because other texts could only be invented or padded.
- The texts are kept in `product_preparations` and are taken back by the same undo as the other prepared values.
- `php artisan products:write-texts {ids}` shows what is missing and the highest cost, `--pay` sends the requests, `--apply=<user>` writes.
- Not built: use of keywords (waits for real demand data), a screen, a depth per category or brand (ADR-054).

## Reviews and questions of buyers

Owner decisions of 2026-12-25 and 2026-12-28 (ADR-100, ADR-101, ADR-112). Works from the card of a product («Що кажуть покупці»), from the list of
products and by `php artisan buyer-voice:collect`. Only staff sees the analysis; what may be shown to buyers
goes into two fields of the product.

**Search** (`BuyerVoiceCollector`)

- **Once per model.** A lookup belongs to brand, model, country and the way of searching, so cards of one model in several
  colours share it. The model is read by `NameParser`. An accessory («чохол для …») is another model and is searched by its
  barcode only.
- **Steps.** By name, then by barcode, in the main country of the shop (`KeywordSettings`); then the same in one more country.
  The next step is paid for only while no product with reviews is found: the service gives one product the same number and the
  same reviews in every country, so a second country adds nothing to a found product.
- **The second country** is where products of the brand were found before, else where the barcode was registered (GS1 prefix, a
  hint only, `VoiceMarket`), else none. There is no rule for a brand or a shop.
- **The right model.** By name the title must hold the brand and the whole model as separate words; by barcode the brand is
  enough. A title of a part for the model is refused. When nothing matches, the state is "not found", never the nearest product.
- **Up to 50 reviews** are bought (20 until 2026-12-27: in stock data they missed shops and complaints), by the number of the product (`gid`), once for a workspace.
- **Nothing is made up or hidden.** Complaints are kept, a missing rating stays empty, the shop is saved, names of reviewers are not.

**Analysis** (`BuyerVoiceAnalyst`)

- **Different reviews.** One text left in several shops counts once: spaces, line breaks, marks and letter case do not matter,
  long texts are the same from 85 percent of common words (`ReviewText`). A review is read whole, up to 3000 characters.
- **Reading**, one request per model: at most 12 statements, one quality and one cause each, never two joined together; a breakdown is always a statement of its own. Reviews about another product, delivery
  or a shop, and about used or refurbished items, are not counted.
- **Counting**, a second request that goes review by review and compares each with every statement. A model asked for all reviews of
  a statement at once named other ones every time (since 2026-12-27). A review counts only with its own words; the code drops words
  that do not stand in it. Reviews go in portions of 12 (25 until 2026-12-29: over a longer list the model thought until its limit ended); one that is missing in the answer is asked about again, and a result with a gap
  is refused. The same request writes the texts of all languages from one statement, as opinions of buyers and not as
  properties of the product. The words stay under each statement on the card, so a person can check it at a glance.
- **Independent reviews.** What stands on the site of the maker (`MakerSites`: a confirmed address of the brand, or a host named
  exactly like the brand) is not counted and not sent to the model: the maker decides which reviews are seen there.
- **Answers**, one request per product and a second one that checks them: the model only chooses characteristics that answer a question, also ones that are still
  empty, and writes a sentence with an empty place for the value. The platform puts the value in (`ProductQuestions`). A sentence
  with a number of the model or without a place for a value is thrown away; then the answer is the name of the characteristic with
  its value. A measure without a unit, an option without a translation and a choice between variants are not answers. The model is
  asked again only when the questions or the set of characteristics change, not when a value does.
- **Limits of this.** A value of the card is taken as it is: where it came from is not stored for characteristics, so an error of a
  supplier shows in the answer as well as in the table of characteristics. A value in the letters of another language is no answer
  until it is translated (`ContentScript`); two languages with the same letters are not told apart. Fields kept in the product itself (net weight and sizes
  of the package) are not used. Units belong to ADR-016.
- A result knows the version of its instructions. An older one is not fit for buyers and is made again when a person asks.
- The model is the shop's own one, else the cheapest one switched on with a price.
- **Never fit for buyers** (`BuyerVoiceDoubt`), whatever the settings: 80 percent or more come from one shop and have the highest
  rating; 20 percent or more are about used goods; the title found names a generation, version or year that our model does not.
- A mark of health or safety gets one of seven topics (`BuyerVoiceTopic`). It goes from a statement to its question and is never
  taken off by a later request.

#### Who can answer a question

Proposed on 2026-12-29 (ADR-114) after the trial on 11 models. There a characteristic often stood for an answer because it was about the
same thing: a Wi-Fi standard for a stable connection, «air-filled» for an inner tube.

| Source (`BuyerVoiceSource`) | Example | Answer |
|---|---|---|
| `fact` | How much does it weigh? | The value of the characteristic |
| `maker` | Does it fold with one hand? | A characteristic that says exactly this. Without one the staff sees what the maker has to confirm |
| `experience` | Is the connection stable? | Statements of reviews with the number of mentions, introduced as reviews from other shops |

- **Danger is a mark and not a fourth source.** «From what age» is a statement of the maker and a matter of safety at once. Such a
  question always waits for a person and is never answered by experience.
- **The second look** goes through every pair of a question and what is to answer it, also the name of a missing characteristic. The
  characteristic stays only when its value alone settles the question. What this look has not confirmed is no answer.
- **An empty characteristic** is judged by its name by both looks, so that the staff sees which field to fill. Until this process reads the unit of the field
  (ADR-016), a unit is read by code from the name of the characteristic («Weight, kg») by the units of the names (AI-003), not from the opinion of a model; a sentence that leaves it out gives
  way to the name with the value.
- **Experience** follows the rules of the reviews: enough reviews and shops, no doubt, enough mentions. Praise and complaints about the
  same thing stand together; when a repeated complaint is hidden, there is no answer. It is put together without AI and changes with the
  rules and decisions about the reviews.
- **Voices against.** Each review is asked for every statement it confirms and for every one it contradicts, with its own words.
  Praise and complaints follow one rule. While neither side has more than three times the voices of the other, buyers disagree: the
  list gives both numbers and the short summary only names the quality («Buyers disagree about: noise level»). With more, the short
  summary keeps the majority, and the few stay in the list with both numbers.
- **Both ways in one review.** «Clear by day, hardly visible at night» makes two statements with their conditions. When a statement
  names no condition, such a review is counted as «partly» and for neither side.
- **Trial of 2026-12-29** on five collected models: 12.1 kg and «from 6 months» came from the card, the second one waits for a person; one-hand folding,
  an inner tube and folded sizes without a confirmed value gave no answer; a changed or removed characteristic changed the answer
  without a request. Weak spots: the analysis of a model with 50 long reviews takes about 13 minutes of the 15 a job has, because one long
  answer makes all later portions small; when the budget ends between the two looks, the first one is paid for nothing.
- **The threshold** (three times) is a constant for now. It moves to the rules of a shop and its categories with the next stage
  (ADR-113), by the mechanism of settings that exists (AI-002).

**Rules of a shop** (`ReviewSettings`, `QuestionSettings`; screens `ManageReviews`, `ManageQuestions`). They are read when a text is
put together, so a change is tried on everything collected at no cost and without AI (`ReviewSummary`, `ProductQuestions`).

- Reviews: at least 10 different ones from 2 shops, 3 mentions of a statement. A shop may set more, never less. Excluded words, words
  to ask a person about, the parts of the text and their order, the number of mentions.
- Questions: excluded words, words to ask about, a full sentence or name and value.
- A danger mentioned three times always waits for a person: neither a higher number nor an excluded word hides it. Without a
  decision it is not shown, and the rest goes on.
- When buyers have named a fault three times and none is shown, there is no summary at all.
- **Decisions** (`BuyerVoiceDecisions`): "never show" holds for a topic in all products and is set only on the settings screen, with
  the number of products it touches; such complaints are still counted there. Other decisions hold for a statement of a model or a
  question of a product. After a new analysis a decision finds its statement by the words or by a common quotation; one that finds none is
  shown to a person, and the text of the card stays until then.

**Three modes** (`BuyerVoiceMode`, `BuyerVoiceTrial`), apart for each process.

- *Trial* (the start) and *by hand*: nothing goes into a card by itself; a person accepts a text in the card.
- *Automatic* can be switched on only inside the limits: 100 prepared results checked by a person (a smaller shop all it has, at
  least 10), 95 percent without a person, at most 2 percent of errors, no missed danger. The form cannot go round the limits.
- No mark is chosen in advance. A check belongs to the text that was seen: when other rules show something nobody has marked, that
  result counts as unchecked again, also when the question or its answer is worded in another way. The automation stops when more
  than half of the checked results have changed since.
- A mistake reported later in a card counts at once. When the errors leave the limits, the automation stops by itself; texts that are in cards stay.
- The check is made in the main language of the shop.

**Card of a product** (`BuyerSummaryPanel`, `BuyerFaqPanel`), both on the page itself, without a window.

- The summary as a buyer reads it, then praise and complaints as chips with a cross, like the words of the settings. A chip opens the
  words of the reviews and its editing. The label is written in the nominative, so it reads well in the chip and in the sentence.
- Questions with their answers in a list: change, hide, drag. An own question needs no collected reviews. Below are the ones without
  an answer, with the field of the missing characteristic, and the hidden ones, which come back with one press.
- **A question keeps its number** when a new analysis puts it in other words or in another order (`same_as`), so what a person has
  hidden or written stays with it. A question a person has touched stays also when the analysis no longer asks it. The model is not
  believed when the characteristics differ, so an answer never moves to another question. A new question that names a hidden one, or
  stands on its characteristic, waits for a person: a hidden question does not come back to buyers in words nobody has recognised.
- The cross hides any question; an own one can be deleted for good from the hidden ones. An own question without an answer stays in
  the list until the analysis has really taken it up, in the words of the person. When it is hidden, deleted, answered or reworded
  while the model works, the last word belongs to the person and the answer of the model is dropped.
- Every language is written, confirmed and given back on its own, in answers and in statements.
- **An answer of a person remembers the values it was written for.** When a characteristic changes, the answer leaves the text for
  buyers and waits (`BuyerVoiceStatus::Outdated`): take the new automatic one or confirm the own one.

**Work** (`BuyerVoiceWork`, `PrepareBuyerVoiceJob`): the service prepares an answer for minutes, so the job comes back until it is
ready, about three hours at most. One run makes one slow step (the analysis of one model or the answers for one product, about a
minute) and goes to the end of the queue, because checks and transfers of products use the same one. A request without an answer is repeated only when a person asks again. "Not found" may be asked
again after 30 days.

**Fields of the product** (`BuyerVoiceTexts`, since 2026-12-27): `buyer_summary` ("What buyers say") and `faq` ("Questions and
answers"), two optional texts in every language of the shop, kept like the description (CAT-006).

- The summary is composed of the statements that are shown and nothing else: a short sentence of their short words, lists with
  mentions, and the note that AI made it from N reviews nobody checked. The platform writes the markup.
- A text is stored as accepted by the person who took it or started the automation (`ai_accepted`).
- **Follows the card.** A changed characteristic, rule or decision marks the product; `buyer-voice:refresh` puts its texts together
  again every five minutes without AI. Without the automation only questions a person has accepted are renewed.
- A text written or corrected by a person is never overwritten, one emptied by a person is not filled again. A text by AI is taken away when
  the reviews are not fit any more.
- Nothing is sent by itself: the fields reach a channel only when a person maps them (CH-006).

Rules for what comes next:

- Showing to buyers is a switch per field and channel, off by default. When the last answer or statement is gone, an explicit order
  takes away only a text that is still ours; a text changed in the channel stays and the difference is shown (ADR-106). The text goes through the existing mapping of fields; a missing
  field never stops a product. Label: "Made by AI from N reviews of other shops whose authenticity we did not check".
- An answer about safety is confirmed by a person.
- Single outside reviews are never published, also not reworded, and never enter the shop's rating, `AggregateRating` markup or
  the Merchant Center feed.
- There is no fixed number of questions. Questions are not bought separately: "People also ask" gave none in the trial.
- Google shows no FAQ rich results since 2026-05-07, so the FAQ is written for buyers and not for markup.

### Launch of reviews and questions

Decision of the owner of 2026-12-29 (ADR-115). The work has three steps, each started on its own from the list of products:

| Step | Pays for | Where |
|---|---|---|
| Collect reviews | search and reviews, no AI model | the window "Prepare information for buyers", or `buyer-voice:collect --only-collect` |
| Analyse the collected ones | the AI model only | the same window |
| Put ready texts into cards | nothing | "Put the ready texts for buyers into the cards"; a text of a person stays, nothing goes to a shop |

The list of products is narrowed by stock, category, brand and the state of the reviews (not collected, in work, collected, analysed, not
found). Colours of one model lead to one paid search. The filter looks at products: a colour never started itself is still shown as not
collected, and the window counts its model as already paid for.

**Which goods reviews are taken from** (ADR-115, 2026-12-30). First titles have to prove that they are about our model, then the number of
reviews is compared. There is no list of versions and none of accessories. A title and our own name are taken apart by the one parser of
names (AI-003), and one rule holds for every trade:

- Explained are only the brand, the model, the type of goods of the dictionary, our article numbers and barcodes, and «one piece». Every
  other word has to stand on both sides, wherever it stands: «Plus», «Adventure», a year, a size, a set.
- When our card says what the goods are, a title has to say it too, in any language of the dictionary. A bare «Anex Air-Z» is not enough for
  a rain cover «Дощовик Anex Air-Z», whether the card has «for» or not and whatever else the shop sells.
- A number is compared whole and as often as it stands: 4.2 is not 42, 5 litres are not 5,5, 55 is not 55 by 55. Signs like «½», «Ⅱ», «²» and
  «♀» are read and not dropped.
- A different colour is the same model only when the data of our card has a colour. Otherwise the colour is a part of the name, as with a
  whisky or a perfume.
- One product of the search service has a title in every country, and all of them are read together, those without the brand too. One has to
  prove our model, none may name other goods, another generation or a word that nothing explains. One more title can only prove or refuse
  and never takes a refusal back: «Plus» and «Pro» are not two translations. A translation is known when it stands in the dictionary.
- The name of the supplier and our own are both read, and nothing that either of them says is lost: «Anex Air-Z» of the supplier is
  «Коляска Anex Air-Z Plus» on our card. When the two name different goods, no reviews are looked for.
- The whole brand is compared, so the size of the catalogue and the order of its cards change nothing. The same rule follows a search by
  barcode and decides about reviews saved before.

Without proof no reviews are ordered, and the card names the similar goods that were found. Fewer reviews are the accepted price.

**Words of other shops.** Titles that a search has brought are kept with it. From them the platform proposes words for the dictionary of
types: a word is sure when at least two products stand under two titles that differ only in it, otherwise it is a guess to look at. A person
confirms them on the screen of names, all sure ones with one button, once for the whole type of goods: the word then works for every brand
and model. The same screen joins two types that shops do not tell apart. After a new version of the dictionary refused titles are checked
again in the background without a new search, and reviews set aside return by themselves when they are proven.

**One model or two.** Cards share reviews only when their brand, model, type of goods and all unexplained words of the name are the same.
A short field «Air-Z» does not join «Air-Z» and «Air-Z Plus», in any order of the cards; colours in the data of the cards stay
together. A new word in the dictionary may change the model of a card: the next start then shows its price again.

**Reviews paid for before this rule** go to the one model that the title they were bought by proves, whatever key they had. All others are
set aside with their analysis, decisions and the questions made from them: they do not count as collected, no analysis, summary or card
uses them, and nothing of them is deleted. Own questions of a person stay in the card. They come back by themselves when a word added to
the dictionary proves the title, or when a person confirms whose they are (`buyer-voice:aside` lists them and takes the confirmation).
Nothing is paid for either way. `buyer-voice:aside --all` proves everything again, what is set aside too, and runs every night.

The word of a person holds for one product and for what its card said then. A word added to the dictionary changes nothing about it. When the
brand, the model or a name in the card changes so that it means another model, the reviews are set aside with everything made from them, unless
their title proves an owner; the only card left is no proof. When the card says again what it said, they come back without a new
confirmation. Any change of these fields, also from a source, is looked at within minutes (`buyer-voice:refresh`), and always before a text is put
into a card. Our text made from reviews that belong to another model now leaves the card; a text a person has written stays.

A start keeps what was agreed: the models, their analyses and the products with answers. When a card has changed while the work was waiting and
going on would need a request that was not in the price, that product is left with a note and waits for a new start.

Known limits. When neither our card nor a title says what the goods are, an accessory named like its model cannot be told from it. When only
the titles say it, the reviews wait until our card says it too. A shop that
writes colours only into names pays for each colour apart. An unknown word on our own card («Petrol Blue» missing in the dictionary of
colours) leads to a refusal, not to an error.

**The price before a start** is counted by the same rule as the work, so what is shown as free asks no model. In a free
start the ban stands at the only door to the model: a question changed while the work runs is left for a new confirmation. A start that would cost more
than the person has seen, or a changed list of models, is asked again. "Only analyse" never searches, "only collect" never asks a model.

**Putting texts into many cards** shows how many cards change and names those of other colours that were not chosen: the summary belongs to
the model, the questions to one product. Texts of a person stay.

Left before buyers see the texts in Magento, in this order:

1. Done: a migration puts the two fields into the directory of fields of an installed platform, so they can be mapped.
2. Two text attributes with a value for each store view in Magento, in the needed sets, and their place on the page of a product.
3. The mapping by the existing screen (CH-006) and texts for store views (ADR-107). The mapping is the switch for each field and channel:
   nothing is mapped by itself, and without it nothing is sent.
4. An order that takes our own text away when it is not valid any more (ADR-106).
5. A certification on a test product, then the permission of the owner.

### Next stage of reviews and questions

Approved by the owner on 2026-12-29 (ADR-113), not built. The launch above goes first (ADR-115). Then in this order:

1. **Rules for categories.** One set of rules for one or several categories, over the rules of the shop, by the same mechanism of versions.
2. **Which products start by themselves:** new ones, existing ones, in stock, without a filled block.
3. **What buyers miss most.** A question without an answer shows how many reviews and how many shops raise its topic; the frequent ones
   stand first, the rare ones are folded. Questions of the staff and of safety are never folded away. The number is called mentions in
   reviews: it is neither a number of questions asked nor demand in search.
4. **Check of the finished text** by code, without AI: rude words, links, personal data.
5. **Before other rules are published:** a list of the products that gain or lose a summary.
6. **Renewal** when there are new reviews. First it is measured what can be noticed without a paid request, because at most 50 reviews of
   a model are bought.
7. **Signals to the staff** about a complaint that repeats.
8. **Transfer to a shop**, switched on for each field and channel apart, with an order to take our own text away.

Building starts only after the owner has seen the results of the repeated analysis of the 11 collected models.

To be researched for this stage, asked for by the owner on 2026-12-29, the solution is not decided:

- **Fields kept in the product itself:** its net weight and sizes and those of the package as a source of answers. An answer never
  mixes the weight or size of the product with those of the package.
- **How far a characteristic can be trusted:** now a mistake of a supplier shows in the answer as well. The check belongs to the
  characteristics themselves (CAT-005, ADR-108), so that the card, the channel and the answer use one result.
- **Whether the characteristics fit the product at all**, before they are given to an analysis: a projector with a weight limit of a child
  must not be answered from it. The employee is warned about a conflict between the characteristics, the category and the kind of the
  product, and the unfit characteristics are left out of the answers. The check is common to every trade and works from the fields of
  the product type (CAT-004) and the filling of characteristics (ADR-108), not from a list of words.
- **The number of statements** read from the reviews of a model, now at most eight, as a setting of the shop.

## Filling of characteristics and filters [Approved, 2026-12-26]

Owner decision of 2026-12-26 (ADR-108). Built so far: the search by the model itself, as a trial without writing (ADR-122, below).
It extends AI-005 and uses the field matrix (CAT-005), the product
types (CAT-004), the mappings of a channel (CH-006), the table of a channel (CH-001), the import of a file (CAT-011), the reading
back from a channel (CH-009) and `AiGateway` (AI-001). There is no second table, list of fields or mapping.

**Eight rules**

1. **Passport of a field**, once per field: its meaning, its unit (ADR-016), whether it belongs to the model or to the variant,
   where its value comes from (the accounting system, the brand, the manufacturer, a rule of the shop), whether it is about
   safety, and when it does not apply. AI proposes the passport, a person looks through the list once.
2. **Code first, a model second** (changed by ADR-125 and ADR-122). Ready tables of a page (variants with their articles, structured product data, tables of
   characteristics) are read by one reader for the common formats. A model reads only the free text that is left.
3. **A product is known without a barcode too**: by its barcode, or by its brand and the article of the manufacturer when the
   colour and the size agree. An article of a supplier may differ from the article of the manufacturer; leading zeros are kept.
4. **Once per model.** Common characteristics are read once and serve every colour and size; differences stay on the variant
   (CAT-002). Another set or generation is another model. What was read is kept per shop and read again when the page changed.
5. **The right to write by itself is given per field.** Before it is switched on, the platform checks itself on products whose
   value is known. A field whose share of errors rises above the limit loses the right by itself. Fields about safety follow the same rule as the others since 2026-12-26 (ADR-117).
6. **Values are matched to the lists of a channel by a rule** (ADR-026). A new value is asked once; the answer holds for its
   shop, channel, attribute set and field (ADR-011, ADR-094). A shade is never silently turned into its base colour.
7. **What is missing goes to the supplier as one file** and comes back through the usual import. A new search starts when a new
   file or page appeared, not on a schedule. Nothing is sent outside without a person.
8. **Check after the transfer.** Values are read back from the channel and filters are checked on a sample. A product made of
   several items whose filter values differ is marked before the transfer: the store finds it by any combination of them.

**Order of work.** Identify the product, fill the characteristics, then build the final variant groups and the name, then SEO,
then the check of the channel. A characteristic found at the manufacturer may change a group or a name; an approved name is
never changed by itself, a correction is proposed (ADR-035).

**Levels.** The three levels of ADR-103 stay. Exact: the manufacturer or a file of the supplier, the exact model, no
contradiction, or a value computed by an approved rule of the shop. To confirm: a contradiction or one weak source in a field
the transfer needs, as one question per cause (ADR-042); data about safety was here until ADR-117 replaced it on 2026-12-26. Missing: an optional field with a weak or disputed source stays empty without a question.

**What is guaranteed by construction**: no value without a source, a value corrected by a person is not changed, every mass
change can be undone, a field without proven accuracy is not written by itself.

**What is only measured** (ADR-097 stays): the share of the whole incoming batch that is ready without a person, questions and
errors per 1,000 products, and completeness as three separate numbers: required characteristics, all that apply, all filters
that apply. Hard products are not left out. All work of a person is counted: questions, confirmations of safety, the monthly
check of a random sample, minutes; the first load and the later ones are shown apart. The target for errors is proven only on
about 600 fully checked products without an error; until then the platform proposes.

**Universal by rule.** Brands, categories, characteristics and lists are data and settings of a shop. The core knows
characteristics and filters; what is special for a store system lives in its connector, which also keeps which attributes are
filters, for the catalogue and for the search separately. The reading model is a setting. A shop of another trade is connected
without a change of code, and that is proven by a second test shop.

**Steps.** A trial on test products without writing, with the part of each step measured apart (own data, ready tables, the
model, the second check, a person) and with wrong documents the model must refuse. Then 100 new products, then the second test
shop. Not in this version: a second model, reading of photos, a model that studies corrections of people, a common list of
brand sites.

### The model searches by itself [Approved, 2026-12-26]

Owner decision of 2026-12-26 (ADR-125). It replaced rule 2 above and the source of the level "Exact". In the trials the model
with the tools of its provider missed pages, returned no text to check for a part of them and cost several times more, so on
2026-12-27 the search and the reading were replaced (ADR-122, next section). What stays in force: only the characteristics of
the product type with their allowed values are looked for, nothing found is dropped, and what is missing is searched again.

### The platform searches, two models read [Approved, 2026-12-27]

Owner decision of 2026-12-27 (ADR-122). Code: `Services/Ai/Attributes`, the command `products:research-attributes`. It writes
nothing into products.

1. **What to look for** comes from the platform only: the characteristics of the product type (CAT-004, CAT-005) with their kind
   and the whole list of allowed values. Nothing in code names a trade, a brand or a category. A field, its place or its group
   in the archive is not searched, nor is a list without values, and every field is searched once. While the type of a product is
   not decided (the default type in a shop that has others), only the common fields of the platform are searched.
2. **Passports of the fields** are asked once per product type: what the field means and with what it must not be confused, how
   shops call it, where it can be proven. A price, a date, a label of a picture or a technical flag belongs to the shop and is
   not searched.
3. **The search** goes through the connected search service (AI-001), in the country and language of the shop (AI-002): by the
   name, by the model with the word for characteristics, by the barcode (not by one a shop made for itself) and by the brand
   with the article. The result says which search found every page. At most two pages of one site are taken from one search, and the own
   site of the shop is left out, because it repeats what the shop wrote.
4. **Pages are opened by the platform** through the guarded transport of the connectors: web pages and data sheets in PDF. A
   page that refuses or answers with a check against robots stays unread. The text keeps every label with its value.
5. **The first model sorts and reads.** It gives every page its role ([what a page may prove](#what-a-page-may-prove-proposed-2026-12-27)),
   then reads the pages one by one and copies the words that state each value.
6. **What is not proven is searched once more** ([what exactly](#the-second-search-proposed-2027-01-01)): the product in other countries, the
   words of the fields, in English, for the manual, on the confirmed sites of the brand, and for the page of the other side of a
   compatibility or a test.
7. **The second model reads all pages of the product together**, best one of another provider. In the trial 25 of 550 values came
   only from it.
8. **Code checks every statement**: the words stand on the page, a number is in the words (also in another unit), the value
   belongs to the list. An option with fewer details is no contradiction; another number is, also a rounded one (ADR-124).
9. **The second model decides** where one site speaks, sites disagree or the value is zero. It sees every offered value with its
   places and the confirmed site of the brand, adds nothing, and may answer "none".

**Levels of proof**, shown for every value: the manufacturer; two sites or more; one site that nobody disputes; disputed; only the
extract of a search result, when the page did not open; none. A level is no permission to write. The status of a value
follows ADR-117 and ADR-124, and the result shows beside it what other rules would take from the same evidence: two sites, three sites,
undisputed (ADR-121), and the choice of the second model with two sites or the manufacturer.

**Money.** Searches and models are paid through `AiGateway` with its limits. Pages, answers and searches are kept 30 days per
shop, so a repeated run is not paid and does not change a value while its evidence is the same. When the limit is reached, what
was found stays. Without `--pay` the command only shows the highest cost.

**Measured 2026-12-27** with this code on 14 of the 30 products of the trials (5 trades, 263 characteristics), nothing written:
222 filled, 113 of them could be checked and none was wrong. The trial programs, with more rounds and with facts from the memory
of a model, had filled 242 with 2 errors among 123 checked. The rule in force alone confirms 153, with 1 error among 97. Levels:
121 two sites, 40 manufacturer, 51 one site, 9 disputed, 1 extract. A new product costs about 3 cents. The products were known
from the trials, so only new ones can prove the accuracy.

**Measured on new products, 2026-12-27**, two product types of the test shop (strollers and car seats), characteristics read from
the types, 18 + 15 products of different brands that nobody had searched before, nothing written. 198 values of 21 products were
written down from manufacturers' pages, laboratories and some shops before the run; the code was not changed during it. The search
service ran out of paid searches after 33 of the planned 100 products.

| Of 804 characteristics | Taken | Right | Wrong |
|---|---|---|---|
| Rule in force, ADR-117 | 479 (60 %) | 152 | 9 |
| Undisputed, ADR-121 | 647 (80 %) | 176 | 13 |

- The values that only ADR-121 adds are worse than the others: 5 wrong of 31 that could be checked, against 9 of 161. The
  proposal was measured without errors on known products and does not hold on new ones, so it is **not recommended as it stands**.
- Height, weight, group, direction, fixation, standard and use on a stroller of car seats: 55 of 55 right under the rule in force,
  59 of 60 under ADR-121.
- 12 of the 13 errors are numbers (sizes, weights, ages), 11 of the 13 are stated by two shops or more; 5 differ by at most 1.5 cm
  or 0.2 kg.
- One error took 50 pounds for 50 kilograms. Fixed: a number in pounds proves only its kilograms, unless the name of the field
  asks for pounds; inches prove only centimetres when the name of the field asks for a metric unit.
- Only 53 values came from a confirmed site of the brand; 23 of them were checked and all were right. Leaving out the pages found only by the barcode and
  the article takes away 35 of the 479 values. The sites of brands were given by hand, without the registry of brand sites.
- A new product costs 3.8 cents.

**Three ways to fewer errors, compared on the same evidence** (239 of its 241 pages were opened again, no paid request):

| Rule | Taken | Right | Wrong | Wrong on the 14 earlier products, two runs |
|---|---|---|---|---|
| In force, ADR-117 | 479 | 152 | 9 | 3 and 1 |
| Shops with one text count once | 438 to 472 | 152 to 155 | 9 to 10 | not measured |
| More than twice as many sites as any other value, ADR-123, not taken over | 452 | 149 | 6 | 2 and 0 |
| Different numbers are not taken, units are checked, ADR-124 | 423 | 132 | 4 | not measured |
| **The same, value and denial read from the saved page, now in force** | 415 | 130 | 4 | not measured |
| No site disputes the value | 411 | 136 | 4 | 1 and 0 |

- Counting copied texts once does not remove a single error, at any of five thresholds: shops repeat a wrong number in texts of
  their own. So a detector of copies is **not built**. The literature finds copying by shared false values, not by shared words
  ([Dong and others](https://lunadong.com/publication/dependence_vldb.pdf)); that needs many checked products per shop.
- The large errors had one thing in common: a third site stated another value and two sites outvoted it. Under ADR-124 such a
  number is not taken. 60 numbers that ADR-117 confirmed stay empty, 6 of them stated by the manufacturer. 3 of the 4 errors
  left are widths that differ from the reference by at most 1.5 cm; the fourth is an age all shops state otherwise than the reference.
- The common table of units took the proof from 12 of 1148 statements, all rightly: «from 6 months» for half a month, a weight in
  centimetres, 50 pounds for 50 kilograms. The products are few.
- The product systems we looked at do not compare numbers of open pages. SAP and Microsoft choose between known sources by
  their rank or date, Oracle by a confidence level per source and attribute; the barcode lookup of Odoo takes one paid catalogue.

**Kept and shown (2026-12-30)**: every found value is stored per product and field with its sources and level (`ProductCharacteristic`),
and the page «Характеристики товарів» shows it. A button puts proven values into empty fields; a filled field is never replaced, and
every change can be taken back. A doubtful value is a question; the answer of a person is stronger than any search. "Does not concern
these goods" is said for one product or for its type of goods, is kept in the names dictionary and holds for later products.

**What is asked.** Only facts about the goods: `NoCharacteristics` leaves out what the store fills itself, prices, labels of pictures and
page layouts, by the classification of store attributes that exists (CH-010), and fields the platform already feeds, such as the brand.

**A fact about the brand** comes from the card of the brand (`BrandFacts`): a field whose name has the words of the platform field
«Brand: Country» takes the country of the card. While the card has none nothing is taken, and what pages say is shown to a person.
When a channel maps this attribute to the field of the brand, it is no question at all.

**When a product is ready.** It has a set of characteristics of its own, all required ones and at least 90% of the others are filled, and
every value has a known source. A product that has only the common fields of the platform is shown as one without a set, never as ready.

**Not built**: a stored result per model (it is per product), scans
without text, sets of characteristics for goods whose shop has none.

### One rule for every field [Approved, 2026-12-26]

Owner decision of 2026-12-26 (ADR-117). It replaces the rule of ADR-095 and ADR-108 that a person confirms data about safety.

Fields are not divided into more and less important. Every value, also one about safety, is confirmed in the same way: the
manufacturer states it on the page of exactly this model, or at least two sources state it for the same product. The model
reads the first five sites the search gives and the site of the manufacturer. That site is not always found and may show
another model: every page is checked for the same model and version, and a page counts as the manufacturer only when the
model says so and its address is confirmed for the brand (ADR-110); otherwise two sites are needed. One shop against the manufacturer does not
change the value; two shops against it make a dispute that more sources decide. Five is a starting number, the trial shows whether three
are enough. A value of one shop, or a dispute, is not taken; nothing is guessed. A person checks results afterwards and
confirms nothing beforehand, and a value a person corrected is never changed. For numbers ADR-124 is stricter.

Writing by itself is switched off for every field until a separate decision; a person puts proven values with a button.

### Different numbers are not taken [Approved, 2026-12-29]

Owner decision of 2026-12-29 (ADR-124). When proven numbers for one characteristic differ, none of them is taken: not the one
of most sites and not the one of the manufacturer. The field stays empty and a person sees every number with its sources. The
tolerance is a property of the characteristic, zero by default; a characteristic about safety may have no automatic tolerance.
Numbers within it are one value, stated by all their sites. Lists and yes/no stay under ADR-117. A number that is not proven on
its page disputes nothing.

A quote is read with the unit of the field and the common table of units (ADR-016): 7000 g proves 7 kg; 70 cm, 70 kg and 7000 mm do
not. A number without any unit counts only as written and only when no other word follows it («7 toys» is no weight). A field
without a unit takes the usual units of what its name measures.

**The quote of a model only finds the place; the value is read from the page.** A model may change a digit, cut off a sign, a unit
or half of a number, or drop a «not». So `EvidenceReader` takes the line of the page and:

- lets a model drop single words of a long quote, but not add or change any;
- reads a number whole: «1 250» is neither 1 nor 250, «5 kg 200 g» is 5.2 kg and neither of its parts, «1/2 in» is half an inch;
- keeps the sign: «-20 °C» is no 20; a dash that may be a minus proves nothing;
- takes zero only when it is written, or for an age said in words («from birth»);
- takes «1,250» only when other numbers of the page tell whether the comma separates decimals or thousands;
- passes over prices, times, names of models, deviations («± 5») and numbers of pieces («2 x 500 W» is no 2 W);
- reads a denial on the page (`DenialReader`): before, inside or after the quote, in the next cell of a table, in the heading of a
  list («not included: …»). For yes and no the clause and what is said of the thing right after it count, for an option only the words
  of the quote and those beside it. «Rain cover: no» proves no «yes», «rain cover: yes» proves no «no», and a «no» needs a denial or
  the answer itself. The same words elsewhere on the page, as in a menu, do not help. «Not suitable from birth» and «not 7 kg but 8»
  prove neither zero nor 7; a limit («not more than 9 kg», «not for children over 22 kg») and «not in stock» are no denial;
- refuses an option when the quote names exactly one option of the list and it is another one;
- wants the numbers of a text from the page as well.

What can be read in two ways proves nothing. Words of languages are data (`resources/data/evidence_words.php`), units come from the
common table; there are no rules for a trade, a brand or a site. Whether the right number was taken from a page with several is
still for the two models and the second site.

Measured without a paid request on the 33 products (2026-12-30): 3558 statements that counted before, 3548 of them with the saved
page, 10 with the quote only. 75 no longer prove their value. Two right values are lost: a «no» for rotation whose quote says
nothing about it, and «forward-facing» concluded from «reversible seat: no». The 4 errors stay: they are numbers a page really states.

### The best supported value [Proposed, 2026-12-31]

A proposal (ADR-126), chosen with `characteristics_rule` and on trial on the stand since 2026-12-31. It leaves ADR-124 for numbers as it is and changes only what
ADR-117 says of lists and of a single site:

- the manufacturer decides when it states exactly one value; otherwise the value that at least one and a half times as many sites
  state as all other values together;
- one site is enough only with an answer that has proved right on at least 5 different models: where two others agreed, at least 97 % of the
  single sites that gave it were right, every model counting once however many sites describe it (`FeatureMemory::single`). Never for safety. Otherwise the value is offered;
- an option with more details also has the votes of the one it contains, when at least two sites state it: «ISOFIX» does not deny «ISOFIX and seat belt»;
- a yes/no feature nobody mentions is **offered** as «no», when enough sites describe the product: silence is no proof. How often sites name the feature is learned
  from the products that have it (`FeatureMemory`); for a characteristic marked as safety silence says nothing;
- different numbers are not taken. The best supported one is offered to a person in one click, for safety none is offered.

**Measured** on the 33 products (18 strollers, 15 car seats) on the saved evidence with the sites of 29 brands confirmed by hand in a
copy, without a paid request:

| Rule | Strollers, required filled | Car seats, required filled | Checked values right | Wrong |
|---|---|---|---|---|
| In force, ADR-117 and ADR-124 | 152 of 306 (50 %) | 187 of 315 (59 %) | 129 | 4 |
| First form of ADR-126: any single site and silence are enough | 222 (73 %) | 254 (81 %) | 155 | 4 |
| ADR-126 before the size of a part had to be named | 179 (58 %), 68 more offered | 216 (69 %), 48 more offered | 150 | 4 |
| **ADR-126 as it is now** | 173 (57 %), 74 more offered | 216 (69 %), 48 more offered | 150 | 1 |
| First form, sites that contradict themselves left out, ADR-128 | 225 (74 %) | 266 (84 %) | 164 | 4 |
| First form, different numbers also decided by the sites | 245 (80 %) | 281 (89 %) | 181 | 10 |

- **One site.** Compared with at least two others that agree, a single site was right in 1,368 of 1,505 cases (91 %), two agreeing ones in
  98 %. Judged by the characteristic, trusted single sites were right in 95.7 % of 302 cases; judged by the answer, in 97.7 % of 514: «yes,
  it folds» is safe, the kind of the wheel is a guess. Counted by models and not by sites (since 2026-12-31): 98.6 % of 349, and twenty
  shops with one product teach nothing. Every product was judged by what the others teach.
- **Silence.** None of the 14 values «no» taken from silence could be checked, and about 5 of them were probably «yes».
- **The settings of a field.** No numeric field had a mark of safety, so limits of age, height and weight were treated as any number. With
  8 marks no number about safety is offered while sites disagree. Words of other measures (the carrycot, the frame, the seat unit)
  settled 4 numbers; 3 could be checked and were right. A tolerance of 2 % would add 5 values of 621 and let the order of pages choose
  between 5.9 and 6 kg, so it stays 0 %.
- **What a number means** (`NumberMeaning`, under every rule). A number that stands on the page is still no proof when the page calls it the
  other end: «up to 105 cm», «≤ 13 kg», «40–105 cm», «to 12 years (150 cm)» say nothing about the least height or weight. The end a field keeps
  is read from its name; a field without an end refuses one only when another field of the product keeps it («max. 22 kg» of the child
  is not the weight of the stroller). The same holds for a size of the folded thing or the package, by the line or the heading above it, and for
  «from birth» beside words of another measure. The words are data (`resources/data/number_words.php`). Measured on the ranges of the car seats: of 540
  exchanged bounds 393 were taken as proven before and 4 are now, while 516 right ones are proven instead of 509. On 33 ranges of the saved pages that
  nobody had quoted: 64 of 66 exchanged bounds before, none now, and the same 64 right ones.
- **What was measured** (`MeasuredPart`, since 2026-12-31). A field may ask for a size or a weight of a part or of a state («width of the
  chassis», «suction power» against the power of the motor). Its name says so: words are left after the type of the product and words for the whole thing.
  Then a number is a proof only when the page names that part, and the value is proven by the manufacturer or by two sites that name it. A
  number without the name still contradicts, and the question shows its words («something else is measured here, or it is not said what»). One
  field of the 33 products was affected: 3 wrong widths are no longer taken, 1 right one stays, 3 without a reference
  are offered instead. No list of products or fields is behind it; the cases of the test are also cables, vacuum cleaners and packages.
- **Searching the opened pages once more by code** was tried and is not built. Any number of a field: 146 found, no right new value, more
  noise. Ranges already found elsewhere: when the page has to name what the range is one of, no value more is proven; without that
  condition «0–13 kg» of a group or the width of a thing would become a proof about the child.
- The order in which pages are read decides nothing: of values with equal support the same one is always chosen.
- The columns «Checked values right» count all compared fields of a product, required or not; a table by attribute counts the required ones.
- The wrong value that is left is a lowest age: every saved page says 6 months, the reference says from birth, which holds with a carrycot. No rule can see a
  contradiction that no page states; a person decides. The three wrong widths before were off by at most 1.5 cm. Two wrong countries
  of brands were taken from shops before the card of the brand became the only source; the cards were filled by hand in the copy.
- A shop often fills its filters with other numbers than its text («height up to 74» beside «40 to 83 cm»). Such a site proves
  neither number. Leaving it out (ADR-128) gives 15 more required values, 9 of the 19 new ones could be checked and all were right.
- The last row is not proposed: it adds wrong weights and a wrong age, because shops measure another configuration.
- No product had every required characteristic under the first three rules, two had under the last. The norms of ADR-097 are not reached.
- Tried and not built, as nothing new came of it: reading the tables of pages by code, finding more pages through the site maps of
  shops, learned phrases, learned reliability of shops.
- What stays empty: facts nobody publishes (the angle of the backrest, hand luggage), options of an attribute that do not exclude
  each other, numbers of different configurations, old models with few pages.

### The second search [Proposed, 2027-01-01]

A proposal (ADR-131), built. Until then the second search looked only for fields nobody stated; a value of one site never got its second one.

- **What is searched**, in this order: fields nobody states, values of one site, options on which the sites are divided. Different numbers
  are not searched: under ADR-124 a person decides however many pages agree. The search is not told what was found, so that it
  does not bring only pages that agree, and the rule of proof stays the same.
- **Where.** Besides the earlier searches: the barcode in the country where it was registered (GS1 prefix, `VoiceMarket::ofBarcode`) and in
  English, and the name with the word for characteristics in the language of that country. Catalogues there keep tables with fields
  that shops of the home country leave out.
- **A side of an option.** «EVA» names «EVA / plastic» and no other option, so its quote is no proof of «Polyurethane». A side that
  two options share, a part of a longer word and sides without words say nothing.

**Measured** on the 33 products with the saved pages, the confirmed sites of 29 brands and 242 more addresses found by hand with such
searches in an ordinary search engine (half of them opened; 214 statements with exact quotes on 69 pages, all checked by the same code):

| | Before | With the further pages |
|---|---|---|
| Required filled, ADR-126 | 388 of 621 (62 %) | 421 (68 %) |
| The same with values offered for one click | 510 (82 %) | 526 (85 %) |
| Required filled, rule in force | 352 (57 %) | 379 (61 %) |
| Compared with a reference: right, wrong | 148, 1 | 154, 0 |

- This shows what the pages of the internet can give: the pages were chosen and the quotes copied by hand.

**The paid run of 2027-01-01** on the same 33 products: the platform searched, opened and read by itself. It was asked for the same fields
and counted by the same code as the run of 2026-12-27.

| | First run, 2026-12-27 | Second run | Both together |
|---|---|---|---|
| Required filled, ADR-126 | 388 of 621 (62 %) | 378 (61 %) | 411 (66 %) |
| The same with values offered for one click | 510 (82 %) | 500 (81 %) | 522 (84 %) |
| Required filled, rule in force | 352 (57 %) | 352 (57 %) | 378 (61 %) |
| Compared with a reference: right, wrong | 148, 1 | 133, 1 | 146, 0 |

- **One run is no better than the other.** The wider search opened more pages, yet half of the pages read in the second run were new ones: every search
  finds others. So nothing a page has said is thrown away, see [the next section](#evidence-is-kept-page-by-page-approved-2027-01-01).
- **One wrong word of a model emptied a field for a whole type.** The safety standard had no value in any of 15 car seats, though in 14 of them two or more read
  sites name it. The likely cause is the passport of the field: when it says «result of a laboratory», a result counts only if the name of the field names
  the laboratory. Now the code checks that at once, and a field that names no laboratory is an ordinary characteristic. Checked by a test, not by
  another paid run.
- The search service may return addresses of the search engine instead of pages. They all look like one site, so they are left out.
- The last 25 addresses gave no value more: the free internet is used up for these products. The code alone, without new pages, changes no value.
- The second model is still not asked about a value of two sites: in the trial it never contradicted one of them, only the words of the label differed.
- What stays open, 200 fields: 71 numbers the sites state differently, 49 of them limits of safety; 105 values are offered for one click (19 of those numbers among them); for 34 fields nothing was found (the angle of the backrest, hand luggage).
  The norm of 95 % is not reached by searching the internet.

### Evidence is kept page by page [Approved, 2027-01-01]

ADR-132, built and approved by the owner. The danger is not an empty field but a filled one that is wrong: nobody looks at it again.

- **What is kept.** For every page: the product, the goods it was read for, the fields it was asked about, what it stated and with which words
  (`product_characteristic_pages`, `PageTestimonies`). A search begins with all of it, adds its own pages, and the value is decided anew
  from everything. A site that contradicted once goes on contradicting, one that proved goes on proving, a new rule is applied without a new search.
- **The goods, not the card.** Evidence is found by barcode, article and the words of the model, also those after a comma («…, Gen 2»). After a change of the model in the same card the old
  evidence is not used and an unfinished result of the old model is not saved; with the old model back it is there again.
- **Words must say the answer** (`QuoteCheck`). That a quote stands on the page does not mean that the conclusion follows from it: «perfect for a holiday» is no hand
  luggage. Code recognises words that name the answer; every other quote is shown to another model, which sees the quote and the conclusion and nothing else.
  Only one clear verdict for the number of the quote counts: none, two, or one for a number that was not asked leave it unchecked. A value found under an
  older version of this check is not put by the common button, it waits for a person or a new search.
- **What fails the check still contradicts.** Words nobody has checked, and refused ones about a number or safety, prove nothing, but a value is taken only when it wins
  with them on the other side. Otherwise a refused «from birth» would leave a wrong «6 months» without a contradiction.
- **The place of production** is proven only by the manufacturer: shops copy the country of the brand. **A laboratory result** needs the name of
  that laboratory. **A guess** that a field does not concern the product hides no required field and is asked again.

**Measured** without a paid request on the saved pages of both runs, 33 products, 621 required fields. All 450 values taken before were read by eye beside
their quotes: no wrong number was seen; what was wrong or unsupported were choices, yes/no answers and countries of production. Then 2,044 different quotes
that code cannot recognise were judged by hand: 193 (9 %) do not say the answer. These judgements stand here for the second model.

| | Every quote believed | Only quotes that say the answer |
|---|---|---|
| Required filled, rule in force | 383 (62 %) | 370 (60 %) |
| Required filled, ADR-126 | 412 (66 %) | 399 (64 %) |
| The same with values offered for one click | 521 (84 %) | 503 (81 %) |
| Compared with a reference, ADR-126: right, wrong | 147, 1 | 145, 1 |

- The unsupported values found by eye are no longer taken, with one exception: a stroller sold in several sets is «2-in-1» for most shops.
  The wrong value of the last row is the name of an option («3-in-1»), not a fact about the product.
- When the second model refuses every quote, 6 compared values were wrong before refused words could contradict and 2 are now, both of them less exact names
  of an option. A failure of the check mostly empties fields; it is no proof that what remains is right.
- The second run read 285 pages instead of 431, because the others were known.
- The same answers give the same value in any order of pages; a test proves it. The two runs replayed the other way round gave 402 and not 412, because a page read in both
  was read once, by the other run, and a model does not read a page twice in the same way.
- No product has all required fields. The norms of ADR-097 are not reached, and 145 compared values cannot prove «at most 5 errors in 1,000»: about 600 checked ones without an error are needed.
- **The real second model**, asked about the same 2,044 quotes for $0.49. With 120 quotes in one request and only the supported ones listed in the answer it refused 20 of 97 plainly
  written answers. With a verdict for every quote and 40 in a request it refused 9 of them and caught as many wrong conclusions, so this is how it is asked now.
  On the 1,924 quotes that were not used for this change it caught 146 of 170 unsupported conclusions (86 %) and refused 167 of 1,754 supported ones (10 %).
- **The same products with its answers**: 394 of 621 required fields under ADR-126 (63 %), 500 with the offered ones, 145 compared right and 1 wrong. Of the 24 values that only
  unsupported quotes had carried, 22 are no longer taken. The check does not fill more fields; its price is 18 fields of 412.
- The judgements by hand are those of one reader and are strict: part of the 24 missed ones («for newborns» as age 0) can be defended.

**Where it comes from.** Knowledge-Based Trust of Google keeps what every source says apart from how it was read and decides from all of it together; it found far more
errors of reading than of the sources ([paper](https://arxiv.org/pdf/1502.03519v1)). Of claims with an exact quote 21–66 % were not fully supported by it, and a separate
judge that sees only claim and quote is recommended ([paper](https://arxiv.org/pdf/2609.15964)). Akeneo lets a person approve values of AI and marks them; sources
of single values are not described in its help ([help](https://help.akeneo.com/ai-enhanced-enrichment-in-the-pim)).

**Next, not built:** a random sample of the values written without a person is shown to an employee, a few a day. When the errors of a field exceed the norm,
the field is not written any more until somebody has looked. This is the only way to learn the real share of errors and to keep knowing it.

### When the work on the search stops [Approved, 2027-01-01]

ADR-133. The search for characteristics stays an assistant of the employee, and its development ends here. The norms of ADR-097 stay and are not reached:
95 % of the 33 products (32 cards) need at least 600 of 621 required fields, 394 are proven and 500 with the offered ones. Another prompt on the same pages
cannot close this.

- Sources are collected once for the exact goods and used again for characteristics, descriptions and SEO.
- The common button puts only values proven for these goods under the rules of today, only into empty fields. Disputed values are questions, gaps stay visible,
  what a person has corrected stays.
- No new paid search over the same data, and no settings, dictionaries or algorithms for one category.
- Work is taken up again only for an error that can be reproduced, or for a gain measured on a copy: the same products, fields and rules, more right
  values, no more errors, no critical one. New documents that come with ordinary work need no development.

### What a page may prove [Proposed, 2026-12-27]

A proposal (ADR-120), built in the trial command and waiting for the owner. It replaces the answer "the same product or not"
of the trial and, together with the confirmed sites of a brand (ADR-110), the check of the address in ADR-117.

| The page is about | What is taken from it |
|---|---|
| exactly this model, also in another colour, its manual | every characteristic |
| a set with it, or a part of it | what is said about the product itself |
| another thing that fits it (an adapter, an accessory) | only whether the two work together |
| a test in which it has its own result | only that result |
| another version or generation, anything else | nothing |

- The model gives the role; **code decides what the role allows**. For a page about another thing the quoted words must name
  exactly this model: "Runner" is not "Runner 2" or "Runner Pro", a year is not a version. The words of other versions are
  learned from the names of the pages about them ("Runner Carbon" makes "Carbon" a version of this model), so no list grows;
  a page taken for the product whose name carries such a word is treated as another version.
- **The result of a laboratory counts only for the field that names this laboratory**, on whatever page it stands.
- Which characteristics are about compatibility or a test is said once per search for the fields of the product type. Nothing
  about a trade is written in code.
- A page that does not name the product never proves "does not fit".
- **The manufacturer is only a site confirmed for the brand** (`OfficialPages`). Until brands keep such sites, nobody is the
  manufacturer and a value needs two sites.

**Measured 2026-12-27** on 30 products of 5 trades, 802 pages already found, without writing anything. Compatibility was read
from accessory pages for 8 products and was right for all 8; for one of them the answer was found nowhere else. The new sorting
returned 23 pages of the product or its set that had been thrown away and closed one more field. Of the sites the old rule called the manufacturer,
more than half had no proof, among them a shop and a review site. The gain in filled fields is small (two of 591), the gain in proof is larger.

An old address of a manufacturer may lead to the page of the next generation, so the name is read on the page. Pages that
answer with a check against robots are not opened by force: they stay unread.

### Which value is taken without a person [Proposed, 2026-12-27]

A proposal (ADR-121), built only as a comparison (ADR-122). **Measured** on the same 30 products (591 characteristics) by what the pages say about each value:

| Values found | Characteristics | Checked by hand | Wrong |
|---|---|---|---|
| the rule of ADR-117 alone: the manufacturer or two sites, no equal rival | 355 | 154 | 4 |
| nobody disputes it, also from one site, a second model confirmed the quote | 465 | 198 | 1 |
| disputed, the chosen value stands on two sites or more | 45 | 12 | 0 |
| disputed, the chosen value stands on one site or none | 40 | 17 | 3 |

- The second and the third row (510 of 591) are taken; the last 40, a little more than one per product, go to a
  person with both quotes. Three of the four known errors are among them.
- Two sites alone are not safer: shops repeat a simplified value ("ISOFIX" without the support leg) and each other's errors.
- Searching the 40 disputed values again (81 searches) corrected one value and broke two where shops outvoted the manufacturer,
  so the second model must be told which site is the confirmed one, and a further search is no cure by itself.
- Planted pages that say "does not fit", name another version or speak of another accessory were never read as "fits" (10 pages,
  three readings each).

The rule was found on the products it is measured on. It is tried on new ones before it is used.

### Who the manufacturer is, and what a number measures [Proposed, 2026-12-26]

A proposal (ADR-118), not approved, except for the site of the brand: since 2026-12-27 a page is the manufacturer only on an
address that is confirmed for this brand and the category of the product (ADR-110, ADR-111). That replaces the check in ADR-117.

**Why.** A check of the trial code showed what the address of a site and a quote cannot prove: a shop with the brand in its
address passes for the manufacturer; a quote "7 kg" may be the weight of the package; a page may describe another version.
Counting sites does not cure it: shops repeat each other, also in errors.

1. **The official site of a brand is established once per brand and kept** with its evidence: the register of the barcode
   owner (GS1), a public register of official sites, the legal notice of the site itself. Until then a page the model calls
   the manufacturer is one site like any other, and the rule is two sites. The answer serves every later product of the brand.
2. **A second, cheap reading without the internet, only for values about to be confirmed**: it gets the field, the product
   with its version and the quotes, and answers whether the quote states this field of this very product. It replaces the
   look of a person, not the search. Whether it is needed is measured on planted wrong cases.
3. **A dispute is searched further by itself** with the specification or the manual; a person sees only what still blocks
   the transfer after that.
4. **Obvious copies only**: one registered domain is one site (built). No detector of rewritten texts.

Not part of it: a list of brand sites common to all shops (ADR-108 keeps it out; the answer is kept per shop).
