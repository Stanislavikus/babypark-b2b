# Capability registry

What the platform already has. Look here before any concept, mock-up, task or code.
One row = one capability. Extend the row you find; add a row only when none fits. Any capability may read the data of another.

- **ID** is permanent. A row that is no longer needed gets the state `retired`; its number is not reused.
- **State**: `planned` (rules decided, no code), `preview` (works, changes no products), `built` (in `develop`),
  `verified` (built and proven on a real target system, the proof is in the linked text), `retired`.
- **Data** is written only by its owner: a model stands in one row. **Uses** names the rows whose data or service this one reads.
- **Decision** links the approved behaviour: `ADR-…` is in [DECISIONS.md](DECISIONS.md), the rest is a direct link. `GAP` means that
  the text is missing. What exists is then still in force: write the decision down, do not design it again.
- **Checked before adding** is required for every row that did not exist on 2026-12-24: which rows were looked at and why they
  could not be extended.
- `tests/Unit/CapabilityRegistryTest.php` fails when a screen, a model or a service folder is missing here, or a name or link is dead.

## Current work

Everything that is decided but not finished, or not decided yet. What is not listed here is either built or not planned.
The test fails when an unfinished capability or decision is missing here, and when a finished one is still listed.

| Open | Today | Next step | Not allowed until then |
|---|---|---|---|
| CAT-003, ADR-021 | Groups of variants are proposed on a screen | The owner decides on a scheme of merging and splitting | Merging or splitting products |
| AI-003, ADR-014, ADR-105 | Names are composed and compared on a screen. Filling the category, brand, name and stated characteristics of new drafts from a source is built and switched off; the parsing result is not stored | The owner looks at the result on the test products and permits it or not | Switching the filling on, writing composed names into other products |
| ADR-035 | The approved name reaches a card in preparation by a button. Sending names of new products without the button is built and switched off | The approved trial on a few named cards, then the owner permits it for all or not; then offer a later name of a prepared card to the employee in Odoo | Switching the automatic return on, overwriting the name of a prepared card |
| AI-005, ADR-024, ADR-093, ADR-094, ADR-095, ADR-097 | A person confirms every category and value. The table of the channel compares and accepts categories and sets, without AI | The owner checks the branch with stage 1, then proposals for values and a pilot | AI or a new rule accepting by itself, paid requests |
| ADR-108 | The way of filling characteristics and filters is approved. Nothing is built; values have no stored source and the channel does not keep which attributes are filters | A trial on test products without writing, then 100 new products and a second test shop of another trade | Writing found values into products, deleting test values |
| ADR-026 | One button accepts exact categories and sets of a channel, with an undo. Fields and values are still confirmed one by one | The same for fields and values, then a pilot of accepting without the button | A rule accepting by itself |
| AI-004, AI-007, ADR-052 | Keywords work on demonstration data. Descriptions and meta texts are prepared from the list and the card, for all channels or for one, and wait for a person. Tried on test products: titles are filled, descriptions wait for real characteristics | A paid trial on a few products with real characteristics; then the length of a description that counts as complete (200 words now, the writer writes less); real keyword data | Writing texts of new products by itself, paid requests without a person who starts them |
| ADR-106 | An empty value no longer erases a value in Magento | The owner approves the rule; then an explicit order to erase | Sending an empty value |
| ADR-107 | Texts for the store views of Magento are built with a screen of languages, switched off | Certification on a `B2BTEST-*` product, then the owner permits it | Saving the languages of a channel with real products |
| ADR-048 | Texts per channel are built | Mock-ups for images per channel | Images per channel |
| ADR-099 | Completeness of data and for SEO stand side by side in the table of a channel | The owner decides on the number of reviews and its source | Reviews inside a percent of completeness |
| AI-006, ADR-100, ADR-101, ADR-112 | The summary of reviews and the questions have their own settings, three modes and a trial. In a trial nothing goes into a card by itself. Nothing is mapped to a channel | The owner permits the sum of a trial on the stand and checks the results; then a separate switch of transfer per field and channel, with an order to take our own text away | Showing the summary or the answers to buyers |
| ADR-114 | Every question has a source that can answer it, and a second look checks the answer. Texts and voices against were repeated on five models and are sound. Two defects of the answers found there are corrected: a unit in the name of a characteristic was overlooked, and an empty characteristic was not offered to be filled | The owner permits a short repeat of the questions of two products; then a decision about ADR-114 | Automatic mode for questions |
| ADR-115 | Collecting, analysing and putting texts into cards are three separate steps with filters by stock, category, brand and state of reviews | The owner permits a sum for the first collection; then an order that takes our own text away, and a certification of the two fields on a test product in Magento | Paid collection without a permitted sum, sending texts to a shop |
| ADR-113 | The next stage of reviews and questions is approved with its order. Nothing is built | After the launch (ADR-115): rules for categories by the mechanism of settings that exists (AI-002), then the choice of products, the order of unanswered questions and the check of the finished text | Renewal that pays by itself, sending texts to a shop |
| ADR-016 | A numeric field has a unit, a tolerance (0% at first) and a mark of safety. Nothing fills values by them yet | The search for characteristics reads them: disputed numbers stay empty; then the questions of buyers take the unit from the field; then the [approved plan of automation](02-ATTRIBUTE_DICTIONARY.md#automation-of-units-and-tolerances-approved-not-built), which does not hold up the collection of reviews | A second list of units, a tolerance common to all fields |
| ADR-019 | The archive of originals is not built | Approved, no date set | Another solution for the same need |

## Catalogue

| ID | Capability | State | Screen | Code | Data | Uses | Decision | Checked before adding |
|---|---|---|---|---|---|---|---|---|
| CAT-001 | Products: card, list, draft, lifecycle, "Стан даних" | built | `ProductResource` | `Services/Catalog`, `ProductListDataStateService` | `Product` |  | [contract](reviews/MASTER_PRODUCT_WORKSPACE_IMPLEMENTATION_CONTRACT_2026_09_30.md) |  |
| CAT-002 | Variants and the choices a buyer makes | built | `ProductResource` | `ProductVariantStructureService`, `ProductVariantIdentityMutationService` | `ProductVariant`, `ProductVariantAxis` |  | [alignment](reviews/MASTER_PRODUCT_VARIANTS_IMPLEMENTATION_ALIGNMENT_2026_10_01.md) |  |
| CAT-003 | Variant groups: proposals from separate cards (preview, changes nothing) | preview | `ManageVariantGroups` | `Services/Catalog/VariantGroups` | `VariantGroupRejection` | AI-003, AI-002, CAT-002 | [Variant groups](03-DOMAIN_MODEL.md#variant-groups-rules-and-preview-resolved-for-stage-1--2026-12-24), ADR-020, ADR-021 |  |
| CAT-004 | Completeness by product type, types and field groups | built | `ProductResource` | `Services/ProductStructure`, `ProductCompletenessService` | `ProductType`, `AttributeGroup`, `ProductTypeFieldPlacement`, `ProductTypeGroupPlacement`, `ProductActiveOptionalGroup` | CAT-005 | [contract](reviews/PRODUCT_STRUCTURE_UX_AI_IMPLEMENTATION_CONTRACT_2026_09_13.md), ADR-015 |  |
| CAT-005 | Product fields and their values; the unit and the tolerance of a number, the only table of units | built | `FieldDefinitionResource`, `FieldMatrix` | `Services/Fields`, `MeasureUnits`, `MeasureConversion` | `FieldDefinition`, `FieldBinding`, `ProductFieldValue`, `VariantFieldValue`, `CustomerFieldValue` |  | [dictionary](02-ATTRIBUTE_DICTIONARY.md), ADR-010, ADR-016 |  |
| CAT-006 | Texts per language and who wrote them; texts of one channel | built | `ProductResource` | `Services/Localization`, `ChannelTexts` | `ProductLocalizedValueProvenance`, `ProductChannelText` |  | [Multilingual](03-DOMAIN_MODEL.md#multilingual-product-content-resolved--2026-12-13), ADR-012, ADR-048 |  |
| CAT-007 | Categories of the platform | built | `CategoryResource` | `CategoryTreeMutationService`, `CategoryBulkAssignmentService` | `Category` |  | [architecture](reviews/CATEGORY_CLASSIFICATION_ARCHITECTURE_2026_10_07.md), ADR-030, ADR-031 |  |
| CAT-008 | Brands: name, logo, country, official site, sites for categories, addresses trusted as pages of the manufacturer, search for this data | built | `BrandResource` | `BrandManager`, `Services/Catalog/Brands`, `BrandLookupService`, `BrandSourceRegistry` | `Brand`, `BrandSource`, `BrandLookup` | AI-001, CAT-007, CAT-010 | [brand](reviews/MASTER_BRAND_ENTITY_2026_10_07.md), ADR-022, ADR-110, ADR-111 |  |
| CAT-009 | Tags | built | `TagResource` | `TagManager`, `TagBulkAssignmentService` | `Tag`, `ProductTag` |  | [DEC-013](CANONICAL_PRODUCT_FIELD_REGISTRY.md#dec-013--tags-remain-a-relation-backed-product-classification-capability) |  |
| CAT-010 | Photos and media library | built | `MediaAssetResource` | `Services/Media`, `ProductMediaMutationService`, `VariantMediaMutationService` | `MediaAsset`, `ProductMedia`, `VariantMedia` |  | [assets](reviews/MASTER_ASSETS_V1_CORE_2026_10_08.md), ADR-019 |  |
| CAT-011 | Import from a file, remembered column names | built | `ProductResource` | `Services/ProductImport` | `WorkspaceImportAlias` |  | [dictionary](02-ATTRIBUTE_DICTIONARY.md), ADR-017 |  |

## Sources (where products come from)

| ID | Capability | State | Screen | Code | Data | Uses | Decision | Checked before adding |
|---|---|---|---|---|---|---|---|---|
| SRC-001 | Any external source: records, cursors, conflicts | built | `ManageOdooDataSource` | `Services/Sources`, `Services/Sources/Records` | `DataSource`, `SourceRecord`, `SourceSyncCursor` |  | ADR-030, ADR-032 |  |
| SRC-002 | Odoo: connection, reading, intake queue, automatic intake | built | `ManageOdooDataSource`, `OdooNewProductsQueue` | `Services/Sources/Odoo`, `OdooAutoIntakeService` |  | SRC-001 | ADR-032, ADR-033, ADR-034 |  |
| SRC-003 | Return of the approved name and status to Odoo | verified | `ManageOdooDataSource` | `Services/Sources/Odoo/Write`, `OdooNameWriteBackService` | `SourceWriteOperation` | SRC-001, CAT-006 | [name to Odoo](03-DOMAIN_MODEL.md#approved-product-name-is-returned-to-odoo-resolved--2026-12-21-confirmed-2026-12-23), ADR-035, ADR-037 |  |
| SRC-004 | Categories of a source | built | `CategoryResource` | `Services/Sources/Categories` | `SourceCategory`, `ProductSourceCategory` |  | ADR-030 |  |
| SRC-005 | Brands of a source matched to ours, "not a brand" | built | `ManageOdooBrands` | `OdooBrandMappingService` | `SourceBrandMapping` | CAT-008 | [brand](reviews/MASTER_BRAND_ENTITY_2026_10_07.md), ADR-022 |  |

## Channels (where products go)

| ID | Capability | State | Screen | Code | Data | Uses | Decision | Checked before adding |
|---|---|---|---|---|---|---|---|---|
| CH-001 | **Daily work with products of a Magento channel**: table, readiness, problems by product and by cause, comparison and acceptance of proposals, corrections of many products by level with history and undo, filters, bulk category and set, transfer | built | `ManageAdobeProductsChannel` | `ProductChannelWorkbenchReadService`, `ProductChannelWorklistPresentationService`, `ProductChannelReadinessReadService`, `ProductChannelTransferEligibilityService`, `ProductChannelProblemReadService`, `ProductChannelProposalReadService`, `ProductChannelProposalConsistencyService`, `ProductChannelProposalAcceptanceService`, `ChannelCorrectionHistoryService` | `ChannelCorrection`, `ChannelCorrectionChange`, `ChannelProposalRejection` | CH-002, CH-004, CH-007, CH-008, CAT-001 | [contract §4](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#4-merchant-information-architecture), ADR-040, ADR-041, ADR-042, ADR-093, ADR-103 |  |
| CH-002 | Which products belong to a channel, and the rule for new ones | built | `ManageAdobeProductsChannel`, `ManageAdobeProductsExportSetup`, `ProductResource` | `ProductChannelSelectionService`, `SyncProductSelectionService`, `ProductChannelIntakeRuleService` | `SyncConfiguration`, `SyncConfigurationProductSelection`, `SyncConfigurationProductExclusion` |  | [contract §1](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#1-one-master-catalogue-channel-membership-is-a-projection), ADR-096 |  |
| CH-003 | What exists in Magento now, import from it | built | `ManageAdobeRemoteCatalog` | `RemoteCatalogScanService`, `Services/RemoteCatalog`, `Services/RemoteCatalog/Import` | `RemoteCatalogScan`, `RemoteCatalogSnapshot`, `RemoteCatalogSnapshotItem`, `RemoteCatalogSnapshotItemCategory`, `RemoteCatalogCurrentSnapshot` | CH-008 | [contract §6](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#6-remote-catalogue-projection-is-not-a-second-product-truth), ADR-018 |  |
| CH-004 | Category and attribute set of a product in Magento: rule, suggestion, exception per product | built | `ManageAdobeStructure`, `ManageAdobeProductsChannel` | `AdobeProductClassificationReadService`, `AdobeProductClassificationMutationService`, `MagentoCategoryMappingSuggestionService`, `ConnectorCategoryMappingMutationService` | `ConnectorCategoryMapping`, `AdobeProductTypeAttributeSetDefault`, `AdobeProductCategoryOverride`, `AdobeProductAttributeSetOverride` | CH-005, CAT-007, SRC-004 | [architecture](reviews/CATEGORY_CLASSIFICATION_ARCHITECTURE_2026_10_07.md), ADR-023, ADR-031 |  |
| CH-005 | Structure read from Magento: categories, sets, attributes | built | `ManageAdobeStructure` | `AdobeMagentoStructureRefreshService` | `AdobeProductCategory`, `AdobeProductCategoryAssignment`, `AdobeProductCategoryCatalogueState`, `AdobeProductAttributeSet`, `AdobeProductAttributeGroup`, `AdobeProductAttributeLineage`, `AdobeProductAttributeMaterialization`, `AdobeProductAttributeOptionLineage`, `AdobeProductAttributeSetMembership`, `ConnectorStructureRefreshRun` |  | [synthesis](connectors/adobe-commerce/MAGENTO_V1_STAGE2_STRUCTURE_RESEARCH_SYNTHESIS.md), ADR-044 |  |
| CH-006 | Mapping of fields and of their values | built | `ManageSyncFieldMappings`, `ManageSyncFieldOptionMappings` | `FieldMappingMutationService`, `FieldOptionMappingMutationService`, `CanonicalFieldMappingSuggestionProvider` | `FieldMapping`, `FieldOptionMapping`, `ChannelOptionCreation` | CAT-005, CH-005, CH-010 | [UX contract](CONNECTOR_INTEGRATION_UX_CONTRACT.md#7-mapping--layer-b), ADR-010, ADR-011 |  |
| CH-007 | Check and transfer to a channel; changed products are checked by themselves | verified | `ManageAdobeProductsExportPreview`, `ManageAdobeProductsExportSetup`, `ListSyncDataSetup` | `Services/Sync`, `SyncPreviewAdmissionService`, `SyncLiveAdmissionService`, `ChangedChannelProductsCheckService` | `SyncRun`, `SyncRunItem` | CH-004, CH-006, CH-008, B2B-002, CAT-006 | [atlas](08-CONNECTOR_SYNC_RUNTIME_ATLAS.md), [support truth](03-DOMAIN_MODEL.md#live-support-truth), ADR-045, ADR-046, ADR-047, ADR-104, ADR-107 |  |
| CH-008 | Trusted link between our product and a remote one | built | `ManageAdobeProductsChannel` | `Services/Sync/EntityTrust` | `ExternalRecordLink` |  | [atlas](08-CONNECTOR_SYNC_RUNTIME_ATLAS.md), ADR-018, ADR-047 |  |
| CH-009 | Reading values back from a channel | built | `ManageAdobeRemoteCatalog` | `Services/Sync/Receive` |  | CH-006, CH-008 | [atlas](08-CONNECTOR_SYNC_RUNTIME_ATLAS.md) |  |
| CH-010 | Connections to platforms and their fields | built | `Integrations`, `ListPlatformConnections`, `ConnectPlatformIntegration`, `ConnectorAccountResource`, `ConnectorDefinitionResource` | `Services/Connectors` | `ConnectorAccount`, `ConnectorDefinition`, `ConnectorConnectionCheck`, `ConnectorDiscoveryRun`, `ConnectorSchemaSource`, `ConnectorSchemaSnapshot`, `ConnectorSchemaSnapshotField`, `ConnectorSchemaDiff`, `ConnectorSchemaDiffItem`, `ConnectorSchemaFieldClassification` |  | [UX contract](CONNECTOR_INTEGRATION_UX_CONTRACT.md) |  |

## AI and SEO

| ID | Capability | State | Screen | Code | Data | Uses | Decision | Checked before adding |
|---|---|---|---|---|---|---|---|---|
| AI-001 | Keys, limits and costs of AI and data services | built | `ManageAi` | `Services/Ai`, `Services/Ai/Sdk`, `AiGateway` | `AiConnection`, `AiModel`, `AiPlatformSettings`, `AiWorkspaceSettings`, `AiUsageEntry` |  | [whose key](AI_AND_SEO.md#whose-key-who-uses-it-whose-budget-resolved-2026-12-23), ADR-057 |  |
| AI-002 | Settings of a process with versions (platform, then shop) | built | `ManageNames`, `ManageKeywords`, `ManageVariantGroups` | `Services/Ai/Process`, `ProcessSource` | `AiProcessVersion` | AI-001 | [AI and SEO](AI_AND_SEO.md), ADR-056, ADR-109 |  |
| AI-003 | Product names; the only parser of a supplier name (preview) | preview | `ManageNames` | `Services/Ai/Names`, `NameParser`, `Services/Catalog/Preparation`, `PrepareProductsCommand` | `ProductPreparation` | AI-002, CAT-005, CAT-007, CAT-008, SRC-001 | [names](AI_AND_SEO.md#product-names-process), ADR-014, ADR-050, ADR-051, ADR-105 |  |
| AI-004 | Keywords (demonstration data) | preview | `ManageKeywords` | `Services/Ai/Keywords` |  | AI-002 | [keywords](AI_AND_SEO.md#keywords-process-demonstration-data), ADR-055 |  |
| AI-007 | Descriptions, meta titles and meta descriptions from characteristics: rules by product, brand, category, channel, shop and platform, start from the list or the card with the highest cost, review and undo | preview | `ManageTexts`, `ProductResource` | `Services/Ai/Texts`, `ProductTextWriter`, `TextRules`, `TextWork`, `WriteProductTextsJob`, `WriteProductTextsCommand` | `ProductTextRun`, `ProductTextProposal`, `ProductContentSetting` | AI-001, AI-002, AI-003, AI-006, CAT-005, CAT-006, CAT-007, CAT-008 | [texts](AI_AND_SEO.md#product-texts-process), ADR-048, ADR-049, ADR-052, ADR-053, ADR-054, ADR-059 | AI-003 composes names by rules without a model; AI-004 selects phrases and writes no text |
| AI-005 | AI proposals for types, categories, mappings and values | planned |  |  |  | AI-001 | [contract §16](PRODUCT_CHANNEL_SELECTION_REMOTE_CATALOGUE_CONTRACT.md#16-ai-governance-compatibility), ADR-024, ADR-025 |  |
| AI-006 | Reviews of buyers from the internet, once per model: likes, complaints, missing data, questions with answers from characteristics; rules of a shop, decisions of people and a trial before texts go into cards by themselves (staff only) | preview | `ManageReviews`, `ManageQuestions`, `ProductResource`, `BuyerSummaryPanel`, `BuyerFaqPanel` | `Services/Ai/BuyerVoice`, `BuyerVoiceTexts`, `BuyerVoiceTrial`, `MakerSites`, `CollectBuyerVoice`, `RefreshBuyerVoice`, `PrepareBuyerVoiceJob` | `BuyerVoiceLookup`, `BuyerVoiceRecord`, `BuyerVoiceInsight`, `BuyerVoiceQuestions`, `BuyerVoiceDecision` | AI-001, AI-002, AI-003, AI-007, CAT-005, CAT-006 | [reviews and questions](AI_AND_SEO.md#reviews-and-questions-of-buyers), ADR-100, ADR-101, ADR-112, ADR-114, ADR-115 | AI-004 keeps phrases and demand, not texts of people with a source; CAT-005 keeps one value per product, not many records per model |

## Sales in the B2B cabinet

| ID | Capability | State | Screen | Code | Data | Uses | Decision | Checked before adding |
|---|---|---|---|---|---|---|---|---|
| B2B-001 | Cabinet of a buyer: login, catalogue, cart | built | `Login`, `Dashboard`, `Catalog`, `ProductDetail`, `CartToolbar`, `CartIndicator` | `CustomerCatalogQuery`, `SessionCart` |  | CAT-001, B2B-002, B2B-003 | [B2B projection](03-DOMAIN_MODEL.md#b2b-catalogue-projection--resolved) |  |
| B2B-002 | Prices, price lists, why a price is what it is | built | `PriceListResource`, `PriceInspector` | `Services/Pricing`, `Services/Pricing/Resolution`, `Services/Pricing/Inspection` | `PriceList`, `PriceListItem`, `Price` | B2B-005 | [price priority](03-DOMAIN_MODEL.md#price-resolver-priority) |  |
| B2B-003 | Stock and reservations | built | `StockResource`, `ReservationResource` | `Services/Availability` | `Stock`, `InventoryRecord`, `InventoryLocation`, `Reservation` |  | [stock](03-DOMAIN_MODEL.md#availability-source-of-truth) |  |
| B2B-004 | Orders and delivery | built | `OrderResource`, `DeliverySettingResource` | `Services/Orders` | `Order`, `OrderItem`, `DeliverySetting` | B2B-002, B2B-003, B2B-005 | [orders](03-DOMAIN_MODEL.md#orders-context) |  |
| B2B-005 | Customers | built | `CustomerResource` | `CustomerPriceListAssignmentService` | `Customer` |  | [customers](03-DOMAIN_MODEL.md#customers-context) |  |

## Company and system

| ID | Capability | State | Screen | Code | Data | Uses | Decision | Checked before adding |
|---|---|---|---|---|---|---|---|---|
| SYS-001 | Company, staff, roles and permissions | built | `UserResource`, `WorkspaceAccess`, `WorkspaceAccessMembersTable`, `WorkspaceAccessRolesTable` | `Services/Workspace` | `Workspace`, `User`, `WorkspaceUser`, `WorkspaceRole`, `WorkspacePermission` |  | [RBAC](03-DOMAIN_MODEL.md#workspace-rbac-physical-architecture-resolved--gap-026-0-2026-08-13) |  |
| SYS-002 | Taxes | built | `WorkspaceTaxSettings` | `WorkspaceTaxDefaults` |  |  | [VAT](03-DOMAIN_MODEL.md#vat-handling-in-pricelistitem) |  |
| SYS-003 | Decisions and gaps of the field registry | built | `Governance` | `CanonicalGovernanceReader` |  |  | [gaps](IMPLEMENTATION_GAPS.md) |  |
| SYS-004 | Old synchronisation log | built | `SyncLogResource` |  | `SyncLog` |  | GAP |  |
| SYS-005 | Items of the menu "Канали" | built | `AdminChannelsNavigationRegistrar` | `AdminChannelsNavigation` |  |  | ADR-030, ADR-043 |  |
