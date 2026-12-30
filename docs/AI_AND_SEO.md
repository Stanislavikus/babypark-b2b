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
  marks a disputed translation: products of the type wait until a person clears it. Brand and model are never translated.
- **Words of the shop** (`values`) are recognised in the language of the original and have one of three treatments:
  translate (patterns, materials, descriptive words), keep as written (brands, collections, maker's colours) or service note
  (removed from the name and shown as removed). There is no rule "Latin letters are not translated". A word may name the field
  it belongs to, so the same value read from the field is not repeated. **Units** (`units`) work the same way; common ones are
  built in, a shop adds its own.
- **Unrecognised words** stay in the name of the original language and are listed on the dictionary tab. Other languages are
  not composed until the word is translated (`words_untranslated`): a characteristic is never lost silently, whether or not
  names repeat. AI may later classify only this remainder, after a separately approved paid test.
- **Equal names** of different products are a warning with the reason, not an error. Names are not required to be unique, and
  no SKU or id is added to tell products apart.
- **One parsing result.** `NameParser` returns `NameFacts` (type, model, colour, measures, values, removed notes, rest).
  Filling of fields, characteristics and descriptions must read this result, not parse the supplier name again.
- **Type of a product** is a dictionary word at the start of the name; Latin words may stand before a Cyrillic type. The
  Magento attribute set is too coarse for this and is not used as a guess.
- **Colour has two meanings.** The supplier colour is taken exactly as written («Petrol Blue», «SHEA»). The filter colour
  is a separate dictionary value (`base` of a shade). An unknown Latin name keeps its spelling in all languages and waits for
  a check. The colour field is only compared with the name, unless the shop marks it as reliable (`trust_color_field`);
  a value found only in the field never enters a name. Colours of several variants stay out of the common name.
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

`ProductPreparationService` runs after every reading of a source and fills drafts created after the shop switched it on
(`prepare_since` of the names settings). It uses the version in force, never a draft.

- **Category:** a row of the types dictionary names a category of the shop. It is filled only when it is empty.
- **Brand:** an active brand of the shop found in the supplier name, only when it is empty.
- **Name:** every language that can be composed, when the only remarks say where a part came from (`brand_from_name`,
  `model_from_name`, `color_unconfirmed`, `color_field_differs`). Any other remark leaves the name to a person.
- **Characteristics:** the model, the colour and every word of the values dictionary that has a field, only when the field is empty
  and the name passed the same check as above. A colour of a choice list is the filter colour of the shade; the platform list has
  the basic colours. A value missing in a list is left out, two values for one text are left to a person. A field of variants is
  filled only when the product has one variant. The attribute set of a channel needs nothing here: it follows from the category (CH-004).
- `product_preparations` keeps the values before and after. A field in it is never filled again, also after an undo.
- A name the source gave is stored as `import`; only a name typed by a person at the intake is `manual`.
- `php artisan products:prepare {ids}` shows what would be filled, `--apply=<user>` writes, `--undo=<user>` takes it back.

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
- Numbers are checked by `NumberCheck`, without a model. A number that stands nowhere in the data leaves the text out. A number with
  another unit («7 г» instead of «7 кг»), or one that stands with another characteristic («Вага коляски 22 кг», where 22 kg is the
  weight of the child), does not: the text waits with a remark, "accept all checked" passes it by and the console command does not
  write it. This holds also when the weight of the pushchair is not filled: the words beside a number have to name its own
  characteristic, and what the shop knows but this product lacks competes for the words too. A minus belongs to the number,
  whatever stands before it. A limit in the text must be the same one as in the data: «від 22 кг», «понад 22 кг» and a plain «22 кг» wait for a
  person when 22 kg is the most (`other_limit`). The limit is read from the value, or else from the name of the characteristic. The names of the characteristics come from the shop, so where one has no
  name in the language of the text, its number waits for a person. Words without a number are not checked against the facts.
- Also checked here, not by the model: no word in the letters of another language except names, the brand once in a title, length limits, no foreign markup (the platform
  builds the HTML). A text that fails is left out with a reason.
- Fewer than 3 characteristics: only the meta title is ordered, because other texts could only be invented or padded.
- The texts are kept in `product_preparations` and are taken back by the same undo as the other prepared values.
- `php artisan products:write-texts {ids}` shows what is missing and the highest cost, `--pay` sends the requests, `--apply=<user>` writes.
- Not built: use of keywords (waits for real demand data), writing for new products by itself.

### Settings, list, card and texts per channel

Mock-ups accepted by the owner on 2026-12-27 (ADR-048, ADR-049, ADR-053, ADR-054, ADR-059).

- **One list of rules** (`ContentRule`) for the list of products, the card and the settings. A rule that is not ready is shown
  grey with «Незабаром» and is refused by the server too.
- **Who decides** (`TextRules`): every rule is inherited on its own; the level nearest to the product wins: product, brand,
  category (then its parents), channel, shop, platform. The card shows the result and where it comes from. The rules of a channel
  count only when a text is written for that channel.
- **Texts for buyers follow the same rules.** «Що кажуть покупці» and «Питання та відповіді» are switched on and off here, without
  the level of a channel, because every channel gets the same text. How they are prepared is set in `ManageReviews` and
  `ManageQuestions`. Both come from one work, so at the start there is one choice, «Відгуки та питання покупців», with its own
  price. With "follow the rules of each product" a product that wants neither text is not collected and not paid for. Where a rule
  is off, the automation puts no new text into the card; a person still can.
- **Named sets** (`TextSettings`, screen `ManageTexts`) hold differences only and are given to brands, categories and channels. One
  brand, category or channel belongs to one set. The settings have versions like every process; saving starts nothing.
- **Start** (`ProductTextActions`, `TextWork`): the person chooses rules, languages and the channel and sees the number of texts and
  the highest cost before anything is paid. At most 200 products at a time, one product per step of the queue. A product leaves
  the list before it is paid for, so it is never paid for twice. A spending limit or a missing model stops the whole run.
- **The window is an agreement.** The start is refused when more texts or a higher cost are needed by then than the window has
  shown. The run keeps its texts by product, field and language and the sum (`ordered`, `agreed_usd`): what is needed only later is
  not written, and a request that does not fit into the rest of the sum is not sent. A shown sum is rounded up to a cent.
- **A text is as old as its data.** Every proposal keeps a hash of the names, brand, category and characteristics (value, name and
  unit) it was written from. After a change of them, also one made while the model was writing, it cannot be accepted, neither alone nor with others. It
  says why, and a new one may be ordered; nothing is ordered and paid for by itself. The same holds when the
  shop has switched off the language or the own texts of the channel. A text of a channel also keeps hashes of the common texts the
  model was shown (`other_texts`), and a change of one of them holds it back too. The channel is looked at once more before every
  request: switched off in the meantime, it ends the run and nothing more is paid for.
- **Decision** (`ReviewProductTexts` or the card): a proposed text reaches the product only when a person accepts it, and only while the text it would
  replace is still the same. "Accept all checked" takes texts for empty fields only, and only those of the list as it is filtered.
  Accepting chosen texts first says how many replace a text or have a remark. An accepted text can be taken back as long
  as nobody has changed it.
- **Texts of a channel** (`ProductChannelText`, `ChannelTexts`): one row per product, channel, field and language. They are laid over the common texts
  when the product is checked for that channel or sent to it, also to its store views. Without a row the channel gets the
  common text. A change makes only this channel check the product again. The model gets the common text to say it in other
  words, and the wishes of the channel, which never allow a new fact.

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

Owner decision of 2026-12-26 (ADR-108). Nothing is built yet. It extends AI-005 and uses the field matrix (CAT-005), the product
types (CAT-004), the mappings of a channel (CH-006), the table of a channel (CH-001), the import of a file (CAT-011), the reading
back from a channel (CH-009) and `AiGateway` (AI-001). There is no second table, list of fields or mapping.

**Eight rules**

1. **Passport of a field**, once per field: its meaning, its unit (ADR-016), whether it belongs to the model or to the variant,
   where its value comes from (the accounting system, the brand, the manufacturer, a rule of the shop), whether it is about
   safety, and when it does not apply. AI proposes the passport, a person looks through the list once.
2. **Code first, a model second.** Ready tables of a page (variants with their articles, structured product data, tables of
   characteristics) are read by one reader for the common formats. A model reads only the free text that is left.
3. **A product is known without a barcode too**: by its barcode, or by its brand and the article of the manufacturer when the
   colour and the size agree. An article of a supplier may differ from the article of the manufacturer; leading zeros are kept.
4. **Once per model.** Common characteristics are read once and serve every colour and size; differences stay on the variant
   (CAT-002). Another set or generation is another model. What was read is kept per shop and read again when the page changed.
5. **The right to write by itself is given per field.** Before it is switched on, the platform checks itself on products whose
   value is known. A field whose share of errors rises above the limit loses the right by itself. Fields about safety never get it.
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
the transfer needs, as one question per cause (ADR-042); data about safety, as one action for the shown list of identical
versions (ADR-095). Missing: an optional field with a weak or disputed source stays empty without a question.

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
