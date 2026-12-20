# MageOS_RMA

Return Merchandise Authorization (RMA) module for Magento / MageOS.

## Installation

### Via Composer

```bash
composer require mage-os/module-rma
```

### Enable the module

```bash
bin/magento module:enable MageOS_RMA
bin/magento setup:upgrade
bin/magento cache:flush
```

> The `setup:upgrade` command creates the database tables and inserts default data (status, reason, resolution type, item condition) via Data Patches.

## Configuration

Module settings are located at **Stores > Configuration > Sales > RMA - Return Management**.

### General

| Field | Type | Default | Description |
|---|---|---|---|
| Enable RMA | Yes/No | No | Enable or disable the RMA feature (scope: website) |
| Increment ID Prefix | Text | `RMA-` | Prefix for the return increment ID (e.g. `RMA-000001`) |
| Return Period (Days) | Numeric | `30` | Number of days within which a return can be requested. Unshipped items have no limit; for shipped items the count starts from the shipment date. By law the period starts when the customer receives the goods, which Magento cannot know: set this value adding the expected delivery time to the legal period (e.g. 14 + 3 = 17). `0` = no limit |
| Allow Withdrawal of Virtual and Downloadable Items | Yes/No | No | Lets customers withdraw from virtual items (licences, services, digital content). Their return period counts from the order date, and the order must have an allowed status, see [Virtual and downloadable items](#virtual-and-downloadable-items) (scope: website) |

### Policy

| Field | Type | Default | Description |
|---|---|---|---|
| Auto-Approve Returns | Yes/No | No | When enabled, new return requests are automatically approved |
| Allowed Order Statuses | Multiselect | `complete` | Only orders with these statuses can have a return request |

### Email Notifications

| Field | Type | Default | Description |
|---|---|---|---|
| Email Sender | Select | `General Contact` | Sender identity for RMA emails |
| New RMA Email Template (Customer) | Select | — | Email template sent to the customer when a new return is created |
| Status Change Email Template (Customer) | Select | — | Email template sent to the customer on return status change |
| New RMA Email Template (Admin) | Select | — | Email template sent to the admin when a new return is created |
| Admin Notification Email | Text (email) | — | Email address to receive admin notifications about returns |

### Attachments

| Field | Type | Default | Description |
|---|---|---|---|
| Allowed File Extensions | Text | `jpg,jpeg,png,gif,webp,mp4,mov,pdf,doc,docx,zip` | Comma-separated list of allowed file extensions |
| Maximum File Size (MB) | Numeric | `10` | Maximum allowed file size in megabytes per single file |
| Maximum Files Per Upload | Numeric | `5` | Maximum number of files allowed per RMA creation or comment |

Files are uploaded to `var/rma/tmp` and moved to the request when it (or the comment) is saved. Uploads of forms that were never submitted are deleted after a day by the `mageos_rma_clean_tmp_attachments` cron job.

## Admin Area

### Menu

Module entries are located under **Sales > RMA**:

- **RMA Requests** — main grid with all return requests
- **Statuses** — manage the return lifecycle statuses
- **Reasons** — manage return reasons
- **Resolution Types** — manage resolution types (refund, replacement, etc.)
- **Item Conditions** — manage item conditions (opened, sealed, etc.)

### Store view values of statuses, reasons, resolution types and item conditions

Besides a label per store view, each of these entities can be enabled, disabled or reordered per store view. On its edit form, the section **Store View Specific Status and Sort Order** has two fields for every store view:

- **Active** — `Use Default`, `Yes` or `No`. `Yes` also enables an entity that is disabled by default, so a reason can exist in one store view only
- **Sort Order** — empty means the default sort order

The lists on the customer and guest forms use the values of the current store view. The admin lists and forms always use the defaults. In code the values travel with the entity as `store_values` (`[store id => ['is_active' => ..., 'sort_order' => ...]]`), next to `store_labels`.

### Creating an RMA from admin

1. Go to **Sales > RMA > RMA Requests**, click **Add New RMA**
2. Search and select an order in the **Order** field (only shows orders from websites with RMA enabled)
3. Customer fields (name, email) and store are automatically filled from the order
4. Select reason and resolution type
5. In the **Items to Return** section, select the order items to include in the return, specifying quantity and condition for each
6. Save — the system automatically generates an increment ID (e.g. `RMA-000001`) and sends notification emails

### Edit RMA

In edit mode, the form shows order and item information as read-only. You can modify status, reason, resolution type and admin notes.

Changing the status automatically sends a notification email to the customer.

### Attachments

The RMA edit page displays a unified **Attachments** section above the comments timeline. This section shows all attachments associated with the RMA, regardless of whether they were uploaded at RMA creation or within a comment.

- Each attachment has a **download** link and a **delete** button
- Deleting an attachment from the unified section also removes it from the corresponding comment in the timeline (and vice versa)
- The section updates dynamically when new comments with attachments arrive via polling

### Comments / Chat

The RMA edit page includes a **Comments** section that enables communication between admin and customer.

- Admin can write comments visible to the customer or **internal notes** (not visible to the customer) via the "Visible to Customer" checkbox
- Internal notes display an **Internal Note** badge in the timeline
- Admin can attach files to comments via drag & drop or file picker
- Comments update in real time via AJAX polling with progressive backoff (10s → 30s → 60s)
- Polling pauses when the browser tab is not visible and resumes when it becomes active again
- Messages can be sent with **Ctrl+Enter** in addition to the button

## Frontend — Customer

### Withdrawals and Returns

A **Withdrawals and Returns** link appears in the customer account sidebar. The page shows all of the customer's returns sorted by date descending, with pagination.

Table columns:

| Column | Description |
|---|---|
| RMA # | Return increment ID (e.g. `RMA-000001`) |
| Order # | Associated order increment ID |
| Status | Current return status (translated per store view) |
| Created At | Creation date |
| Action | **View** link to the detail page |

The **Withdraw from purchase** button at the top leads to the creation form.

### RMA Detail

The page displays return information and the items table:

- **General information**: increment ID, order, status, reason, preferred resolution, creation and update dates
- **Items table**: product name, SKU, requested quantity, item condition
- **Attachments section**: all attachments uploaded across the RMA lifecycle (creation and comments) displayed in a unified list with download links. The section is always present and updates dynamically when new comments with attachments arrive
- All labels (status, reason, resolution, condition) are translated according to the current store view

#### Customer Comments / Chat

Below the detail section there is a comments area that allows the customer to communicate with support:

- The customer only sees comments marked as visible (admin internal notes are not shown)
- Admin messages display a **Support** badge
- Customers can attach files to comments via drag & drop or file picker
- Attachments are also shown inline within each comment for context
- Same real-time polling mechanism as the admin side (backoff 10s → 30s → 60s, pauses on hidden tab)
- Submit with **Ctrl+Enter** or the **Send** button

### Creating an RMA from the customer area

1. From **Withdrawals and Returns**, click **Withdraw from purchase**
2. Select an order from the dropdown (only eligible orders are shown — see Eligibility section)
3. On order change, available items are loaded via AJAX
4. For each item: check the checkbox, specify quantity and condition. Items whose return period has expired are shown greyed out and cannot be selected, with the reason ("Return period expired on …") shown below the product name and as a tooltip
5. Select reason and preferred resolution
6. Optionally attach files via drag & drop or file picker (allowed extensions and size limits are configurable — see Attachments configuration)
7. Click **Confirm withdrawal**

If arriving from the **Withdraw from purchase** button on the order detail page, the order is pre-selected and the dropdown is disabled.

### "Withdraw from purchase" button on order detail

On the customer order detail page (**Sales > My Orders > View Order**), a **Withdraw from purchase** button (tooltip: "Cancel the order or return the items") appears in the action bar if the order is eligible for a return. Clicking it leads to the creation form with the order pre-selected.

## Frontend — Guest

Guests (orders without an account) can request a return from the guest order detail page:

1. Access the guest order detail via **Orders and Returns** (order number + email/ZIP)
2. If the order is eligible, the **Withdraw from purchase** button appears
3. The form is identical to the logged-in customer form, but without the order dropdown (the order is already determined)
4. After submission, the return is created with `customer_id = null`

> Guests do not have a "Withdrawals and Returns" section — they can only create returns from the order detail page.

## Extending the create forms

The customer and guest create forms (Luma and Hyvä) render child blocks at fixed places, so another module can add fields without replacing the templates. Add the blocks to `rma.customer.create` / `rma.guest.create` in layout XML with these aliases:

| Alias | Rendered | Templates |
|---|---|---|
| `additional` | After the form fields, inside the form | Luma and Hyvä |
| `item_columns_head` | After the last header cell of the items table; output a `<th>` | Hyvä |
| `item_columns` | After the last cell of each item row; output a `<td>`. It sits inside the Alpine `x-for`, so `item` is in scope | Hyvä |

```html
<!-- a Hyvä `item_columns` child -->
<td class="px-4 py-3">
    <input type="text" :name="'items[' + item.order_item_id + '][note]'" x-model="item.note" :disabled="!item.selected"/>
</td>
```

On Luma the items table is built in `MageOS_RMA/js/rma-create`. After each render it triggers `rmaItemsRendered` on the form, with the loaded items as argument; every row carries `data-item-id`:

```js
$('#rma-create-form').on('rmaItemsRendered', function (event, items) {
    // add a cell to each row, for example an input named items[<order_item_id>][note]
});
```

## Order Eligibility for RMA

An order is eligible for a return request if **all** of these conditions are met:

1. **RMA enabled** — the module is enabled for the order's website (`isEnabled()`)
2. **Allowed status** — the order status is among those configured in "Allowed Order Statuses"
3. **Available items** — the order has at least one item with remaining returnable quantity (qty ordered − qty canceled − qty already requested in other RMAs > 0) that is still within the return period (see below). Child items of configurable/bundle products are excluded (the parent item is the returnable line); virtual items (the order item's `is_virtual` flag, or, when the flag is missing, a virtual order or the product type `virtual`/`downloadable`) are excluded unless "Allow Withdrawal of Virtual and Downloadable Items" is enabled

### Return period

The return period ("Return Period (Days)") is evaluated **per item quantity, starting from the shipment date**:

- **Unshipped quantity** is always returnable (no time limit)
- **Shipped quantity** is returnable only if its shipment was created within the configured number of days
- If the period is `0`, returns are always allowed (no time limit)

Cancelled quantities are never returnable, and units refunded before shipment do not count as unshipped. The returnable quantity of an item is:

- total: `qty ordered − qty canceled − qty already requested`
- within the period: `unshipped + (qty shipped − qty shipped before the cutoff)`, where `unshipped = qty ordered − qty canceled − qty refunded − qty shipped` (the same as Magento's quantity to ship)
- returnable: `min(total, within the period)`

Example with a 30-day period: 3 units ordered, 2 shipped 40 days ago and 1 shipped 5 days ago → 1 unit returnable. Example: 2 units ordered, 1 shipped, 1 cancelled → only the shipped unit is returnable, while within the period.

For bundle products shipped separately, child shipments are converted to parent units: a parent unit counts as expired only when all its components have expired.

Items whose returnable quantity is `0` because of the return period are still returned by `getEligibleItems()` with `is_eligible = false` and a localized `disabled_reason`; the customer, guest and admin creation forms show them greyed out and not selectable. Items that are already fully requested, and virtual items while their withdrawal is not allowed, are not returned at all. The same quantity check is enforced server side when the RMA is submitted (frontend, admin and GraphQL).

### Virtual and downloadable items

A line is virtual when its order item has `is_virtual = 1`: virtual and downloadable products, and configurable or bundle lines whose selected product or options have no physical part. Magento multishipping saves order items without the flag; for those, a virtual order makes every line virtual, otherwise the product type decides. By default these lines cannot be returned. With **Allow Withdrawal of Virtual and Downloadable Items** enabled they are treated like the other items, except for the start of the return period:

- They are never shipped, so the period counts from the **order date** (`sales_order.created_at`), the date the distance contract is concluded. For digital content and services the EU withdrawal period starts on that day (Directive 2011/83/EU, art. 9(2))
- Returnable quantity: `min(qty ordered − qty canceled − qty already requested, qty ordered − qty canceled − qty refunded)`
- After the period the item is returned with `is_eligible = false` and "Return period expired on …" (order date + Return Period), and the forms show it greyed out
- `0` = no limit, as for shipped items
- In a bundle shipped separately with physical and virtual options, the line is physical; its virtual options are ignored when the shipments are converted to parent units, so they do not keep it from expiring

> **Order status.** Virtual items are only offered while the order status is in "Allowed Order Statuses", but their period runs from the order date. Orders with physical items stay `processing` until shipped, and orders paid offline stay `pending` until invoiced. Add those statuses, or the period can end before the customer can withdraw.

A return does not refund the order or revoke access by itself: Magento expires download links only once the item is fully refunded through a credit memo. The default resolution types are Repair, Return and Exchange; add a refund resolution type if you accept withdrawals of digital products.

Whether the right of withdrawal applies to a digital product (e.g. it may be lost once the download starts with the customer's consent) is a legal decision of the merchant; the setting only makes the withdrawal possible.

The logic is centralized in the `Service\OrderEligibility` service with the following methods:

| Method | Description |
|---|---|
| `isOrderEligible(OrderInterface $order): bool` | Checks all 3 conditions |
| `getEligibleItems(OrderInterface $order): array` | Returns items with remaining quantity, each with `qty_available`, `is_eligible` and `disabled_reason` |
| `getCustomerEligibleOrders(int $customerId, int $storeId): Collection` | Customer orders with an allowed status that have unshipped items or a shipment within the return period, or (when allowed) virtual items ordered within the return period |

## Repositories and Service Contracts

Each entity exposes a repository with interfaces in `Api/`:

| Interface | Implementation | Methods |
|---|---|---|
| `RMARepositoryInterface` | `Model\RMARepository` | `get`, `getByIncrementId`, `save`, `delete`, `deleteById`, `getList` |
| `StatusRepositoryInterface` | `Model\StatusRepository` | `get`, `save`, `delete`, `deleteById`, `getList` |
| `ReasonRepositoryInterface` | `Model\ReasonRepository` | `get`, `save`, `delete`, `deleteById`, `getList` |
| `ResolutionTypeRepositoryInterface` | `Model\ResolutionTypeRepository` | `get`, `save`, `delete`, `deleteById`, `getList` |
| `ItemConditionRepositoryInterface` | `Model\ItemConditionRepository` | `get`, `save`, `delete`, `deleteById`, `getList` |
| `ItemRepositoryInterface` | `Model\ItemRepository` | `get`, `save`, `delete`, `deleteById`, `getList` |
| `CommentRepositoryInterface` | `Model\CommentRepository` | `get`, `save`, `delete`, `deleteById`, `getList` |

All `getList` methods support `SearchCriteriaInterface` for filtering, sorting and pagination.

To create a return from code, use `RmaManagementInterface::createRma()` (implemented by `Service\RmaSubmitService`). It runs the eligibility and quantity checks and saves the request, its items and its attachments in one transaction, which `RMARepositoryInterface::save()` and `RmaItemManagementInterface::save()` do not do.

## Business Events

The module dispatches custom events in `RMARepository::save()` to allow other modules to react to return lifecycle changes.

### How dispatching works

1. **Creation**: when a new RMA is saved, `rma_created_after` fires
2. **Status change**: when the status changes, **two** events fire in sequence:
   - `rma_status_change_after` (generic, fires on any transition)
   - A specific semantic event based on the new status (e.g. `rma_approved_after`)
3. **Items**: `RmaSubmitService::saveItems()` fires `rma_item_create_before` and `rma_item_create_after` around each item of a submitted request. `item_data` holds the fields posted for that item, including the ones the module does not know (for example a `reason_id` per item). When the items are saved through `createRma()`, both events run inside its transaction

### Events table

| Event | When it fires | Available data |
|---|---|---|
| `rma_created_after` | New RMA created | `rma` |
| `rma_item_create_before` | Before an item of a submitted request is saved | `item`, `item_data`, `order` |
| `rma_item_create_after` | After an item of a submitted request is saved | `item`, `item_data`, `order` |
| `rma_status_change_after` | Any status change | `rma`, `old_status_id`, `new_status_id` |
| `rma_approved_after` | Status &rarr; Approved | `rma`, `old_status_id`, `new_status_id` |
| `rma_rejected_after` | Status &rarr; Rejected | `rma`, `old_status_id`, `new_status_id` |
| `rma_shipped_by_customer_after` | Status &rarr; Shipped by Customer | `rma`, `old_status_id`, `new_status_id` |
| `rma_received_after` | Status &rarr; Received by Admin | `rma`, `old_status_id`, `new_status_id` |
| `rma_canceled_after` | Status &rarr; Canceled by Customer | `rma`, `old_status_id`, `new_status_id` |
| `rma_resolved_after` | Status &rarr; Resolved | `rma`, `old_status_id`, `new_status_id` |

### Email event

`rma_email_send_before` is dispatched by `Service\Email\Sender` right before each RMA email is sent, so other modules can change the template or add template variables without replacing `SenderInterface`.

| Data | Description |
|---|---|
| `rma` | The RMA the email is about |
| `email_type` | One of the `SenderInterface::EMAIL_TYPE_*` constants: `customer_new`, `customer_status_change`, `admin_new` |
| `transport` | `DataObject` with `template_id` and `template_vars`; the email is sent with whatever the observers leave in it |

```php
public function execute(Observer $observer): void
{
    if ($observer->getData('email_type') !== SenderInterface::EMAIL_TYPE_CUSTOMER_STATUS_CHANGE) {
        return;
    }

    $transport = $observer->getData('transport');
    $transport->setData('template_id', 'my_module_rma_refunded_template');
    $transport->setData(
        'template_vars',
        $transport->getData('template_vars') + ['refunded_amount' => '19.90']
    );
}
```

An exception thrown by an observer is logged like any other send failure and the email is not sent.

### Example: Observer to book a carrier when a return is approved

**`etc/events.xml`** in your custom module:

```xml
<config xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="urn:magento:framework:Event/etc/events.xsd">
    <event name="rma_approved_after">
        <observer name="my_module_book_carrier"
                  instance="MyVendor\MyModule\Observer\BookCarrierPickup"/>
    </event>
</config>
```

**`Observer/BookCarrierPickup.php`**:

```php
<?php

declare(strict_types=1);

namespace MyVendor\MyModule\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\RMA\Api\Data\RMAInterface;

class BookCarrierPickup implements ObserverInterface
{
    public function execute(Observer $observer): void
    {
        /** @var RMAInterface $rma */
        $rma = $observer->getData('rma');
        $oldStatusId = $observer->getData('old_status_id');
        $newStatusId = $observer->getData('new_status_id');

        // Your carrier booking logic here
        // $rma->getCustomerEmail(), $rma->getOrderId(), etc.
    }
}
```

### Example: Generic observer to log all status changes

```xml
<event name="rma_status_change_after">
    <observer name="my_module_log_status_change"
              instance="MyVendor\MyModule\Observer\LogStatusChange"/>
</event>
```

```php
<?php

declare(strict_types=1);

namespace MyVendor\MyModule\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

class LogStatusChange implements ObserverInterface
{
    public function __construct(
        protected readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        $rma = $observer->getData('rma');

        $this->logger->info('RMA status changed', [
            'rma_id' => $rma->getEntityId(),
            'increment_id' => $rma->getIncrementId(),
            'old_status_id' => $observer->getData('old_status_id'),
            'new_status_id' => $observer->getData('new_status_id'),
        ]);
    }
}
```

## REST API

All endpoints require an admin integration token (`Authorization: Bearer <token>`) and are protected by ACL resources.

### RMA Entity

| Method | Endpoint | ACL | Description |
|---|---|---|---|
| `GET` | `/V1/rma/:entityId` | `MageOS_RMA::rma_manage` | Get RMA by ID |
| `GET` | `/V1/rma/increment-id/:incrementId` | `MageOS_RMA::rma_manage` | Get RMA by increment ID |
| `POST` | `/V1/rma` | `MageOS_RMA::rma_manage` | Create RMA |
| `PUT` | `/V1/rma/:entityId` | `MageOS_RMA::rma_manage` | Update RMA |
| `DELETE` | `/V1/rma/:entityId` | `MageOS_RMA::rma_manage` | Delete RMA |
| `GET` | `/V1/rma/search` | `MageOS_RMA::rma_manage` | Search RMAs (SearchCriteria) |

### RMA Items

Items are managed as a **sub-resource** of the parent RMA, following the same pattern as Magento core (e.g. `OrderInterface` / `OrderItemRepositoryInterface`). The `GET /V1/rma/:entityId` endpoint returns the RMA header only — to retrieve items, use the dedicated endpoints below.

| Method | Endpoint | ACL | Description |
|---|---|---|---|
| `GET` | `/V1/rma/:rmaId/items` | `MageOS_RMA::rma_manage` | List items for an RMA (SearchCriteria) |
| `POST` | `/V1/rma/:rmaId/items` | `MageOS_RMA::rma_manage` | Add item to an RMA |
| `DELETE` | `/V1/rma/:rmaId/items/:itemId` | `MageOS_RMA::rma_manage` | Remove item from an RMA |

### RMA Comments

Comments are managed as a **sub-resource** of the parent RMA, same as items above.

| Method | Endpoint | ACL | Description |
|---|---|---|---|
| `GET` | `/V1/rma/:rmaId/comments` | `MageOS_RMA::rma_manage` | List comments for an RMA (SearchCriteria) |
| `POST` | `/V1/rma/:rmaId/comments` | `MageOS_RMA::rma_manage` | Add comment to an RMA |

### Lookup Entities

Each lookup entity (status, reason, resolution type, item condition) exposes full CRUD endpoints.

#### Statuses

| Method | Endpoint | ACL |
|---|---|---|
| `GET` | `/V1/rma/status/:entityId` | `MageOS_RMA::rma_status` |
| `POST` | `/V1/rma/status` | `MageOS_RMA::rma_status` |
| `PUT` | `/V1/rma/status/:entityId` | `MageOS_RMA::rma_status` |
| `DELETE` | `/V1/rma/status/:entityId` | `MageOS_RMA::rma_status` |
| `GET` | `/V1/rma/status/search` | `MageOS_RMA::rma_status` |

#### Reasons

| Method | Endpoint | ACL |
|---|---|---|
| `GET` | `/V1/rma/reason/:entityId` | `MageOS_RMA::rma_reason` |
| `POST` | `/V1/rma/reason` | `MageOS_RMA::rma_reason` |
| `PUT` | `/V1/rma/reason/:entityId` | `MageOS_RMA::rma_reason` |
| `DELETE` | `/V1/rma/reason/:entityId` | `MageOS_RMA::rma_reason` |
| `GET` | `/V1/rma/reason/search` | `MageOS_RMA::rma_reason` |

#### Resolution Types

| Method | Endpoint | ACL |
|---|---|---|
| `GET` | `/V1/rma/resolution-type/:entityId` | `MageOS_RMA::rma_resolution_type` |
| `POST` | `/V1/rma/resolution-type` | `MageOS_RMA::rma_resolution_type` |
| `PUT` | `/V1/rma/resolution-type/:entityId` | `MageOS_RMA::rma_resolution_type` |
| `DELETE` | `/V1/rma/resolution-type/:entityId` | `MageOS_RMA::rma_resolution_type` |
| `GET` | `/V1/rma/resolution-type/search` | `MageOS_RMA::rma_resolution_type` |

#### Item Conditions

| Method | Endpoint | ACL |
|---|---|---|
| `GET` | `/V1/rma/item-condition/:entityId` | `MageOS_RMA::rma_item_condition` |
| `POST` | `/V1/rma/item-condition` | `MageOS_RMA::rma_item_condition` |
| `PUT` | `/V1/rma/item-condition/:entityId` | `MageOS_RMA::rma_item_condition` |
| `DELETE` | `/V1/rma/item-condition/:entityId` | `MageOS_RMA::rma_item_condition` |
| `GET` | `/V1/rma/item-condition/search` | `MageOS_RMA::rma_item_condition` |

## GraphQL API

The module provides GraphQL queries and mutations for headless frontend integration.

### Queries

#### customerReturns

Returns a paginated list of returns for the logged-in customer. Requires customer token.

```graphql
query {
    customerReturns(pageSize: 10, currentPage: 1) {
        items {
            rma_id
            increment_id
            order_number
            status { code label }
            created_at
        }
        total_count
        page_info { page_size current_page total_pages }
    }
}
```

#### customerReturn

Returns a single return by ID for the logged-in customer. Requires customer token.

```graphql
query {
    customerReturn(rma_id: 1) {
        rma_id
        increment_id
        order_number
        status { id code label }
        reason { id code label }
        resolution_type { id code label }
        items {
            product_name
            product_sku
            qty_requested
            condition { code label }
        }
        comments {
            comment_id
            author_type
            author_name
            comment
            created_at
        }
    }
}
```

#### guestReturn

Returns a single return for a guest order, authenticated by order number and email.

```graphql
query {
    guestReturn(order_number: "000000001", email: "guest@example.com", rma_id: 1) {
        rma_id
        increment_id
        status { code label }
        items { product_name qty_requested }
    }
}
```

#### returnComments

Returns a paginated list of customer-visible comments for a return. Requires customer token.

```graphql
query {
    returnComments(rma_id: 1, pageSize: 50, currentPage: 1) {
        items {
            comment_id
            author_type
            author_name
            comment
            created_at
        }
        total_count
    }
}
```

### Mutations

#### createCustomerReturn

Creates a return for a customer order. Requires customer token.

```graphql
mutation {
    createCustomerReturn(input: {
        order_id: 1
        reason_id: 1
        resolution_type_id: 1
        items: [
            { order_item_id: 1, qty_requested: 1, condition_id: 1 }
        ]
    }) {
        return {
            rma_id
            increment_id
            status { code label }
        }
    }
}
```

#### createGuestReturn

Creates a return for a guest order, authenticated by order number and email.

```graphql
mutation {
    createGuestReturn(input: {
        order_number: "000000001"
        email: "guest@example.com"
        reason_id: 1
        resolution_type_id: 1
        items: [
            { order_item_id: 1, qty_requested: 1, condition_id: 1 }
        ]
    }) {
        return {
            rma_id
            increment_id
            status { code label }
        }
    }
}
```

#### addReturnComment

Adds a comment to a return. Requires customer token.

```graphql
mutation {
    addReturnComment(input: {
        rma_id: 1
        comment: "When will my refund be processed?"
    }) {
        comment_id
        author_type
        author_name
        comment
        created_at
    }
}
```

### Authentication

| Operation | Auth |
|---|---|
| `customerReturns`, `customerReturn`, `returnComments`, `addReturnComment` | Customer token (`Authorization: Bearer <customer_token>`) |
| `createCustomerReturn` | Customer token — ownership of the order is verified |
| `guestReturn`, `createGuestReturn` | No token — authenticated by `order_number` + `email` |

### Types

All lookup fields (status, reason, resolution_type, condition) return a `ReturnLookupValue` with `id`, `code` and `label`. The `label` is store-localized based on the current store view header (`Store`).

## Hyvä Theme Compatibility

This module is **Hyvä-ready** out of the box. It includes both Luma (default) and Hyvä templates within the same module — no separate compatibility module is needed.

### How it works

The module ships `hyva_` prefixed layout XML files alongside the standard Luma layout files. When running under a Hyvä theme, Magento automatically processes these `hyva_*` handles **after** the regular handles. The Hyvä layouts remove the Luma blocks and replace them with blocks pointing to Alpine.js + Tailwind CSS templates.

### What's included

| Luma layout | Hyvä layout | Purpose |
|---|---|---|
| `customer_account.xml` | `hyva_customer_account.xml` | "Withdrawals and Returns" sidebar link |
| `rma_customer_history.xml` | `hyva_rma_customer_history.xml` | Returns list page |
| `rma_customer_view.xml` | `hyva_rma_customer_view.xml` | Return detail + comments |
| `rma_customer_create.xml` | `hyva_rma_customer_create.xml` | Create return form |
| `rma_guest_create.xml` | `hyva_rma_guest_create.xml` | Guest return form |
| `sales_order_view.xml` | `hyva_sales_order_view.xml` | "Withdraw from purchase" button (customer) |
| `sales_guest_view.xml` | `hyva_sales_guest_view.xml` | "Withdraw from purchase" button (guest) |

### Templates

Hyvä templates are located under `view/frontend/templates/hyva/` and use:

- **Alpine.js** for all interactive behavior (AJAX item loading, comments polling, form validation)
- **Tailwind CSS** utility classes for styling
- **Native `fetch()`** instead of jQuery `$.ajax()`
- **`hyva.getCookie('form_key')`** for CSRF token retrieval instead of jQuery Cookie

The comments system implements the same smart polling mechanism as the Luma version (10s → 30s → 60s backoff, Visibility API pause/resume) using plain Alpine.js.

### Tailwind Build

Hyvä automatically discovers and purges Tailwind classes from module templates. After installing or updating this module, rebuild Tailwind from your Hyvä theme:

```bash
cd app/design/frontend/<Vendor>/<theme>/web/tailwind
npm run build
```

## Status Codes

Status codes are defined as constants in `Model\RMA\StatusCodes`:

| Constant | Value |
|---|---|
| `NEW_REQUEST` | `new_request` |
| `NEED_DETAILS` | `need_details` |
| `APPROVED` | `approved` |
| `REJECTED` | `rejected` |
| `SHIPPED_BY_CUSTOMER` | `shipped_by_customer` |
| `RECEIVED_BY_ADMIN` | `received_by_admin` |
| `CANCELED_BY_CUSTOMER` | `canceled_by_customer` |
| `RESOLVED` | `resolved` |
