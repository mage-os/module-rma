# Changelog

## [Unreleased]

### Added
- "Allow Withdrawal of Virtual and Downloadable Items" configuration (`rma/general/allow_virtual_withdrawal`, scope: website, default No) and `ModuleConfig::isVirtualWithdrawalAllowed()`: when enabled, virtual items (order item `is_virtual = 1`: virtual and downloadable products, and configurable or bundle lines without a physical part) are listed in the customer, guest and admin creation forms and can be withdrawn. They are never shipped, so their return period counts from the order date; after it they are shown greyed out with "Return period expired on …", like expired shipped items. `0` still means no limit. `getCustomerEligibleOrders()` also lists orders with such items placed within the return period. They are only offered while the order has an allowed status: see the README for the statuses to add

### Changed
- Virtual lines are recognised by the order item's `is_virtual` flag instead of the product type: configurable products with a virtual child and bundles with only virtual options are now virtual lines. With "Allow Withdrawal of Virtual and Downloadable Items" off (default) they are **no longer returnable**; before they took the "unshipped = no limit" path and could be returned forever. When an order item has no flag, a virtual order (`sales_order.is_virtual`) makes it virtual, otherwise its product type decides (`virtual` and `downloadable` are virtual), in `getEligibleItems()`, for bundle options and in both order list subqueries: Magento multishipping saves order items without it. `OrderEligibility::VIRTUAL_PRODUCT_TYPES` lists those types and `isVirtualItem()` applies the rule; `EXCLUDED_PRODUCT_TYPES` is deprecated

### Fixed
- A bundle shipped separately with physical and virtual options never expired, because its virtual options never ship: they are now skipped when child shipments are converted to parent units
- Virtual and downloadable items of multishipping orders were treated as unshipped physical items, returnable without a time limit even with "Allow Withdrawal of Virtual and Downloadable Items" off: `Quote\Address\Item::importQuoteItem()` does not copy `is_virtual`, so these order items have `is_virtual = NULL`. They now fall back to the product type, and on a virtual order every line without the flag is virtual: multishipping also leaves it empty on configurable and bundle parents, whose type does not tell
- Decimal quantities were truncated before the returnable quantity was computed: with 1 ordered and 0.5 refunded through a credit memo, 1 unit was offered. Ordered, canceled and refunded quantities now keep their stored precision, and only the available quantity is rounded down to whole units

## [2.7.0] - 2026-12-16

### Added
- `mageos_rma_clean_tmp_attachments` daily cron job (`Cron\CleanTmpAttachments`) and `AttachmentService::cleanTmp()`: temporary attachment uploads older than a day that were never attached (form not submitted or save failed) are deleted from `var/rma/tmp`; only regular files named like an upload token are deleted, so `.htaccess` and sub-folders are left alone. The module now requires `magento/module-cron`

### Changed
- `AttachmentService::moveFromTmpAndSave()` deletes the uploads past "Maximum Files Per Upload" after attaching the first N, instead of leaving them in the temp folder; a caller that relied on attaching the surplus with a second call has to pass the files in chunks

### Fixed
- Saving a return or a comment no longer fails, after moving the attachments ahead of it, when the request contains a token-shaped temp name that Magento's path validator rejects (e.g. `<32 hex>.htaccess`): the name is skipped like any other entry that is not an upload

## [2.6.2] - 2026-12-03

### Fixed
- Admin RMA grid showing the order entity ID instead of the order number: the "Order ID" column is replaced by "Order #" (`order_increment_id`, joined from `sales_order`), with a text filter and sorting. Admin users with a saved grid view see the new column at the end of the grid until they move it by @gianporta in #73
- Item condition label not translated in the Requested Items table of the admin RMA view by @gianporta in #73

## [2.6.1] - 2026-11-17

### Security
- RMA attachment uploads are stored in the temp folder under an unguessable random name (`<32 hex>.<ext>`) returned only to the uploader, and `AttachmentService::moveFromTmpAndSave()` only accepts names in that format, so another customer can no longer claim an upload by guessing its filename; moving into `rma/attachments/{rmaId}/` no longer overwrites an existing attachment with the same name; uploads without an extension are rejected. The original filename is still used as display and download name. Temp files uploaded before the update and not yet submitted must be uploaded again by @rhoerr in #68 (fixes #57)

## [2.6.0] - 2026-11-13

### Added
- `rma_email_send_before` event, dispatched before each RMA email is sent: observers receive the RMA, the email type (`SenderInterface::EMAIL_TYPE_*`) and a transport object, and can change the template and the template variables without replacing `SenderInterface` by @Bashev in #58
- `rma_item_create_before` and `rma_item_create_after` events, dispatched around each item saved by `RmaSubmitService::saveItems()` with the item, its posted data and the order; `getSelectedItems()` now keeps the extra per-item fields posted next to `qty_requested` and `condition_id` by @Bashev in #64
- `Api\RmaManagementInterface` (`@api`) service contract with `createRma()`, implemented by `RmaSubmitService` and bound in `di.xml` by @Bashev in #65
- Extension points in the create-request forms: `additional` child block in all four `create.phtml` templates, `item_columns_head` and `item_columns` child blocks in the Hyvä customer and guest templates, `rmaItemsRendered` event in the Luma `rma-create.js` by @Bashev in #66
- Store view values for `is_active` and `sort_order` of statuses, reasons, resolution types and item conditions, with a new "Store View Specific Status and Sort Order" section in the admin forms by @Bashev in #67

### Changed
- `Service\Email\Sender::__construct()` takes `EventManagerInterface` as its last argument; subclasses calling `parent::__construct()` positionally need the extra argument (#58)
- The four `*_label` lookup tables get nullable `is_active` and `sort_order` columns and `label` becomes nullable; `getStoreLabels()` of the lookup resource models skips rows without a label (#67)

### Fixed
- Unit tests no longer matching the code (`RmaSubmitServiceTest`, `RMARepositoryTest`) and `@dataProvider` docblocks replaced with the `#[DataProvider]` attribute for PHPUnit 12 by @Bashev in #59

## [2.5.1] - 2026-10-02

### Fixed
- Units refunded before shipment are no longer returnable when Return Period is `0` (no limit): shipped and unshipped quantities are now calculated whatever the return period, only the expiry check depends on it; fully refunded unshipped items are no longer listed (#54)

## [2.5.0] - 2026-09-29

### Changed
- **Return period** now starts from the shipment date instead of the order date, evaluated per item quantity: unshipped quantities are always returnable, shipped quantities only within the configured number of days (bundle products shipped separately are converted from child shipments). `0` still means no limit. Cancelled quantities and units refunded before shipment are not returnable
- Items whose return period has expired are shown greyed out and not selectable in the customer, guest and admin RMA creation forms, with the reason ("Return period expired on …") shown below the product name and as a tooltip; `OrderEligibility::getEligibleItems()` now returns `is_eligible` and `disabled_reason` for each item
- Customer order list for RMA creation filters orders with unshipped items (excluding cancelled and refunded quantities) or a shipment within the return period
- "Return Period (Days)" configuration comment explains the shipment-date rule and the legal delivery-date requirement
- **Right of withdrawal labels**: the "Request Return" buttons (order detail for customers and guests, returns history) and the RMA creation page title are now "Withdraw from purchase", with the tooltip "Cancel the order or return the items"; the form submit button is now "Confirm withdrawal"; the customer account menu link, the returns history page title and the "Back to" link are now "Withdrawals and Returns". All labels translated in the i18n CSVs

## [2.4.1] - 2026-07-23

### Fixed
- Support PHP 8.2 and declare an open Magento compatibility range by @marcelmtz in #47
- Use full qalified class names in API interfaces result types by @stollr in #49 and @Hawksama in #50

## [2.4.0] - 2026-07-05

### Added
- Guest-form RMA requests are now linked to the customer account when the order belongs to a registered customer, so they appear in "My Returns"

### Fixed
- **[i18n]** Lookup labels (status, reason, resolution type, item condition) now translated in transactional emails (store emulation in `Service\Email\Sender`) and frontend selects (`__()` in `AbstractLookupSource::toOptionArray()`); seed label translations added to all i18n CSVs
- **[Code Quality]** `TypeError` on repository `getList()` — dedicated SearchResults classes in `Model/Data/` wired via `di.xml` preferences

## [2.3.3] - 2026-06-22

### Fixed
- Add a new event (`rma_commit_after`) to use for sending new RMA emails. This fixes the issue #39

## [2.3.2] - 2026-06-18

### Fixed
- Shortened long DB constraint names to comply with database limitations

### Added
- **Romanian translations** for UI, emails, and configuration

## [2.3.1] - 2026-06-05
### Fixed
- Fix unqualified column reference in customer RMA list (#36)

## [2.3.0] - 2026-05-10

### Changed
- **Enable RMA** system configuration default switched from `Yes` to `No` at installation — RMA feature must now be explicitly enabled by the admin after install (#34)
- README updated to reflect the new `Enable RMA` default value (#34)

## [2.2.1] - 2026-04-27

### Fixed
- **[Code Quality]** Raw SQL `getConnection()->fetchOne()` in `RMARepository::save()` for old status detection replaced with repository pattern `$this->get()->getStatusId()` (#22)
- **[Code Quality]** N+1 query in customer RMA history — `ListRma::getOrderIncrementId()` calling `orderRepository->get()` per row replaced with single LEFT JOIN on `sales_order` via new opt-in `Collection::joinSalesOrder()` method (#24)
- **[Compatibility]** PHP 8.5: nullable getter return values cast to `(int)`/`(string)` before use as array keys in 5 admin DataProviders (`RMA`, `Status`, `Reason`, `ResolutionType`, `ItemCondition`), 3 UI listing columns (`RmaActions`, `StatusActions`, `GenericEntityActions`), and `ReturnDataProvider` GraphQL lookup — prevents null-as-array-key warnings on PHP 8.5+

## [2.2.0] - 2026-04-21

### Fixed
- **[Security]** Trailing slash gap on absolute attachment paths in `AttachmentService` allowed potential path-traversal edge cases (#32)

### Added
- Unit test coverage for `AbstractRepository`, `RMARepository`, `StatusResolver`, `OrderEligibility`, `RmaSubmitService`, `AttachmentService`, attachment upload, and customer attachment download (#32)

## [2.1.0] - 2026-04-15

### Fixed
- **[Security]** Allowed file extensions config switched from free-form comma list to multiselect with server-side mimetype validation in `AttachmentService` (#30)

### Added
- `Model/Config/Source/AllowedExtensions.php` source model backing the new multiselect config (#30)

## [2.0.1] - 2026-04-09

### Fixed
- `NoSuchEntityException` resolved in wrong namespace in `Block/Customer/Rma/ListRma.php` — catch block never matched
- `SearchCriteriaBuilder::addSortOrder()` called with two strings instead of `SortOrder` object in `AbstractRmaManagement` — runtime error when sorting items/comments via management layer

## [2.0.0] - 2026-04-08

### Breaking Changes
- `RmaSubmitService::saveItems()` now requires `OrderInterface $order` as third parameter
- `AbstractRmaManagement` now injects `SearchCriteriaBuilderFactory` instead of `SearchCriteriaBuilder` (affects `RmaItemManagement` and `RmaCommentManagement` constructors)

### Fixed
- **[Security]** Order item IDs not validated against submitted order (#6)
- **[Security]** No quantity validation against available qty — customers could request more than ordered (#7)
- **[Data Integrity]** RMA creation not transactional — partial saves on failure (#10)
- **[Data Integrity]** Store view deletion cascading to RMA records — changed FK to SET NULL (#11)
- **[Data Integrity]** `db_schema_whitelist.json` missing `rma_attachment` table and indexes for `reason_id`/`resolution_type_id` (#12)
- **[Infrastructure]** `AutoApproveRma` observer causing redundant double-save — removed, service already handles it (#15)
- **[Code Quality]** `SearchCriteriaBuilder` shared instance mutated across calls in `AbstractRmaManagement` (#23)
- **[Code Quality]** Frontend Luma templates using inline styles — extracted to LESS classes (#25)
- **[API]** `getStoreLabels()` return type `array` not Web API serializable — typed as `string[]` (#21)
- **[i18n]** 65 missing translation strings added to all 4 locale CSVs (#27)

### Added
- `@api` annotation on all 27 interfaces (#16)
- Sequence dependencies in `module.xml` for `Magento_Sales`, `Magento_Webapi`, `Magento_GraphQl` (#13)
- Composer `require` for `magento/module-sales`, `magento/module-webapi`, `magento/module-graph-ql` (#13)
- Indexes on `rma_entity.reason_id` and `rma_entity.resolution_type_id` (#12)
- Sub-resource pattern documented in README for items and comments endpoints (#19)

### Removed
- `Observer/AutoApproveRma.php` and its event binding in `events.xml` (#15)

## [1.3.1] - 2026-03-09

### Fixed
- JSON responses returning objects instead of arrays due to `array_map` preserving entity ID keys from `$collection->getItems()` — caused admin comment polling to silently fail and Hyvä comment save to throw TypeError on `forEach`
- Comment save controllers now wrap everything in a catch-all `Exception` handler to guarantee JSON response even on unexpected errors
- Comment attachments not appearing in real-time — `toArray()` was called before `saveFromJson()`, so attachments were not yet in DB when queried
- Guest RMA creation not passing `attachmentsJson` to `createRma()` — caused silent data loss for guest attachments

### Added
- Accepted file types info (extensions, max size, max files) displayed in comment upload dropzones (Luma, Hyvä, Admin)

## [1.3.0] - 2026-03-08

### Changed

#### Controller Deduplication (~500 lines removed)
- New abstract controllers: `AbstractLookupSave`, `AbstractLookupDelete`, `AbstractLookupInlineEdit`, `AbstractLookupMassDelete`, `AbstractLookupEdit`
- 20 concrete lookup controllers (Status, Reason, ResolutionType, ItemCondition × 5 actions) reduced to minimal subclasses

#### Security
- Path traversal protection in `AttachmentService::getAbsolutePath()` — validates resolved path starts with base attachments directory
- Filename sanitization in `moveFromTmpAndSave()` via `basename()`
- File size validation before and after upload in `uploadToTmp()`
- Inline edit mass assignment protection via field whitelists in abstract controller

#### Code Quality
- `foreach` loops replaced with `array_map`/`array_filter` across 6 locations
- `AbstractHelper` removed from `ModuleConfig` — now injects `ScopeConfigInterface` directly
- Unused `LoggerInterface` removed from `AttachmentService`
- `json_encode`/`json_decode` replaced with `Magento\Framework\Serialize\Serializer\Json`
- Download logic deduplicated into `AttachmentService::createDownloadResponse()`
- Status label resolution moved inside `Sender::sendCustomerStatusChangeEmail()`
- Double order load eliminated in `ReturnDataProvider`
- Comment save error handling split: comment save and attachment save in separate try/catch blocks
- Hyvä Alpine `submitComment()` now has proper error handling (catch + else branches)
- FQCN inline references replaced with `use` imports
- Coding style fixes: spacing, import ordering, redundant annotations removed
- `$block->escape*()` migrated to `$escaper->escape*()` in all 13 PHTML templates
- FK validation added for status_id, reason_id, resolution_type_id in RMA save controllers
- FilterGroup OR semantics preserved in `AbstractRmaManagement::buildScopedSearchCriteria()`

### Added
- `@throws` annotations on all methods that can throw (direct or indirect)
- `HttpPostActionInterface` on `AbstractLookupInlineEdit`
- Magic number constants `BYTES_PER_KB`, `BYTES_PER_MB` in `AttachmentService`
- New i18n strings for error messages (4 languages)

## [1.2.0] - 2026-03-04

### Removed
- 5 `NewAction` controllers (Rma, Status, Reason, ResolutionType, ItemCondition) — redundant `forward('edit')`, listing buttons now point directly to `*/*/edit`
- 3 entity-specific Actions columns (ReasonActions, ResolutionTypeActions, ItemConditionActions) — replaced by `GenericEntityActions` with di.xml virtual types

### Added
- `GenericEntityActions` UI component column with parameterized `editUrlPath`, `deleteUrlPath`, `entityLabel` — reused via 3 virtual types in di.xml

### Fixed
- `$storeId` undefined in `Service\Email\Sender::sendRmaEmail()` — now correctly resolved from `$rma->getStoreId()`

### Changed
- All constants switched to unqualified `const` with explicit type hints (`const string`, `const array`) across the entire module
- `CleanupCommand::getClosedStatusIds()` condensed from foreach to `array_map`
- `StatusCommand::renderItems()` inlined intermediate `$conditionLabel` variable
- Removed 2 unused imports (`ItemInterface` in OrderItems block, `SearchResultsInterface` in AbstractRmaManagement)

## [1.1.0] - 2026-02-22

### Added

#### File Attachments
- File upload support at RMA creation (drag & drop or file picker) for both customer and guest
- File upload support in comments (admin and customer)
- Unified **Attachments** section on RMA detail page showing all attachments regardless of source (creation or comment)
- Attachments remain visible inline within each comment for context
- Dynamic update of unified section when new comments with attachments arrive via AJAX polling
- Admin can delete attachments from both the unified section and comment timeline (synchronized)
- Dedicated download controller with authorization checks (customer ownership, admin ACL)
- Temporary upload endpoint with server-side validation (extension, file size)
- Configurable allowed file extensions (default: jpg, jpeg, png, gif, webp, mp4, mov, pdf, doc, docx, zip)
- Configurable maximum file size per file (default: 10 MB)
- Configurable maximum files per upload (default: 5)
- Configuration available at Stores > Configuration > Sales > RMA - Return Management > Attachments
- Full Hyvä support with Alpine.js upload widget and dynamic unified section
- Shared JS utilities (`rma-utils.js`, `rma-file-upload.js`) for Luma frontend and admin
- Attachment translations for it_IT, fr_FR, de_DE, es_ES (24 new strings per language)
- `AttachmentService` with `saveFromJson()`, `moveFromTmpAndSave()`, `getByRmaId()`, `toArray()`, `formatFileSize()`
- `AttachmentConfigTrait` for shared configuration getters across blocks
- Database table `rma_attachment` with fields: entity_id, rma_entity_id, comment_id (nullable), file_name, file_path, file_size

## [1.0.2] - 2026-02-20
### Fixed
- Added PHP version constraint to composer.json to reflect requirements

## [1.0.1] - 2026-02-15

### Fixed
- Admin mass delete not working on all grids (RMA, Status, Reason, Resolution Type, Item Condition) — added missing `$_idFieldName` to all collections so `Document::getId()` resolves correctly in `Filter::getFilterIds()`
- Multi-store order eligibility — `OrderEligibility::getCustomerEligibleOrders()` now filters by all store IDs within the same website instead of exact store ID

## [1.0.0] - 2026-02-13

### Added

#### Core RMA Management
- Full RMA entity with auto-generated increment IDs (configurable prefix)
- RMA items linked to original order items with quantity tracking (requested, approved, returned)
- Chat-like comments system with real-time polling (smart backoff: 10s, 30s, 60s) and Page Visibility API
- Configurable return eligibility period (days) and allowed order statuses

#### Lookup Entities
- Status management with protected system statuses (`new_request`, `approved`, `rejected`, `items_received`, `closed`)
- Reason management (default: Defective, Wrong Item, Changed Mind, Not as Described)
- Resolution Type management (default: Refund, Replacement, Store Credit)
- Item Condition management (default: Unopened, Opened, Damaged)
- Multi-store label support for all lookup entities

#### Admin Panel
- RMA request grid with filtering, sorting, inline editing, and mass delete
- RMA edit form with status management and admin comments
- RMA creation form with order search, item selection, and quantity picker
- Full CRUD grids and forms for Status, Reason, Resolution Type, and Item Condition
- Inline editing support on all lookup grids
- ACL resources: `rma_manage`, `rma_status`, `rma_reason`, `rma_resolution_type`, `rma_item_condition`

#### Customer Frontend
- "My Returns" section in customer account with paginated history
- RMA detail view with item list, status, and chat comments
- RMA creation form with dynamic order item loading (AJAX)
- "Request Return" link on order view page

#### Guest Support
- Guest RMA creation via order number + email lookup
- "Request Return" link on guest order view page

#### REST API
- Full CRUD endpoints for RMA entity (`/V1/rma`)
- RMA search by increment ID (`/V1/rma/increment-id/:incrementId`)
- RMA item management (`/V1/rma/:rmaId/items`)
- RMA comment management (`/V1/rma/:rmaId/comments`)
- Full CRUD + search for Status, Reason, Resolution Type, and Item Condition
- 30+ REST API endpoints total

#### GraphQL API
- `customerReturns` query with pagination
- `customerReturn` query for single RMA detail
- `guestReturn` query for guest order returns
- `returnComments` query for RMA chat history
- `createCustomerReturn` mutation
- `createGuestReturn` mutation
- `addReturnComment` mutation

#### Email Notifications
- Customer email on new RMA creation
- Customer email on RMA status change
- Admin email on new RMA creation
- Configurable sender identity and admin notification address

#### CLI Commands
- `bin/magento rma:list` - List RMA requests with filters
- `bin/magento rma:status` - Show RMA status details
- `bin/magento rma:cleanup` - Clean up old closed RMAs

#### System Configuration
- Enable/disable RMA module
- Increment ID prefix
- Return period (days)
- Auto-approve toggle
- Allowed order statuses for returns
- Email sender, templates, and admin notification address

#### Internationalization
- Italian (it_IT)
- French (fr_FR)
- German (de_DE)
- Spanish (es_ES)

#### Hyva Theme Compatibility
- Alpine.js + Tailwind CSS templates for all customer-facing pages
- Hyva-prefixed layout XML files with automatic template discovery
- Smart comment polling with `hyva.getCookie('form_key')` for CSRF

#### Architecture
- Service layer: `OrderEligibility`, `RmaSubmitService`, `GuestOrderService`, `LabelResolver`, `CommentFormatter`
- Abstract base repository (`AbstractRepository`) for all lookup entity repositories
- Abstract admin controller (`AbstractLookupController`) for lookup entity management
- Generic admin button blocks (`GenericBackButton`, `GenericSaveButton`, `GenericDeleteButton`) with di.xml virtual types
- Event-driven architecture: `rma_created_after`, `rma_status_change_after`, semantic status events
- Data patches for default statuses, reasons, resolution types, and item conditions
- Shared JS in `view/base/web/js/` for admin and frontend comment systems
