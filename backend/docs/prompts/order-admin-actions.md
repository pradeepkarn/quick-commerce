# Admin order actions: cancel, test, archive, delete

Admin can cancel any order at any stage (paid or not), mark it as a test order, archive it, restore it, or delete it
for good. Test and archived orders disappear from everywhere except admin's own lists; deleted orders disappear from
admin too. Any page that still points at a missing or hidden order shows **"Order not available"** instead of breaking.

Planned 2026-11-15. Decisions from the owner: archive hides everywhere (also from reports); any order may be deleted.

## The actions (Admin → Orders → an order)

| Action | Who | What happens |
|---|---|---|
| **Cancel order** | `orders.manage` | Every package is cancelled through the existing cancellation (stock back, coupon released, order history). Allowed at any stage, even shipped or delivered, with a reason. **Paid online:** admin chooses: *refund through the payment gateway* (the usual refund), *already refunded outside the site*, or *no refund (test payment)*. **Courier booked:** the pickup is cancelled with the courier when it has not been picked up yet; otherwise admin is told to arrange the return with the courier. Customer and seller get the usual cancellation emails (none for test orders). |
| **Mark as test** | `orders.manage` | The order is cancelled the same way (no refund, no emails) and flagged **test**. It is hidden from everyone but admin and left out of every report. |
| **Archive** | `orders.manage` | Flagged **archived**: hidden from customers, sellers, admin's normal list and every report and export, as chosen. Nothing else changes (no refund, no stock change). |
| **Restore** | `orders.manage` | Takes a test or archived order back to normal (a cancelled order stays cancelled). |
| **Delete permanently** | Super admin only | Admin types the order number to confirm. The order and everything that only exists for it (packages, items, status history, shipments, invoice and fee snapshots, settlement and ledger rows, refunds, credit notes, return requests, payment records, coupon redemptions) are removed. Records in other modules that mention it (support cases, reviews, visitor insights) stay and show "Order not available". A **deletion log** keeps the order number, customer, sellers, totals, payment, invoice number if any, who deleted it, when and why. Cannot be undone. |

Every action asks for a reason, is written to the admin activity log, and shows on the order's history.

## Hidden everywhere (test and archived)

- **Customers:** My orders, order page, order emails and tracking, reviews ("write a review" eligibility), returns,
  support (the order cannot be picked; existing cases show "Order not available").
- **Sellers:** order lists, packages, pick-up and labels, dashboard numbers, returns, payouts and settlements, reports
  and exports.
- **Admin:** left out of the normal Orders list, dashboard, every report and export (orders, GST sales, GST HSN, TCS,
  settlements, coupons, visitor insights). Shown only under the new **Test** and **Archived** tabs.
- **Background work:** unpaid-order expiry, payout runs, review requests and reminders skip them.

## "Order not available"

Wherever a page or email builds a link or line from an order (support cases, reviews, refunds, returns, visitor
insights, settlements, admin pages of other modules), a deleted order, or an order hidden from that viewer, shows
"Order not available" (plain text, no link) and the page keeps working.

## Admin Orders list

Tabs: **Active** (default, as today), **Cancelled**, **Test**, **Archived**, and **Deleted** (the deletion log,
read-only). Each order row and page shows a badge when the order is test or archived.

## Warnings shown before acting

- **Archive or delete of a real order** (paid, invoiced, or delivered): "This order will no longer appear in your GST,
  TCS and sales reports. Keep your own record of it for GST (about 6 years)."
- **Delete:** also "This cannot be undone."
- **Cancel after shipping:** "The parcel has left the seller. Arrange its return with the courier."

## Data

- `orders.admin_state` (`test` | `archived` | null), `admin_state_reason`, `admin_state_at`, `admin_state_by`.
- One place decides visibility: `Order::scopeVisible()` / `SellerOrder::scopeVisible()`, used by customer, seller,
  report and background queries, so a new feature only has to use it.
- `deleted_orders` table: the deletion log (no foreign keys, so it survives the deletion).

## Phases

- **O1:** cancel at any stage (with the refund choice and courier cancellation), mark as test, archive, restore, the
  admin tabs, hiding everywhere, "Order not available".
- **O2:** permanent delete with the deletion log, then cleaning the 3 live orders when the owner says which.

## Tests

Cancel at each stage (placed, packed, shipped, delivered; COD and paid online with each refund choice), stock and
coupon restored once; test and archived orders absent from every customer, seller and admin list, report and export,
and from settlements and background jobs; restore brings them back; "Order not available" on support cases, reviews,
refunds and insights for hidden and deleted orders; delete removes the order's own records, keeps others, writes the
log, needs the typed order number and a super admin; permissions for every action.

## As built (O1, 2026-11-15)

- Hiding: `App\Shared\Concerns\ExcludesHiddenOrders` is a global scope on Order, SellerOrder, OrderItem,
  CustomerRefund, CreditNote, Shipment, ReturnRequest, SellerOrderSettlement and SellerLedgerEntry. Admin screens
  use `Model::includingHiddenOrders()`. A seller order copies its order's `admin_state`.
- The actions live in `App\Services\AdminOrderActions` (cancel with gateway / outside / no refund, mark as test,
  archive, restore). Cancel reuses `OrderService::cancelSellerOrder`, which now takes a `$refund` flag; courier bookings
  are cancelled first, and a failed courier cancel or a shipped parcel only gives a warning.
- Admin opens a hidden order by its address: `Order::resolveRouteBindingQuery` drops the scope on `admin.*` routes only.
- "Order not available": `bootstrap/app.php` shows `errors.order-unavailable` (404) for a missing Order or SellerOrder
  and for every 404 on the customer and seller order pages.
- Also covered: review eligibility, the unverified-user prune, insights order events, admin payments list, and order
  emails (`deleteWhenMissingModels`).
- Tests: `tests/Feature/Admin/AdminOrderActionsTest.php`.
- Not in O1: permanent delete and the deletion log (O2). Coupon release on cancel is the existing
  `cancelSellerOrder` code, so it isn't tested again here.

## As built (O2, 2026-11-15)

- `App\Services\AdminOrderDeletion` deletes by table name (it must also reach rows the hidden-orders scope leaves
  out), children first, in one transaction. Packages not yet shipped are cancelled first (stock and coupon back, no
  refund, no emails). Shipping labels, manifests, and return and RTO photos are deleted after the rows are gone.
- Kept but unlinked: support cases keep the order number and show "Order not available"; reviews lose the item link;
  another order's replacement links are cleared.
- Blocked: an order whose seller was already paid in a payout, because deleting it would break that payout. Archive it instead.
- Log: `deleted_orders` (no foreign keys) holds the order number, customer, status, payment, totals, packages with
  invoice numbers, payments with gateway ids, rows removed per table, reason, and who deleted it and when. Also written
  to the admin activity log as `order.deleted`.
- UI: Admin order page → "Delete…" (super admin only). Admin types the order number and a reason.
