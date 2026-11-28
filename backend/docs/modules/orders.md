---
title: Orders
covers:
  - app/Orders
  - app/Listeners/ClearCartOnOrderPlaced.php
  - app/Policies/OrderPolicy.php
  - app/Policies/SellerOrderPolicy.php
  - resources/views/pages/storefront/⚡order-index.blade.php
  - resources/views/pages/storefront/⚡order-show.blade.php
  - resources/views/pages/storefront/⚡order-success.blade.php
  - resources/views/pages/seller/⚡orders-index.blade.php
  - resources/views/pages/seller/⚡orders-show.blade.php
  - resources/views/pages/admin/⚡orders-index.blade.php
  - resources/views/pages/admin/⚡orders-show.blade.php
  - resources/views/pages/admin/⚡refunds-index.blade.php
verified: 90aebc1
---

# Orders

## In one minute

The Orders module turns a checkout into an **order**, splits it into one **seller order** per seller, and follows
each package until it is delivered, cancelled, returned or refunded.

Example: a customer buys 2 lamps from Origin Items and 1 puzzle from Giftkidukan in one checkout.

- That is **one order** (what the customer sees, with one total).
- It has **two seller orders**, one per seller. Each is a separate package with its own status, courier and invoice.
- Each seller order has **order items**: "Moon Lamp × 2" and "Jigsaw × 1", with the price and tax at the moment of
  buying, so later price changes never change past orders.

The module also keeps the **customer refunds**: what the customer is owed back when something is cancelled, returned
or not delivered.

**Not in this module:** how the customer pays ([Payments](/modules/payments)), couriers and tracking (Shipping), fees
(Fees), seller payouts (Settlements), the return request itself (Returns). Those modules use Orders to change orders.

## Where the code is

```
app/Orders/
├── OrdersServiceProvider.php   which class answers which contract
├── Services/                   the real work
├── Contracts/                  what other modules may ask
├── Adapters/                   answers questions other modules ask in their own words (Helpdesk, Coupons, Reviews)
├── Models/                     Order, SellerOrder, OrderItem, OrderStatusHistory, CustomerRefund, ...
├── Enums/                      order, seller order, payment and refund statuses
├── Events/                     "an order was placed", "a package was delivered", ...
└── DTOs/                       data passed to and from other modules
```

| Class | What it does |
|---|---|
| [`OrderService`](../../app/Orders/Services/OrderService.php) | Places orders, changes a seller order's status, cancels, puts stock back, keeps the order's status in step with its packages |
| [`SellerOrderFulfillmentService`](../../app/Orders/Services/SellerOrderFulfillmentService.php) | What couriers and returns do to a package: shipped, delivered, partly delivered, returned to seller, lost; invoice numbers |
| [`CustomerRefundService`](../../app/Orders/Services/CustomerRefundService.php) | Creates refunds, works out how much is owed per unit, records payouts, sends online refunds back through Payments |
| [`ReplacementOrderService`](../../app/Orders/Services/ReplacementOrderService.php) | Creates a free replacement package when a return asks for one |
| [`UnitRefundCalculator`](../../app/Orders/Services/UnitRefundCalculator.php) | How much one returned unit is worth after its share of the coupon |
| Lookup services (`SellerOrderStatusLookupService`, `SellerOrderShippingDetailsLookupService`, `ReturnableOrderLookupService`, `SellerOrderReturnWindowLookupService`, `OrderItemsFeeLookupService`) | Read-only answers for other modules, through contracts |

## Data

| Table | One row for | Important columns |
|---|---|---|
| `orders` | each checkout | `order_number`, customer, delivery address (a copy), `status`, `payment_method`, `payment_status`, totals, coupon, `source` (cart or buy now) |
| `seller_orders` | each seller's package | seller, `status`, totals, courier and tracking, invoice number, dates for each step |
| `order_items` | each line | product, variant, seller, price, quantity, coupon share, HSN, GST, personalisation, declaration |
| `order_status_histories` | each status change of a package | from, to, who did it, why, when |
| `customer_refunds` | each refund owed to a customer | amount, `status`, where it is paid (UPI, bank or original payment method) |
| `customer_refund_items` | each refunded line | units, amount |
| `seller_invoice_sequences` | each seller and financial year | the next invoice number |

Orders, seller orders and refunds use **ULIDs** as ids (text, not numbers). Money is in **paise**.

**Copies on purpose:** the delivery address, product title, image, price, tax and declaration are copied onto the
order when it is placed. If the seller later edits the product, past orders still show what the customer bought.

### The seller's copy on each package

Each `seller_orders` row also carries the seller as they were when the order was placed, in `seller_snapshot`
(JSON): store name, legal name, business type, GSTIN, PAN (encrypted), email, phone and the full pickup address
with its fingerprint. Spec: [`docs/prompts/seller-snapshot.md`](../prompts/seller-snapshot.md).

- Read it only through `$sellerOrder->sellerSnapshot()` (`App\Orders\Data\SellerSnapshot`), never the raw JSON.
  Orders from before the copy existed fall back to the old columns plus the live profile.
- To copy another field: add it to `SellerSnapshot` (`fromProfile`, `toStorage`, `fromStorage`) and raise `VERSION`.
- The invoice, credit notes, courier booking and order pages all use the copy. Contacting the seller and payouts
  use the seller's **current** details; bank details are never copied.
- The courier collects from the copied pickup address. `SellerWarehouseRegistry` keeps one courier warehouse per
  seller, courier and address (`seller_shipping_profiles.address_hash`); the first keeps the usual name, others
  add `-` and 8 characters of the fingerprint.
- Admin can change one package's pickup address on the order page before it is handed to a courier
  (`SellerOrderPickupService`). It must stay in the same state, the invoice keeps the original address, and the
  change is logged as `order.pickup_changed`.

### A package's journey (seller order status)

```mermaid
stateDiagram-v2
    [*] --> pending_payment: online order, not paid yet
    pending_payment --> placed: paid
    pending_payment --> cancelled: not paid in time
    [*] --> placed: COD order
    placed --> confirmed: seller accepts
    confirmed --> packed: seller packs
    packed --> shipped: courier picks up
    shipped --> delivered
    shipped --> partially_delivered: some items refused
    shipped --> rto: returned to seller
    shipped --> lost: lost in transit
    placed --> cancelled: customer or seller cancels
    confirmed --> cancelled
    delivered --> partially_refunded: return of some items
    delivered --> refunded: return of everything
```

| Status | Means | Who moves it there |
|---|---|---|
| Awaiting payment | online order not paid; hidden from the seller | Payments |
| Placed | new order for the seller | checkout, or Payments once paid |
| Confirmed | seller accepted it | seller |
| Packed | ready to ship | seller |
| Shipped | courier has it | seller, or Shipping when a shipment is booked |
| Delivered / Partially delivered | reached the customer, all or some items | Shipping (tracking), or admin |
| Returned to origin (RTO) / Lost | did not reach the customer | Shipping and Returns |
| Cancelled | stopped before shipping | customer, seller or admin; Payments for unpaid orders |
| Refunded / Partially refunded | money returned after a return | Returns |

The **order's** status is worked out from its packages by `OrderService::updateParentOrderStatus()`: all cancelled
→ Cancelled; all delivered → Completed; some cancelled → Partially cancelled; and so on. You never set it by hand.

## How it works

### Placing an order

`OrderService::place()` takes a `PlaceOrderData` (who, which address, which lines, which payment method, the total
the customer saw) and does this:

1. **Same checkout twice?** If an order already exists for this checkout, it returns that one. A double click never
   makes two orders.
2. **Checks the customer and address.** The address must belong to the customer.
3. **Checks every line.** The listing must be live, not the customer's own, in stock, and have personalisation details
   if the product is made to order.
4. **Applies the coupon** (asks the Coupons module) and works out the total.
5. **Compares totals.** If the price changed since checkout started, it stops and shows the new total.
6. **Checks the payment method** with Payments (for example, COD may be off or the order above the COD limit).
7. **Saves everything in one database transaction**: the order, takes the stock (only if enough is left), one seller
   order per seller, the order items with their copies, a status history row, and the coupon use. If anything fails,
   nothing is saved.
8. **After saving**, for a COD order: fires `OrderPlaced` (the Fees module works out fees, the cart is emptied) and
   emails the customer and each seller. Customers who signed up by phone may have no email; that is fine.
   For an online order, step 8 waits until Payments confirms the money (`confirmPaidOrder()`).

### Changing a package's status

All status changes go through `OrderService::transitionSellerOrderStatus()`. It:

1. saves the new status and the date for that step (confirmed, packed, shipped, delivered, cancelled);
2. writes a row in `order_status_histories` (who, why);
3. updates the order's overall status;
4. after saving, fires the matching event (`SellerOrderShipped`, `SellerOrderDelivered`, `SellerOrderCancelled`,
   `SellerOrderReturnedToOrigin`) so other modules react.

The seller's order page calls it for **Confirm**, **Pack** and **Mark shipped**. Shipping calls
`SellerOrderFulfillmentService::markShipped()` / `markDelivered()` when the courier reports. The enum methods
`canConfirm()`, `canPack()`, `canShip()`, `canCancelByCustomer()` say which step is allowed when.

### Cancelling

`OrderService::cancelSellerOrder()` works while a package is Placed or Confirmed. It puts the stock back, releases the
coupon share, refreshes the product's buy box, and fires `SellerOrderCancelled` (Settlements cancels the seller's
payment for it). If the order was **paid online**, it also creates a refund for the package.

### Refunds

`CustomerRefundService::createRefund()` is called by Returns (approved return), by undelivered packages, and by
cancellation of a paid order. It:

1. works out each unit's value after its share of the coupon (`UnitRefundCalculator`), never refunding more units than
   were bought;
2. saves the refund and its lines, and releases the coupon for those units;
3. for **COD**: nothing was charged for undelivered items, so those refunds are "Not charged". For returns the
   customer adds UPI or bank details on their order page, and staff pay by hand and record the bank reference (UTR)
   on **Admin → Refunds**;
4. for **online** orders: after saving, sends it back to the card or UPI through Payments (see
   [Payments → refunds](/modules/payments#refunds-to-the-card-or-upi)).

A refund that is still owed (pending, in progress or failed) stops the customer deleting their account.

### Invoices

`SellerOrderFulfillmentService::getOrCreateInvoiceNumber()` gives each package a GST invoice number from the seller's
own sequence for the Indian financial year (April to March), the first time an invoice is needed.

## Works with

| Module | How | Why |
|---|---|---|
| Payments | contracts both ways; direct calls `confirmPaidOrder()`, `expireUnpaidOrder()` | allowed payment methods, online payments and refunds |
| Coupons | contracts `CouponEvaluatorInterface`, `CouponRedemptionInterface` | apply the coupon, record and release its use |
| Catalog | `DeclarationService` | copy the seller's declaration onto each order item |
| Personalisation | `PersonalisationService` | check the made-to-order details |
| Fees | event `OrderPlaced`; contract `OrderItemsFeeLookupInterface` | work out fees per item |
| Settlements | events `SellerOrderDelivered`, `SellerOrderCancelled`, `SellerOrderReturnedToOrigin`, `SellerOrderPartialDelivered` | hold, release or cancel the seller's money |
| Shipping | contracts `SellerOrderShippingDetailsLookupInterface`, `SellerOrderFulfillmentInterface` | what to ship and where; mark shipped and delivered |
| Returns | contracts `ReturnableOrderLookupInterface`, `CustomerRefundServiceInterface`, `ReplacementOrderServiceInterface`, `OrderRestockInterface` | what can be returned, refunds, replacements, restock |
| Helpdesk, Reviews, Coupons | adapters in `app/Orders/Adapters` | "which orders does this customer have?", "did they receive this product?", "is this a new customer?" |

Orders must not use the Checkout module's code. A test in `tests/Feature/Architecture/` checks this.

## Entry points

| What | Where | Who |
|---|---|---|
| My orders | `/orders` | customer |
| Order page (cancel, return, refund details) | `/orders/{number}` | the customer who owns it (`OrderPolicy`) |
| Order placed | `/orders/{number}/success` | the customer who owns it |
| Seller orders | `/seller/orders`, `/seller/orders/{id}` | the seller of that package (`SellerOrderPolicy`); unpaid online orders are hidden |
| Admin orders | `/admin/orders`, `/admin/orders/{id}` | staff with `orders.view`; changing status needs `orders.manage` |
| Admin refunds | `/admin/refunds` | staff with `returns.view`; paying out needs `refunds.manage` |

## Settings

| Setting | Where |
|---|---|
| Return window (days) per product type | the vertical's `return_window_days`, default `config('returns.default_return_window_days')` (7) |
| Payment methods allowed | Admin → Payment Settings (Payments module) |

## Watch out

- **Never change a seller order's `status` column directly.** Use `transitionSellerOrderStatus()` (or the fulfilment
  service) so history, the order's status and events stay right.
- **Never trust the browser's total.** `place()` recalculates and refuses if it differs.
- **Stock is taken when the order is saved**, including unpaid online orders. Every path that ends an order early
  (cancel, expiry, return to seller) must put it back.
- **Some order fields are copies.** Don't "fix" an old order by reading today's product or today's seller profile.
- **Customers may have no email** (phone sign-up). Any new email to customers must check for it.
- **Never write "Cash on Delivery" as fixed text.** Show `$order->payment_method->label()`, and for sellers and couriers
  `PaymentMethod::collectionNote()` ("the courier collects ₹666" or "Paid online: nothing to collect"). Show stored
  statuses with `SellerOrderStatus::labelFor()`, not the raw value.
- **Product images on order items** are saved with the order. Show them with `OrderItem::imageUrl()`, which handles
  both full addresses and older stored paths.
- **Adding a payment method or status:** PHPStan lists each `match` that must handle it. Decide each one.

## Tests

| File | Covers |
|---|---|
| [`OrderServiceTest.php`](../../tests/Feature/Orders/OrderServiceTest.php) | placing orders, stock, totals, coupons, mails, checkout confirm |
| [`OrderStatusWorkflowTest.php`](../../tests/Feature/Orders/OrderStatusWorkflowTest.php) | confirm → pack → ship → deliver, and what is not allowed |
| [`ParentOrderRtoRollupTest.php`](../../tests/Feature/Orders/ParentOrderRtoRollupTest.php) | the order's status worked out from its packages |
| [`CustomerRefundTest.php`](../../tests/Feature/Orders/CustomerRefundTest.php) | refund amounts, payouts, failures |
| [`MultiSellerVisibilityTest.php`](../../tests/Feature/Orders/MultiSellerVisibilityTest.php), [`OrderAuthorizationTest.php`](../../tests/Feature/Orders/OrderAuthorizationTest.php) | each seller sees only their package; customers only their orders |
| [`SellerSnapshotTest.php`](../../tests/Feature/Orders/SellerSnapshotTest.php) | the seller copy on orders, warehouses per pickup address, admin pickup change |
| [`AccountDeletionOrderHistoryTest.php`](../../tests/Feature/Orders/AccountDeletionOrderHistoryTest.php) | order history when an account is deleted; open refunds block deletion |

```bash
php artisan test --compact tests/Feature/Orders
```

## How to change it: add a new package status

1. Add the case to [`SellerOrderStatus`](../../app/Orders/Enums/SellerOrderStatus.php) with its label, and decide which
   `can...()` methods and groups (`isClosedUndelivered()`, `isDeliveredToCustomer()`) include it.
2. If it needs a date column, add a migration and set it in `transitionSellerOrderStatus()`.
3. Decide how `updateParentOrderStatus()` treats it for the order's overall status.
4. If other modules must react, add an event and fire it after the change is saved.
5. Show it on the customer, seller and admin order pages.
6. Run `composer ci:check`: PHPStan points at any `match` that now misses the new case.
