# Order alerts and refund tracking

Status (2026-11-18): approved; **R1 live** (848363b) and **R2 live** (e91f9b2), 2026-11-18; **R3 built** on branch `order-alerts`, not yet live.

## Why

Live order **KH-20261118-HRSCPL** (₹699, paid online with Razorpay, cancelled by the customer 11 minutes later):

1. On cancel the site created a refund and tried Razorpay at once. Razorpay refused: *"Your account does not have
   enough balance to carry out the refund operation"* (a new account has no settled money yet). The refund was left
   **pending, waiting for a manual payout**, and the customer was asked for UPI details (they entered them).
2. The owner then refunded from the **Razorpay dashboard**. The site has never received a Razorpay webhook (0 ever),
   so it still shows the refund as pending, and a manual UPI payout could pay the customer **twice**.
3. The owner got emails only from Razorpay, none from the site: the site emails admins only about failed refunds.

## R1: refunds done in the Razorpay dashboard

- **Admin → refund: "Already refunded in Razorpay"**: admin enters the Razorpay refund ID (`rfnd_…`). The site asks
  Razorpay for that refund and checks it belongs to this order's payment and is for this refund's amount (or less, a
  partial refund is refused with a clear message). Then the refund becomes *Refunded to the original payment method*
  (paid when Razorpay says processed, else processing; the existing 15-minute check finishes it), with the ID saved, the
  customer emailed (existing refund email) and the manual payout buttons gone. Only for online orders.
- **Webhook**: a `refund.processed` / `refund.failed` from Razorpay for a refund the site did not start (made in the
  dashboard) is matched to the order's pending refund by payment ID and amount, and recorded the same way. Needs the
  owner to add the webhook in the Razorpay dashboard (below).
- **Payment status shown as "Refunded"** (or "Partly refunded") on the customer's order page, admin's order page and
  lists, worked out from the refunds paid; the stored payment status is unchanged.

### As built (R1)

- Admin → Refunds: a pending refund of an online order shows **Already refunded in Razorpay** with a box for the
  refund ID (`rfnd_…`). `CustomerRefundService::recordGatewayRefund()` asks Razorpay for it
  (`GatewayRefundInterface::findOrderRefund()`): refused if Razorpay can't find it, if it is for another payment, for
  another amount, or failed. Recorded refunds go to the original payment method (Paid, or Processing until Razorpay
  processes it), any UPI or bank details the customer gave are removed, the customer gets the refund email, and the
  manual payout buttons stop showing. Logged as `refunds.gateway_recorded`.
- Webhook: `applyGatewayRefund()` now matches a `refund.processed` for a refund the shop didn't start to the order's
  oldest pending refund with exactly that amount (`matchDashboardRefund()`, via `orderIdForPayment()`); a smaller
  (partial) refund is left for admin.
- The shop's own automatic refund now only updates a refund that is still pending without an ID, so a webhook that
  got there first is never overwritten.
- `Order::paymentLabel()`: Refunded / Partly refunded / Refund in progress / the stored status, on the admin order list,
  the admin order page and the customer's order page ("Online · Refunded"). The stored payment status is unchanged.
- Tests: the R1 block at the end of `tests/Feature/Payments/RazorpayPaymentTest.php`.

## R2: the customer's payment timeline

On the order page, one "Payment" box in date order: *Paid ₹699 online (Razorpay, 18 Nov 12:05)* → *Order cancelled
by you (18 Nov 12:16)* → *Refund ₹699: started / waiting for your UPI details / processing / refunded to your original
payment method on 18 Nov, reference rfnd_… (banks take 5–7 working days to show it) / failed: we will contact you*.
COD orders show the same with "Pay on delivery" and UPI/bank payouts.

### As built (R2)

- `App\Orders\Support\PaymentTimeline::for($order)`: the steps in date order, each with a time, a title, an optional
  detail and a tone (done, waiting, problem). Online: paid (time and the last 6 characters of the payment reference,
  from the package history), not paid, or waiting for payment. Cash on delivery: to pay on delivery, then paid per
  delivered package. Each cancelled package: by you / by the seller / by us / payment not completed; only the
  customer's own reason is shown, never a seller's or admin's note. Each refund: started, then refunded to the original
  payment method (reference last 6, "banks usually take 5–7 working days"), paid to the masked UPI or bank (UTR last
  4), being refunded, waiting for UPI or bank details, we'll pay it to (masked), or could not be paid.
- Shown as a "Payment" box under the payment method in the order summary
  (`resources/views/components/orders/payment-timeline.blade.php`); the per-package refund cards stay as they were.
- Kept apart from the `headless` branch: a new class and view, plus one line on the order page.
- Tests: the R2 block at the end of `tests/Feature/Payments/RazorpayPaymentTest.php`.

## R3: order alerts by email to the owner

- **Admin → Settings → Order alerts**: one or more email addresses (first: originkart@gmail.com), and a switch per
  kind of alert. Super admin or `settings.manage` only.
- Alerts (each with order number, brand, amount, customer name, what happened, a link to the admin order page):
  - new order: paid online, or cash on delivery;
  - order or package cancelled (by customer, seller or admin, with reason);
  - refund: started, could not go back to the card/UPI automatically (needs action), refunded, failed;
  - return requested; delivery failed; returned to origin (RTO).
- Sent in the background through Brevo from store@khilauna.com; one email per event, never per page view.
- Customer emails are unchanged.

### As built (R3)

- Module `App\Alerts` (its own service provider, registered from `AppServiceProvider` so `bootstrap/providers.php` stays free for the multi-site branch; nothing in Orders, Returns or Shipping calls it):
  `OrderAlertSubscriber` listens to `OrderPlaced`, `SellerOrderCancelled`, `CustomerRefundChanged` (new, in Orders:
  started for a cash-on-delivery refund to pay by hand, needs action when Razorpay won't refund by itself, paid,
  failed), `ReturnRequested` (new, in Returns), `ShipmentDeliveryFailed` and `SellerOrderReturnedToOrigin`.
  `OrderAlerts::send()` queues one `OrderAlertMail` to every address, for the kinds switched on.
- The email: headline, an action note where needed ("Never both" for a refund to make by hand), order number,
  total, payment and its refunded state, customer's name, placed date, the event's details (seller, reason, refund
  amount, masked payout, reference) and a button to the order in admin. No phone, address or full payout details.
- Customer refund details (added 2026-11-19, after KH-20261118-HRSCPL's customer gave a UPI ID nobody saw): when a
  customer saves or changes UPI or bank details for a refund, `CustomerRefundChanged` `details_added` /
  `details_changed` sends "Customer added (changed) refund details" with the details masked and what to do (pay it in
  Refunds, or record the Razorpay refund ID if already refunded there; never both). The full details are only in
  Admin → Refunds and on the admin order page, and are removed once the money goes back to the original method.
- Not sent: a cancellation of an online order that was never paid (abandoned at the payment page). An alert that
  can't be built is logged and skipped; it never stops the order, refund or return.
- Admin → Settings → Email → **Order alerts**: up to 5 addresses (commas, spaces or new lines; each once, checked)
  and a switch per kind; saving needs Branding: manage. Table `order_alert_settings` (one row). No address = no alerts.
- Tests: `tests/Feature/Alerts/OrderAlertSettingsTest.php` and the R3 block in `RazorpayPaymentTest.php`.

## Owner's tasks

- Razorpay dashboard → Settings → Webhooks → add `https://www.khilauna.com/webhooks/payments/razorpay`, events
  `payment.captured`, `payment.failed`, `order.paid`, `refund.processed`, `refund.failed`, and the same secret as
  `RAZORPAY_WEBHOOK_SECRET` in the live `.env` (the owner set it; Claude never sees it).
- After R3 is live: originkart@gmail.com is set as the alert address (Admin → Settings → Email → Order alerts,
  where it can be changed).
- After R1 is live: record KH-20261118-HRSCPL's refund with its `rfnd_…` ID. **Until then, do not pay this customer by
  UPI.**
