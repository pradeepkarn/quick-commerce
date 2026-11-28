# Cancellation fee after a free window

Status (2026-11-22): **approved by the owner** (60-minute window). **C1 live** (a08d532); **C2 live** (a36338e); **C3 built** on branch `cancellation-fee-c3`,
not merged. Switched off until the owner turns it on (after the policy page says it).

A customer who paid online can cancel for free for a while after paying. After that, until the package is packed,
they can still cancel, but the **payment gateway's charge on that payment is kept** and the rest is refunded. Khilauna
stops losing the gateway fee (2% + 18% GST on it) on every prepaid order a customer cancels late.

## Why

Razorpay keeps its fee when a payment is refunded. Today a customer who cancels a paid order gets 100% back, so
Khilauna pays about ₹23.58 on every ₹999 cancelled (owner, 2026-11-18: "every transaction takes 2% Razorpay commission
+ 18% of 2% as GST when a customer cancels a prepaid order"). The owner chose a free window with the fee after it
(2026-11-22). Hold-then-capture (docs/prompts/payments.md, "Next") comes later and removes the cost for most early
cancellations; this rule still covers payments already captured.

## The rule

- **Free window:** for a set time after the payment was captured (`payments.captured_at`), the customer can cancel
  and gets **everything back**. Default **60 minutes**, set in Admin → Payments → Settings.
- **After the window**, while the customer can still cancel (package `placed` or `confirmed`, as today; after that
  they use returns): the refund is the amount paid for that package **less the cancellation fee**.
- **The fee = the gateway's own charge on that payment, with its GST**, as Razorpay reports it on the payment (`fee`,
  in paise, already includes the GST; `tax` is the GST part of it and is kept for the records). When the payment has no fee recorded (older payments, or another gateway), it is worked out:
  **2% of the amount + 18% GST on that**, both set in Admin → Payments → Settings.
- **Several packages in one order:** the fee on the payment is shared by each package's share of what was paid
  (rounded to the paisa), so cancelling one package costs only its share.
- **Never charged:**
  - cash on delivery (there is no gateway charge);
  - cancelled by the seller, by Khilauna (admin), for out of stock, or by the system (an unpaid order expiring);
  - inside the window;
  - a payment that failed or was never captured.
- The fee never takes the refund below zero, and is never more than the amount paid for the package.
- **Switch:** "Cancellation fee after the free window" on / off in Admin → Payments → Settings. **Off by default**:
  it is switched on only after the policy page is updated (below).

## Legal (owner and CA to check before switching on)

- The Consumer Protection (E-Commerce) Rules, 2020 say a marketplace may not charge a customer for cancelling after
  confirming a purchase unless it bears similar charges when it cancels the order itself. Here, any cancellation by
  the seller or Khilauna refunds **100%** and Khilauna bears the gateway fee.
- The charge must be clear **before** the customer pays: checkout, order page, confirmation email and the
  Cancellation & Refund policy page all say it (below).
- **GST on the fee:** ask the CA whether the amount kept is a cancellation charge that needs GST charged on it
  (and a document to the customer), or a recovery of the gateway cost. The build records it either way; no GST
  invoice for it is made until the CA answers.

## What customers see

- **Checkout**, next to Pay (online only): "Free cancellation for 60 minutes after paying. After that, until your
  order is packed, the payment gateway charge (about 2.4%) is kept if you cancel." with a link to the policy.
- **Order page**, for a paid online order still cancellable:
  - inside the window: "Free cancellation until 4:35 PM" (with the time left);
  - after it: "Cancelling now keeps the gateway charge of ₹23.58. You get ₹975.42 back.", shown before they confirm.
  - The cancel confirmation repeats the figures.
- **Order confirmation email** (online payments): one line with the free cancellation time and the rule.
- **Refund timeline** (order page and refund emails): "Refund ₹975.42 (paid ₹999.00, gateway charge kept ₹23.58)".
- **Cancellation & Refund policy page** (an existing content page the owner edits in Admin → Content): a draft
  paragraph is given in the build notes for the owner to paste and adjust.

## What admin and sellers see

- Admin → Payments → Settings: the switch, free window (minutes), and the fallback 2% and 18% GST.
- Admin refunds list and the admin order page: the fee kept on each refund, and a total of fees kept.
- The seller is not affected: a cancelled package is not settled to them either way.

## Build (chunks, each on its own branch, switched off until the owner says)

| Chunk | What |
|---|---|
| **C1 Fee data** | `payments.gateway_fee_paise` and `gateway_tax_paise` (new empty columns), filled from Razorpay's payment (`fee`, `tax`) when a payment is captured (return and webhook) and by `payments:reconcile` for older ones; `GatewayPaymentDto` gets the two figures. Settings: switch (off), window minutes (60), fallback percents (2, 18). `CancellationFeeCalculator`: for a package, whether the window is open, until when, and the fee and refund if cancelled now. |
| **C2 Cancelling** | Customer cancel on the order page shows the fee and refund before confirming; `OrderService::cancelSellerOrder` for actor `customer` after the window passes the reduced amount to `createRefund` (it already takes an amount) and saves `customer_refunds.cancellation_fee_paise` (new column). Every other actor stays 100%. Refund timeline, refund emails and admin refunds show the fee. |
| **C3 Telling the customer** | The checkout line, order page countdown, confirmation email line, and the policy paragraph for the owner. |

Tests: the window edge (59 and 61 minutes), Razorpay fee used when present and the fallback when not, sharing across
packages, COD and seller / admin / system cancellations never charged, refund never below zero, the switch off
changes nothing, no outside calls in tests (`Http::preventStrayRequests()`).

## As built (C1, branch `cancellation-fee-c1`)

- New empty columns: `payments.gateway_fee_paise` and `gateway_tax_paise`; `payment_settings.cancel_fee_enabled`
  (off), `cancel_free_minutes` (60), `cancel_fee_percent` (2) and `cancel_fee_gst_percent` (18).
- `GatewayPaymentDto` carries `feePaise` / `taxPaise` (Razorpay's `fee` / `tax`). `OnlinePaymentService::recordFees()`
  saves them when a payment is captured (return, webhook) and `payments:reconcile` fills them for payments captured
  without them; a saved fee is never overwritten.
- Admin → Payments → Settings → **Cancellation fee**: the switch, the free window and the two fallback percents,
  saved on their own (`PaymentSettingsService::updateCancellation`, logged).
- `CancellationFeeCalculator::forSellerOrder($package, $now)` → `CancellationFeeDto`: paid online or not, free
  until, the package's share of the gateway charge (reported, or 2% + 18% GST of the payment), the fee if cancelled
  now (only with the switch on and the window over), what was paid for the package (unit price less coupon, as a full
  cancellation refunds it) and the refund. Nothing uses it yet: cancelling is unchanged until C2.
- Tests: in `tests/Feature/Payments/RazorpayPaymentTest.php` (cancellation fee section).

## As built (C2, branch `cancellation-fee-c2`)

- New empty column `customer_refunds.cancellation_fee_paise`.
- `App\Orders\Contracts\CancellationFeeLookupInterface`, implemented by `CancellationFeeCalculator` (bound in
  `PaymentsServiceProvider`), so Orders asks for the fee without knowing the gateway.
- `OrderService::cancelSellerOrder`: only for actor `customer` with a refund, the fee is worked out at the moment of
  cancelling; when it applies, the refund is created for what was paid less the fee (`createRefund`'s amount) and the
  fee is saved on the refund; the gateway refund goes out for that amount. Seller, admin and system cancellations
  are never charged. A fee that would leave less than one paisa is not kept.
- Customer order page: the cancel box says either "You get the full ₹… back. Free cancellation until 4:35 PM", or
  "The free cancellation time ended at … Cancelling now keeps the payment gateway charge of ₹35.38: you get ₹1,463.62
  back of the ₹1,499.00 you paid"; after cancelling, the message names the charge kept. The figures are worked out
  again when they confirm.
- Shown where the refund is: the payment timeline ("Paid ₹1,499, payment gateway charge kept ₹35.38 …"), the refund
  box on the order page, the refund-paid email, the admin order page and the admin refunds list.
- Tests: in `tests/Feature/Payments/RazorpayPaymentTest.php` (C2 section).

## As built (C3, branch `cancellation-fee-c3`)

Everything here shows only while the switch is on.

- `CancellationFeeCalculator::policyLine()`: "Free cancellation for 1 hour after paying. After that, until your order
  is packed, the payment gateway charge (about 2.4%) is kept if you cancel." (the window and percent from the
  settings), and `policyUrl()` → `/pages/return-policy` (the "Returns & Refunds" content page).
- Checkout: that line, with a "Cancellation policy" link, under the Online payment option.
- Order page, next to "Cancel Package" (paid online, still cancellable): "Free cancellation until 4:35 PM (12 min 05 s
  left)", counting down and refreshing when it ends; after it, "Cancelling now keeps the gateway charge of ₹35.38".
- Order confirmation email (paid online): "Free cancellation until 4:35 PM, 22 Nov 2026. After that, until your
  order is packed, the payment gateway charge is kept if you cancel."
- Tests: in `tests/Feature/Payments/RazorpayPaymentTest.php` (C3 section).

### Paragraph for the "Returns & Refunds" page (owner to paste in Admin → Content → Pages, after the CA checks it)

> **Cancelling an order paid online.** You can cancel free of charge within 1 hour of paying, and get the full
> amount back. After that, you can still cancel until your order is packed; we then keep the charge our payment
> gateway took on your payment (about 2.4% of the amount, including GST) and refund the rest to the same card, UPI
> or account. The exact amount is shown before you confirm the cancellation. Cash on delivery orders can be
> cancelled free of charge until they are packed. If we or the seller cancel your order for any reason, you always
> get the full amount back. Once your order is packed or shipped, please use a return instead.

## Live stays untouched until it works

Each chunk on its own branch; only new columns; the switch is off after merging, so the site behaves exactly as today
until the owner turns it on in Admin → Payments → Settings after the policy page says it.

## Open questions for the owner

1. **Window:** 60 minutes after paying, or another time (30 minutes, 2 hours, until the seller confirms)?
2. **CA:** GST on the amount kept, and the policy wording.
