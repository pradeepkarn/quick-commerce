# Hold, then capture (online payments)

Status (2026-11-22): asked for by the owner ("please build here"); built on branch `hold-capture`, switched **off**.
Before switching on, the owner checks two things in the Razorpay Dashboard (below).

## Why

Razorpay charges its fee (about 2% + 18% GST) when a payment is **captured**, and keeps it when the payment is
refunded. Today every online payment is captured the moment it is authorised, so every cancelled prepaid order costs
the fee. If the payment is only **authorised** at checkout and captured when the seller packs the order, a customer
who cancels before that costs nothing: the payment is never captured, so there is no fee. The cancellation fee
(docs/prompts/cancellation-fee.md) still covers cancellations after capture.

## How it works (switch on)

1. **Checkout:** the Razorpay order is created with **manual capture** for that order (`payment.capture = manual`,
   `capture_options.manual_expiry_period` = the gateway hold in minutes, `refund_speed = optimum`). The customer pays
   as now. When Razorpay says *authorised*, the site **does not capture**: the payment is saved as **held**
   (`payments.held_at`, `capture_by` = held + "capture anyway after" hours) and the order is confirmed exactly as a
   paid order is today. Orders, sellers, invoices, alerts and the customer all see it as paid.
2. **Capture when packed:** as soon as any package of the order is packed, shipped or delivered (by the seller, a
   label, admin or the courier), the whole payment is captured (Razorpay captures the full amount only). Captured =
   Razorpay's fee is charged and recorded (C1 of the cancellation fee).
3. **Capture anyway:** an hourly job captures held payments that reached `capture_by` (default **72 hours** after
   paying) even if nothing is packed, so Razorpay never gives the money back on its own while the order is open. The
   job also retries captures that failed.
4. **Cancelled before capture:**
   - **Every package cancelled** (by the customer, seller, admin or system): nothing is captured and **no refund call
     is made**. The refund is recorded as **"payment hold released"** and the customer is told their bank returns it
     when the hold ends (Razorpay's hold expiry). The payment is marked released.
   - **Some packages still open:** the cancelled package's refund waits ("will be refunded once your payment is
     confirmed") and goes out through Razorpay right after the capture.
   - The cancellation fee never applies before capture (nothing was charged).
5. **Razorpay gave it back first** (the hold expired before capture, e.g. the hourly job could not reach Razorpay):
   the payment is flagged, the owner is alerted, and the order needs a decision in admin.

The free cancellation window (cancellation fee) counts from **when the customer paid** (`held_at`), not from capture.

## Settings (Admin → Payments → Settings → "Hold, then capture")

- **Switch** (off by default). Only new payments use it; payments already made stay as they were.
- **Capture anyway after** (hours, default 72).
- **Razorpay hold** (minutes, default 5760 = 4 days): sent to Razorpay as the manual expiry; must be longer than
  "capture anyway after" plus 6 hours.

## Before switching on (owner, in the Razorpay Dashboard)

- Payment capture settings: manual capture per order must be allowed on the account (Account & Settings → Payment
  capture). If the account refuses per-order manual capture, Razorpay support enables it.
- The longest manual hold Razorpay allows on the account; set "Razorpay hold" to that or less.
- Note for customers: a card hold simply drops off; with UPI and net banking the money has left their account and
  returns when the hold ends (a few days), which is slower than a normal refund. The Returns & Refunds page should
  say so.

## Build (on `hold-capture`)

- Columns (new, empty): `payments.capture_mode` (`manual` when held), `held_at`, `capture_by`, `capture_error`,
  `hold_released_at`; `payment_settings.hold_enabled` (off), `hold_capture_after_hours` (72),
  `hold_gateway_expiry_minutes` (5760).
- Razorpay: `createOrder(..., holdMinutes)` sends the capture options; a payment Razorpay refunded without capturing
  reads as expired.
- `OnlinePaymentService`: authorised + held → saved as held and the order confirmed (no capture); a later
  "captured" from Razorpay for a held payment just marks it captured (never treated as a second payment);
  `captureHeld()` captures, records the fee, then sends the refunds that were waiting.
- `payments:capture-held` hourly: captures held payments whose order has a package packed or later, or that reached
  `capture_by`; marks released those whose every package is cancelled; flags expired holds.
- Packing triggers an immediate capture attempt after the change is saved (never blocks the seller; failures are
  retried by the job and the owner is told after repeated failure).
- Refunds: `CustomerRefundService` does not call the gateway for a held payment: all packages cancelled → refund
  "hold released" (paid, no gateway); otherwise it waits and is sent after capture.
- Customer: the refund line says "Payment hold released: your bank returns ₹1,499 when the hold ends (usually within
  a few days)."; admin payments list shows "Held until …".
- Tests with `Http::fake` only (no Razorpay calls).

## As built (branch `hold-capture`)

- Migration `2026_11_22_000006_add_hold_capture_fields` (new columns only; rehearsed on a throwaway copy of the live
  database 2026-11-22: only the payments and settings columns were added, no row count changed).
- `Payment::isHeld()` / `paidAt()`; `OnlinePaymentService`: `hold()` on authorisation, `captureHeld()`,
  `releaseHold()`, `holdExpired()`; new flags `hold_expired`, `capture_failed` (shown in Admin → Payments with
  "Held: captured when the order is packed, or by …" and "Hold released …").
- `HeldPaymentCapture` (`forOrder()` after any package change to packed or later; `run()` for
  `payments:capture-held`, hourly in `routes/console.php`).
- Refunds: `GatewayRefundInterface::paymentIsHeld()` / `releaseHold()`; `CustomerRefund::METHOD_HOLD_RELEASED`;
  `CustomerRefundServiceInterface::sendWaitingRefunds()`; payment timeline and refund email wording for a released
  hold and for a refund waiting for capture.
- Cancellation fee: a held payment is never charged a fee; the free window counts from `held_at`.
- Admin → Payments → Settings → **Hold, then capture** (switch, capture anyway after, Razorpay hold), saved on its own.
- Tests: `tests/Feature/Payments/RazorpayPaymentTest.php` (hold section): held at checkout with manual capture sent to
  Razorpay, capture on packing with the fee recorded and the later webhook ignored, all cancelled → released with no
  gateway call, one of two cancelled → refunded after capture, the hourly capture by `capture_by`, an expired hold
  flagged, settings validation.

## Not in this

- Capturing less than the full amount (Razorpay captures the authorised amount only).
- Holding cash-on-delivery orders (nothing to hold).
